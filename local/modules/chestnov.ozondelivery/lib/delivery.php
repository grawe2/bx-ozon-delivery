<?php
namespace Chestnov\OzonDelivery;

final class Delivery
{
    public static function business(int $account): bool
    {
        return Accounts::get($account)['MODE'] === 'business';
    }

    public static function checkPhone(int $account, string $phone): bool
    {
        $phone = Phone::normalize($phone);
        if (self::business($account)) {
            $data = Api::post($account, '/v1/delivery/check-client', ['phone_number'=>'+'.$phone]);
            if (($data['can_be_delivered'] ?? null) !== true) {
                throw new \DomainException('Доставка недоступна для этого номера. Проверьте регистрацию в Ozon.');
            }
            return false;
        }
        $data = Api::post($account, '/v1/delivery/check', ['client_phone'=>$phone]);
        if (!is_bool($data['is_possible'] ?? null)) {
            throw new \RuntimeException('Ozon не подтвердил проверку получателя.');
        }
        return !$data['is_possible'];
    }

    public static function checkout(int $accountId, array $items, string $pointId, string $phone, ?array $courier = null): array
    {
        $phone = Phone::normalize($phone);
        if ($courier !== null) {
            $courier = Courier::normalize($courier);
            if (self::business($accountId) || !hash_equals(Courier::id($courier), $pointId)) {
                throw new \DomainException('Проверьте адрес и способ получения заказа.');
            }
        }
        $point = $courier === null ? self::pointId($pointId) : null;
        $emailRequired = self::checkPhone($accountId, $phone);
        if (self::business($accountId)) {
            $request = Business::quoteRequest($items, $point, $phone, (int)Accounts::get($accountId)['METHOD_ID']);
            $response = Api::post($accountId, '/v1/order/checkout', $request);
            return Business::quote($request, $response) + ['map_point_id'=>$pointId];
        }
        $request = [
            'buyer_phone'=>$phone, 'delivery_schema'=>'MIX',
            'delivery_type'=>$courier ? ['courier'=>['coordinates'=>$courier['coordinates']]] : ['pick_up'=>['map_point_id'=>$point]],
            'items'=>array_map(static fn($v)=>['offer_id'=>$v['offer_id'],'quantity'=>$v['quantity']],$items),
        ];
        $response = Api::post($accountId,'/v2/delivery/checkout',$request);
        $splits = $response['splits'] ?? [];
        self::validate($items, $splits, $courier !== null);
        $dates = [];
        foreach ($splits as $split) {
            $slot = $split['delivery_method']['timeslots'][0];
            $date = $slot['client_date_range']['to'] ?? '';
            if ($date && ($when = strtotime($date))) {
                $dates[] = $when;
            }
        }
        return ['splits'=>$splits, 'map_point_id'=>$pointId, 'email_required'=>$emailRequired, 'courier'=>$courier,
            'eta'=>$dates ? 'до '.date('d.m.Y',max($dates)) : ''];
    }

    public static function pointId(string $id): int
    {
        if (!preg_match('/^[1-9]\d{0,18}$/D',$id) || (string)(int)$id !== $id) {
            throw new \DomainException('Некорректный номер ПВЗ.');
        }
        return (int)$id;
    }

    public static function validate(array $items, array $splits, bool $courier = false): void
    {
        $remaining = array_column($items, 'quantity', 'offer_id');
        if (!$splits || !$remaining || count($remaining) !== count($items)) {
            throw new \DomainException('Нет подходящего варианта доставки для заказа.');
        }
        foreach ($splits as $split) {
            $method = $split['delivery_method'] ?? [];
            foreach ([$split,$method] as $entry) {
                $reason = $entry['unavailable_reason'] ?? 'UNSPECIFIED';
                if ($reason !== 'UNSPECIFIED') {
                    throw new \DomainException($reason === 'OUT_OF_STOCK'
                        ? 'Товар закончился на складе Ozon.' : 'По выбранному адресу нельзя доставить все товары.');
                }
            }
            if ((array_key_exists('commissions',$split) && $split['commissions'] === null)
                || empty($split['items']) || empty($method['id']) || !isset($method['timeslots'][0]['timeslot_id'])
                || empty($method['timeslots'][0]['logistic_date_range']['from'])
                || empty($method['timeslots'][0]['logistic_date_range']['to'])) {
                throw new \DomainException('Ozon не вернул доступный интервал доставки.');
            }
            if (!in_array($method['delivery_type'] ?? '', $courier ? ['COURIER'] : ['PVZ', 'POSTAMAT'], true)) {
                throw new \DomainException('Ozon не подтвердил выбранный способ доставки.');
            }
            foreach ($split['items'] as $row) {
                $id = (string)($row['offer_id'] ?? '');
                $qty = filter_var($row['quantity'] ?? null, FILTER_VALIDATE_INT);
                if (!isset($remaining[$id]) || !$qty || $qty<1 || $remaining[$id]<$qty) {
                    throw new \DomainException('Состав отправления Ozon отличается от заказа.');
                }
                $remaining[$id] -= $qty;
            }
        }
        if (array_sum($remaining) !== 0) {
            throw new \DomainException('Часть товаров не вошла в отправление Ozon.');
        }
    }

    public static function createPayload(int $orderId, array $items, array $checkout, array $recipient, float $deliveryPrice): array
    {
        $phone = Phone::normalize($recipient['phone']);
        $buyer = ['first_name'=>trim($recipient['first_name']), 'last_name'=>trim($recipient['last_name']), 'phone'=>$phone];
        if ($buyer['first_name'] === '' || $buyer['last_name'] === '') {
            throw new \DomainException('Укажите имя и фамилию получателя.');
        }
        if (!empty($checkout['business'])) {
            return Business::createPayload($orderId,$items,$checkout,$buyer);
        }
        if (!empty($checkout['email_required'])) {
            if (!filter_var($recipient['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
                throw new \DomainException('Для этого покупателя Ozon требует электронную почту.');
            }
            $buyer['email'] = $recipient['email'];
        }
        $splits = $checkout['splits'] ?? [];
        $courier = $checkout['courier'] ?? null;
        self::validate($items, $splits, $courier !== null);
        $prices = array_column($items,'price','offer_id');
        $fee = (int)round($deliveryPrice * 100);
        $parts = [];
        foreach (array_values($splits) as $index=>$split) {
            $method = $split['delivery_method'];
            $slot = $method['timeslots'][0];
            $part = [
                'delivery_method'=>[
                    'delivery_method_id'=>$method['id'],
                    'delivery_type'=>$method['delivery_type'],
                    'logistic_date_range'=>$slot['logistic_date_range'],
                    'timeslot_id'=>$slot['timeslot_id'],
                    'price'=>Cargo::money(intdiv($fee,count($splits)) + (int)($index < $fee % count($splits))),
                ],
                'items'=>[],
            ];
            if (isset($split['warehouse_id'])) {
                $part['warehouse_id'] = $split['warehouse_id'];
            }
            foreach ($split['items'] as $line) {
                $id = (string)$line['offer_id'];
                $part['items'][] = ['offer_id'=>$id,'quantity'=>(int)$line['quantity'],'price'=>$prices[$id]];
            }
            $parts[] = $part;
        }
        return [
            'buyer'=>$buyer, 'delivery'=>$courier ? ['courier'=>Courier::normalize($courier)]
                : ['pick_up'=>['map_point_id'=>self::pointId($checkout['map_point_id'])]],
            'delivery_schema'=>'MIX',
            'recipient'=>['recipient_first_name'=>$buyer['first_name'],'recipient_last_name'=>$buyer['last_name'],'recipient_phone'=>$phone],
            'splits'=>$parts,
        ];
    }
}
