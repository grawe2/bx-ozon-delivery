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
    foreach (['access','audit','batch','tracking','courier'] as $name) require_once __DIR__ . '/../lib/'.$name.'.php';

    final class Manage
    {
        public static function candidates(int $id): array { return []; }
        public static function courierOrder(int $orderId, int $shipmentId): bool { return $orderId===8 && $shipmentId===17; }
        public static function locate(int $orderId, int $shipmentId, int $revision, array $input): array
        {
            Orders::$calls[] = ['locate', $orderId, $shipmentId, $revision];
            if ($input['house_number'] !== '15') throw new \DomainException('Уточните номер дома');
            return ['courier'=>Courier::normalize(['latitude'=>55.751, 'longitude'=>37.612] + $input),
                'formatted'=>'Москва, Тестовая улица, 15 <sample>'];
        }
        public static function choose(int $orderId, int $shipmentId, int $revision, string $point, ?string $digest, array $input): array
        {
            Orders::$calls[] = ['choose', $shipmentId, $digest];
            $choice = Courier::point(Courier::normalize($input));
            verify($point === '' || $point === $choice['id'], 'Stale suggestion');
            return $choice + ['price'=>123.45,'digest'=>'digest-17','eta'=>'завтра'];
        }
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
        public static function change(array $previous, string $state, array $fields): array
        {
            $id = $previous['SHIPMENT_ID'];
            verify($previous === self::$rows[$id], 'The parcel action must use the current shipment revision');
            return self::$rows[$id] = ['STATE'=>$state, 'REVISION'=>$previous['REVISION'] + 1] + $fields + $previous;
        }
        public static function page(int $orderId, int $page): array
        {
            $all = array_filter(self::$rows, static fn($r) => !$orderId || $r['ORDER_ID'] === $orderId);
            $total = count($all);
            $pages = max(1, (int)ceil($total / 2));
            $rows = array_slice(array_values($all), ($page - 1) * 2, 2);
            return compact('rows', 'total', 'page', 'pages');
        }
    }

    final class Api
    {
        public static function label(int $account, string $posting): string
        {
            Orders::$calls[] = ['label', $account, $posting];
            return '%PDF-fixture-' . $posting;
        }
        public static function post(int $account, string $path, array $data): array
        {
            Orders::$calls[] = [$path, $account, $data];
            return [];
        }
    }

    final class Orders
    {
        public const STATES = ['READY' => 'Ready', 'CREATED' => 'Created', 'CANCELLING' => 'Pending',
            'MULTI' => 'Multiple parcels', 'APPROVED' => 'Approved'];
        public static array $calls = [];
        public static function statusTitle(string $status): string { return 'display-' . $status; }
        public static function canCancel(array $row): bool { return in_array($row['STATE'], ['CREATED','APPROVED'], true); }
        public static function canRefresh(array $row): bool { return in_array($row['STATE'], ['CANCELLING','MULTI','APPROVED'], true); }
        public static function posting(array $row): string
        {
            $numbers = Tracking::data($row)['numbers'];
            verify(count($numbers) === 1, 'Unexpected single-posting request for multiple parcels');
            return $numbers[0];
        }
        public static function readStatus(int $account, string $number): array
        {
            self::$calls[] = ['read', $account, $number];
            $row = Shipments::$rows[15];
            return ['order_number'=>$row['OZON_NUMBER'], 'posting_number'=>$number, 'status'=>Tracking::data($row)['details'][$number]];
        }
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
        putenv('CHESTNOV_OZON_GEOCODER_KEY=fixture-geo-key');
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
        $bindings = [11 => 8, 12 => 8, 13 => 9, 14 => 8, 15 => 8, 16 => 8, 17 => 8];
        foreach ($fixture['ids'] as $sid) {
            Shipments::$rows[$sid] = [
                'SHIPMENT_ID' => $sid, 'ORDER_ID' => $bindings[$sid], 'ACCOUNT_ID' => 1,
                'POINT_ID' => (string)$sid, 'NAME' => 'Point-' . $sid, 'ADDRESS' => 'Address-' . $sid . ' <sample>',
                'ETA' => 'ETA', 'MODE' => 'seller', 'STATE' => $sid === 12 ? 'CREATED' : 'READY',
                'POSTINGS' => '', 'REVISION' => 3, 'OZON_NUMBER' => $sid === 12 ? 'OZ-TEST-12' : '',
            ];
            if ($sid === 17) {
                Shipments::$rows[$sid]['POINT_ID'] = '';
            } elseif ($sid === 15) {
                $details = [
                    'BOX-A'=>'created', 'BOX-B'=>'ready_for_shipping', 'BOX-C'=>'in_courier_service',
                    'BOX-D'=>'delivered', 'BOX-E'=>'canceled', 'BOX-F'=>'created',
                    'BOX-G'=>'ready_for_shipping', 'BOX-H'=>'forming_failed', 'BOX-I'=>'unknown', 'BOX-J'=>'on_way',
                ];
                Shipments::$rows[$sid] = [
                    'ACCOUNT_ID'=>2, 'MODE'=>'business', 'STATE'=>'MULTI', 'OZON_NUMBER'=>'OZ-TEST-15', 'REMOTE_STATUS'=>'mixed',
                    'POSTINGS'=>json_encode(['numbers'=>array_keys($details), 'details'=>$details,
                        'pending'=>['BOX-F'=>'approve', 'BOX-G'=>'cancel']], JSON_THROW_ON_ERROR),
                ] + Shipments::$rows[$sid];
            } elseif ($sid === 16) {
                Shipments::$rows[$sid] = [
                    'ACCOUNT_ID'=>2, 'MODE'=>'business', 'STATE'=>'APPROVED', 'OZON_NUMBER'=>'OZ-TEST-16',
                    'REMOTE_STATUS'=>'ready_for_shipping', 'POSTINGS'=>'["BOX-SINGLE"]',
                ] + Shipments::$rows[$sid];
            }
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

    function popup(string $html, int $shipmentId = 0, bool $updated = false, int $revision = 3): DOMXPath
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
                foreach (['shipment_id' => (string)$shipmentId, 'revision' => (string)$revision, 'sessid' => 'fixture-session', 'operation' => $node->getAttribute('data-operation')] as $key => $value) {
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

    // The same server-rendered courier form works in a dialog and as a separate admin page.
    $courier = ['shipment_id'=>'17'] + $scope;
    $lookup = ['shipment_id'=>'17', 'operation'=>'pick_check', 'locate_house'=>'Y',
        'city'=>'Москва', 'street'=>'Тестовая', 'house_number'=>'15', 'apartment'=>'90'] + $post;
    [$html,,$calls] = render($courier, ids:[17]);
    $path = popup($html, 17);
    verify(!$calls && $path->query('//button[@name="locate_house" and @formnovalidate]')->length===1
        && !str_contains($html, 'fixture-geo-key') && !str_contains($html, '<script'), 'Lookup controls in popup');
    foreach ([['revision'=>'2'],['sessid'=>'invalid'],['shipment_id'=>'12']] as $bad) {
        [$html,,$calls] = render($courier, $bad+$lookup, [17]);
        verify(!$calls && str_contains($html, 'role="alert"'), 'Rejected lookup reached geocoder');
    }
    [$html,,$calls] = render($detail, ['shipment_id'=>'11']+$lookup);
    verify(!$calls && str_contains($html, 'role="alert"'), 'Lookup on pickup-point delivery');
    [$html,,$calls] = render($courier, $lookup, [17]);
    $path = popup($html, 17);
    verify($calls === [['locate',8,17,3]] && str_contains($html,'15 &lt;sample&gt;')
        && !str_contains($html, 'fixture-geo-key') && !str_contains($html,'pick_save')
        && $path->query('//input[@name="latitude" and @value="55.751"]')->length===1
        && $path->query('//input[@name="longitude" and @value="37.612"]')->length===1
        && $path->query('//input[@name="apartment" and @value="90"]')->length===1, 'Geocoder preview only');
    $checkAddress = ['locate_house'=>'', 'latitude'=>'55.751','longitude'=>'37.612',
        'point_id'=>$path->query('//input[@name="point_id"]')->item(0)->getAttribute('value')] + $lookup;
    [$html,,$calls] = render($courier, $checkAddress, [17]);
    $path = popup($html, 17);
    verify($calls===[['choose',17,null]] && $path->query('//form[@data-operation="pick_save"]//input[@name="confirm" and @required]')->length===1
        && str_contains($html,'digest-17'), 'Confirmation after courier checkout');
    [$html,,$calls] = render($courier, ['operation'=>'pick_save','digest'=>'digest-17']+$checkAddress, [17]);
    verify(!$calls && str_contains($html, 'role="alert"'), 'Address saved without confirmation');
    [$html,,$calls] = render(['shipment_id'=>'17'], $lookup, [17], false);
    verify($calls === [['locate',8,17,3]] && str_contains($html,'TEST_ADMIN_HEADER')
        && str_contains($html,'/local/modules/chestnov.ozondelivery/assets/admin-orders.js')
        && str_contains($html,'data-geocode-result') && !str_contains($html,'fixture-geo-key')
        && !str_contains($html,'https://'), 'Standalone courier form loaded foreign script or lacked lookup');
    [$html] = render($courier, ['house_number'=>'16','latitude'=>'55.751','longitude'=>'37.612']+$lookup, [17]);
    verify(str_contains($html,'Уточните номер дома') && !str_contains($html,'55.751')
        && !str_contains($html,'37.612'), 'Stale coordinates preserved after failed lookup');

    // Both cards belong to the same order. Only MULTI uses parcel-scoped forms.
    $multi = ['shipment_id'=>'15'] + $scope;
    $multiPost = ['shipment_id'=>'15'] + $post;
    $single = ['shipment_id'=>'16'] + $scope;
    $ids = [15, 16];
    [$html, $status, $calls] = render($single, ids: $ids);
    $path = popup($html, 16);
    verify($status === 200 && !$calls && !str_contains($html, 'BOX-A')
        && $path->query('//tbody/tr[td[1]="BOX-SINGLE" and normalize-space(td[2])="display-ready_for_shipping"]')->length === 1
        && !$path->query('//tbody//form | //input[@name="posting"]')->length
        && $path->query('//form[@data-operation="label"]')->length === 1,
        'The original single-parcel card must keep its shipment-level label button');
    [$pdf, $status, $calls] = render($single, ['shipment_id'=>'16', 'operation'=>'label'] + $post, $ids);
    verify($status === 200 && $pdf === '%PDF-fixture-BOX-SINGLE' && $calls === [['label', 2, 'BOX-SINGLE']],
        'Single shipment resolves its only posting without a form parameter');

    [$html, $status, $calls] = render($multi, ids: $ids);
    $path = popup($html, 15);
    $expected = [
        'BOX-A'=>['created', ['confirm_approve','reasons']],
        'BOX-B'=>['ready_for_shipping', ['label','reasons']],
        'BOX-C'=>['in_courier_service', []],
        'BOX-D'=>['delivered', []],
        'BOX-E'=>['canceled', []],
        'BOX-F'=>['created', [], 'Запрошена сборка'],
        'BOX-G'=>['ready_for_shipping', [], 'Запрошена отмена'],
        'BOX-H'=>['forming_failed', ['confirm_approve','reasons']],
        'BOX-I'=>['unknown', []],
        'BOX-J'=>['on_way', ['reasons']],
    ];
    verify($status === 200 && !$calls && !str_contains($html, 'BOX-SINGLE')
        && $path->query('//tbody/tr')->length === count($expected), 'Only this shipment’s parcels are shown');
    foreach ($expected as $number => $spec) {
        $rows = $path->query('//tbody/tr[td[1]="' . $number . '"]');
        verify($rows->length === 1, 'Expected one row for ' . $number);
        $row = $rows->item(0);
        $caption = $path->evaluate('normalize-space(td[2])', $row);
        verify(str_contains($caption, 'display-' . $spec[0])
            && (isset($spec[2]) ? str_contains($caption, $spec[2]) : !str_contains($caption, 'Запрошена')),
            'Parcel status and pending operation are bound to ' . $number);
        $buttons = [];
        foreach ($path->query('./td[3]/form', $row) as $form) {
            $buttons[] = $form->getAttribute('data-operation');
            verify($path->query('.//button[@type="submit"]', $form)->length === 1
                && $path->query('.//input[@name="posting"]', $form)->length === 1
                && $path->evaluate('string(.//input[@name="posting"]/@value)', $form) === $number,
                'Button points to the wrong parcel in row ' . $number);
        }
        sort($buttons);
        verify($buttons === $spec[1], 'Unexpected parcel actions for ' . $number);
    }
    verify($path->query('//form[not(ancestor::tr) and not(@data-operation="sync" or @data-operation="refresh")]')->length === 0
        && $path->query('//form[@data-operation="sync" or @data-operation="refresh"]')->length === 2,
        'Refresh and tracking sync belong to the shipment; no blanket parcel actions');
    [$pdf, $status, $calls] = render($multi, ['operation'=>'label', 'posting'=>'BOX-B'] + $multiPost, $ids);
    verify($status === 200 && $pdf === '%PDF-fixture-BOX-B' && $calls === [['label', 2, 'BOX-B']],
        'Label belongs only to the selected ready parcel');

    foreach ([['confirm_approve','approve','BOX-A','сборка'], ['reasons','cancel','BOX-B','отмена']] as [$start, $action, $number, $pending]) {
        [$html, $status, $calls] = render($multi, ['operation'=>$start, 'posting'=>$number] + $multiPost, $ids);
        $path = popup($html, 15);
        $confirm = $path->query('//form[@data-operation="' . $action . '"]');
        verify($status === 200 && !$calls && $confirm->length === 1 && !$path->query('//tbody//form')->length,
            'One parcel confirmation, without unrelated action buttons');
        $form = $confirm->item(0);
        verify(str_contains($form->textContent, $number)
            && $path->query('.//input[@name="confirm" and @required]', $form)->length === 1,
            'Confirmation must name and require approval for ' . $number);
        $submitted = [];
        foreach ($path->query('.//input', $form) as $input) {
            $submitted[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        verify(($submitted['posting'] ?? '') === $number, 'Confirmation lost selected parcel');
        [$html, $status, $calls] = render($multi, $submitted, $ids);
        $path = popup($html, 15, true, 4);
        verify($calls === [['read', 2, $number], ['/v1/posting/' . $action, 2, ['posting_number'=>$number]]]
            && $path->query('//tbody/tr[td[1]="' . $number . '" and contains(td[2],"Запрошена ' . $pending . '") and not(.//form)]')->length === 1,
            'Only the chosen parcel is submitted and marked pending for ' . $action);
    }
    foreach ([
        ['approve', 'BOX-B'], ['cancel', 'BOX-C'], ['cancel', 'BOX-D'], ['approve', 'BOX-F'],
        ['label', 'BOX-G'], ['label', 'BOX-A'], ['cancel', 'BOX-SINGLE'], ['approve', ''],
        ['approve', 'BOX-A', 'N'], ['cancel', 'BOX-B', 'N'],
    ] as $invalid) {
        [$html, $status, $calls] = render($multi,
            ['operation'=>$invalid[0], 'posting'=>$invalid[1], 'confirm'=>$invalid[2] ?? 'Y'] + $multiPost, $ids);
        verify(!$calls && popup($html, 15)->query('//*[@role="alert"]')->length === 1,
            'Invalid parcel action must be rejected before any remote call');
    }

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
    echo "OK admin popup: courier lookup, order scope, navigation, preview, create, cancellation, permissions, CSRF, revision, confirmation, single and multi-parcel actions\n";
}
