<?php
declare(strict_types=1);

namespace {
    if (PHP_SAPI !== 'cli' || defined('B_PROLOG_INCLUDED')) {
        exit;
    }
}

namespace Bitrix\Main {
    use Chestnov\OzonDelivery\PointTable;
    use Chestnov\OzonDelivery\SyncTable;
    final class Application
    {
        public bool $locked = false;
        public array $transaction = [];
        public static function getConnection(): self
        {
            static $instance;
            return $instance ??= new self();
        }
        public function lock($name, $timeout): bool
        {
            if ($this->locked) return false;
            return $this->locked = true;
        }
        public function unlock($name): void { $this->locked = false; }
        public function startTransaction(): void { $this->transaction = [PointTable::$rows, SyncTable::$rows]; }
        public function rollbackTransaction(): void
        {
            [PointTable::$rows, SyncTable::$rows] = $this->transaction;
            $this->transaction = [];
        }
        public function commitTransaction(): void { $this->transaction = []; }
        public function queryExecute($sql): void
        {
            if (!preg_match('/^DELETE FROM test WHERE ACCOUNT_ID = (\d+)(?: AND GENERATION <> (\d+))?$/', $sql, $m)) {
                throw new \LogicException('Unexpected SQL');
            }
            PointTable::$rows = array_filter(PointTable::$rows, static fn($r) =>
                $r['ACCOUNT_ID'] !== (int)$m[1] || $r['GENERATION'] === (int)($m[2] ?? 0));
        }
    }
}

namespace Chestnov\OzonDelivery {
    use Bitrix\Main\Application;
    final class Result
    {
        public function __construct(private array $rows = []) {}
        public function fetch(): array|false { return array_shift($this->rows) ?? false; }
        public function isSuccess(): bool { return true; }
    }
    final class SyncTable
    {
        public static array $rows = [];
        public static function getById(int $id): Result { return new Result([self::$rows[$id] ?? false]); }
        public static function add(array $row): Result { return self::update($row['ACCOUNT_ID'], $row); }
        public static function update(int $id, array $row): Result { self::$rows[$id] = $row; return new Result(); }
        public static function delete(int $id): Result { unset(self::$rows[$id]); return new Result(); }
    }
    final class PointTable
    {
        public static array $rows = [];
        public static bool $fail = false;
        public static function getTableName(): string { return 'test'; }
        public static function getList(array $args): Result
        {
            $rows = self::$rows;
            foreach ($args['filter'] as $name => $target) {
                $rows = array_filter($rows, static fn($r) => match ($name[0]) {
                    '@' => in_array($r[substr($name, 1)], $target, false),
                    '>' => $r[substr($name, 2)] >= $target,
                    '<' => $r[substr($name, 2)] <= $target,
                    default => $r[$name] === $target,
                });
            }
            return new Result($rows);
        }
        public static function addMulti(array $batch): Result
        {
            self::$rows = array_merge(self::$rows, $batch);
            if (self::$fail) throw new \LogicException('rollback');
            return new Result();
        }
    }
    final class Accounts
    {
        public static function get(int $id): array { return self::all()[$id]; }
        public static function all(): array { return [1 => ['MODE' => 'business', 'METHOD_ID' => 22], 2 => ['MODE' => 'seller']]; }
    }
    final class Api
    {
        public static array $responses = [];
        public static array $requests = [];
        public static function post(int $id, string $url, array $data): array
        {
            check(!Application::getConnection()->transaction, 'HTTP inside transaction');
            self::$requests[] = [$id, $url, $data];
            if (!self::$responses) throw new \LogicException('unexpected HTTP');
            return array_shift(self::$responses);
        }
    }
    require __DIR__ . '/../lib/delivery.php';
    require __DIR__ . '/../lib/businesspoints.php';
    function check(bool $ok, string $test): void
    {
        if (!$ok) throw new \LogicException($test);
    }
    function item(int $id, mixed $methods = 22): array
    {
        return ['delivery_point_id' => $id, 'shipment_method_ids' => $methods];
    }
    function point(int $id, float $lat = 55.7558, bool $enabled = true): array
    {
        return [
            'delivery_point_id' => $id, 'is_active' => $enabled, 'name' => 'PVZ ' . $id,
            'full_address' => 'Address ' . $id, 'coordinates' => ['latitude' => $lat, 'longitude' => 37.6176],
            'schedule' => [['date' => '2026-07-14', 'periods' => [['from_local' => '09:00:00', 'to_local' => '21:00:00']]]],
        ];
    }
    function page(array $list, array $points, string $cursor = ''): void
    {
        Api::$responses[] = ['delivery_points' => $list, 'next_cursor' => $cursor];
        if ($points) Api::$responses[] = ['delivery_points' => $points];
    }
    page([item(8), item(90, 12)], [point(8)]);
    check(BusinessPoints::agent() === '\\Chestnov\\OzonDelivery\\BusinessPoints::agent();', 'Agent signature');
    check(Api::$requests[0][2] === ['pagination' => ['limit' => 1000]], 'First page');
    check(Api::$requests[1][2] === ['delivery_point_ids' => [8]], 'Method filter');
    BusinessPoints::agent();
    check(count(Api::$requests) === 2, 'Daily interval');
    page([item(10, [21, 22]), item(11)], [point(10), point(11, 51, false)], 'page2');
    BusinessPoints::sync(1);
    check(array_column(BusinessPoints::info(1, [8, 10]), 'id') === ['8'], 'Staged page hidden');
    page([item(12)], [point(12)], 'page2');
    check(str_contains(BusinessPoints::sync(1), 'Не удалось'), 'Duplicate cursor');
    Api::$responses = [];
    check(count(BusinessPoints::info(1, [8])) === 1, 'Previous data after failure');
    page([item(12)], [point(12)]);
    PointTable::$fail = true;
    BusinessPoints::sync(1);
    check(count(PointTable::$rows) === 2, 'Rollback partial additions');
    PointTable::$fail = false;
    $point = point(13, 51);
    $point['schedule'] = [
        ['date' => '2026-07-15', 'periods' => []],
        ['date' => '2026-02-31', 'periods' => []],
        ['date' => '2026-07-16', 'periods' => [['from_local' => '11:00', 'to_local' => '25:00']]],
        ['date' => '2026-07-14', 'periods' => [
            ['from_local' => '09:30', 'to_local' => '13:00'],
            ['from_local' => '14:00:00', 'to_local' => '24:00:00'],
        ]],
    ];
    page([item(10), item(12), item(13)], [point(10), point(12, 55.75581), $point]);
    BusinessPoints::sync(1);
    check(Api::$requests[count(Api::$requests) - 2][2]['pagination']['cursor'] === 'page2', 'Resume cursor');
    $points = BusinessPoints::info(1, [12, 10, 11, 8, 13]);
    check(array_column($points, 'id') === ['12', '10', '13'], 'Publish generation, preserve requested order');
    check($points[0]['hours'] === '14.07 09:00–21:00', 'Schedule');
    check($points[2]['name'] === 'PVZ 13' && $points[2]['address'] === 'Address 13', 'Business point card');
    check($points[2]['hours'] === '14.07 09:30–13:00, 14:00–24:00 · 15.07 выходной', 'Local hours and non-working days');
    $groups = BusinessPoints::map(1, 55, 37, 56, 38, 11);
    check(count($groups) === 1 && $groups[0]['count'] === 2 && $groups[0]['ids'] === ['10', '12'], 'Map bounds and cluster');
    check(BusinessPoints::info(2, [10]) === [], 'Separate accounts');
    check(!Api::$responses, 'Consumed planned network responses');
    BusinessPoints::reset(1);
    check(!PointTable::$rows && !SyncTable::$rows && !Application::getConnection()->locked, 'Reset');
    echo "OK business points: staging, locking, pagination, rollback, filtering, clustering and scheduling\n";
}
