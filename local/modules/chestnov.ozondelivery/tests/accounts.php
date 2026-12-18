<?php
declare(strict_types=1);

// Run in a separate CLI process. No database or outbound HTTP connections.
namespace {
    if (PHP_SAPI !== 'cli' || defined('B_PROLOG_INCLUDED')) {
        exit;
    }
    final class CEventLog
    {
        public static array $events = [];
        public static function Add(array $fields): void { self::$events[] = $fields; }
    }
}

namespace Bitrix\Main\Config {
    final class Option
    {
        public static function get(string $module, string $key, string $default): string { return $default; }
    }
}

namespace Bitrix\Main {
    final class Application
    {
        private static ?self $instance = null;
        public array $session = [];
        public bool $locked = false;
        public static function getInstance(): self { return self::$instance ??= new self(); }
        public static function getConnection(): self { return self::getInstance(); }
        public function getSession(): self { return $this; }
        public function set($key, $value): void { $this->session[$key] = $value; }
        public function get($key): mixed { return $this->session[$key] ?? null; }
        public function remove($key): void { unset($this->session[$key]); }
        public function lock($name, $timeout): bool
        {
            if ($this->locked) return false;
            return $this->locked = true;
        }
        public function unlock($name): void { $this->locked = false; }
    }
}

namespace Bitrix\Main\Web {
    final class HttpClient
    {
        public static array $replies = [];
        public static array $requests = [];
        private array $headers = [];
        private int $status;
        private mixed $trace = null;
        public function __construct(private array $options) {}
        public function setHeader($name, $value): void { $this->headers[$name] = $value; }
        public function getStatus(): int { return $this->status; }
        public function getHeaders(): self { return $this; }
        public function get(string $name): mixed
        {
            return $name === 'x-o3-trace-id' ? $this->trace : 'NOT_FOR_CLIENT';
        }
        public function post($url, $body): string|false
        {
            if (!$this->options['socketTimeout'] || !$this->options['streamTimeout'] || $this->options['privateIp']
                || $this->options['disableSslVerification'] || $this->options['redirect'] || !self::$replies) {
                throw new \LogicException('Unsafe or unplanned request.');
            }
            self::$requests[] = [$url, json_decode($body, true), $this->headers];
            $reply = array_shift(self::$replies);
            [$this->status, $response] = $reply;
            $this->trace = $reply[2] ?? null;
            return is_array($response) ? json_encode($response) : $response;
        }
    }
}

namespace Chestnov\OzonDelivery {
    use Bitrix\Main\Application;
    use Bitrix\Main\Web\HttpClient;

    final class AccountTable
    {
        public static array $rows = [];
        private function __construct(private array $items = [], private int $id = 0) {}
        public function fetch(): array|false { return array_shift($this->items) ?? false; }
        public function getId(): int { return $this->id; }
        public function isSuccess(): bool { return true; }
        public static function getList(array $args): self
        {
            $fields = array_flip($args['select']);
            $rows = self::$rows;
            foreach ($args['filter'] ?? [] as $field => $value) {
                $rows = array_filter($rows, fn($row) => $row[substr($field, 1)] === $value);
            }
            return new self(array_map(fn($row) => array_intersect_key($row, $fields), $rows));
        }
        public static function getById(int $id): self { return new self([self::$rows[$id] ?? false]); }
        public static function add(array $values): self
        {
            $id = count(self::$rows) + 1;
            self::$rows[$id] = ['ID' => $id] + $values;
            return new self([], $id);
        }
        public static function update(int $id, array $values): self
        {
            self::$rows[$id] = $values + self::$rows[$id];
            return new self([], $id);
        }
    }
    final class BusinessPoints
    {
        public static int $reset = 0;
        public static function reset(int $id): void { self::$reset = $id; }
    }

    require __DIR__ . '/../lib/apidiagnostic.php';
    require __DIR__ . '/../lib/audit.php';
    require __DIR__ . '/../lib/api.php';
    require __DIR__ . '/../lib/accounts.php';
    function check(bool $ok, string $test): void
    {
        if (!$ok) throw new \LogicException($test);
    }
    function fails(callable $fn, string $expected, ?int $status = null): string
    {
        try {
            $fn();
        } catch (\RuntimeException $e) {
            check(get_class($e) === \RuntimeException::class, 'Unexpected exception type');
            check($status === null || $status === $e->getCode(), 'HTTP status changed');
            check(str_contains($e->getMessage(), $expected), 'Incorrect error: ' . $expected);
            check(!str_contains($e->getMessage(), 'NOT_FOR_CLIENT'), 'Response body leak');
            check(!Application::getConnection()->locked, 'Leaked lock');
            return $e->getMessage();
        }
        throw new \LogicException('Missing exception: ' . $expected);
    }
    function token(string $seller, int $ttl = 3600): string
    {
        $data = json_encode(['sub' => $seller, 'exp' => time() + $ttl, 'nonce' => bin2hex(random_bytes(5))]);
        return 'mock.' . rtrim(strtr(base64_encode($data), '+/', '-_'), '=') . '.test';
    }

    putenv('CHESTNOV_OZON_HOST=ozon.example.com');
    putenv('CHESTNOV_OZON_KEY=' . bin2hex(random_bytes(32)));
    $uuid = '11111111-2222-4333-a444-555555555555';
    $seller = Accounts::save(0, '111', 'First', $uuid, 'NOT_FOR_CLIENT', [12 => 123, 13 => 'XML_ID'], 'seller', 0);
    $business = Accounts::save(0, '222', 'Second', $uuid, 'NOT_FOR_CLIENT', [5 => 'ID'], 'business', 9);
    check(array_keys(Accounts::all()) === [1, 2], 'Cabinet list');
    check(Accounts::get($seller)['MAPPING'] === [12 => 123, 13 => 'XML_ID'], 'Offer mapping');
    check(!isset(Accounts::all()[1]['CREDENTIALS']), 'Secret metadata');
    check(!str_contains(json_encode(AccountTable::$rows), 'NOT_FOR_CLIENT'), 'Plaintext secret');
    fails(fn() => Accounts::save(0, '111', 'Duplicate', $uuid, 'x', [], 'seller', 0), 'уже существует');
    fails(fn() => Accounts::save(1, '111', 'Wrong', $uuid, '', [], 'business', 5), 'отдельный');
    fails(fn() => Accounts::save(0, '333', 'Wrong', $uuid, 'x', [], 'business', 0), 'метода');
    fails(fn() => Api::post(1, 'https://other.invalid/', []), 'Неизвестный');
    fails(fn() => Api::post(2, '/v2/order/create', []), 'Неизвестный');
    fails(fn() => Api::post(2, '/v1/order/create', []), 'UUID');
    fails(fn() => Accounts::accessToken(1), 'Авторизуйте');
    check(!HttpClient::$requests, 'Unnecessary request');
    parse_str(parse_url(Accounts::beginAuthorization(1, 11, true), PHP_URL_QUERY), $explicit);
    check($explicit['scope'] === 'seller-api.ozon-logistics seller-api.posting-fbo seller-api.posting-fbs', 'Explicit extended FBS authorization');
    $auth = Accounts::beginAuthorization(1, 11);
    parse_str(parse_url($auth, PHP_URL_QUERY), $params);
    $state = $params['state'];
    check(!str_contains($auth, 'NOT_FOR_CLIENT') && $params['access_type'] === 'offline', 'Authorization URL');
    check($params['redirect_uri'] === 'https://ozon.example.com' . Accounts::ADMIN_PATH, 'Canonical redirect');
    check($params['scope'] === 'seller-api.ozon-logistics seller-api.posting-fbo seller-api.posting-fbs-read-only', 'Delivery and tracking scopes');
    fails(fn() => Accounts::finishAuthorization(11, 'wrong', 'c'), 'устарел');
    fails(fn() => Accounts::finishAuthorization(12, $state, 'c'), 'устарел');
    HttpClient::$replies[] = [200, ['access_token' => token('222'), 'refresh_token' => 'r', 'expires_in' => 3600]];
    fails(fn() => Accounts::finishAuthorization(11, $state, 'c'), 'другой кабинет');
    fails(fn() => Accounts::finishAuthorization(11, $state, 'c'), 'устарел');
    parse_str(parse_url(Accounts::beginAuthorization(1, 11), PHP_URL_QUERY), $params);
    $access = token('111');
    HttpClient::$replies[] = [200, ['access_token' => $access, 'refresh_token' => 'r', 'expires_in' => 3600]];
    Accounts::finishAuthorization(11, $params['state'], 'new');
    check(Accounts::accessToken(1) === $access, 'Access token persistence');
    check(!str_contains(json_encode(AccountTable::$rows), $access), 'Encrypted access token');
    $new = token('111');
    HttpClient::$replies = [
        [401, 'NOT_FOR_CLIENT'], [200, ['access_token' => $new, 'refresh_token' => 'r2', 'expires_in' => 3600]],
        [200, ['ok' => true]],
    ];
    check(Api::post(1, '/v1/delivery/map', []) === ['ok' => true], 'Safe retry');
    check(Accounts::accessToken(1, $access) === $new, 'Reuse concurrent refresh');
    check(HttpClient::$requests[3][1]['refresh_token'] === 'r', 'Refresh grant');
    check(HttpClient::$requests[4][2]['Authorization'] === 'Bearer ' . $new, 'Bearer changed');
    HttpClient::$replies = [
        [200, ['access_token' => token('222'), 'expires_in' => time() + 3600]], [200, ['number' => 'abc']],
        [204, ''], [200, '%PDF-1.6...'], [401, 'NOT_FOR_CLIENT'], [307, 'NOT_FOR_CLIENT'], [200, 'NOT_FOR_CLIENT'],
    ];
    check(Api::post(2, '/v1/order/create', [], $uuid) === ['number' => 'abc'], 'Business create');
    check(HttpClient::$requests[5][1]['grant_type'] === 'client_credentials' && count(HttpClient::$requests[5][1]['scope']) === 4, 'Scope');
    check(HttpClient::$requests[6][0] === 'https://api-delivery.ozon.ru/v1/order/create'
        && HttpClient::$requests[6][2]['Idempotency-Key'] === $uuid, 'Business endpoint and idempotency');
    check(Api::post(2, '/v1/posting/cancel', []) === [], 'Cancel accepted');
    check(Api::label(2, 'x') === '%PDF-1.6...', 'Label');
    fails(fn() => Api::post(2, '/v1/order/create', [], $uuid), 'авторизацию');
    fails(fn() => Api::post(2, '/v1/posting/info', []), 'HTTP 307');
    fails(fn() => Api::label(2, 'x'), 'PDF');
    check(!HttpClient::$replies, 'Expected exactly the prepared requests');
    $audit = json_encode(\CEventLog::$events, JSON_UNESCAPED_SLASHES);
    check(str_contains($audit, '/v1/order/create') && str_contains($audit, 'HTTP_401')
        && !str_contains($audit, 'NOT_FOR_CLIENT') && !str_contains($audit, $access)
        && !str_contains($audit, $uuid) && !str_contains($audit, '/v1/delivery/map'), 'Only operation names and status in log');
    foreach ([86400, 604800, 31536000] as $ttl) {
        $minimum = time() + $ttl;
        HttpClient::$replies[] = [200, ['access_token' => token('222', $ttl), 'expires_in' => $ttl]];
        Accounts::accessToken(2, null, true);
        check(Accounts::get(2)['EXPIRES_AT'] >= $minimum, 'Long relative TTL');
    }
    $trace = '3bde27fa65d74ce0b7ad08ce3c229a15';
    HttpClient::$replies[] = [422, ['error'=>['code'=>'PostingIncorrectState','message'=>'NOT_FOR_CLIENT']], $trace];
    $message = fails(fn()=>Api::post(2, '/v1/posting/approve', ['posting_number'=>'NOT_FOR_CLIENT']), 'статус', 422);
    check(str_contains($message, 'POST /v1/posting/approve · HTTP 422') && str_contains($message, 'PostingIncorrectState')
        && str_contains($message, 'x-o3-trace-id '.$trace), 'method, allowed code and support trace');
    $entry = end(\CEventLog::$events)['DESCRIPTION'];
    check(str_contains($entry, $trace) && str_contains($entry, 'PostingIncorrectState')
        && str_contains($entry, 'HTTP_422'), 'safe audit details');
    foreach (['+70000000000', '1234567890123456', 'NOT_FOR_CLIENT', $trace."\r\nx-secret: NOT_FOR_CLIENT",
        str_repeat('a', 65), [$trace], 'not-a-uuid', $trace.', '.$trace] as $unsafe) {
        HttpClient::$replies[] = [400, ['code'=>'UNKNOWN_CODE', 'message'=>'OUT_OF_STOCK NOT_FOR_CLIENT',
            'details'=>['phone'=>'+70000000000'], 'error'=>['code'=>['NOT_FOR_CLIENT']]], $unsafe];
        $message = fails(fn()=>Api::post(1, '/v2/delivery/checkout', []), 'параметры запроса', 400);
        $entry = end(\CEventLog::$events)['DESCRIPTION'];
        foreach (['x-o3-trace-id', 'UNKNOWN_CODE', 'OUT_OF_STOCK', 'NOT_FOR_CLIENT', '+70000000000'] as $value) {
            check(!str_contains($message.$entry, $value), 'untrusted code, trace or message leaked');
        }
    }
    HttpClient::$replies[] = [200, ['error'=>'INVALID_WEIGHT', 'message'=>'NOT_FOR_CLIENT'], 'abcd0123456789ef'];
    fails(fn()=>Api::post(1, '/v2/delivery/checkout', []), 'вес товаров', 0);
    HttpClient::$replies[] = [400, ['error'=>'invalid_grant','error_description'=>'NOT_FOR_CLIENT'], $trace];
    $message = fails(fn()=>Accounts::accessToken(1, null, true), 'Авторизуйте кабинет', 400);
    check(str_contains($message, 'POST /oauth/token') && str_contains($message, 'invalid_grant'), 'OAuth diagnostics');
    HttpClient::$replies = [
        [401, ['error'=>'invalid_client'], $trace],
        [200, ['access_token'=>token('111'),'refresh_token'=>'mock','expires_in'=>3600]],
        [403, ['message'=>'NOT_FOR_CLIENT']],
    ];
    $message = fails(fn()=>Api::post(1, '/v3/posting/fbo/list', []), 'авторизацию', 403);
    check(!str_contains($message.end(\CEventLog::$events)['DESCRIPTION'], $trace), 'trace belongs to pre-refresh attempt');
    check(!HttpClient::$replies && !str_contains(json_encode(\CEventLog::$events), 'NOT_FOR_CLIENT'), 'unexpected replay or audit leak');
    Accounts::save(2, '222', 'Updated', $uuid, '', [], 'business', 15);
    check(BusinessPoints::$reset === 2, 'Reset business points when method changed');
    AccountTable::$rows[2]['CREDENTIALS'] = AccountTable::$rows[1]['CREDENTIALS'];
    fails(fn() => Accounts::accessToken(2), 'ключ шифрования');
    echo "OK accounts: OAuth state, encryption, grant isolation, mapping, refresh, request policy, PDF, safe diagnostics\n";
}
