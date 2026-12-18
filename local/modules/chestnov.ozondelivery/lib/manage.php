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

/** Administrative pickup changes always use the selected shipment's actual service and basket. */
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

    public static function services(): array
    {
        if (!Access::canWrite()) {
            return [];
        }
        $rows = Table::getList(['select'=>['ID','NAME'], 'filter'=>[
            '@CLASS_NAME'=>[Handler::class, '\\'.Handler::class], '=ACTIVE'=>'Y',
        ]]);
        $result = [];
        while ($row = $rows->fetch()) {
            $result[(int)$row['ID']] = $row['NAME'];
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
            [$order, , $account] = self::context($orderId, $shipmentId);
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

    private static function check(Order $order, Shipment $shipment, int $account, string $id): array
    {
        $props = Checkout::properties($order);
        $phone = Phone::normalize((string)($props['phone'] ? $props['phone']->getValue() : ''));
        $point = Points::info($account, [Delivery::pointId($id)])[0] ?? null;
        if (!$point || (string)$point['id'] !== $id || empty($point['address'])) {
            throw new DomainException('Пункт выдачи недоступен. Выберите другой.');
        }
        $items = Cargo::fromShipment($shipment, $account);
        $quote = Delivery::checkout($account, $items, $id, $phone);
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
            throw new RuntimeException('Не удалось записать адрес ПВЗ.');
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

    public static function choose(int $orderId, int $shipmentId, int $revision, string $id, ?string $digest): array
    {
        [$order, $shipment, $account] = self::context($orderId, $shipmentId);
        $binding = Shipments::find($shipmentId);
        if ((int)($binding['REVISION'] ?? 0) !== $revision
            || ($binding && ((int)$binding['ORDER_ID'] !== $orderId || $binding['STATE'] !== 'READY'))) {
            throw new DomainException('Отгрузка уже изменилась. Проверьте её перед выбором ПВЗ.');
        }
        $point = self::check($order, $shipment, $account, $id);
        if ($digest === null) {
            return $point;
        }
        if (!hash_equals($point['digest'], $digest)) {
            throw new DomainException('Состав или условия изменились. Проверьте ПВЗ ещё раз.');
        }
        Shipments::bind($orderId, $shipmentId, $account, $point, $revision, static function () use ($order, $point) {
            if (self::address($order, $point)) {
                $save = $order->save();
                if (!$save->isSuccess() || $save->getWarningMessages()) {
                    throw new RuntimeException('Не удалось сохранить адрес в Битриксе. Проверьте заказ.');
                }
            }
        });
        Audit::write('PICKUP_CHANGED', $account, $orderId);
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
            $reply = Orders::readStatus($account, $posting);
            if ($reply['order_number'] !== $number || $reply['posting_external_id'] !== "$id-$sid-1"
                || ($reply['order_external_id'] !== '' && $reply['order_external_id'] !== "$id-$sid")
                || ($reply['delivery_point_id'] !== '' && $reply['delivery_point_id'] !== (string)$row['POINT_ID'])) {
                throw new DomainException('В Ozon не совпали заказ, отгрузка или пункт выдачи.');
            }
            $state = Orders::stateForStatus('business', $reply['status']);
            $fields['POSTINGS'] = json_encode([$posting], JSON_THROW_ON_ERROR);
            $fields['REMOTE_STATUS'] = $reply['status'];
            $fields['DELIVERY_AT'] = $reply['delivery_at'];
        } elseif ($row['MODE'] !== 'seller' || $posting !== '') {
            throw new DomainException('Проверьте тип кабинета Ozon.');
        }
        $saved = Shipments::recover($row, $state, $fields);
        Audit::write('MANUAL_RECOVERY', $account, $id);
        if (!in_array($state, ['CANCELLED', 'CANCELLING'], true)) {
            Orders::syncTracking($saved);
        }
    }
}
