<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Web\HttpClient;
use DomainException;
use Throwable;

/** Address for Seller checkout and creation. Never substitute the city centre for a house. */
final class Courier
{
    private static function address(array $input, string $location): array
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
        return $address;
    }

    public static function normalize(array $input, string $location = ''): array
    {
        $address = self::address($input, $location);
        foreach (['latitude'=>90, 'longitude'=>180] as $field=>$bound) {
            $raw = $input['coordinates'][$field] ?? $input[$field] ?? null;
            if (!is_numeric($raw) || !is_finite((float)$raw) || abs((float)$raw) > $bound || !round((float)$raw, 7)) {
                throw new DomainException('Уточните расположение дома на карте.');
            }
            $address['coordinates'][$field] = round((float)$raw, 7);
        }
        return $address;
    }

    private static function geocoderKey(): string
    {
        $key = trim((string)getenv('CHESTNOV_OZON_GEOCODER_KEY'));
        if ($key !== '') {
            return $key;
        }
        try {
            $key = Configuration::getValue('chestnov_ozondelivery')['geocoder_key'] ?? '';
            return is_string($key) ? trim($key) : '';
        } catch (Throwable) {
            return '';
        }
    }

    public static function canLocate(): bool
    {
        return self::geocoderKey() !== '';
    }

    /** A manager explicitly requests a suggestion. Never send apartment, contact or order details. */
    public static function locate(array $input, string $location): array
    {
        $address = self::address($input, $location);
        $key = self::geocoderKey();
        if ($key === '') {
            throw new DomainException('Поиск координат не настроен. Введите их вручную.');
        }
        $place = $location !== '' ? $location : $address['city'];
        if (!preg_match('/^Россия(?:,|$)/iu', $place)) {
            $place = 'Россия, ' . $place;
        }
        $query = http_build_query([
            'apikey'=>$key, 'lang'=>'ru_RU', 'format'=>'json', 'results'=>2,
            'geocode'=>$place . ', ' . $address['street'] . ', д. ' . $address['house_number'],
        ], '', '&', PHP_QUERY_RFC3986);
        try {
            $client = new HttpClient([
                'socketTimeout'=>3, 'streamTimeout'=>5, 'bodyLengthMax'=>131072,
                'redirect'=>false, 'privateIp'=>false, 'disableSslVerification'=>false, 'debugLevel'=>0,
            ]);
            $body = $client->get('https://geocode-maps.yandex.ru/v1/?' . $query);
            $ok = (int)$client->getStatus() === 200 && is_string($body) && strlen($body) <= 131072;
        } catch (Throwable) {
            // The request URL contains the server key. Never expose the transport diagnostics.
            $ok = false;
        }
        if (!$ok) {
            throw new DomainException('Поиск Яндекса недоступен. Введите координаты вручную или повторите позже.');
        }
        $items = json_decode($body, true, 32)['response']['GeoObjectCollection'] ?? [];
        $found = $items['metaDataProperty']['GeocoderResponseMetaData']['found'] ?? 1;
        $members = $items['featureMember'] ?? [];
        $object = $members[0]['GeoObject'] ?? [];
        $meta = $object['metaDataProperty']['GeocoderMetaData'] ?? [];
        $formatted = $meta['Address']['formatted'] ?? $meta['text'] ?? '';
        $position = $object['Point']['pos'] ?? '';
        if (!is_array($members) || count($members) !== 1 || !in_array($found, [1, '1'], true)
            || ($meta['kind'] ?? '') !== 'house' || ($meta['precision'] ?? '') !== 'exact'
            || !in_array($meta['Address']['country_code'] ?? '', ['RU','RUS'], true)
            || !is_string($formatted) || trim($formatted) === '' || mb_strlen($formatted) > 600
            || !is_string($position) || !preg_match('/^(-?\d+(?:\.\d+)?) +(-?\d+(?:\.\d+)?)$/D', $position, $pos)) {
            throw new DomainException('Яндекс не определил единственный точный адрес дома. Уточните адрес или введите координаты вручную.');
        }
        // A house can match exactly in a different locality. Require manual review in that case.
        $components = $meta['Address']['Components'] ?? [];
        $cities = [];
        foreach (is_array($components) ? $components : [] as $part) {
            if (($part['kind'] ?? '') === 'locality' && is_string($part['name'] ?? null)) {
                $cities[] = mb_strtolower(trim($part['name']));
            }
        }
        if ($cities && !in_array(mb_strtolower($address['city']), $cities, true)) {
            throw new DomainException('Яндекс вернул другой населённый пункт. Уточните адрес или введите координаты вручную.');
        }
        // Yandex returns longitude first. Ozon requires named coordinates.
        $courier = self::normalize($address + ['longitude'=>$pos[1], 'latitude'=>$pos[2]]);
        return ['courier'=>$courier, 'formatted'=>trim($formatted)];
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
