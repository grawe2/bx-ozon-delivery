<?php
declare(strict_types=1);

namespace {
    if (PHP_SAPI !== 'cli' || defined('B_PROLOG_INCLUDED')) {
        exit;
    }
}

namespace Bitrix\Main {
    final class Loader
    {
        public static bool $loaded = true;
        public static function includeModule(string $id): bool { return self::$loaded && in_array($id, ['sale', 'chestnov.ozondelivery'], true); }
    }
}

namespace Bitrix\Main\Page {
    final class Asset
    {
        public static function getInstance(): self { return new self(); }
        public function addString(string $link, bool $unique): void
        {
            check($unique && str_contains($link, '/assets/admin-menu.css') && is_file(__DIR__.'/../assets/admin-menu.css'), 'menu CSS');
        }
    }
}

namespace Bitrix\Main\ORM\Data {
    class DataManager
    {
        public static function getList(array $params): \FixtureResult
        {
            $filter = $params['filter'];
            $rows = [];
            for ($id = 350; $id > 0 && count($rows) < $params['limit']; --$id) {
                $order = $id > 100 ? 2 : ($id % 2 ? 3 : 1);
                if ($id >= ($filter['<SHIPMENT_ID'] ?? 351)
                    || (isset($filter['@SHIPMENT_ID']) && !in_array($id, $filter['@SHIPMENT_ID'], true))
                    || (isset($filter['@ORDER_ID']) && !in_array($order, $filter['@ORDER_ID'], true))) {
                    continue;
                }
                $rows[] = ['ORDER_ID'=>$order, 'SHIPMENT_ID'=>$id];
            }
            return new \FixtureResult($rows);
        }
    }
}

namespace Bitrix\Sale {
    final class Order
    {
        public static function getList(array $options): \FixtureResult
        {
            $sites = [1 => 's1', 2 => 's2', 3 => 's1', 4 => 's2', 5 => 's1'];
            $rows = [];
            foreach ($options['filter']['@ID'] as $id) {
                if (isset($sites[$id])) {
                    $rows[] = ['ID' => $id, 'LID' => $sites[$id]];
                }
            }
            return new \FixtureResult($rows);
        }
    }
}

namespace {
    use Chestnov\OzonDelivery\Access;
    use Chestnov\OzonDelivery\Shipments;

    function check(bool $ok, string $name): void
    {
        if (!$ok) throw new LogicException($name);
    }
    class FixtureResult
    {
        public function __construct(private array $rows) {}
        public function fetch(): array|false { return array_shift($this->rows) ?? false; }
        public function fetchAll(): array { return $this->rows; }
    }
    class CMain
    {
        public static string $sale = 'U';
        public static string $ozon = 'D';
        public static function GetUserRight(string $module, array $groups): string
        {
            check($groups === [5], 'current employee groups');
            return match ($module) {
                'sale' => self::$sale, 'chestnov.ozondelivery' => self::$ozon,
            };
        }
    }
    class CSaleGroupAccessToSite
    {
        public static function GetList($order, $filter): FixtureResult
        {
            check($filter['GROUP_ID'] === [5], 'site grants must use employee groups');
            return new FixtureResult([['SITE_ID' => 's1']]);
        }
    }
    class CSaleOrder
    {
        public static function checkUserPermissionOrderList(array $ids, string $action, array $groups, int $owner): array
        {
            check($owner === 0 && $action === 'view' && $groups === [5], 'never grant customer ownership');
            $result = [];
            foreach ($ids as $id) {
                $result[$id] = CMain::$sale === 'W' || $id !== 3;
            }
            return $result;
        }
        public static function CanUserUpdateOrder(int $id, array $groups, string $site = ''): bool
        {
            check($groups === [5], 'update rights checked for employee');
            return $id ? ($id !== 5) : ($site === 's1');
        }
    }
    $USER = new class {
        public bool $admin = false;
        public bool $auth = true;
        public function IsAdmin(): bool { return $this->admin; }
        public function IsAuthorized(): bool { return $this->auth; }
        public function GetUserGroupArray(): array { return [5]; }
    };
    require __DIR__ . '/../lib/access.php';
    require __DIR__ . '/../lib/shipments.php';

    check(!Access::canUse() && !Access::canWrite() && !Access::canView(1), 'module D');
    CMain::$ozon = 'W';
    foreach (['D', 'P'] as $level) {
        CMain::$sale = $level;
        check(!Access::canUse() && Access::visibleOrderIds([1]) === [], 'no sales staff rights');
    }
    CMain::$sale = 'U';
    CMain::$ozon = 'R';
    check(Access::canView(1) && !Access::canEdit(1) && !Access::canCreate('s1'), 'read-only user');
    check(Access::visibleOrderIds([5, 1, 2, 3, 4, 5, 9, 0, '2x']) === [5, 1], 'view status + site + existence');
    $first = Shipments::page(0, 1);
    $last = Shipments::page(0, 2);
    check($first['total'] === null && $first['pages'] === 2 && $last['pages'] === 2
        && array_column(array_merge($first['rows'], $last['rows']), 'SHIPMENT_ID') === range(100, 2, -2),
        'private orders must not appear or affect pagination');
    CMain::$ozon = 'W';
    check(Access::canEdit(1) && !Access::canEdit(2) && !Access::canEdit(3) && !Access::canEdit(5), 'site + view + update');
    check(Access::canCreate('s1') && !Access::canCreate('s2') && !Access::canCreate(''), 'site creation rights');
    CMain::$sale = 'W';
    check(Access::visibleOrderIds([2, 3, 4, 9]) === [2, 3, 4], 'sale W includes all sites, ignores deleted records');
    $USER->auth = false;
    check(!Access::canUse() && !Access::canEdit(1), 'guest denied');
    $USER->auth = true;
    \Bitrix\Main\Loader::$loaded = false;
    check(!Access::canUse(), 'sale unavailable');
    CMain::$ozon = CMain::$sale = 'D';
    $USER->admin = true;
    check(Access::canUse() && Access::canEdit(2) && Access::canCreate('s2'), 'administrators');
    check(!Access::canEdit(0) && !Access::canView(-1), 'invalid IDs');
    define('B_PROLOG_INCLUDED', true);
    define('LANGUAGE_ID', 'ru');
    function AddEventHandler($module, $event, $handler): void
    {
        global $sections;
        check($module === 'main' && $event === 'OnBuildGlobalMenu', 'global menu event');
        $handler($sections);
    }
    $sections = [];
    $menu = static fn() => require __DIR__.'/../admin/menu.php';
    \Bitrix\Main\Loader::$loaded = true;
    $USER->admin = false;
    check($menu() === false && !$sections, 'hidden without access');
    CMain::$sale = 'U';
    CMain::$ozon = 'R';
    $staff = $menu();
    check(count($staff) === 1 && $staff[0]['text'] === 'Отправления'
        && isset($sections[$staff[0]['parent_menu']]), 'employee shortcut');
    $USER->admin = true;
    check(array_column($menu(), 'text') === ['Отправления','Подключения'] && count($sections) === 1, 'admin shortcut');
    echo "OK access: module rights, employee, site, order, status and creation grants\n";
}
