<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\Context;
use Bitrix\Sale\Delivery\Services\Manager;
use Bitrix\Sale\Delivery\Services\Table;
use Bitrix\Sale\Order;
use Bitrix\Sale\Shipment;
use DomainException;
use RuntimeException;

/** Адрес и ПВЗ проверяются по службе доставки и товарам выбранной отгрузки. */
final class Manage
{
    public static function candidates(int $id): array
    {
        if (!Access::canEdit($id) || !($order = Order::load($id)) || $order->isCanceled()) {
            return [];
        }
        $result = [];
        foreach ($order->getShipmentCollection() as $shipment) {
            if (!$shipment->isSystem() && self::editable($shipment) && Checkout::accountId($shipment)
                && !Shipments::find((int)$shipment->getId())) {
                $result[] = (int)$shipment->getId();
            }
        }
        return $result;
    }

    private static function editable(Shipment $shipment): bool
    {
        return $shipment->getField('CANCELED') !== 'Y' && $shipment->getField('DEDUCTED') !== 'Y'
            && trim((string)$shipment->getField('TRACKING_NUMBER')) === '';
    }

    public static function isCourier(Shipment $shipment): bool
    {
        $service = Manager::getById((int)$shipment->getDeliveryId());
        return ($service['CONFIG']['MAIN']['KIND'] ?? 'pickup') === 'courier';
    }

    public static function courierOrder(int $orderId, int $shipmentId): bool
    {
        if (!Access::canView($orderId)) {
            return false;
        }
        $shipment = Order::load($orderId)?->getShipmentCollection()->getItemById($shipmentId);
        return $shipment instanceof Shipment && !$shipment->isSystem() && self::isCourier($shipment);
    }

    public static function services(): array
    {
        if (!Access::canWrite()) {
            return [];
        }
        $rows = Table::getList(['select'=>['ID','NAME','CONFIG'], 'filter'=>[
            '@CLASS_NAME'=>[Handler::class, '\\'.Handler::class], '=ACTIVE'=>'Y',
        ]]);
        $result = [];
        while ($row = $rows->fetch()) {
            if (($row['CONFIG']['MAIN']['KIND'] ?? 'pickup') === 'pickup') {
                $result[(int)$row['ID']] = $row['NAME'];
            }
        }
        return $result;
    }

    private static function context(int $orderId, int $shipmentId): array
    {
        if (!Access::canEdit($orderId)) {
            throw new RuntimeException('Нет права изменять этот заказ.');
        }
        $order = Order::load($orderId);
        $shipment = $order?->getShipmentCollection()->getItemById($shipmentId);
        if (!$shipment instanceof Shipment || $shipment->isSystem() || $order->isCanceled()
            || !self::editable($shipment) || !($account = Checkout::accountId($shipment))) {
            throw new DomainException('Проверьте службу доставки, трек-номер и состояние отгрузки.');
        }
        return [$order, $shipment, $account];
    }

    public static function search(int $orderId, int $shipmentId, int $delivery, string $city, string $id): array
    {
        if ($orderId) {
            [$order, $shipment, $account] = self::context($orderId, $shipmentId);
            if (self::isCourier($shipment)) {
                throw new DomainException('Для курьера укажите адрес дома вместо ПВЗ.');
            }
        } else {
            if ($shipmentId || !isset(self::services()[$delivery])) {
                throw new DomainException('Выберите действующую службу Ozon.');
            }
            $account = (int)(Manager::getById($delivery)['CONFIG']['MAIN']['ACCOUNT_ID'] ?? 0);
        }
        if ($id !== '') {
            return Points::info($account, [Delivery::pointId($id)]);
        }
        if ($city !== '') {
            $places = Checkout::cities($city);
            if (count($places) !== 1) {
                throw new DomainException('Город не найден или совпадает несколько названий. Укажите номер ПВЗ.');
            }
            [$lat, $lon] = [$places[0]['lat'], $places[0]['lon']];
        } elseif (isset($order)) {
            $prop = Checkout::properties($order)['location'];
            [$lat, $lon] = Checkout::center($prop ? (string)$prop->getValue() : '');
        }
        if (!isset($lat, $lon) || $lat === '') {
            throw new DomainException('Укажите город или номер ПВЗ.');
        }
        $clusters = Points::map($account, [
            'south'=>max(-90, $lat - .08), 'north'=>min(90, $lat + .08),
            'west'=>max(-180, $lon - .16), 'east'=>min(180, $lon + .16), 'zoom'=>14,
        ]);
        $distance = static fn($group) => ($group['lat'] - $lat)**2 + (($group['lon'] - $lon)*cos(deg2rad($lat)))**2;
        usort($clusters, static fn($a, $b) => $distance($a) <=> $distance($b));
        $ids = [];
        foreach ($clusters as $cluster) {
            foreach ($cluster['ids'] as $point) {
                $ids[$point] = $point;
                if (count($ids) === 50) {
                    break 2;
                }
            }
        }
        return $ids ? Points::info($account, array_values($ids)) : [];
    }

    private static function check(Order $order, Shipment $shipment, int $account, string $id, ?array $courier = null): array
    {
        $props = Checkout::properties($order);
        $phone = Phone::normalize((string)($props['phone'] ? $props['phone']->getValue() : ''));
        if (self::isCourier($shipment) !== ($courier !== null)) {
            throw new DomainException('Проверьте выбранный способ доставки и адрес получения.');
        }
        if ($courier !== null) {
            foreach (['latitude', 'longitude'] as $coordinate) {
                if (is_string($courier[$coordinate] ?? null)) {
                    $courier[$coordinate] = str_replace(',', '.', trim($courier[$coordinate]));
                }
            }
            $city = Checkout::cityQuery($props['location'] ? (string)$props['location']->getValue() : '');
            $courier = Courier::normalize($courier, $city);
            $point = Courier::point($courier);
            if ($id !== '' && !hash_equals($point['id'], $id)) {
                throw new DomainException('Адрес изменился. Проверьте его ещё раз.');
            }
        } else {
            $point = Points::info($account, [Delivery::pointId($id)])[0] ?? null;
            if (!$point || (string)$point['id'] !== $id || empty($point['address'])) {
                throw new DomainException('Пункт выдачи недоступен. Выберите другой.');
            }
        }
        $items = Cargo::fromShipment($shipment, $account);
        $quote = Delivery::checkout($account, $items, $point['id'], $phone, $courier);
        if (!empty($quote['email_required']) && (!$props['email'] || !filter_var($props['email']->getValue(), FILTER_VALIDATE_EMAIL))) {
            throw new DomainException('Для этого получателя заполните электронную почту в заказе.');
        }
        $point['phone'] = $phone;
        $point['eta'] = $quote['eta'];
        $point['price'] = (float)$shipment->getPrice();
        $point['estimate'] = isset($quote['cost']) ? Business::tariff($quote) / 100 : null;
        $point['digest'] = hash('sha256', json_encode([$account, $items, $point, $order->getId(),
            $shipment->getId(), $shipment->getDeliveryId()], JSON_THROW_ON_ERROR));
        return $point;
    }

    private static function address(Order $order, array $point): bool
    {
        $address = Checkout::properties($order)['address'];
        if (!$address || (string)$address->getValue() === $point['address']) {
            return false;
        }
        // A shared order property cannot describe different destinations for multiple shipments.
        $count = 0;
        foreach ($order->getShipmentCollection() as $entry) {
            if (!$entry->isSystem() && ++$count > 1) {
                return false;
            }
        }
        if (!$address->setValue($point['address'])->isSuccess()) {
            throw new RuntimeException('Не удалось записать адрес доставки.');
        }
        return true;
    }

    public static function newPoint(Order $order, Shipment $shipment, int $account): array
    {
        $request = Context::getCurrent()->getRequest();
        $raw = $request->getPost('CHESTNOV_OZON_MANUAL');
        if ($raw === null && is_array($form = $request->getPost('order'))) {
            $raw = $form['CHESTNOV_OZON_MANUAL'] ?? null;
        }
        if ($raw === null || $raw === '') {
            // An unbound draft can be completed in the saved card. Never send it to Ozon.
            return ['pending'=>true, 'id'=>''];
        }
        if (!is_string($raw) || !preg_match('/^([1-9]\d*):([1-9]\d{0,18})$/D', $raw, $matches)
            || (int)$matches[1] !== (int)$shipment->getDeliveryId()) {
            throw new DomainException('Выбранный ПВЗ относится к другой службе. Выберите его заново.');
        }
        $point = self::check($order, $shipment, $account, $matches[2]);
        self::address($order, $point);
        return $point;
    }

    private static function addressContext(int $orderId, int $shipmentId, int $revision): array
    {
        $context = self::context($orderId, $shipmentId);
        $binding = Shipments::find($shipmentId);
        if ((int)($binding['REVISION'] ?? 0) !== $revision
            || ($binding && ((int)$binding['ORDER_ID'] !== $orderId || $binding['STATE'] !== 'READY'))) {
            throw new DomainException('Отгрузка уже изменилась. Проверьте её перед выбором адреса.');
        }
        return $context;
    }

    public static function locate(int $orderId, int $shipmentId, int $revision, array $input): array
    {
        [$order, $shipment, $account] = self::addressContext($orderId, $shipmentId, $revision);
        if (!self::isCourier($shipment) || Accounts::get($account)['MODE'] !== 'seller') {
            throw new DomainException('Поиск адреса доступен для курьерской доставки Seller.');
        }
        $location = Checkout::properties($order)['location'];
        return Courier::locate($input, Checkout::cityQuery($location ? (string)$location->getValue() : ''));
    }

    public static function choose(int $orderId, int $shipmentId, int $revision, string $id, ?string $digest,
        ?array $courier = null): array
    {
        [$order, $shipment, $account] = self::addressContext($orderId, $shipmentId, $revision);
        $point = self::check($order, $shipment, $account, $id, $courier);
        if ($digest === null) {
            return $point;
        }
        if (!hash_equals($point['digest'], $digest)) {
            throw new DomainException('Состав или условия изменились. Проверьте доставку ещё раз.');
        }
        Shipments::bind($orderId, $shipmentId, $account, $point, $revision, static function () use ($order, $point) {
            if (self::address($order, $point)) {
                $save = $order->save();
                if (!$save->isSuccess() || $save->getWarningMessages()) {
                    throw new RuntimeException('Не удалось сохранить адрес в Битриксе. Проверьте заказ.');
                }
            }
        });
        Audit::write($courier === null ? 'PICKUP_CHANGED' : 'COURIER_CHANGED', $account, $orderId);
        return $point;
    }

    public static function canRecover(array $row): bool
    {
        global $USER;
        return $USER && $USER->IsAdmin() && empty($row['OZON_NUMBER'])
            && ($row['STATE'] === 'UNCERTAIN' || ($row['STATE'] === 'CREATING' && (int)($row['UPDATED_AT'] ?? 0) < time() - 600));
    }

    /** Reconcile an earlier write without sending any new order to Ozon. */
    public static function recover(array $row, string $number, string $posting): void
    {
        $id = (int)$row['ORDER_ID'];
        $sid = (int)$row['SHIPMENT_ID'];
        if (!self::canRecover($row) || !preg_match('~^[A-Za-z0-9._/-]{1,100}$~D', $number)) {
            throw new DomainException('Проверьте состояние отгрузки и номер заказа Ozon.');
        }
        [, , $account] = self::context($id, $sid);
        if ($account !== (int)$row['ACCOUNT_ID'] || Accounts::get($account)['MODE'] !== $row['MODE']) {
            throw new DomainException('Изменился кабинет Ozon. Проверьте службу доставки.');
        }
        $state = 'CREATED';
        $fields = ['OZON_NUMBER'=>$number, 'POSTINGS'=>'[]'];
        if ($row['MODE'] === 'business') {
            $expected = (int)(json_decode((string)$row['POSTINGS'], true)['expected'] ?? 1);
            $numbers = preg_split('/[,\s]+/', trim($posting), -1, PREG_SPLIT_NO_EMPTY);
            if ($expected < 1 || $expected > 100 || count($numbers) !== $expected || count(array_unique($numbers)) !== $expected) {
                throw new DomainException('Укажите все номера посылок. Ожидается '. $expected . '.');
            }
            $replies = Orders::readPostings($account, $numbers);
            $byIndex = [];
            foreach ($numbers as $part) {
                $reply = $replies[$part] ?? null;
                if (!$reply || $reply['order_number'] !== $number
                    || !preg_match('/^'.$id.'-'.$sid.'-([1-9]\d*)$/D', $reply['posting_external_id'], $match)
                    || (int)$match[1] > $expected || isset($byIndex[$match[1]])
                    || ($reply['order_external_id'] !== '' && $reply['order_external_id'] !== "$id-$sid")
                    || ($reply['delivery_point_id'] !== '' && $reply['delivery_point_id'] !== (string)$row['POINT_ID'])) {
                    throw new DomainException('В Ozon не совпали заказ, отгрузка или пункт выдачи.');
                }
                $byIndex[$match[1]] = $part;
            }
            ksort($byIndex);
            $fields['POSTINGS'] = json_encode(array_values($byIndex), JSON_THROW_ON_ERROR);
            if ($expected === 1) {
                $state = Orders::stateForStatus('business', $reply['status']);
                $fields['REMOTE_STATUS'] = $reply['status'];
                $fields['DELIVERY_AT'] = $reply['delivery_at'];
            } else {
                $state = 'MULTI';
            }
        } elseif ($row['MODE'] !== 'seller' || $posting !== '') {
            throw new DomainException('Проверьте тип кабинета Ozon.');
        }
        $saved = Shipments::recover($row, $state, $fields);
        if ($state === 'MULTI') {
            Tracking::business($saved, $replies);
            $saved = Shipments::find($sid);
            $state = $saved['STATE'];
        }
        Audit::write('MANUAL_RECOVERY', $account, $id);
        if (!in_array($state, ['CANCELLED', 'CANCELLING'], true)) {
            Orders::syncTracking($saved);
        }
    }
}
