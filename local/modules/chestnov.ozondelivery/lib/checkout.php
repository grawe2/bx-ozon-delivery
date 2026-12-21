<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\Context;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Page\Asset;
use Bitrix\Sale\Delivery\Services\Manager;
use Bitrix\Sale\Location\LocationTable;
use Bitrix\Sale\Order;
use Bitrix\Sale\ResultError;
use Bitrix\Sale\Shipment;

final class Checkout
{
    private const SESSION = 'chestnov.ozondelivery.checkout';
    private const TTL = 1800;
    private static array $markers = [];
    private static array $pending = [];

    public static function handlers(): EventResult
    {
        return new EventResult(EventResult::SUCCESS, [
            '\\' . Handler::class => '/local/modules/chestnov.ozondelivery/lib/handler.php',
        ], 'chestnov.ozondelivery');
    }

    private static function assets(): void
    {
        static $added = false;
        if (!$added) {
            $added = true;
            \CJSCore::Init(['core']);
            Asset::getInstance()->addJs('/local/modules/chestnov.ozondelivery/assets/checkout.js');
            Asset::getInstance()->addCss('/local/modules/chestnov.ozondelivery/assets/checkout.css');
        }
    }

    /** Also load the picker if a later location change first makes Ozon available. */
    public static function onJsData(&$result, &$parameters): void
    {
        self::assets();
        if (!isset($result['JS_DATA']['DELIVERY']) || !is_array($result['JS_DATA']['DELIVERY'])) {
            return;
        }
        foreach ($result['JS_DATA']['DELIVERY'] as $key => &$service) {
            $id = (int)($service['ID'] ?? $key);
            // Some templates keep failed services selectable even without a pickup widget.
            if ((self::$markers[$id] ?? null) === false) {
                unset($result['JS_DATA']['DELIVERY'][$key]);
                continue;
            }
            if (!isset(self::$markers[$id])) {
                continue;
            }
            if (empty($service['LOGOTIP_SRC']) && empty($service['LOGOTIP'])) {
                $service['LOGOTIP_SRC'] = '/local/modules/chestnov.ozondelivery/assets/pickup.svg';
            }
            $description = (string)($service['DESCRIPTION'] ?? '');
            if (!str_contains($description, 'class="chestnov-ozon"')) {
                $service['DESCRIPTION'] = $description . self::$markers[$id];
            }
        }
        unset($service);
    }

    private static function service(int $id, bool $active): int
    {
        if ($id < 1) {
            return 0;
        }
        $row = Manager::getById($id);
        if (!$row || ltrim((string)$row['CLASS_NAME'], '\\') !== Handler::class || ($active && $row['ACTIVE'] !== 'Y')) {
            return 0;
        }
        $account = (int)($row['CONFIG']['MAIN']['ACCOUNT_ID'] ?? 0);
        if (!$account) {
            throw new \DomainException('Подключение Ozon не настроено.');
        }
        return $account;
    }

    public static function accountId(Shipment $shipment): int
    {
        return self::service((int)$shipment->getDeliveryId(), false);
    }

    public static function properties(Order $order): array
    {
        $props = $order->getPropertyCollection();
        return [
            'location' => $props->getDeliveryLocation() ?: $props->getItemByOrderPropertyCode('LOCATION'),
            'phone' => $props->getPhone() ?: $props->getItemByOrderPropertyCode('PHONE'),
            'email' => $props->getUserEmail() ?: $props->getItemByOrderPropertyCode('EMAIL'),
            'address' => (is_callable([$props, 'getAddress']) ? $props->getAddress() : null)
                ?: $props->getItemByOrderPropertyCode('ADDRESS') ?: $props->getItemByOrderPropertyCode('DELIVERY_ADDRESS'),
        ];
    }

    public static function center(string $code): array
    {
        if ($code !== '') {
            $row = LocationTable::getList([
                'select'=>['LATITUDE','LONGITUDE'], 'filter'=>['=CODE'=>$code], 'limit'=>1,
            ])->fetch();
            if ($row && ((float)$row['LATITUDE'] || (float)$row['LONGITUDE'])) {
                return [(float)$row['LATITUDE'], (float)$row['LONGITUDE']];
            }
        }
        return ['', ''];
    }

    /** Build the geocoder query from the Bitrix location tree, excluding street and address fields. */
    public static function cityQuery(string $code): string
    {
        if ($code === '') {
            return '';
        }
        try {
            $path = LocationTable::getPathToNodeByCode($code, [
                'select'=>['DEPTH_LEVEL', 'PLACE_NAME'=>'NAME.NAME', 'PLACE_TYPE'=>'TYPE.CODE'],
                'filter'=>['=NAME.LANGUAGE_ID'=>'ru'],
            ]);
            $parts = [];
            $locality = false;
            while ($row = $path->fetch()) {
                $type = (string)$row['PLACE_TYPE'];
                $name = trim((string)$row['PLACE_NAME']);
                $isTown = in_array($type, ['CITY', 'VILLAGE', 'TOWN', 'SETTLEMENT'], true);
                if ($name === '' || (!$isTown && !in_array($type, ['COUNTRY', 'REGION', 'SUBREGION', 'DISTRICT'], true))) {
                    continue;
                }
                $locality = $locality || $isTown;
                $parts[(int)$row['DEPTH_LEVEL']] = $name;
            }
            ksort($parts, SORT_NUMERIC);
            return $locality ? implode(', ', array_unique($parts)) : '';
        } catch (\Throwable) {
            // A missing location translation must not prevent checkout with Bitrix coordinates.
            return '';
        }
    }

    public static function cities(string $query): array
    {
        $query = trim($query);
        if (!preg_match('/^[\p{L}0-9 .-]{2,80}$/uD', $query)) {
            throw new \DomainException('Укажите название города от 2 до 80 символов.');
        }
        $rows = LocationTable::getList([
            'select'=>['CITY_NAME'=>'NAME.NAME', 'LATITUDE', 'LONGITUDE'],
            'filter'=>['=NAME.LANGUAGE_ID'=>'ru', '=NAME.NAME'=>$query, '!=LATITUDE'=>0],
            'limit'=>15,
        ]);
        $cities = [];
        while ($row = $rows->fetch()) {
            $cities[] = ['name'=>$row['CITY_NAME'], 'lat'=>(float)$row['LATITUDE'], 'lon'=>(float)$row['LONGITUDE']];
        }
        return $cities;
    }

    private static function fingerprint(array $items, int $account, string $location): string
    {
        usort($items, static fn($a,$b) => strcmp($a['offer_id'], $b['offer_id']));
        return hash('sha256', json_encode([$account,$location,$items], JSON_THROW_ON_ERROR));
    }

    /** Only the shipment calculated by Bitrix supplies prices, SKUs and quantities. */
    public static function capture(Shipment $shipment, int $delivery, int $account, string $key, bool $dynamic = false, bool $courier = false): string
    {
        // A later successful calculation for this basket replaces the failure marker.
        self::$markers[$delivery] = false;
        $order = $shipment->getCollection()->getOrder();
        $site = (string)$order->getSiteId();
        $props = self::properties($order);
        $location = (string)($props['location'] ? $props['location']->getValue() : '');
        $items = Cargo::fromShipment($shipment, $account, $delivery);
        $hash = self::fingerprint($items, $account, $location);
        $state = &$_SESSION[self::SESSION][$site][$delivery];
        if (($state['hash'] ?? '') !== $hash || ($state['until'] ?? 0) < time() || ($state['dynamic'] ?? null) !== $dynamic
            || ($state['courier'] ?? false) !== $courier) {
            // Bitrix can price an intermediate basket while recalculating the final order.
            // Keep at most one confirmed quote, and restore it only for exactly the same basket.
            $saved = null;
            if ($dynamic && !empty($state['dynamic']) && $state['account'] === $account && $state['until'] >= time()) {
                $saved = isset($state['fee'])
                    ? array_intersect_key($state, array_flip(['hash','fee','point','expires','checked']))
                    : ($state['saved'] ?? null);
            }
            $state = compact('account','location','items','hash','dynamic','courier');
            if (($saved['expires'] ?? 0) > time()) {
                if ($saved['hash'] === $hash) {
                    $state += $saved;
                } else {
                    $state['saved'] = $saved;
                }
            }
        }
        $state['until'] = time() + self::TTL;
        [$lat, $lon] = self::center($location);
        $attrs = compact('delivery','site','location','lat','lon','key');
        $attrs['city'] = self::cityQuery($location);
        $attrs['kind'] = $courier ? 'courier' : 'pickup';
        $attrs['revision'] = substr($hash, 0, 16) . ($dynamic ? 'd' : '') . ($courier ? 'c' : '');
        foreach ($props as $role=>$property) {
            $attrs[$role . '-id'] = $property ? (int)$property->getPropertyId() : 0;
        }
        $html = '<div class="chestnov-ozon"';
        foreach ($attrs as $name=>$value) {
            $html .= ' data-' . $name . '="' . htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }
        self::assets();
        return self::$markers[$delivery] = $html . '></div>';
    }

    public static function selectedPrice(Shipment $shipment, int $delivery): ?float
    {
        $site = (string)$shipment->getCollection()->getOrder()->getSiteId();
        $state = $_SESSION[self::SESSION][$site][$delivery] ?? [];
        return !empty($state['dynamic']) && ($state['expires'] ?? 0) > time() && isset($state['fee'])
            ? $state['fee'] / 100 : null;
    }

    private static function throttle(string $action): void
    {
        $bucket = in_array($action, ['check','select','courier'], true) ? 'phone' : 'map';
        $rate = &$_SESSION[self::SESSION . '.rate'][$bucket];
        if (($rate['expires'] ?? 0) <= time()) {
            $rate = ['expires'=>time()+60, 'count'=>0];
        }
        if (++$rate['count'] > ($bucket === 'phone' ? 12 : 100)) {
            throw new \DomainException('Слишком много запросов. Повторите через минуту.');
        }
    }

    public static function pickup(array $input): array
    {
        $action = (string)($input['action'] ?? '');
        self::throttle($action);
        $site = (string)($input['site'] ?? '');
        $delivery = (int)($input['delivery'] ?? 0);
        if (!isset($_SESSION[self::SESSION][$site][$delivery])) {
            throw new \DomainException('Обновите оформление заказа и выберите доставку заново.');
        }
        $state = &$_SESSION[self::SESSION][$site][$delivery];
        $account = $state['account'];
        if ($state['until'] < time() || $state['location'] !== (string)($input['location'] ?? '')
            || self::service($delivery, true) !== $account) {
            throw new \DomainException('Данные доставки изменились. Обновите оформление заказа.');
        }
        if ($action === 'restore') {
            return ['point'=>($state['expires'] ?? 0) > time() ? $state['point'] : null];
        }
        if ($action === 'clear') {
            if (isset($state['saved']['point']) && $state['saved']['point']['id'] === ($input['point'] ?? null)) {
                unset($state['saved']);
            }
            if (isset($state['point']) && $state['point']['id'] === ($input['point'] ?? null)) {
                unset($state['point'], $state['expires'], $state['fee']);
            }
            return [];
        }
        $phone = Phone::normalize((string)($input['phone'] ?? ''));
        if ($action === 'check') {
            $required = Delivery::checkPhone($account, $phone);
            $state['checked'] = $phone;
            return ['emailRequired'=>$required];
        }
        if (($state['checked'] ?? '') !== $phone) {
            throw new \DomainException('Сначала проверьте номер телефона.');
        }
        if ($action === 'courier' || !empty($state['courier'])) {
            if ($action !== 'courier' || empty($state['courier'])) {
                throw new \DomainException('Проверьте выбранный способ доставки.');
            }
            $address = Courier::normalize($input, self::cityQuery($state['location']));
            $point = Courier::point($address);
            $quote = Delivery::checkout($account, $state['items'], $point['id'], $phone, $address);
            $point += ['phone'=>$phone, 'eta'=>$quote['eta'], 'emailRequired'=>!empty($quote['email_required'])];
            $state['expires'] = time() + self::TTL;
            $state['point'] = $point;
            return ['point'=>$point];
        }
        if ($action === 'city') {
            return ['cities'=>self::cities((string)($input['query'] ?? ''))];
        }
        if ($action === 'map') {
            return ['clusters'=>Points::map($account, $input)];
        }
        if ($action === 'points') {
            $ids = json_decode((string)($input['ids'] ?? ''), true);
            if (!is_array($ids) || !array_is_list($ids)) {
                throw new \DomainException('Не удалось определить пункты выдачи.');
            }
            $points = Points::info($account, $ids);
            if ($points && Delivery::business($account)) {
                $points = Business::available($account, $points, $state['items']);
            }
            return ['points'=>$points];
        }
        if ($action === 'select') {
            $id = (string)Delivery::pointId((string)($input['point'] ?? ''));
            $info = Points::info($account, [$id])[0] ?? null;
            if (!$info || (string)$info['id'] !== $id || empty($info['address'])) {
                throw new \DomainException('Этот ПВЗ недоступен. Выберите другой.');
            }
            $quote = Delivery::checkout($account, $state['items'], $id, $phone);
            $point = [
                'id'=>$id, 'address'=>$info['address'], 'name'=>$info['name'], 'phone'=>$phone,
                'hours'=>$info['hours'] ?? '', 'description'=>$info['description'] ?? '',
                'eta'=>$quote['eta'], 'emailRequired'=>!empty($quote['email_required']),
            ];
            if (!empty($state['dynamic'])) {
                $state['fee'] = Business::tariff($quote);
                $point['costText'] = number_format($state['fee'] / 100, 2, ',', ' ') . ' ₽';
            }
            unset($state['saved']);
            $state['point'] = $point;
            $state['expires'] = time() + self::TTL;
            return ['point'=>$state['point']];
        }
        throw new \DomainException('Неизвестная операция выбора ПВЗ.');
    }

    public static function beforeSave(Event $event): ?EventResult
    {
        $order = $event->getParameter('ENTITY');
        if (!$order instanceof Order || $order->getId()) {
            return null;
        }
        $key = spl_object_id($order);
        unset(self::$pending[$key]);
        try {
            $site = (string)$order->getSiteId();
            $adminOrder = defined('ADMIN_SECTION') && ADMIN_SECTION === true;
            $manual = [];
            foreach ($order->getShipmentCollection() as $shipment) {
                if ($shipment->isSystem() || !($account = self::accountId($shipment))) {
                    continue;
                }
                $delivery = (int)$shipment->getDeliveryId();
                if ($adminOrder) {
                    if (!Access::canCreate($site)) {
                        throw new \DomainException('Нет права выбирать доставку Ozon для нового заказа.');
                    }
                    if (self::service($delivery, true) !== $account) {
                        throw new \DomainException('Выберите действующую службу Ozon.');
                    }
                    $manual[] = compact('shipment','account','site','delivery');
                    continue;
                }
                $state = $_SESSION[self::SESSION][$site][$delivery] ?? [];
                $point = $state['point'] ?? null;
                $props = self::properties($order);
                $location = (string)($props['location'] ? $props['location']->getValue() : '');
                $request = Context::getCurrent()->getRequest();
                $posted = $request->getPost('CHESTNOV_OZON_POINT');
                if ($posted === null && is_array($form = $request->getPost('order'))) {
                    $posted = $form['CHESTNOV_OZON_POINT'] ?? null;
                }
                if (!$point || ($state['expires'] ?? 0) <= time() || $state['account'] !== $account
                    || self::service($delivery, true) !== $account || !is_scalar($posted) || $point['id'] !== (string)$posted
                    || $state['hash'] !== self::fingerprint(Cargo::fromShipment($shipment, $account), $account, $location)) {
                    throw new \DomainException('Подтвердите адрес доставки или пункт выдачи Ozon для текущего заказа.');
                }
                if ($props['phone'] && Phone::normalize((string)$props['phone']->getValue()) !== $point['phone']) {
                    throw new \DomainException('Телефон изменился. Подтвердите доставку Ozon заново.');
                }
                if ($point['emailRequired'] && (!$props['email'] || !filter_var($props['email']->getValue(), FILTER_VALIDATE_EMAIL))) {
                    throw new \DomainException('Для получения в Ozon укажите электронную почту.');
                }
                $config = Manager::getById($delivery)['CONFIG']['MAIN'] ?? [];
                if ((($config['KIND'] ?? '') === 'courier') !== !empty($point['courier'])) {
                    throw new \DomainException('Способ доставки изменился. Обновите оформление заказа.');
                }
                $dynamic = ($config['TARIFF'] ?? '') === 'ozon';
                if ($dynamic !== !empty($state['dynamic']) || ($dynamic && (!isset($state['fee'])
                    || (int)round((float)$shipment->getField('BASE_PRICE_DELIVERY') * 100) !== $state['fee']))) {
                    throw new \DomainException('Стоимость доставки изменилась. Пересчитайте заказ и подтвердите новый тариф.');
                }
                if ($props['address'] && !$props['address']->setValue($point['address'])->isSuccess()) {
                    throw new \DomainException('Не удалось записать адрес доставки в заказ.');
                }
                self::$pending[$key][] = compact('shipment','account','point','site','delivery');
            }
            foreach ($manual as $draft) {
                // A new order form has only one picker, and unsaved shipment IDs are indistinguishable.
                $point = count($manual) === 1 ? Manage::newPoint($order, $draft['shipment'], $draft['account'])
                    : ['pending'=>true, 'id'=>''];
                self::$pending[$key][] = $draft + ['point'=>$point, 'manual'=>true];
            }
        } catch (\Throwable $e) {
            unset(self::$pending[$key]);
            $message = $e instanceof \DomainException ? $e->getMessage() : 'Не удалось проверить доставку Ozon.';
            return new EventResult(EventResult::ERROR, new ResultError($message, 'CHESTNOV_OZON_PICKUP'), 'chestnov.ozondelivery');
        }
        return null;
    }

    public static function afterSave(Event $event): void
    {
        $order = $event->getParameter('ENTITY');
        if (!$order instanceof Order || !$order->getId() || !$event->getParameter('IS_NEW')) {
            return;
        }
        $key = spl_object_id($order);
        $bindings = self::$pending[$key] ?? [];
        unset(self::$pending[$key]);
        foreach ($bindings as $data) {
            $shipment = $data['shipment'];
            try {
                Shipments::bind((int)$order->getId(), (int)$shipment->getId(), $data['account'], $data['point']);
                if (empty($data['manual'])) {
                    unset($_SESSION[self::SESSION][$data['site']][$data['delivery']]);
                }
            } catch (\Throwable) {
                \CEventLog::Add([
                    'SEVERITY'=>'ERROR', 'AUDIT_TYPE_ID'=>'CHESTNOV_OZON_BIND', 'MODULE_ID'=>'chestnov.ozondelivery',
                    'ITEM_ID'=>(int)$order->getId(), 'DESCRIPTION'=>'Ошибка записи места доставки ' . $data['point']['id']
                        . ' для отгрузки ' . (int)$shipment->getId() . '. Проверьте заказ до передачи в Ozon.',
                ]);
            }
        }
    }
}
