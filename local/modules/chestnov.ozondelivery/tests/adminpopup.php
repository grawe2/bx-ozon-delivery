<?php
declare(strict_types=1);

// Each request runs in a fresh CLI process so the real page can send headers or exit.
namespace {
    if (PHP_SAPI !== 'cli' || defined('B_PROLOG_INCLUDED')) {
        exit;
    }

    function check_bitrix_sessid(): bool { return ($_POST['sessid'] ?? '') === 'fixture-session'; }
    function bitrix_sessid_post(): string { return '<input type="hidden" name="sessid" value="fixture-session">'; }
    function verify(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }
}

namespace Bitrix\Main {
    final class Context
    {
        public static function getCurrent(): self { return new self(); }
        public function getRequest(): self { return $this; }
        public function getQuery(string $name): mixed { return $_GET[$name] ?? null; }
        public function getPost(string $name): mixed { return $_POST[$name] ?? null; }
        public function isPost(): bool { return $_SERVER['REQUEST_METHOD'] === 'POST'; }
        public function isAjaxRequest(): bool { return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'; }
    }
    final class Loader
    {
        public static function includeModule(string $id): bool { return in_array($id, ['sale', 'chestnov.ozondelivery'], true); }
    }
}

namespace Chestnov\OzonDelivery {
    foreach (['access','audit','batch'] as $name) require_once __DIR__ . '/../lib/'.$name.'.php';

    final class Manage
    {
        public static function candidates(int $id): array { return []; }
        public static function services(): array { return [123=>'Тестовая доставка']; }
        public static function canRecover(array $row): bool { return false; }
        public static function search(int $orderId, int $sid, int $service, string $city, string $id): array
        {
            return [['id'=>'42','address'=>'Address-42 <sample>', 'name'=>'Point-42']];
        }
    }

    final class Shipments
    {
        public static array $rows = [];
        public static function find(int $shipmentId): ?array { return self::$rows[$shipmentId] ?? null; }
        public static function page(int $orderId, int $page): array
        {
            $all = array_filter(self::$rows, static fn($r) => !$orderId || $r['ORDER_ID'] === $orderId);
            $total = count($all);
            $pages = max(1, (int)ceil($total / 2));
            $rows = array_slice(array_values($all), ($page - 1) * 2, 2);
            return compact('rows', 'total', 'page', 'pages');
        }
    }

    final class Orders
    {
        public const STATES = ['READY' => 'Ready', 'CREATED' => 'Created', 'CANCELLING' => 'Pending'];
        public static array $calls = [];
        public static function canCancel(array $row): bool { return $row['STATE'] === 'CREATED'; }
        public static function canRefresh(array $row): bool { return $row['STATE'] === 'CANCELLING'; }
        public static function preview(array $row): array
        {
            self::$calls[] = ['preview', $row['SHIPMENT_ID']];
            return [
                'recipient' => ['first_name' => 'Demo', 'last_name' => 'Example', 'phone' => '70000000000'],
                'items' => [['offer_id' => 'Test & item', 'quantity' => 1, 'price' => ['units' => '21', 'nanos' => 0]]],
                'price' => 5, 'parcel' => null, 'fingerprint' => 'review-11',
            ];
        }
        public static function create(array $row, string $digest): string
        {
            $id = $row['SHIPMENT_ID'];
            self::$calls[] = ['create', $id, $digest];
            Shipments::$rows[$id]['STATE'] = 'CREATED';
            return Shipments::$rows[$id]['OZON_NUMBER'] = 'OZ-TEST-' . $id;
        }
        public static function reasons(array $row): array
        {
            self::$calls[] = ['reasons', $row['SHIPMENT_ID']];
            return [508 => 'Test reason'];
        }
        public static function cancel(array $row, int $reason): void
        {
            self::$calls[] = ['cancel', $row['SHIPMENT_ID'], $reason];
            Shipments::$rows[$row['SHIPMENT_ID']]['STATE'] = 'CANCELLING';
        }
        public static function approve(array $row): void { self::$calls[] = ['approve', $row['SHIPMENT_ID']]; }
    }
}

namespace {
    use Chestnov\OzonDelivery\Orders;
    use Chestnov\OzonDelivery\Shipments;

    if (($argv[1] ?? '') === '--request') {
        $fixture = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
        $_GET = $fixture['query'];
        $_POST = $fixture['post'];
        $_REQUEST = $_POST + $_GET;
        $_SERVER['REQUEST_METHOD'] = $_POST ? 'POST' : 'GET';
        if ($fixture['ajax']) {
            $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        } else {
            unset($_SERVER['HTTP_X_REQUESTED_WITH']);
        }
        $USER = new class($fixture['admin']) {
            public function __construct(private bool $admin) {}
            public function IsAdmin(): bool { return $this->admin; }
        };
        $APPLICATION = new class {
            public function SetTitle(string $text): void {}
            public function AuthForm(string $text): void { echo 'AUTH_REQUIRED'; }
            public function RestartBuffer(): void { if (ob_get_level()) ob_clean(); }
        };
        $bindings = [11 => 8, 12 => 8, 13 => 9, 14 => 8];
        foreach ($fixture['ids'] as $sid) {
            Shipments::$rows[$sid] = [
                'SHIPMENT_ID' => $sid, 'ORDER_ID' => $bindings[$sid], 'ACCOUNT_ID' => 1,
                'POINT_ID' => (string)$sid, 'NAME' => 'Point-' . $sid, 'ADDRESS' => 'Address-' . $sid . ' <sample>',
                'ETA' => 'ETA', 'MODE' => 'seller', 'STATE' => $sid === 12 ? 'CREATED' : 'READY',
                'POSTINGS' => '', 'REVISION' => 3, 'OZON_NUMBER' => $sid === 12 ? 'OZ-TEST-12' : '',
            ];
        }
        $root = sys_get_temp_dir() . '/chestnov_popup_' . bin2hex(random_bytes(8));
        $_SERVER['DOCUMENT_ROOT'] = $root;
        $include = $root . '/bitrix/modules/main/include';
        mkdir($include, 0700, true);
        $templates = [
            'prolog_admin_before.php' => '<?php define("B_PROLOG_INCLUDED", true); define("LANGUAGE_ID", "ru");',
            'prolog_admin_after.php' => '<header>TEST_ADMIN_HEADER</header>',
            'epilog_admin.php' => '<footer>TEST_ADMIN_FOOTER</footer>',
        ];
        register_shutdown_function(static function () use ($root, $include, $templates) {
            foreach (array_keys($templates) as $file) {
                if (is_file($include . '/' . $file)) unlink($include . '/' . $file);
            }
            foreach ([$include, $root . '/bitrix/modules/main', $root . '/bitrix/modules', $root . '/bitrix', $root] as $dir) {
                rmdir($dir);
            }
            fwrite(STDERR, json_encode([http_response_code() ?: 200, Orders::$calls], JSON_THROW_ON_ERROR));
        });
        foreach ($templates as $name => $template) {
            file_put_contents($include . '/' . $name, $template);
        }
        require dirname(__DIR__) . '/admin/orders.php';
        exit;
    }

    /** Render the actual controller, including all early exits, with no Bitrix or Ozon connection. */
    function render(array $query, array $post = [], array $ids = [11, 12, 13], bool $ajax = true, bool $admin = true): array
    {
        $query += ['lang' => 'ru'];
        $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', __FILE__, '--request'],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        verify(is_resource($proc), 'Cannot launch PHP subprocess');
        fwrite($pipes[0], json_encode(compact('query', 'post', 'ids', 'ajax', 'admin'), JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $html = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $report = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        $result = json_decode($report, true);
        verify($exit === 0 && is_array($result), 'Request failed at ' . http_build_query($query) . ': ' . $report);
        return [$html, ...$result];
    }

    function popup(string $html, int $shipmentId = 0, bool $updated = false): DOMXPath
    {
        verify(!str_contains($html, 'TEST_ADMIN_'), 'Fragment leaked the Bitrix header or footer');
        verify(!str_contains($html, '<sample>'), 'Unescaped address in response');
        verify(!str_contains($html, 'Address-13'), 'Leaked another order in popup');
        $doc = new DOMDocument();
        $doc->loadHTML('<!doctype html><meta charset="utf-8"><body>' . $html . '</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $path = new DOMXPath($doc);
        $roots = $path->query('/html/body/*[contains(concat(" ",normalize-space(@class)," ")," ch-oz-orders ")]');
        verify($roots->length === 1 && $roots->item(0)->getAttribute('data-order-id') === '8'
            && $roots->item(0)->getAttribute('data-shipment-id') === (string)$shipmentId
            && $roots->item(0)->getAttribute('data-updated') === ($updated ? 'Y' : 'N'),
            'Expected one popup root for this order');
        foreach ($path->query('//form | //a[contains(@href,"chestnov_ozon_orders.php")]') as $node) {
            $form = $node->nodeName === 'form';
            $url = $node->getAttribute($form ? 'action' : 'href');
            parse_str((string)parse_url($url, PHP_URL_QUERY), $params);
            verify(($params['popup'] ?? '') === 'Y' && ($params['order_id'] ?? '') === '8',
                'Missing popup context on ' . $url);
            if ($form) {
                verify(strtolower($node->getAttribute('method')) === 'post', 'Unexpected popup form method');
                verify(($params['shipment_id'] ?? '') === (string)$shipmentId, 'Form links to a different shipment');
                foreach (['shipment_id' => (string)$shipmentId, 'revision' => '3', 'sessid' => 'fixture-session', 'operation' => $node->getAttribute('data-operation')] as $key => $value) {
                    verify($value !== '' && $path->query('.//input[@name="' . $key . '" and @value="' . $value . '"]', $node)->length === 1,
                        'Incorrect form value ' . $key);
                }
            }
        }
        return $path;
    }

    $scope = ['popup' => 'Y', 'order_id' => '8'];
    $detail = ['shipment_id' => '11'] + $scope;
    $created = ['shipment_id' => '12'] + $scope;
    $post = ['shipment_id' => '11', 'revision' => '3', 'sessid' => 'fixture-session'];
    $create = ['operation' => 'create', 'digest' => 'review-11', 'confirm' => 'Y'] + $post;
    $cancel = ['shipment_id' => '12', 'operation' => 'cancel', 'reason' => '508', 'confirm' => 'Y'] + $post;

    [$html] = render([], ajax: false);
    verify(str_contains($html, 'TEST_ADMIN_HEADER') && str_contains($html, 'TEST_ADMIN_FOOTER')
        && str_contains($html, 'Address-11') && str_contains($html, 'Address-12'), 'Standalone order list');
    [$html] = render(['shipment_id' => '11'], ajax: false);
    verify(str_contains($html, 'TEST_ADMIN_HEADER') && str_contains($html, 'TEST_ADMIN_FOOTER')
        && str_contains($html, 'sale_order_view.php?ID=8') && !str_contains($html, 'popup=Y'), 'Standalone shipment');
    [$html] = render($scope, ids: [11, 13]);
    popup($html);
    verify(str_contains($html, 'Address-11') && !str_contains($html, 'Address-12'), 'Single shipment');
    [$html] = render($scope, ids: [11, 12, 13, 14]);
    $path = popup($html);
    foreach ([11, 12] as $sid) {
        verify($path->query('//a[contains(@href,"shipment_id=' . $sid . '")]')->length >= 1, 'Missing link to shipment ' . $sid);
    }
    verify($path->query('//a[contains(@href,"page=2")]')->length === 1, 'Missing popup pagination');
    [$html] = render(['page' => '2'] + $scope, ids: [11, 12, 13, 14]);
    popup($html);
    verify(str_contains($html, 'Address-14'), 'Pagination lost order scope');
    [$html] = render($detail);
    $path = popup($html, 11);
    verify($path->query('//input[@name="operation" and @value="preview"]')->length === 1, 'Missing preview');
    $back = $path->query('//a[contains(@href,"chestnov_ozon_orders.php") and not(contains(@href,"shipment_id="))]');
    verify($back->length === 1, 'Expected a back link to shipments of order 8');
    parse_str(parse_url($back->item(0)->getAttribute('href'), PHP_URL_QUERY), $backQuery);
    [$html] = render($backQuery);
    verify(popup($html)->query('//tbody/tr')->length === 2, 'Back link did not return to the order');

    [$html, $status, $calls] = render($detail, ['operation' => 'preview'] + $post);
    $path = popup($html, 11);
    verify($calls === [['preview', 11]] && $path->query('//input[@name="digest" and @value="review-11"]')->length === 1
        && $path->query('//input[@name="confirm" and @required]')->length === 1
        && $path->query('//a[contains(@href,"shipment_id=11")]')->length === 1, 'Preview, return or confirmation missing');
    [$html, $status, $calls] = render($detail, $create);
    popup($html, 11, true);
    verify($calls === [['create', 11, 'review-11']] && str_contains($html, 'OZ-TEST-11'), 'Create did not refresh shipment');
    [$html, $status, $calls] = render($created, ['operation' => 'reasons', 'shipment_id' => '12'] + $post);
    verify($calls === [['reasons', 12]] && popup($html, 12)->query('//option[@value="508"]')->length === 1, 'Cancellation reasons');
    [$html, $status, $calls] = render($created, $cancel);
    popup($html, 12, true);
    verify($calls === [['cancel', 12, 508]] && str_contains($html, 'Pending'), 'Cancel did not refresh shipment');

    foreach ([
        'session' => [$detail, ['sessid' => 'wrong'] + $create],
        'revision' => [$detail, ['revision' => '2'] + $create],
        'wrong shipment' => [$detail, ['shipment_id' => '12'] + $create],
        'create confirmation' => [$detail, array_diff_key($create, ['confirm' => true])],
        'cancel confirmation' => [$created, array_diff_key($cancel, ['confirm' => true])],
        'approve confirmation' => [$created, ['operation' => 'approve', 'shipment_id' => '12'] + $post],
        'different order' => [['order_id' => '9'] + $detail, $create],
    ] as $test => [$query, $data]) {
        [$html, $status, $calls] = render($query, $data);
        verify(!$calls && ($status >= 400 || str_contains($html, 'role="alert"')), 'Not refused: ' . $test);
        if ($test === 'different order') verify(!str_contains($html, 'Address-11'), 'Wrong order returned shipment data');
    }
    [$html, $status, $calls] = render($detail, $create, admin: false);
    verify($status === 403 && !$calls && !str_contains($html, 'Address-11'), 'Missing administrator check');
    [$html, $status, $calls] = render($detail, $create, ajax: false);
    verify(!$calls && $status === 400 && !str_contains($html, 'Address-'), 'Popup without AJAX');
    [$html, $status, $calls] = render(['popup' => 'Y']);
    verify(!$calls && $status === 400 && !str_contains($html, 'Address-'), 'Popup without an order returned the full list');
    $new = ['popup'=>'Y', 'new_order'=>'Y', 'shipment_id'=>'0'];
    $select = ['operation'=>'pick_search', 'service_id'=>'123', 'shipment_id'=>'0', 'revision'=>'0',
        'point_id'=>'42', 'sessid'=>'fixture-session'];
    [$html, $status] = render($new, $select);
    verify($status === 200 && str_contains($html,'data-ozon-choice="123:42"') && !str_contains($html, '<sample>'), 'New order picker');
    [$html, $status] = render($new, $select, admin:false);
    verify($status === 403 && !str_contains($html,'Address-'), 'No pickup search without permissions');
    echo "OK admin popup: order scope, navigation, preview, create, cancellation, permissions, CSRF, revision, confirmation\n";
}
