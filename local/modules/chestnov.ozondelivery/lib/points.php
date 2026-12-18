<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use DateTimeImmutable;
use DomainException;
use RuntimeException;

/** Формат координат и идентификаторов одинаков для карты и списка ПВЗ. */
final class Points
{
    public static function map(int $accountId, array $input): array
    {
        $south = self::coordinate($input['south'] ?? null, 90);
        $west = self::coordinate($input['west'] ?? null, 180);
        $north = self::coordinate($input['north'] ?? null, 90);
        $east = self::coordinate($input['east'] ?? null, 180);
        $zoom = self::integer($input['zoom'] ?? null, 19);
        if ($south === null || $west === null || $north === null || $east === null
            || $north <= $south || $east <= $west || $zoom === null) {
            throw new DomainException('Проверьте границы и масштаб карты.');
        }
        if (Accounts::get($accountId)['MODE'] === 'business') {
            return BusinessPoints::map($accountId, $south, $west, $north, $east, $zoom);
        }
        $data = Api::post($accountId, '/v1/delivery/map', [
            'viewport' => [
                'left_bottom' => ['lat' => $south, 'long' => $west],
                'right_top' => ['lat' => $north, 'long' => $east],
            ],
            'zoom' => $zoom,
        ]);
        if (!is_array($data['clusters'] ?? null)) {
            throw new RuntimeException('Ozon не вернул данные для карты.');
        }
        $result = [];
        foreach ($data['clusters'] as $group) {
            $lat = self::coordinate($group['coordinate']['lat'] ?? null, 90);
            $lon = self::coordinate($group['coordinate']['long'] ?? null, 180);
            if ($lat === null || $lon === null) {
                continue;
            }
            $ids = [];
            foreach ((array)($group['map_point_ids'] ?? []) as $value) {
                $id = self::id($value);
                if ($id !== null) {
                    $ids[$id] = $id;
                }
            }
            // На малом масштабе API может вернуть только размер группы.
            $count = max(count($ids), self::integer($group['points_count'] ?? null, PHP_INT_MAX) ?? 0);
            if ($ids || $count > 1) {
                $result[] = ['lat' => $lat, 'lon' => $lon, 'count' => $count, 'ids' => array_values($ids)];
            }
        }
        return $result;
    }

    public static function info(int $accountId, array $ids): array
    {
        if (!$ids || !array_is_list($ids) || count($ids) > 100) {
            throw new DomainException('Запросите от 1 до 100 пунктов выдачи.');
        }
        $requested = [];
        foreach ($ids as $raw) {
            $id = self::id($raw);
            if ($id === null) {
                throw new DomainException('Некорректный номер ПВЗ.');
            }
            $requested[$id] = $id;
        }
        if (Accounts::get($accountId)['MODE'] === 'business') {
            return BusinessPoints::info($accountId, array_values($requested));
        }
        $data = Api::post($accountId, '/v1/delivery/point/info', ['map_point_ids' => array_values($requested)]);
        if (!is_array($data['points'] ?? null)) {
            throw new RuntimeException('Ozon не вернул информацию о пунктах выдачи.');
        }
        $points = [];
        foreach ($data['points'] as $entry) {
            $method = $entry['delivery_method'] ?? null;
            if (($entry['enabled'] ?? false) !== true || !is_array($method)) {
                continue;
            }
            $id = self::id($method['map_point_id'] ?? null);
            $address = is_string($method['address'] ?? null) ? trim($method['address']) : '';
            if ($id === null || !isset($requested[$id]) || $address === '') {
                continue;
            }
            $points[$id] = [
                'id' => $id,
                'lat' => self::coordinate($method['coordinates']['lat'] ?? null, 90),
                'lon' => self::coordinate($method['coordinates']['long'] ?? null, 180),
                'address' => $address,
                'name' => is_string($method['name'] ?? null) ? trim($method['name']) : '',
                'description' => is_string($method['description'] ?? null) ? trim($method['description']) : '',
                'hours' => self::hours((array)($method['working_hours'] ?? [])),
            ];
        }
        // Сохраняем порядок близости к центру карты, даже если API поменял его.
        $result = [];
        foreach ($requested as $id) {
            if (isset($points[$id])) {
                $result[] = $points[$id];
            }
        }
        return $result;
    }

    private static function coordinate(mixed $value, int $bound): ?float
    {
        if (!is_numeric($value)) {
            return null;
        }
        $number = (float)$value;
        return is_finite($number) && abs($number) <= $bound ? $number : null;
    }

    private static function integer(mixed $value, int $max): ?int
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $number = (int)$value;
        return (string)$number === (string)$value && $number >= 0 && $number <= $max ? $number : null;
    }

    private static function id(mixed $raw): ?string
    {
        $id = self::integer($raw, PHP_INT_MAX);
        return $id ? (string)$id : null;
    }

    private static function clock(mixed $time): ?string
    {
        if (!is_array($time)) {
            return null;
        }
        $hour = self::integer($time['hours'] ?? 0, 24);
        $minute = self::integer($time['minutes'] ?? 0, 59);
        if ($hour === null || $minute === null || ($hour === 24 && $minute > 0)) {
            return null;
        }
        return sprintf('%02d:%02d', $hour, $minute);
    }

    private static function hours(array $days): string
    {
        $schedule = [];
        foreach ($days as $day) {
            // Рабочие часы ПВЗ локальные. Не переводим их в часовой пояс сервера.
            $raw = $day['date'] ?? null;
            if (!is_string($raw) || !preg_match('/^\d{4}-\d{2}-\d{2}(?:T|$)/D', $raw)) {
                continue;
            }
            $iso = substr($raw, 0, 10);
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $iso);
            if (!$date || $date->format('Y-m-d') !== $iso) {
                continue;
            }
            $times = [];
            foreach ((array)($day['periods'] ?? []) as $period) {
                $from = self::clock($period['min'] ?? null);
                $to = self::clock($period['max'] ?? null);
                if ($from !== null && $to !== null) {
                    $times[] = $from . '–' . $to;
                }
            }
            if (($day['periods'] ?? null) === []) {
                $schedule[$iso] = $date->format('d.m') . ' выходной';
            } elseif ($times) {
                $schedule[$iso] = $date->format('d.m') . ' ' . implode(', ', $times);
            }
        }
        ksort($schedule);
        return implode(' · ', $schedule);
    }
}
