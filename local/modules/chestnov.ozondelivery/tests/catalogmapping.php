<?php
declare(strict_types=1);
// Local ORM fixtures only. No Bitrix database or Marketplace module required.
namespace {
    if (PHP_SAPI !== 'cli' || defined('B_PROLOG_INCLUDED')) {
        exit;
    }

    function check(bool $value, string $test): void
    {
        if (!$value) throw new LogicException($test);
    }
    function reject(callable $action, string $message): void
    {
        try {
            $action();
        } catch (RuntimeException $error) {
            check(str_contains($error->getMessage(), $message), $error->getMessage());
            return;
        }
        throw new LogicException('Expected an error: ' . $message);
    }
    final class Rows
    {
        public function __construct(private array $rows = []) {}
        public function fetch(): array|false { return array_shift($this->rows) ?? false; }
        public function fetchAll(): array { return $this->rows; }
        public function isSuccess(): bool { return true; }
    }
}

namespace Bitrix\Main {
    final class Application
    {
        private static ?self $current = null;
        public bool $locked = false;
        public static function getInstance(): self { return self::$current ??= new self(); }
        public static function getConnection(): self { return self::getInstance(); }
        public function lock(string $name, int $timeout): bool
        {
            if ($this->locked) return false;
            return $this->locked = true;
        }
        public function unlock(string $name): void { $this->locked = false; }
    }
}

namespace Bitrix\Main\ORM\Data {
    use Bitrix\Main\Application;
    use Chestnov\OzonDelivery\AccountTable;

    class DataManager
    {
        public static array $accounts = [], $writes = [];
        public static bool $adminList = false;
        private static function filter(array $where): array
        {
            $rows = self::$accounts;
            foreach ($where as $key => $value) {
                $rows = array_filter($rows, static fn($row) => match ($key) {
                    '=ID' => $row['ID'] === $value,
                    '@ID' => in_array($row['ID'], $value, true),
                    '=MODE' => $row['MODE'] === $value,
                    0 => $value['LOGIC'] === 'OR' && (str_contains($row['NAME'], $value['%NAME'])
                        || str_contains($row['SELLER_ID'], $value['%SELLER_ID'])),
                });
            }
            return array_values($rows);
        }
        public static function getCount(array $filter = []): int { return count(static::filter($filter)); }
        public static function getList(array $params): \Rows
        {
            $rows = static::filter($params['filter'] ?? []);
            if (in_array('CREDENTIALS', $params['select'], true)) {
                check(self::$adminList && isset($params['filter']['@ID']), 'only inspect tokens on the visible admin list');
            } else {
                check(!array_diff($params['select'], ['ID','NAME','MODE','SELLER_ID','MAPPING','EXPIRES_AT']), 'account secrets');
            }
            $order = $params['order'] ?? [];
            foreach (array_reverse($order) as $name => $direction) {
                check(in_array($name, ['ID','NAME','MODE','SELLER_ID','EXPIRES_AT'], true), 'unknown sort');
                check(in_array($direction, ['ASC','DESC'], true), 'unknown direction');
                usort($rows, static fn($left,$right)=>($left[$name] <=> $right[$name]) * ($direction === 'DESC' ? -1 : 1));
            }
            $rows = array_slice($rows, $params['offset'] ?? 0, $params['limit'] ?? null);
            return new \Rows(array_map(static fn($row)=>array_intersect_key($row, array_flip($params['select'])), $rows));
        }
        public static function update(int $id, array $fields): \Rows
        {
            check(static::class === AccountTable::class && Application::getConnection()->locked, 'write without lock');
            check(array_keys($fields) === ['MAPPING'] && self::$accounts[$id]['MODE'] === 'seller', 'unrelated write');
            self::$writes[] = $id;
            self::$accounts[$id] = $fields + self::$accounts[$id];
            return new \Rows();
        }
    }
}

namespace {
    use Bitrix\Main\Application;
    use Bitrix\Main\ORM\Data\DataManager as Fixture;
    use Chestnov\OzonDelivery\Accounts;

    foreach (['accounttable','accounts'] as $file) {
        require __DIR__.'/../lib/'.$file.'.php';
    }
    function mapping(int $id): array { return json_decode(Fixture::$accounts[$id]['MAPPING'], true, 8, JSON_THROW_ON_ERROR); }
    function account(int $id, string $seller, string $mode = 'seller'): array
    {
        return ['ID'=>$id, 'NAME'=>'Seller <'.$id.'>', 'MODE'=>$mode, 'SELLER_ID'=>$seller,
            'EXPIRES_AT'=>0, 'MAPPING'=>'[]'];
    }
    $choices = ['ID'=>'ID', 'XML_ID'=>'XML_ID', 'CODE'=>'CODE'];
    $catalogs = [
        1=>['name'=>'<Products>', 'choices'=>$choices + [101=>'Article']],
        2=>['name'=>'SKU', 'choices'=>$choices + [201=>'SKU']],
        3=>['name'=>'Old', 'choices'=>$choices + [301=>'Art',302=>'Duplicate']],
        4=>['name'=>'Service', 'choices'=>$choices],
    ];
    Fixture::$accounts = [
        1=>account(1, '101', 'business'),
        2=>['MAPPING'=>'{"2":"CODE","9":999}'] + account(2, '101'),
        3=>account(3, '102'), 4=>account(4, '103', 'business'), 5=>account(5, '104'),
    ];
    $db = Application::getConnection();
    Fixture::$accounts[2]['MAPPING'] = '{"2":"CODE","9":999,"1":101}';
    Fixture::$accounts[3]['MAPPING'] = '{"1":"ID","2":201,"3":"XML_ID"}';
    $sellers = Accounts::page('10', 'ID', 'ASC', 1, true)['accounts'];
    check(array_keys($sellers) === [2,3,5], 'seller isolation');
    $versions = array_map([Accounts::class, 'mappingVersion'], $sellers);
    $values = array_fill_keys([2,3,5], [1=>'keep',2=>'keep',3=>'keep',4=>'keep']);
    $common = [1=>'XML_ID',2=>'keep',3=>'keep',4=>'keep'];
    $values[2][2] = '';
    $values[3][2] = '201';
    $values[5][2] = '101';
    reject(fn()=>Accounts::saveMatrix($sellers, $catalogs, $values, $versions, $common), 'каталога');
    $values[5][2] = '201';
    reject(fn()=>Accounts::saveMatrix($sellers, $catalogs, $values, $versions, []), 'не все');
    reject(fn()=>Accounts::saveMatrix($sellers, $catalogs, $values, [5=>'invalid'] + $versions, $common), 'изменились');
    check(Fixture::$writes === [], 'all rows validated before first write');
    check(Accounts::saveMatrix($sellers, $catalogs, $values, $versions, $common) === 5, 'bulk updates');
    check(mapping(2) === [9=>999,1=>'XML_ID'] && mapping(5) === [1=>'XML_ID',2=>201], 'retain hidden catalogs');
    reject(fn()=>Accounts::saveMatrix($sellers, $catalogs, $values, $versions, $common), 'остановки');
    check(!$db->locked, 'lock released after stale write');
    for ($i=6; $i<=26; ++$i) {
        Fixture::$accounts[$i] = account($i, (string)(1000+$i));
    }
    $list = Accounts::page('', 'ID', 'DESC', 999);
    check($list['page'] === 2 && $list['total'] === 26 && array_keys($list['accounts']) === [6,5,4,3,2,1], 'page clamp');
    $filtered = Accounts::page('<22>', 'UNKNOWN', 'UNKNOWN', 1);
    check(array_keys($filtered['accounts']) === [22] && $filtered['sort'] === 'NAME', 'filter and safe sort');

    // Smoke-test the actual admin templates with HTML in catalog and account names.
    define('B_PROLOG_INCLUDED', true);
    function bitrix_sessid_post(): string { return '<input name="sessid" value="test">'; }
    $USER = new class { public function IsAdmin(): bool { return true; } };
    $base = Accounts::ADMIN_PATH;
    $h = static fn($value)=>htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    $listUrl = static fn($changes=[])=>$base.'&'.http_build_query($changes);
    $modes = ['business'=>'Business', 'seller'=>'Seller'];
    $query = '';
    $sort = 'ID';
    $direction = 'ASC';
    $page = $catalogPage = $catalogPages = 1;
    $matrixCatalogs = $catalogs;
    define('OZON_GRID_TEST', true);
    require __DIR__.'/gridfixture.php';
    \Bitrix\Main\Grid\Options::$sort = ['sort'=>['ID'=>'ASC']];
    foreach (['list'=>'Seller &lt;1&gt;', 'matrix'=>'name="mapping[2][1]"'] as $view=>$needle) {
        Fixture::$adminList = $view === 'list';
        ob_start();
        if ($view === 'list') require __DIR__.'/../admin/accountgrid.php';
        else require __DIR__.'/../admin/accountlist.php';
        $html = ob_get_clean();
        check(str_contains($html, $needle) && !str_contains($html, '<Products>') && !str_contains($html, 'Seller <'),
            'template '. $view);
        if ($view !== 'list') check(str_contains($html, 'name="sessid"'), 'missing csrf');
    }
    echo "OK catalog mapping: stale data, seller isolation, bulk mapping and UI.\n";
}
