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
        private array $session = [];
        public bool $exists = false;
        public bool $locked = false;
        public static function getInstance(): self { return self::$current ??= new self(); }
        public static function getConnection(): self { return self::getInstance(); }
        public function getSession(): self { return $this; }
        public function get(string $key): mixed { return $this->session[$key] ?? null; }
        public function set(string $key, mixed $value): void { $this->session[$key] = $value; }
        public function isTableExists(string $name): bool
        {
            check($name === 'maxyss_ozonlogistics_client_token', 'unexpected legacy table');
            return $this->exists;
        }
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
    use Chestnov\OzonDelivery\{AccountTable, LegacyTable};

    class DataManager
    {
        public static array $legacy = [], $accounts = [], $writes = [];
        public static bool $adminList = false;
        private static function filter(array $where): array
        {
            $rows = static::class === LegacyTable::class ? self::$legacy : self::$accounts;
            foreach ($where as $key => $value) {
                $rows = array_filter($rows, static fn($row) => match ($key) {
                    '=ID' => $row['ID'] === $value,
                    '@ID' => in_array($row['ID'], $value, true),
                    '=MODE' => $row['MODE'] === $value,
                    '@SELLER_ID' => in_array($row['SELLER_ID'], $value, true),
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
            if (static::class === LegacyTable::class) {
                check($params['select'] === ['ID','IBLOCK_PROPERTY'], 'read outside the safe projection');
            } elseif (in_array('CREDENTIALS', $params['select'], true)) {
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
            check(static::class === AccountTable::class && Application::getConnection()->locked, 'write to legacy or without lock');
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
    use Chestnov\OzonDelivery\{Accounts, Legacy};

    foreach (['accounttable','accounts','legacytable','legacy'] as $file) {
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
        1=>['name'=>'<Products>', 'choices'=>$choices + [101=>'Article'], 'codes'=>['ART'=>[101]]],
        2=>['name'=>'SKU', 'choices'=>$choices + [201=>'SKU'], 'codes'=>['ART'=>[201]]],
        3=>['name'=>'Old', 'choices'=>$choices + [301=>'Art',302=>'Duplicate'], 'codes'=>['ART'=>[301,302]]],
        4=>['name'=>'Service', 'choices'=>$choices],
    ];
    Fixture::$accounts = [
        1=>account(1, '101', 'business'),
        2=>['MAPPING'=>'{"2":"CODE","9":999}'] + account(2, '101'),
        3=>account(3, '102'), 4=>account(4, '103', 'business'), 5=>account(5, '104'),
    ];
    Fixture::$legacy = [
        ['ID'=>101, 'IBLOCK_PROPERTY'=>'{"1":"ART","2":"ART","3":"ART","4":"<unsupported>","10":"ART"}'],
        ['ID'=>102, 'IBLOCK_PROPERTY'=>'{"1":"ELEMENT_FIELD_ID","2":"ART","3":"ELEMENT_FIELD_XML_ID","4":"ID"}'],
        ['ID'=>103, 'IBLOCK_PROPERTY'=>'{"1":"ART"}'],
        ['ID'=>104, 'IBLOCK_PROPERTY'=>'not-json'],
    ];
    $db = Application::getConnection();
    reject(fn()=>Legacy::preview($catalogs, 1), 'не найдена');
    $db->exists = true;
    $original = Fixture::$legacy;
    $plan = Legacy::preview($catalogs, 1);
    check($plan['count'] === 4 && $plan['changes'][2]['fields'] === [1=>101]
        && $plan['changes'][3]['fields'] === [1=>'ID', 2=>201, 3=>'XML_ID'], 'match property codes independently');
    check(str_contains($plan['rows'][2]['issue'], 'Подключите') && $plan['rows'][3]['issue'] !== '', 'missing and malformed');
    check(!str_contains(json_encode($plan), '<unsupported>') && !Fixture::$writes, 'preview only');
    $key = Legacy::issue($plan, 5);
    reject(fn()=>Legacy::apply($catalogs, $key, 5, false), 'Подтвердите');
    reject(fn()=>Legacy::apply($catalogs, $key, 6, true), 'устарело');
    reject(fn()=>Legacy::apply($catalogs, $key.'x', 5, true), 'устарело');
    Fixture::$legacy[0]['IBLOCK_PROPERTY'] = '{"1":"ELEMENT_FIELD_ID"}';
    reject(fn()=>Legacy::apply($catalogs, $key, 5, true), 'изменились');
    Fixture::$legacy = $original;
    $key = Legacy::issue($plan, 5);
    Fixture::$accounts[3]['MAPPING'] = '{"1":"CODE"}';
    reject(fn()=>Legacy::apply($catalogs, $key, 5, true), 'изменились');
    Fixture::$accounts[3]['MAPPING'] = '[]';
    check(!Fixture::$writes, 'stale previews must not change anything');
    $key = Legacy::issue($plan, 5);
    check(Legacy::apply($catalogs, $key, 5, true) === 4, 'count imported mappings');
    reject(fn()=>Legacy::apply($catalogs, $key, 5, true), 'устарело');
    check(Fixture::$writes === [2,3] && mapping(2) === [2=>'CODE',9=>999,1=>101]
        && mapping(3) === [1=>'ID',2=>201,3=>'XML_ID'], 'only fill missing mappings');
    check(Legacy::preview($catalogs, 1)['count'] === 0 && Fixture::$legacy === $original, 'repeat import');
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
    check(Fixture::$writes === [2,3], 'all rows validated before first write');
    check(Accounts::saveMatrix($sellers, $catalogs, $values, $versions, $common) === 5, 'bulk updates');
    check(mapping(2) === [9=>999,1=>'XML_ID'] && mapping(5) === [1=>'XML_ID',2=>201], 'retain hidden catalogs');
    reject(fn()=>Accounts::saveMatrix($sellers, $catalogs, $values, $versions, $common), 'остановки');
    check(!$db->locked, 'lock released after stale write');
    for ($i=6; $i<=26; ++$i) {
        Fixture::$accounts[$i] = account($i, (string)(1000+$i));
        Fixture::$legacy[] = ['ID'=>1000+$i, 'IBLOCK_PROPERTY'=>'{}'];
    }
    $list = Accounts::page('', 'ID', 'DESC', 999);
    check($list['page'] === 2 && $list['total'] === 26 && array_keys($list['accounts']) === [6,5,4,3,2,1], 'page clamp');
    $filtered = Accounts::page('<22>', 'UNKNOWN', 'UNKNOWN', 1);
    check(array_keys($filtered['accounts']) === [22] && $filtered['sort'] === 'NAME', 'filter and safe sort');
    check(count(Legacy::preview($catalogs, 2)['rows']) === 5, 'legacy pagination');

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
    $userId = 5;
    $matrixCatalogs = $catalogs;
    foreach (['list'=>'Seller &lt;1&gt;', 'matrix'=>'name="mapping[2][1]"', 'legacy'=>'name="preview"'] as $view=>$needle) {
        Fixture::$adminList = $view === 'list';
        ob_start();
        require __DIR__.'/../admin/'.($view === 'legacy' ? 'legacy' : 'accountlist').'.php';
        $html = ob_get_clean();
        check(str_contains($html, $needle) && !str_contains($html, '<Products>') && !str_contains($html, 'Seller <'),
            'template '. $view);
        if ($view !== 'list') check(str_contains($html, 'name="sessid"'), 'missing csrf');
    }
    echo "OK legacy: read-only projection, preview, confirmation, stale data, seller isolation, bulk mapping and UI.\n";
}
