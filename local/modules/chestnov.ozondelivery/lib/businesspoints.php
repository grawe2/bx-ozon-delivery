<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\Application;
use RuntimeException;
use Throwable;

/** Separate local generations let checkout read a complete directory during multi-page refreshes. */
final class BusinessPoints
{
    private const PAGE = 1000;
    private const DAY = 86400;

    public static function install(): void
    {
        $db = Application::getConnection();
        foreach ([SyncTable::class, PointTable::class] as $entity) {
            if (!$db->isTableExists($entity::getTableName())) {
                $entity::getEntity()->createDbTable();
            }
        }
        $columns = ['ACCOUNT_ID', 'GENERATION', 'LATITUDE', 'LONGITUDE'];
        if (!$db->isIndexExists(PointTable::getTableName(), $columns)) {
            $db->createIndex(PointTable::getTableName(), 'ix_chestnov_ozon_bounds', $columns);
        }
    }

    public static function uninstall(): void
    {
        $db = Application::getConnection();
        foreach ([PointTable::class, SyncTable::class] as $entity) {
            if ($db->isTableExists($entity::getTableName())) {
                $db->dropTable($entity::getTableName());
            }
        }
    }

    private static function progress(int $account): array
    {
        $row = SyncTable::getById($account)->fetch();
        if (!$row) {
            return [];
        }
        return json_decode($row['PROGRESS'], true, 16, JSON_THROW_ON_ERROR);
    }

    private static function store(int $account, array $state): void
    {
        $fields = ['PROGRESS' => json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
        $result = SyncTable::getById($account)->fetch()
            ? SyncTable::update($account, $fields)
            : SyncTable::add(['ACCOUNT_ID' => $account] + $fields);
        if (!$result->isSuccess()) {
            throw new RuntimeException('Не удалось сохранить состояние загрузки ПВЗ.');
        }
    }

    private static function locked(int $account, callable $work): mixed
    {
        $db = Application::getConnection();
        $lock = 'chestnov.ozondelivery.points.' . $account;
        if (!$db->lock($lock, 0)) {
            throw new RuntimeException('Справочник ПВЗ уже обновляется. Повторите позже.');
        }
        try {
            return $work();
        } finally {
            $db->unlock($lock);
        }
    }

    // D7 has no bulk delete by filter. Both values are strictly typed internal integers.
    private static function purge(int $account, int $keep = 0): void
    {
        $sql = 'DELETE FROM ' . PointTable::getTableName() . ' WHERE ACCOUNT_ID = ' . $account;
        Application::getConnection()->queryExecute($sql . ($keep ? ' AND GENERATION <> ' . $keep : ''));
    }

    public static function reset(int $accountId): void
    {
        self::locked($accountId, static function () use ($accountId) {
            if (self::progress($accountId) && !SyncTable::delete($accountId)->isSuccess()) {
                throw new RuntimeException('Не удалось сбросить справочник ПВЗ.');
            }
            self::purge($accountId);
        });
    }

    /** Process at most one page per invocation. Give competing accounts a turn. */
    public static function agent(): string
    {
        try {
            $due = [];
            foreach (Accounts::all() as $id => $account) {
                if ($account['MODE'] !== 'business') {
                    continue;
                }
                $s = self::progress($id);
                $attempt = $s['attempt'] ?? 0;
                if (!empty($s['error']) && time() - $attempt < 300) {
                    continue;
                }
                if (($s['cursor'] ?? '') !== '' || ($s['method'] ?? null) !== $account['METHOD_ID']
                    || time() - ($s['completed'] ?? 0) >= self::DAY) {
                    $due[$id] = $attempt;
                }
            }
            if ($due) {
                asort($due, SORT_NUMERIC);
                self::sync((int)array_key_first($due));
            }
        } catch (Throwable) {
            // A busy account or a maintenance window must not unregister this agent.
        }
        return '\\' . self::class . '::agent();';
    }

    public static function status(int $accountId): string
    {
        $s = self::progress($accountId);
        $text = empty($s['completed']) ? 'Справочник ещё не загружен.'
            : 'Доступно ПВЗ — ' . $s['count'] . '. Обновлено ' . date('d.m.Y H:i', $s['completed']) . '.';
        if (($s['cursor'] ?? '') !== '') {
            $text .= ' В новой загрузке обработано ПВЗ — ' . $s['loaded'] . '.';
        }
        return trim($text . ' ' . ($s['error'] ?? ''));
    }

    public static function hasError(int $accountId): bool
    {
        return !empty(self::progress($accountId)['error']);
    }

    public static function sync(int $accountId): string
    {
        return self::locked($accountId, static function () use ($accountId) {
            $account = Accounts::get($accountId);
            $method = (int)$account['METHOD_ID'];
            if ($account['MODE'] !== 'business' || $method < 1) {
                throw new RuntimeException('Для загрузки ПВЗ укажите метод отгрузки Ozon Доставки для бизнеса.');
            }
            $s = self::progress($accountId);
            if (($s['method'] ?? null) !== $method) {
                $s = ['method' => $method];
            }
            $s['attempt'] = time();
            $active = (int)($s['active'] ?? 0);
            $generation = $active + 1;
            if (($s['cursor'] ?? '') === '' || time() - ($s['started'] ?? 0) >= self::DAY) {
                $s['started'] = time();
                $s['cursor'] = '';
                $s['loaded'] = 0;
                self::purge($accountId, $active);
            }
            try {
                [$rows, $next] = self::page($accountId, $method, $s['cursor']);
                // Calls to Ozon can take several seconds. Never hold a transaction across HTTP.
                if (Accounts::get($accountId)['METHOD_ID'] !== $method) {
                    throw new RuntimeException('Метод отгрузки изменился.');
                }
                $db = Application::getConnection();
                $db->startTransaction();
                try {
                    $progress = $s;
                    $progress['loaded'] += self::add($accountId, $generation, $rows);
                    $progress['cursor'] = $next;
                    $progress['error'] = '';
                    if ($next === '') {
                        $progress['active'] = $generation;
                        $progress['count'] = $progress['loaded'];
                        $progress['completed'] = time();
                    }
                    self::store($accountId, $progress);
                    $db->commitTransaction();
                } catch (Throwable $e) {
                    $db->rollbackTransaction();
                    throw $e;
                }
            } catch (Throwable $e) {
                $s['error'] = 'Не удалось обновить справочник ПВЗ. '
                    . (get_class($e) === RuntimeException::class ? $e->getMessage() : 'Проверьте доступ к Ozon и настройки метода отгрузки.');
                self::store($accountId, $s);
            }
            return self::status($accountId);
        });
    }

    private static function page(int $id, int $method, string $cursor): array
    {
        $pagination = ['limit' => self::PAGE];
        if ($cursor !== '') {
            $pagination['cursor'] = $cursor;
        }
        $list = Api::post($id, '/v1/delivery-point/list', ['pagination' => $pagination]);
        $next = $list['next_cursor'] ?? '';
        if (!is_array($list['delivery_points'] ?? null) || !is_string($next)
            || ($next !== '' && $next === $cursor) || strlen($next) > 4096) {
            throw new RuntimeException('Ozon вернул некорректную страницу списка ПВЗ.');
        }
        $ids = [];
        foreach ($list['delivery_points'] as $point) {
            if (!isset($point['shipment_method_ids'], $point['delivery_point_id'])) {
                throw new RuntimeException('В ответе Ozon не указан метод отгрузки или номер ПВЗ.');
            }
            if (in_array((string)$method, array_map('strval', (array)$point['shipment_method_ids']), true)) {
                $key = Delivery::pointId((string)$point['delivery_point_id']);
                $ids[$key] = $key;
            }
        }
        $rows = [];
        if ($ids) {
            $details = Api::post($id, '/v1/delivery-point/info', ['delivery_point_ids' => array_values($ids)]);
            foreach ($details['delivery_points'] ?? [] as $point) {
                $key = (string)($point['delivery_point_id'] ?? '');
                if (!isset($ids[$key])) {
                    continue;
                }
                unset($ids[$key]);
                if (($point['is_active'] ?? true) !== true) {
                    continue;
                }
                $lat = filter_var($point['coordinates']['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
                $lon = filter_var($point['coordinates']['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
                $address = trim((string)($point['full_address'] ?? ''));
                if ($lat === false || $lon === false || abs($lat) > 90 || abs($lon) > 180 || $address === '') {
                    continue;
                }
                $rows[$key] = [
                    'POINT_ID' => $key, 'LATITUDE' => $lat, 'LONGITUDE' => $lon, 'ADDRESS' => $address,
                    'TITLE' => trim((string)($point['name'] ?? '')) ?: 'ПВЗ Ozon',
                    'HOURS' => self::hours((array)($point['schedule'] ?? [])),
                ];
            }
            if ($ids) {
                throw new RuntimeException('Ozon не вернул все запрошенные пункты выдачи.');
            }
        }
        return [$rows, $next];
    }

    private static function hours(array $schedule): string
    {
        $days = [];
        foreach ($schedule as $day) {
            $iso = $day['date'] ?? null;
            if (!is_string($iso) || !preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $iso, $date)
                || !checkdate((int)$date[2], (int)$date[3], (int)$date[1]) || !is_array($day['periods'] ?? null)) {
                continue;
            }
            $times = [];
            foreach ($day['periods'] as $period) {
                $from = self::clock($period['from_local'] ?? null);
                $to = self::clock($period['to_local'] ?? null);
                if ($from !== null && $to !== null) {
                    $times[] = $from . '–' . $to;
                }
            }
            if (!$day['periods'] || $times) {
                $days[$iso] = $date[3] . '.' . $date[2] . ' ' . ($times ? implode(', ', $times) : 'выходной');
            }
        }
        ksort($days);
        return implode(' · ', array_slice($days, 0, 7));
    }

    private static function clock(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^(?:(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?|24:00(?::00)?)$/D', $value)) {
            return null;
        }
        return substr($value, 0, 5);
    }

    private static function add(int $account, int $generation, array $rows): int
    {
        if (!$rows) {
            return 0;
        }
        $base = ['ACCOUNT_ID' => $account, 'GENERATION' => $generation];
        $duplicates = PointTable::getList([
            'select' => ['POINT_ID'], 'filter' => $base + ['@POINT_ID' => array_keys($rows)],
        ]);
        while ($found = $duplicates->fetch()) {
            unset($rows[$found['POINT_ID']]);
        }
        foreach (array_chunk($rows, 100) as $batch) {
            if (!PointTable::addMulti(array_map(static fn($row) => $base + $row, $batch), true)->isSuccess()) {
                throw new RuntimeException('Не удалось сохранить пункты выдачи.');
            }
        }
        return count($rows);
    }

    private static function visible(int $account): ?array
    {
        $state = self::progress($account);
        if (empty($state['active']) || $state['method'] !== Accounts::get($account)['METHOD_ID']) {
            return null;
        }
        return ['ACCOUNT_ID' => $account, 'GENERATION' => $state['active']];
    }

    public static function map(int $accountId, float $south, float $west, float $north, float $east, int $zoom): array
    {
        $base = self::visible($accountId);
        if (!$base || $south >= $north || $west >= $east || $south < -90 || $north > 90 || $west < -180 || $east > 180) {
            return [];
        }
        $filter = $base + ['>=LATITUDE' => $south, '<=LATITUDE' => $north, '>=LONGITUDE' => $west, '<=LONGITUDE' => $east];
        $rows = PointTable::getList(['select' => ['POINT_ID', 'LATITUDE', 'LONGITUDE'], 'filter' => $filter]);
        // Approximately 48 px per cluster in Mercator projection, capped for unusually large viewports.
        $degrees = 360 * 48 / (256 * (2 ** max(1, min(18, $zoom))));
        $dx = max($degrees, ($east - $west) / 24);
        $dy = max($degrees * cos(deg2rad(($south + $north) / 2)), ($north - $south) / 20);
        $groups = [];
        while ($point = $rows->fetch()) {
            $lat = (float)$point['LATITUDE'];
            $lon = (float)$point['LONGITUDE'];
            $key = floor(($lat - $south) / $dy) . '/' . floor(($lon - $west) / $dx);
            $groups[$key] ??= ['lat' => 0.0, 'lon' => 0.0, 'count' => 0, 'ids' => []];
            $groups[$key]['lat'] += $lat;
            $groups[$key]['lon'] += $lon;
            $groups[$key]['count']++;
            if ($groups[$key]['count'] <= 100) {
                $groups[$key]['ids'][] = (string)$point['POINT_ID'];
            } else {
                $groups[$key]['ids'] = [];
            }
        }
        return array_map(static function ($group) {
            $group['lat'] /= $group['count'];
            $group['lon'] /= $group['count'];
            return $group;
        }, array_values($groups));
    }

    public static function info(int $accountId, array $ids): array
    {
        if (!$ids || count($ids) > self::PAGE || !($base = self::visible($accountId))) {
            return [];
        }
        $ids = array_unique(array_map(static fn($id) => (string)Delivery::pointId((string)$id), $ids));
        $rows = PointTable::getList(['filter' => $base + ['@POINT_ID' => $ids]]);
        $byId = [];
        while ($point = $rows->fetch()) {
            $byId[$point['POINT_ID']] = [
                'id' => (string)$point['POINT_ID'], 'lat' => (float)$point['LATITUDE'], 'lon' => (float)$point['LONGITUDE'],
                'address' => $point['ADDRESS'], 'name' => $point['TITLE'], 'hours' => $point['HOURS'],
            ];
        }
        return array_values(array_filter(array_map(static fn($id) => $byId[$id] ?? null, $ids)));
    }
}
