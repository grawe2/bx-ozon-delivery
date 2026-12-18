<?php
declare(strict_types=1);

// CLI only. Real Orders, Shipments and StatusSync over in-memory persistence and API fixtures.
namespace Bitrix\Main {
    if (PHP_SAPI !== 'cli' || defined('B_PROLOG_INCLUDED')) {
        exit;
    }

    final class Application
    {
        public static array $locks = [];
        public static function getConnection(): self { return new self(); }
        public function lock(string $key, int $timeout): bool
        {
            if (isset(self::$locks[$key])) {
                return false;
            }
            return self::$locks[$key] = true;
        }
        public function unlock(string $key): void { unset(self::$locks[$key]); }
    }
}

namespace Bitrix\Main\Config {
    final class Option
    {
        public static string $cursor = '0';
        public static function get(string $module, string $key, string $default): string { return self::$cursor; }
        public static function set(string $module, string $key, string $value): void { self::$cursor = $value; }
    }
}

namespace Bitrix\Main\ORM\Data {
    class DataManager
    {
        public static array $db = [];
        public static bool $fail = false;
        public static function getList(array $params): object
        {
            if (self::$fail) {
                throw new \RuntimeException('private-database-message');
            }
            $filter = $params['filter'];
            $rows = [];
            ksort(self::$db);
            foreach (self::$db as $id => $row) {
                if ($id <= $filter['>SHIPMENT_ID']) {
                    continue;
                }
                foreach ([$filter[0][0], $filter[0][1]] as $branch) {
                    if ($row['MODE'] === $branch['=MODE'] && in_array($row['STATE'], $branch['@STATE'] ?? [$branch['=STATE']], true)) {
                        $rows[] = array_intersect_key($row, array_flip($params['select']));
                    }
                }
            }
            return new class(array_slice($rows, 0, $params['limit'])) {
                public function __construct(private array $rows) {}
                public function fetchAll(): array { return $this->rows; }
            };
        }
        public static function getByPrimary(int $id): object
        {
            return new class(self::$db[$id]) {
                public function __construct(private array $row) {}
                public function fetch(): array { return $this->row; }
            };
        }
        public static function update(int $id, array $update): self
        {
            self::$db[$id] = $update + self::$db[$id];
            return new self();
        }
        public function isSuccess(): bool { return true; }
    }
}

namespace Chestnov\OzonDelivery {
    use Bitrix\Main\Application;
    use Bitrix\Main\Config\Option;
    use Bitrix\Main\ORM\Data\DataManager;

    final class Audit
    {
        public const MODULE = 'chestnov.ozondelivery';
        public static array $events = [];
        public static function write(string $event, int $account, int $order, string $result = 'OK'): void
        {
            self::$events[] = [$event, $account, $order, $result];
        }
    }

    final class Accounts
    {
        public static function get(int $id): array { return ['MODE' => $id === 1 ? 'seller' : 'business']; }
    }

    final class Api
    {
        public static array $calls = [];
        public static array $failed = [];
        public static array $status = [];
        public static function post(int $account, string $path, array $data): array
        {
            self::$calls[] = [$account, $path, $data];
            if (in_array($account, self::$failed, true)) {
                throw new \RuntimeException('private-api-message');
            }
            if ($account === 1 && $path === '/v1/order/cancel/status') {
                return ['state' => 'Подтверждена'];
            }
            if ($account === 1 || $path !== '/v1/posting/info') {
                throw new \LogicException('Unexpected API method');
            }
            $postings = [];
            foreach (array_reverse($data['posting_numbers']) as $number) {
                $id = (int)substr($number, 1);
                $status = self::$status[$id] ?? 'on_way';
                if ($status === 'missing') {
                    continue;
                }
                if ($status === 'race') {
                    ++DataManager::$db[$id]['REVISION'];
                    DataManager::$db[$id]['STATE'] = 'CANCELLING';
                    $status = 'delivered';
                }
                $postings[] = ['order_number' => 'O' . $id, 'posting_number' => $number, 'status' => $status];
            }
            return compact('postings');
        }
    }

    require __DIR__ . '/../lib/orders.php';
    require __DIR__ . '/../lib/statussync.php';

    function check(bool $ok, string $message): void
    {
        if (!$ok) {
            throw new \LogicException($message);
        }
    }
    function seed(int $shipment, int $account = 2, string $state = 'APPROVED', string $remote = ''): void
    {
        DataManager::$db[$shipment] = [
            'SHIPMENT_ID' => $shipment, 'ORDER_ID' => $shipment + 100, 'ACCOUNT_ID' => $account, 'REVISION' => 1,
            'MODE' => $account === 1 ? 'seller' : 'business', 'STATE' => $state, 'REMOTE_STATUS' => $remote,
            'OZON_NUMBER' => 'O' . $shipment, 'POSTINGS' => json_encode(['P' . $shipment]),
        ];
    }
    seed(1, 1, 'CREATED');
    seed(2, 1, 'CANCELLED');
    seed(3, 2, 'DELIVERED');
    seed(4, 2, 'UNCERTAIN');
    seed(5, 2, 'APPROVING');
    seed(6, 3);
    seed(7, 2, 'APPROVED', 'on_way');
    seed(8, 3);
    seed(9, 1, 'CANCELLING');
    seed(10, 2, 'CANCELLING');
    seed(11, 2, 'APPROVED', 'delivered');
    Api::$status = [5 => 'ready_for_shipping', 10 => 'delivered'];
    Api::$failed = [3];
    check(StatusSync::run(4) === ['checked' => 4, 'updated' => 1, 'errors' => 2, 'busy' => false], 'Account failure isolated');
    check(Option::$cursor === '8' && !Application::$locks, 'Cursor advances even on a failed last shipment and releases lock');
    check(Api::$calls === [
        [2, '/v1/posting/info', ['posting_numbers' => ['P5', 'P7']]],
        [3, '/v1/posting/info', ['posting_numbers' => ['P6', 'P8']]],
    ], 'One call per account, no unsupported Seller order checks or terminal requests');
    check(DataManager::$db[5]['STATE'] === 'APPROVED' && DataManager::$db[7]['REVISION'] === 1,
        'Matches postings by number and leaves unchanged rows untouched');
    check(StatusSync::run(4)['updated'] === 3 && Option::$cursor === '0', 'End of page wraps round');
    check(Api::$calls[2] === [1, '/v1/order/cancel/status', ['order_number' => 'O9']], 'Seller checks cancellation by order number');
    check(Api::$calls[3] === [2, '/v1/posting/info', ['posting_numbers' => ['P10']]], 'Old terminal bindings do not trigger remote queries');
    check(DataManager::$db[9]['STATE'] === 'CANCELLED' && DataManager::$db[10]['STATE'] === 'DELIVERED'
        && DataManager::$db[11]['STATE'] === 'DELIVERED', 'Terminal states persisted for both modes');

    Api::$failed = [];
    Api::$status = [5 => 'race', 6 => 'missing', 7 => 'delivered', 8 => 'canceled'];
    $result = StatusSync::run();
    check($result['updated'] === 2 && $result['errors'] === 2 && DataManager::$db[5]['STATE'] === 'CANCELLING',
        'Incomplete response and concurrent manager changes are isolated');
    DataManager::$db = [];
    Api::$calls = Api::$status = [];
    foreach (range(1, 51) as $id) {
        seed($id);
    }
    check(StatusSync::run(999)['checked'] === 50 && Option::$cursor === '50', 'Batch size cap');
    check(StatusSync::run(1)['checked'] === 1 && Option::$cursor === '0', 'Final exact-size page');
    Option::$cursor = '999';
    check(StatusSync::run(1)['checked'] === 1 && Option::$cursor === '1', 'A deleted tail does not stall the cursor');
    Application::$locks['chestnov_ozon_status_sync'] = true;
    check(StatusSync::run()['busy'] && count(Api::$calls) === 3 && Option::$cursor === '1', 'Concurrent worker exits without polling');
    Application::$locks = [];
    DataManager::$fail = true;
    check(StatusSync::agent() === '\\Chestnov\\OzonDelivery\\StatusSync::agent();' && !Application::$locks,
        'Agent remains scheduled and releases the lock after a database failure');
    check(end(Audit::$events)[3] === 'BATCH_FAILED' && !str_contains(json_encode(Audit::$events), 'private-'),
        'No database or API messages in logs');
    echo "statussync OK\n";
}
