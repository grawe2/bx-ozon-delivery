<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use DomainException;

/** Address for Seller checkout and creation. Never substitute the city centre for a house. */
final class Courier
{
    public static function normalize(array $input, string $location = ''): array
    {
        $address = ['country'=>'Россия'];
        foreach (['city'=>160, 'street'=>200, 'house_number'=>50, 'apartment'=>50] as $key=>$length) {
            $value = $input[$key] ?? '';
            if (!is_string($value) || mb_strlen($value) > $length || preg_match('/[\x00-\x1f<>]/u', $value)) {
                throw new DomainException('Уточните адрес доставки.');
            }
            $value = trim($value);
            if ($value === '' && $key !== 'apartment') {
                throw new DomainException('Укажите город, улицу и номер дома.');
            }
            if ($value !== '') {
                $address[$key] = $value;
            }
        }
        if ($location !== '') {
            $parts = explode(',', $location);
            if (mb_strtolower(trim(end($parts))) !== mb_strtolower($address['city'])) {
                throw new DomainException('Город не совпадает с выбранным в заказе. Обновите местоположение.');
            }
        }
        foreach (['latitude'=>90, 'longitude'=>180] as $field=>$bound) {
            $raw = $input['coordinates'][$field] ?? $input[$field] ?? null;
            if (!is_numeric($raw) || !is_finite((float)$raw) || abs((float)$raw) > $bound || !round((float)$raw, 7)) {
                throw new DomainException('Уточните расположение дома на карте.');
            }
            $address['coordinates'][$field] = round((float)$raw, 7);
        }
        return $address;
    }

    public static function id(array $address): string
    {
        return 'courier-' . substr(hash('sha256', json_encode($address, JSON_THROW_ON_ERROR)), 0, 16);
    }

    public static function point(array $address): array
    {
        return ['id'=>self::id($address), 'kind'=>'courier', 'name'=>'Курьер Ozon',
            'address'=>$address['city'] . ', ' . $address['street'] . ', д. ' . $address['house_number']
                . (isset($address['apartment']) ? ', кв. ' . $address['apartment'] : ''),
            'courier'=>$address];
    }

    public static function fromRow(array $row): ?array
    {
        if (!str_starts_with((string)$row['POINT_ID'], 'courier-')) {
            return null;
        }
        $data = json_decode((string)$row['POSTINGS'], true);
        $address = self::normalize($data['destination'] ?? []);
        if (!hash_equals(self::id($address), $row['POINT_ID'])) {
            throw new DomainException('Адрес изменился. Подтвердите его ещё раз.');
        }
        return $address;
    }
}
