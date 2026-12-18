<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

if (PHP_SAPI !== 'cli' || defined('B_PROLOG_INCLUDED')) {
    exit;
}

require __DIR__ . '/../lib/points.php';

final class Accounts
{
    public static function get(int $id): array
    {
        return ['MODE' => $id === 2 ? 'business' : 'seller'];
    }
}

final class Api
{
    public static array $calls = [];
    public static array $reply = [];

    public static function post(int $account, string $url, array $params): array
    {
        self::$calls[] = [$account, $url, $params];
        return self::$reply;
    }
}

final class BusinessPoints
{
    public static function map(int $account, float $s, float $w, float $n, float $e, int $z): array
    {
        return [[$account, $s, $w, $n, $e, $z]];
    }

    public static function info(int $account, array $ids): array
    {
        return [[$account, $ids]];
    }
}

function same(mixed $actual, mixed $expected): void
{
    if ($actual !== $expected) {
        throw new \RuntimeException('Несовпадение: ' . var_export([$actual, $expected], true));
    }
}

function invalid(callable $fn): void
{
    try {
        $fn();
    } catch (\DomainException) {
        return;
    }
    throw new \RuntimeException('Отсутствует проверка входных данных.');
}

$bounds = ['south' => '54.1', 'west' => '37', 'north' => '56', 'east' => '38.2', 'zoom' => '12'];
foreach ([
    ['zoom' => ''], ['zoom' => []], ['zoom' => true], ['zoom' => '20'], ['zoom' => '0.5'],
    ['south' => INF], ['south' => NAN], ['south' => '-90.01'], ['north' => 91], ['south' => 56],
    ['east' => '37'], ['east' => '181'], ['west' => -181], ['west' => 'abc'], ['east' => []],
] as $bad) {
    invalid(static fn() => Points::map(1, $bad + $bounds));
}
foreach ([[], ['id' => 1], ['0'], ['03'], [true], ['<script>'], [-1], [[]],
          [null], ['9223372036854775808'], range(1, 101)] as $bad) {
    invalid(static fn() => Points::info(1, $bad));
}
same(Api::$calls, []);

Api::$reply = ['clusters' => [
    ['coordinate' => ['lat' => '55.75', 'long' => 37.6], 'map_point_ids' => ['42', '42', '43', '0'], 'points_count' => 2],
    ['coordinate' => ['lat' => 95, 'long' => 37], 'map_point_ids' => ['44']],
    ['coordinate' => ['lat' => 55, 'long' => 37], 'points_count' => 37],
    ['coordinate' => null],
]];
same(Points::map(1, $bounds), [
    ['lat' => 55.75, 'lon' => 37.6, 'count' => 2, 'ids' => ['42', '43']],
    ['lat' => 55.0, 'lon' => 37.0, 'count' => 37, 'ids' => []],
]);
same(Api::$calls[0], [1, '/v1/delivery/map', [
    'viewport' => ['left_bottom' => ['lat' => 54.1, 'long' => 37.0], 'right_top' => ['lat' => 56.0, 'long' => 38.2]],
    'zoom' => 12,
]]);

$point = [
    'map_point_id' => 42, 'address' => ' Москва, дом 1 ', 'name' => 'ПВЗ',
    'description' => ' Вход со двора, под вывеской Ozon. ',
    'coordinates' => ['lat' => 55.7, 'long' => 37.6],
    'working_hours' => [
        ['date' => '2026-03-01T22:00:00Z', 'periods' => [
            ['min' => ['hours' => 9], 'max' => ['hours' => 12, 'minutes' => 30]],
            ['min' => ['hours' => 13, 'minutes' => 5], 'max' => ['hours' => 22]],
            ['min' => ['hours' => 29], 'max' => ['hours' => 22]],
        ]],
        ['date' => '2026-02-31', 'periods' => [['min' => ['hours' => 1], 'max' => ['hours' => 2]]]],
        ['date' => '2026-03-02', 'periods' => []],
    ],
];
Api::$reply = ['points' => [
    ['enabled' => false, 'delivery_method' => ['map_point_id' => 44] + $point],
    ['enabled' => true, 'delivery_method' => ['map_point_id' => 150] + $point],
    ['enabled' => true, 'delivery_method' => ['map_point_id' => 43, 'description' => [], 'working_hours' => []] + $point],
    ['enabled' => true, 'delivery_method' => $point],
]];
$response = Points::info(1, ['42', '43', '42', '44']);
same(Api::$calls[1], [1, '/v1/delivery/point/info', ['map_point_ids' => ['42', '43', '44']]]);
same(array_column($response, 'id'), ['42', '43']);
same($response[0], [
    'id' => '42', 'lat' => 55.7, 'lon' => 37.6, 'address' => 'Москва, дом 1',
    'name' => 'ПВЗ', 'description' => 'Вход со двора, под вывеской Ozon.',
    'hours' => '01.03 09:00–12:30, 13:05–22:00 · 02.03 выходной',
]);
same($response[1]['description'], '');
same($response[1]['hours'], '');
same(Points::map(2, ['zoom' => '0'] + $bounds), [[2, 54.1, 37.0, 56.0, 38.2, 0]]);
same(Points::info(2, ['42', 42]), [[2, ['42']]]);
same(count(Api::$calls), 2);
echo "OK: карта, адреса, расписание, ограничения, маршрутизация Seller и Business.\n";
