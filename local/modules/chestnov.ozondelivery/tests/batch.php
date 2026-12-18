<?php
declare(strict_types=1);

namespace {
    if (PHP_SAPI !== 'cli' || defined('B_PROLOG_INCLUDED')) {
        exit;
    }
    function check_bitrix_sessid(): bool { return !empty($GLOBALS['csrf']); }
    function bitrix_sessid_post(): string { return '<input name="sessid" value="demo">'; }
}

namespace Bitrix\Main {
    final class Application
    {
        private array $state = [];
        public static function getInstance(): self { static $app; return $app ??= new self(); }
        public function getSession(): self { return $this; }
        public function set(string $key, mixed $value): void { $this->state[$key] = $value; }
        public function get(string $key): mixed { return $this->state[$key] ?? null; }
        public function remove(string $key): void { unset($this->state[$key]); }
    }
}

namespace Chestnov\OzonDelivery {
    function check(bool $ok, string $test): void
    {
        if (!$ok) throw new \LogicException($test);
    }
    final class Request
    {
        public function __construct(private array $post, private bool $isPost = true) {}
        public function getPost(string $key): mixed { return $this->post[$key] ?? null; }
        public function isPost(): bool { return $this->isPost; }
    }
    final class Access
    {
        public static bool $write = true;
        public static bool $allowed = true;
        public static function canUse(): bool { return self::$allowed; }
        public static function canWrite(): bool { return self::$write; }
        public static function canView(int $order): bool { return $order !== 111; }
        public static function canEdit(int $order): bool { return self::$write && self::canView($order); }
    }
    final class Shipments
    {
        public static array $rows = [];
        public static function find(int $id): ?array { return self::$rows[$id] ?? null; }
    }
    final class Orders
    {
        public static array $calls = [];
        public static function posting(array $row): string { return $row['POSTINGS']; }
        public static function canRefresh(array $row): bool { return $row['STATE'] !== 'CANCELLED'; }
        public static function canCancel(array $row): bool { return $row['STATE'] === 'CREATED'; }
        public static function refresh(array $row): string
        {
            self::$calls[] = ['refresh', $row['SHIPMENT_ID']];
            if ($row['SHIPMENT_ID'] === 2) throw new \RuntimeException('Failed <test>');
            return 'FORMING';
        }
        public static function statusTitle(string $status): string { return 'Сборка'; }
        public static function approve(array $row): void { self::$calls[] = ['approve', $row['SHIPMENT_ID']]; }
    }
    final class Api
    {
        public static bool $bad = false;
        public static function label(int $id, string $posting): string
        {
            return self::$bad ? 'oops' : "%PDF-1.7\n" . $posting . "\0\xfe\n%%EOF";
        }
    }
    require __DIR__ . '/../lib/batch.php';
    $USER = new class {
        public int $id = 7;
        public function GetID(): int { return $this->id; }
    };
    $APPLICATION = new class {
        public function RestartBuffer(): void {}
    };
    $csrf = true;
    foreach ([1, 2, 3, 4, 5, 6, 11] as $id) {
        Shipments::$rows[$id] = [
            'SHIPMENT_ID' => $id, 'REVISION' => 3, 'ACCOUNT_ID' => 5,
            'ORDER_ID' => 100 + $id, 'MODE' => 'business', 'OZON_NUMBER' => 'number-' . $id,
            'STATE' => $id > 3 ? 'APPROVED' : 'CREATED', 'REMOTE_STATUS' => 'ready_for_shipping',
            'POSTINGS' => 'posting-' . $id,
        ];
    }
    $review = ['batch_action' => 'review', 'batch_selection' => [1 => '3', 2 => '3']];
    $refresh = ['batch_action' => 'refresh'] + $review;
    $labels = ['batch_action' => 'labels', 'batch_selection' => [4 => '3', 5 => '3']];
    if (($argv[1] ?? '') === '--zip') {
        Access::$write = false;
        Batch::handle(new Request($labels));
        exit(1);
    }
    $run = static fn(array $fields): array => Batch::handle(new Request($fields));
    check(isset(Batch::handle(new Request($review, false))['error']), 'GET cannot change data');
    $csrf = false;
    check(isset($run($refresh)['error']), 'CSRF');
    $csrf = true;
    Access::$allowed = false;
    check(isset($run($labels)['error']), 'module rights');
    Access::$allowed = true;
    Access::$write = false;
    check(isset($run($refresh)['error']) && isset($run($review)['error']), 'write rights');
    Access::$write = true;
    check(isset($run(['batch_action' => 'cancel'] + $review)['error']), 'unknown operation');
    foreach ([[], [1 => '3', 11 => '3'], [1 => '2'], [1 => '3b'], [1 => ['3']], array_fill(1, 6, '3')] as $bad) {
        check(isset($run(['batch_selection' => $bad] + $refresh)['error']), 'Invalid set or revision rejected');
    }
    check(!Orders::$calls, 'No partial writes on invalid selection');
    $result = $run($refresh);
    check($result['results'][1]['ok'] && !$result['results'][2]['ok'], 'Per-row results');
    $esc = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES);
    $url = static fn($params) => '/test';
    $page = 1;
    $orderId = 0;
    $list = [];
    $batch = $result;
    ob_start();
    require __DIR__ . '/../admin/batch.php';
    $output = ob_get_clean();
    check(str_contains($output, '&lt;test&gt;') && !str_contains($output, '<test>'), 'escaped output');
    Orders::$calls = [];
    $batch = $run($review);
    check(!Orders::$calls && count($batch['review']) === 2, 'preview is local');
    $approve = ['batch_action' => 'approve', 'batch_nonce' => $batch['nonce'], 'batch_confirm' => 'Y'];
    check(isset($run(['batch_nonce' => 'wrong'] + $approve)['error']), 'invalid nonce');
    check(isset($run(['batch_confirm' => 'N'] + $approve)['error']), 'explicit confirmation');
    $USER->id++;
    check(isset($run($approve)['error']), 'bound to the reviewing employee');
    $USER->id--;
    Shipments::$rows[1]['REVISION']++;
    check(isset($run($approve)['error']) && !Orders::$calls, 'changed revision');
    Shipments::$rows[1]['REVISION']--;
    $approve['batch_nonce'] = $run($review)['nonce'];
    Shipments::$rows[1]['POSTINGS'] = 'replacement';
    check(isset($run($approve)['error']) && !Orders::$calls, 'changed target');
    $approve['batch_nonce'] = $run($review)['nonce'];
    $approve['batch_selection'] = [3 => '3'];
    $run($approve);
    check(Orders::$calls === [['approve', 1], ['approve', 2]], 'only reviewed shipments');
    check(isset($run($approve)['error']) && count(Orders::$calls) === 2, 'cannot replay');
    Api::$bad = true;
    check(isset($run($labels)['error']), 'invalid PDF');
    check(isset($run(['batch_selection' => [1 => 3]] + $labels)['error']), 'unavailable label');
    $process = proc_open([PHP_BINARY, __FILE__, '--zip'], [1 => ['pipe', 'w']], $pipes);
    $zip = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    check(proc_close($process) === 0 && str_starts_with($zip, "PK\x03\x04"), 'ZIP response');
    $file = sys_get_temp_dir() . '/ch-ozon-test-' . bin2hex(random_bytes(8)) . '.zip';
    try {
        file_put_contents($file, $zip);
        $archive = new \PharData($file);
        check(count($archive) === 2, 'ZIP entry count');
        Api::$bad = false;
        foreach ([4, 5] as $id) {
            check($archive['ozon-' . $id . '.pdf']->getContent() === Api::label(5, 'posting-' . $id), 'PDF integrity');
        }
        unset($archive);
    } finally {
        if (is_file($file)) unlink($file);
    }
    echo "OK batch: rights, CSRF, limits, review, revision, one-time approval, results, PDF ZIP\n";
}
