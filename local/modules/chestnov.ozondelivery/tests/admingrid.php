<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery {
    if (PHP_SAPI !== 'cli' || defined('B_PROLOG_INCLUDED')) exit;
    final class Access {
        public static bool $write = false;
        public static function canUse(): bool { return true; }
        public static function canWrite(): bool { return self::$write; }
    }
    final class Audit { public const MODULE = 'chestnov.ozondelivery'; }
    final class Orders {
        public const STATES = ['READY'=>'Ожидает проверки'];
        public static function statusTitle(string $name): string { return $name; }
    }
    final class Batch { public const LIMIT = 5; }
}
namespace Bitrix\Main\ORM\Data {
    class DataManager {
        public static array $query;
        public static function getCount(array $filter): int { return 0; }
        public static function getList(array $params): self { self::$query = $params; return new self(); }
        public function fetchAll(): array { return []; }
    }
}
namespace {
    use Chestnov\OzonDelivery\Access;
    use Chestnov\OzonDelivery\AdminGrid;
    use Chestnov\OzonDelivery\Shipments;
    use Bitrix\Main\Grid\Options;
    define('B_PROLOG_INCLUDED', true);
    define('LANGUAGE_ID', 'ru');
    define('OZON_GRID_TEST', true);
    require __DIR__.'/gridfixture.php';
    require __DIR__.'/../lib/shipments.php';
    final class CAgent {
        public static function GetList(...$args): self { return new self(); }
        public function Fetch(): array { return ['LAST_EXEC'=>'14:29']; }
    }
    function ConvertTimeStamp($time, $format): string { return '14:29'; }
    function bitrix_sessid_post(): string { return '<input name="sessid" value="fixture">'; }
    function check($ok, string $test): void { if (!$ok) throw new LogicException($test); }
    $USER = new class { public function IsAdmin(): bool { return Access::$write; } };
    Options::$sort = ['sort'=>['CREDENTIALS'=>'DESC']];
    $grid = new AdminGrid('ch_oz_shipments', [], AdminGrid::columns(['SHIPMENT_ID'=>'№'], ['SHIPMENT_ID']),
        ['SHIPMENT_ID'=>'DESC'], Shipments::PAGE_SIZE);
    check($grid->sort === ['SHIPMENT_ID'=>'DESC'], 'whitelist');
    $orderId = 0;
    $page = 1;
    $esc = static fn($value)=>htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    $state = static fn($row)=>'Ожидает проверки';
    $url = static fn($params=[])=>'/orders?'.http_build_query($params);
    $list = ['rows'=>[[
        'SHIPMENT_ID'=>42, 'ORDER_ID'=>102, 'ACCOUNT_ID'=>9, 'REVISION'=>4, 'UPDATED_AT'=>100,
        'ADDRESS'=>'<street>', 'POINT_ID'=>'34', 'REMOTE_STATUS'=>'<new>', 'OZON_NUMBER'=>'<number>',
    ]], 'total'=>1,'page'=>1,'pages'=>1];
    foreach ([false,true] as $canWrite) {
        Access::$write = $canWrite;
        ob_start();
        require __DIR__.'/../admin/ordergrid.php';
        $html = ob_get_clean();
        $params = $APPLICATION->params['bitrix:main.ui.grid'];
        check($params['GRID_ID'] === $APPLICATION->params['bitrix:main.ui.filter']['FILTER_ID'], 'filter binding');
        check(str_contains($html, '&lt;street&gt;') && !str_contains($html, '<number>') && !str_contains($html, '<new>'), 'escaping');
        check($params['ROWS'][0]['id'] === '42_4' && count($params['ROWS'][0]['actions']) === 2, 'revision and actions');
        check(str_contains($html, 'shipment_id=42&amp;order_id=102') && str_contains($html, 'sale_order_view.php?ID=102'), 'links');
        check(str_contains($html, 'Оформить доставку') === $canWrite && str_contains($html, 'value="refresh"') === $canWrite, 'permissions');
    }
    Shipments::page(0, 1, ['FIND'=>'102','STATE'=>'READY','ACCOUNT_ID'=>'9'], ['ORDER_ID'=>'ASC']);
    $query = \Bitrix\Main\ORM\Data\DataManager::$query;
    check($query['filter'][0]['=ACCOUNT_ID'] === 9 && $query['filter'][1]['=ORDER_ID'] === 102
        && $query['filter']['=STATE'] === 'READY', 'filters');
    check($query['order'] === ['ORDER_ID'=>'ASC', 'SHIPMENT_ID'=>'DESC'], 'stable sorting');
    echo "OK admin grid: navigation, revision, escapes, access, actions\n";
}
