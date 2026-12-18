<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

/** A Bitrix shipment is one Ozon order with 1–100 separately labelled parcels. */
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
        $postings = self::pack($items);
        foreach ($postings as &$posting) {
            $posting['shipment_method_id'] = $methodId;
        }
        unset($posting);
        return [
            'recipient' => ['phone_number' => '+' . Phone::normalize($phone)],
            'postings' => $postings,
            'delivery' => ['delivery_point' => ['delivery_point_id' => $point]],
        ];
    }

    private static function groups(array $items): array
    {
        $limit = (int)($items[0]['box_limit'] ?? 0);
        if (!$limit) {
            return [$items];
        }
        if ($limit < 1 || ceil(array_sum(array_column($items, 'quantity')) / $limit) > 100) {
            throw new \DomainException('Для заказа требуется более 100 посылок. Разделите заказ.');
        }
        // Keep external IDs and packing stable after Bitrix reloads basket items in a different order.
        usort($items, static fn($a, $b) => strcmp($a['offer_id'], $b['offer_id']));
        $groups = [];
        $remaining = 0;
        foreach ($items as $item) {
            $qty = (int)$item['quantity'];
            while ($qty > 0) {
                if (!$remaining) {
                    $remaining = $limit;
                    $groups[] = [];
                }
                $take = min($qty, $remaining);
                $groups[array_key_last($groups)][] = ['quantity'=>$take] + $item;
                $qty -= $take;
                $remaining -= $take;
            }
        }
        return $groups;
    }

    private static function pack(array $items): array
    {
        $boxes = [];
        foreach (self::groups($items) as $index=>$group) {
            $boxes[] = ['request_id'=>$index + 1] + self::parcel($group);
        }
        return $boxes;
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
        $boxes = self::pack($items);
        $response = Api::post($account, '/v1/delivery-point/check-availability', [
            'delivery_point_ids' => $ids, 'shipment_method_id' => $method, 'postings' => $boxes,
        ]);
        $ok = [];
        foreach ($response['results'] ?? [] as $row) {
            $index = (int)($row['request_id'] ?? 0);
            $id = (string)($row['delivery_point_id'] ?? '');
            if (isset($boxes[$index-1])) {
                $ok[$id][$index] = empty($row['error']) && !isset($ok[$id][$index]);
            }
        }
        return array_values(array_filter($points, static fn($v)=>count(array_filter($ok[$v['id']] ?? [])) === count($boxes)));
    }

    public static function quote(array $request, array $response): array
    {
        $byId = [];
        $days = 0;
        foreach ($response['results'] ?? [] as $entry) {
            $index = (int)($entry['request_id'] ?? 0) - 1;
            $posting = $entry['posting'] ?? [];
            $duration = filter_var($posting['estimated_delivery_days'] ?? null, FILTER_VALIDATE_INT);
            if (!isset($request['postings'][$index]) || isset($byId[$index]) || !empty($entry['error'])
                || !$posting || $duration === false || $duration < 0) {
                throw new \DomainException('Ozon не подтвердил доставку всех посылок. Проверьте адрес и параметры отгрузки.');
            }
            $byId[$index] = $posting;
            $days = max($days, $duration);
            if (!empty($posting['cutoff_at'])) {
                $request['postings'][$index]['cutoff_at'] = $posting['cutoff_at'];
            }
        }
        if (!$byId || count($byId) !== count($request['postings'])) {
            throw new \DomainException('Не получен расчёт для каждой посылки.');
        }
        ksort($byId);
        return [
            'business' => true, 'request' => $request, 'eta' => $days ? $days . ' дн.' : 'сегодня',
            'cost' => self::sum($byId, 'estimated_delivery_cost'),
            'insurance' => self::sum($byId, 'estimated_insurance_cost'),
        ];
    }

    private static function sum(array $postings, string $name): ?array
    {
        $total = 0;
        foreach ($postings as $posting) {
            if (!isset($posting[$name])) {
                return null;
            }
            $total += self::tariff(['cost'=>$posting[$name]]);
        }
        return ['amount'=>sprintf('%d.%02d', intdiv($total, 100), $total % 100), 'currency_code'=>'RUB'];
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
        $groups = self::groups($items);
        if (count($groups) !== count($data['postings'])) {
            throw new \DomainException('Изменилось количество посылок. Повторите расчёт.');
        }
        foreach ($groups as $index=>$group) {
            $contents = array_map(static fn($v)=>($v['description'] ?? $v['offer_id'] ?? 'Товар') . ' × ' . $v['quantity'], $group);
            $data['postings'][$index]['posting_external_id'] = $external . '-' . ($index + 1);
            $data['postings'][$index]['description'] = mb_substr(implode(', ', $contents), 0, 100);
        }
        return $data;
    }
}
