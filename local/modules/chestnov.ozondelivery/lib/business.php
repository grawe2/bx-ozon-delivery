<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

/** One Bitrix shipment corresponds to one physical parcel. */
final class Business
{
    /** Delivery only. Insurance is charged to the merchant separately. */
    public static function tariff(array $quote): int
    {
        $cost = $quote['cost'] ?? null;
        $amount = $cost['amount'] ?? null;
        if (!is_array($cost) || ($cost['currency_code'] ?? '') !== 'RUB'
            || !is_string($amount) || !preg_match('/^(\d{1,9})(?:\.(\d{1,2})0*)?$/D', $amount, $parts)) {
            throw new \DomainException('Ozon не вернул стоимость доставки в рублях. Выберите другой ПВЗ.');
        }
        return (int)$parts[1] * 100 + (int)str_pad($parts[2] ?? '', 2, '0');
    }

    public static function quoteRequest(array $items, int $point, string $phone, int $methodId): array
    {
        if (!$items || $point < 1 || $methodId < 1) {
            throw new \DomainException('Проверьте состав отгрузки, ПВЗ и метод отгрузки.');
        }
        return [
            'recipient' => ['phone_number' => '+' . Phone::normalize($phone)],
            'postings' => [self::parcel($items) + ['shipment_method_id' => $methodId]],
            'delivery' => ['delivery_point' => ['delivery_point_id' => $point]],
        ];
    }

    private static function parcel(array $items): array
    {
        // Rotate to the largest face and stack vertically. Keep integer millimetres and kopecks.
        $weight = $length = $width = $height = $kopecks = 0;
        foreach ($items as $item) {
            $box = $item['dimensions'];
            $qty = (int)$item['quantity'];
            $edges = [$box['length_mm'], $box['width_mm'], $box['height_mm']];
            rsort($edges, SORT_NUMERIC);
            if (min($qty, $edges[2], $box['weight_g']) < 1) {
                throw new \DomainException('Проверьте вес, габариты и количество товара.');
            }
            $length = max($length, $edges[0]);
            $width = max($width, $edges[1]);
            $height += $qty * $edges[2];
            $weight += $qty * $box['weight_g'];
            $price = $item['price'];
            $kopecks += $qty * ((int)$price['units'] * 100 + intdiv($price['nanos'], 10000000));
        }
        if ($kopecks < 1 || !is_int($kopecks) || max($weight, $length, $width, $height) > 2147483647) {
            throw new \DomainException('Проверьте объявленную стоимость и размер посылки.');
        }
        return [
            'request_id' => 1,
            'declared_value' => [
                'amount' => sprintf('%d.%02d', intdiv($kopecks, 100), $kopecks % 100),
                'currency_code' => 'RUB',
            ],
            'dimensions' => [
                'weight_g' => $weight, 'length_mm' => $length, 'width_mm' => $width, 'height_mm' => $height,
            ],
        ];
    }

    public static function available(int $account, array $points, array $items): array
    {
        if (!$points) {
            return [];
        }
        $ids = array_map(static fn($v)=>Delivery::pointId((string)$v['id']), $points);
        $method = (int)Accounts::get($account)['METHOD_ID'];
        $response = Api::post($account, '/v1/delivery-point/check-availability', [
            'delivery_point_ids' => $ids, 'shipment_method_id' => $method, 'postings' => [self::parcel($items)],
        ]);
        $ok = [];
        foreach ($response['results'] ?? [] as $row) {
            if ((int)($row['request_id'] ?? 0) === 1 && empty($row['error'])) {
                $ok[(string)($row['delivery_point_id'] ?? '')] = true;
            }
        }
        return array_values(array_filter($points, static fn($v)=>isset($ok[$v['id']])));
    }

    public static function quote(array $request, array $response): array
    {
        $entry = $response['results'][0] ?? [];
        $posting = $entry['posting'] ?? [];
        $days = filter_var($posting['estimated_delivery_days'] ?? null, FILTER_VALIDATE_INT);
        if (count($response['results'] ?? []) !== 1 || (int)($entry['request_id'] ?? 0) !== 1
            || !empty($entry['error']) || !$posting || $days === false || $days < 0) {
            throw new \DomainException('Ozon не подтвердил доставку посылки. Выберите другой ПВЗ или проверьте параметры отгрузки.');
        }
        if (!empty($posting['cutoff_at'])) {
            $request['postings'][0]['cutoff_at'] = $posting['cutoff_at'];
        }
        return [
            'business' => true, 'request' => $request, 'eta' => $days ? $days . ' дн.' : 'сегодня',
            'cost' => $posting['estimated_delivery_cost'] ?? null,
            'insurance' => $posting['estimated_insurance_cost'] ?? null,
        ];
    }

    public static function createPayload(int $orderId, array $items, array $checkout, array $buyer): array
    {
        $shipmentId = (int)($checkout['shipment_id'] ?? 0);
        if ($orderId < 1 || $shipmentId < 1 || empty($checkout['request']['postings'][0])) {
            throw new \DomainException('Нужно рассчитать доставку для сохранённой отгрузки.');
        }
        $data = $checkout['request'];
        $external = $orderId . '-' . $shipmentId;
        $data['order_external_id'] = $external;
        $data['recipient']['full_name'] = $buyer['last_name'] . ' ' . $buyer['first_name'];
        $data['recipient']['phone_number'] = '+' . $buyer['phone'];
        $description = implode(', ', array_filter(array_column($items, 'description')));
        $data['postings'][0]['posting_external_id'] = $external . '-1';
        $data['postings'][0]['description'] = mb_substr($description ?: 'Заказ ' . $orderId, 0, 100);
        return $data;
    }
}
