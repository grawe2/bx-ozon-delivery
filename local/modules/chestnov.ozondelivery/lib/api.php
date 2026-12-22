<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\Web\HttpClient;
use RuntimeException;

/** Keep Seller API and Business Delivery API paths and credentials separate. */
final class Api
{
    private const ORIGINS = ['seller' => 'https://api-seller.ozon.ru', 'business' => 'https://api-delivery.ozon.ru'];
    private const PATHS = [
        'seller' => [
            '/v1/delivery/check', '/v1/delivery/map', '/v1/delivery/point/info',
            '/v1/delivery/point/list', '/v2/delivery/checkout', '/v1/cancel-reason/list',
            '/v1/cancel-reason/list-by-order', '/v1/order/cancel/check', '/v1/order/cancel/status',
            '/v2/order/create', '/v1/order/cancel',
            '/v3/posting/fbo/list', '/v4/posting/fbs/list',
        ],
        'business' => [
            '/v1/delivery/check-client', '/v1/delivery-point/info', '/v1/delivery-point/list',
            '/v1/delivery-point/check-availability', '/v1/order/checkout', '/v1/order/create',
            '/v1/posting/cancel', '/v1/posting/approve', '/v1/posting/info', '/v1/posting/label',
        ],
    ];
    private const WRITE_PATHS = ['/v2/order/create', '/v1/order/cancel', '/v1/order/create', '/v1/posting/cancel', '/v1/posting/approve'];

    public static function post(int $accountId, string $path, array $data, ?string $uuid = null): array
    {
        if ($path === '/v1/posting/label') {
            throw new RuntimeException('Для загрузки этикетки используйте Api::label.');
        }
        return self::call($accountId, $path, $data, $uuid);
    }

    public static function label(int $id, string $postingNumber): string
    {
        return self::call($id, '/v1/posting/label', ['posting_number' => $postingNumber], null);
    }

    public static function testSeller(int $id): array
    {
        $state = Accounts::accessStates([$id])[$id] ?? null;
        if (!$state || Accounts::get($id)['MODE'] !== 'seller') {
            throw new RuntimeException('Выберите сохранённый кабинет Seller.');
        }
        if (!$state['readable']) {
            return ['ok'=>false, 'message'=>'Не удалось прочитать данные кабинета. Проверьте ключ шифрования Ozon.'];
        }
        if (!$state['canCheck']) {
            return ['ok'=>false, 'warning'=>true, 'message'=>$state['status'].'. '
                . ($state['canRenew'] ? 'Нажмите «Получить новый токен».' : 'Нажмите «Авторизовать в Ozon» и выберите компанию с указанным Seller ID.')
                . ' Затем повторите проверку. Запросы к Ozon не отправлялись.'];
        }
        $checks = self::checkConnection($id);
        return ['ok'=>!in_array(false, array_column($checks, 'ok'), true),
            'message'=>implode("\n", array_column($checks, 'message'))];
    }

    /** Admin-initiated read probes only. Never renew a grant, retry a request or look up a real order. */
    public static function checkConnection(int $id): array
    {
        global $USER;
        if (!$USER || !$USER->IsAdmin()) {
            throw new RuntimeException('Проверить подключение может только администратор.');
        }
        $mode = Accounts::get($id)['MODE'];
        $token = Accounts::accessToken($id, readOnly: true);
        $business = $mode === 'business';
        $paths = match ($mode) {
            'seller'=>['FBO'=>'/v3/posting/fbo/list', 'FBS'=>'/v4/posting/fbs/list'],
            'business'=>['Справочник ПВЗ'=>'/v1/delivery-point/list'],
            default=>throw new RuntimeException('Неизвестный тип кабинета Ozon.'),
        };
        $now = time();
        $data = $business ? ['pagination'=>['limit'=>1]] : [
            'filter'=>[
                'order_numbers'=>['00000000-0000'],
                'since'=>gmdate('Y-m-d\TH:i:s\Z', $now-60), 'to'=>gmdate('Y-m-d\TH:i:s\Z', $now-59),
            ],
            'cursor'=>'', 'limit'=>1, 'sort_dir'=>'ASC',
        ];
        $results = [];
        foreach ($paths as $name=>$path) {
            $diagnostic = new ApiDiagnostic();
            $status = 0;
            $error = null;
            try {
                $reply = self::request(self::ORIGINS[$mode].$path, $data, $diagnostic, $token, null, $status);
                $valid = $business
                    ? is_array($reply['delivery_points'] ?? null) && array_is_list($reply['delivery_points'])
                    : ($reply['postings'] ?? null) === [] && ($reply['has_next'] ?? null) === false;
                unset($reply);
                if (!$valid) {
                    throw new RuntimeException('Неожиданный формат ответа.');
                }
                $hint = 'Чтение доступно.';
            } catch (\Throwable $e) {
                $error = $e;
                $hint = match ($status) {
                    0=>'Нет ответа от Ozon. Проверьте соединение.',
                    401=>'Ozon отклонил токен. Обновите доступ и повторите проверку.',
                    403=>$business ? 'Проверьте право delivery-api.delivery-point в приложении.'
                        : 'Проверьте право чтения отправлений '.$name.' и повторите авторизацию Seller.',
                    400, 422=>'Ozon отклонил проверочный фильтр. Доступ не подтверждён.',
                    429=>'Достигнут лимит запросов. Повторите проверку позже.',
                    default=>'Доступ не подтверждён. Проверьте ответ сервиса через поддержку Ozon.',
                };
            }
            Audit::request($path, $id, false, $error, $diagnostic);
            $http = $status >= 100 && $status <= 599 ? ' · HTTP '.$status : '';
            $results[] = [
                'ok'=>$error === null,
                'message'=>$name.' · POST '.$path.$http.($error ? $diagnostic->details() : '').'. '.$hint,
            ];
        }
        return $results;
    }

    /** Issue a temporary grant and read one bounded page of the directory. */
    public static function testBusiness(string $client, string $secret, string $seller, int $method): array
    {
        global $USER;
        if (!$USER || !$USER->IsAdmin()) throw new RuntimeException('Требуются права администратора.');
        $token = self::grant($client, $secret, Accounts::BUSINESS_GRANT, $seller)['access'];
        $path = '/v1/delivery-point/list';
        $diagnostic = new ApiDiagnostic();
        try {
            $reply = self::request(self::ORIGINS['business'].$path, ['pagination'=>['limit'=>20]], $diagnostic, $token);
            $points = $reply['delivery_points'] ?? null;
            if (!is_array($points) || !array_is_list($points)) {
                throw new RuntimeException('Не удалось прочитать справочник ПВЗ Ozon.');
            }
            Audit::request($path, 0, false, null, $diagnostic);
        } catch (\Throwable $e) {
            Audit::request($path, 0, false, $e, $diagnostic);
            throw $e;
        }
        foreach ($points as $point) {
            if (in_array((string)$method, array_map('strval', (array)($point['shipment_method_ids'] ?? [])), true)) {
                return ['ok'=>true, 'message'=>'Подключение работает. Справочник ПВЗ доступен, метод отгрузки найден.'];
            }
        }
        return ['ok'=>true, 'warning'=>true, 'message'=>'Подключение работает. В первой выборке ПВЗ метод отгрузки не найден. Проверьте его ID в Ozon.'];
    }

    private static function call(int $accountId, string $path, array $data, ?string $uuid): array|string
    {
        $error = null;
        $diagnostic = new ApiDiagnostic();
        try {
            return self::execute($accountId, $path, $data, $uuid, $diagnostic);
        } catch (\Throwable $e) {
            $error = $e;
            throw $e;
        } finally {
            $write = in_array($path, self::WRITE_PATHS, true);
            if (in_array($path, self::PATHS['business'], true) || in_array($path, self::PATHS['seller'], true)) {
                Audit::request($path, $accountId, $write, $error, $diagnostic);
            }
        }
    }

    private static function execute(int $accountId, string $path, array $data, ?string $uuid,
        ApiDiagnostic $diagnostic): array|string
    {
        $mode = Accounts::get($accountId)['MODE'];
        if (!in_array($path, self::PATHS[$mode] ?? [], true)) {
            throw new RuntimeException('Неизвестный метод доставки Ozon.');
        }
        if ($path === '/v1/order/create') {
            if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $uuid ?? '')) {
                throw new RuntimeException('Для создания заказа требуется UUID запроса.');
            }
        } elseif ($uuid !== null) {
            throw new RuntimeException('Для этого метода ключ идемпотентности не применяется.');
        }
        $token = Accounts::accessToken($accountId);
        $url = self::ORIGINS[$mode] . $path;
        try {
            return self::request($url, $data, $diagnostic, $token, $uuid);
        } catch (RuntimeException $error) {
            // Never replay an order creation or cancellation automatically.
            if ($error->getCode() !== 401 || in_array($path, self::WRITE_PATHS, true)) {
                throw $error;
            }
        }
        $diagnostic->reset();
        return self::request($url, $data, $diagnostic, Accounts::accessToken($accountId, $token));
    }

    /** @internal Only invoked by Accounts while holding its per-account lock. */
    public static function grant(string $clientId, string $secret, array $grant, string $sellerId): array
    {
        $diagnostic = new ApiDiagnostic();
        try {
            $result = self::exchange($clientId, $secret, $grant, $sellerId, $diagnostic);
            Audit::request('/oauth/token', 0, true, null);
            return $result;
        } catch (\Throwable $e) {
            Audit::request('/oauth/token', 0, true, $e, $diagnostic);
            throw $e;
        }
    }

    private static function exchange(string $clientId, string $secret, array $grant, string $sellerId,
        ApiDiagnostic $diagnostic): array
    {
        $reply = self::request('https://xapi.ozon.ru/oauth/token', [
            'client_id' => $clientId,
            'client_secret' => $secret,
        ] + $grant, $diagnostic);
        $access = $reply['access_token'] ?? null;
        $refresh = $reply['refresh_token'] ?? ($grant['grant_type'] === 'refresh_token' ? $grant['refresh_token'] : null);
        $expires = filter_var($reply['expires_in'] ?? null, FILTER_VALIDATE_INT);
        if (!is_string($access) || ($grant['grant_type'] !== 'client_credentials' && (!is_string($refresh) || $refresh === ''))
            || !preg_match('/^[A-Za-z0-9_-]+\.([A-Za-z0-9_-]+)\.[A-Za-z0-9_-]+$/D', $access, $parts)
            || $expires <= 0) {
            throw $diagnostic->failure('/oauth/token', 'Ozon вернул неполные данные доступа. Повторите авторизацию.');
        }
        // Check consistency only on tokens received directly from the OAuth endpoint over TLS.
        // The user can select the wrong company in the Ozon consent screen.
        $payload = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $claims = $payload === false ? null : json_decode($payload, true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($claims)) {
            throw $diagnostic->failure('/oauth/token', 'Ozon вернул некорректный токен доступа.');
        }
        $sub = (string)($claims['sub'] ?? '');
        if (($grant['grant_type'] !== 'client_credentials' || ctype_digit($sub)) && $sub !== $sellerId) {
            throw $diagnostic->failure('/oauth/token', 'Выбран другой кабинет Ozon. Проверьте Seller ID и повторите авторизацию.');
        }
        // Seller API can express expiry as a UNIX timestamp instead of a TTL.
        $until = $expires <= 365 * 86400 ? time() + $expires : $expires;
        if (isset($claims['exp'])) {
            $until = min($until, (int)$claims['exp']);
        }
        if ($until <= time()) {
            throw $diagnostic->failure('/oauth/token', 'Срок действия полученного токена уже истёк. Проверьте время сервера.');
        }
        return ['access' => $access, 'refresh' => $refresh, 'until' => $until];
    }

    private static function request(string $url, array $payload, ApiDiagnostic $diagnostic,
        ?string $bearer = null, ?string $uuid = null, ?int &$responseStatus = null): array|string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $pdf = $path === '/v1/posting/label';
        try {
            $http = new HttpClient([
                'socketTimeout' => 4,
                'streamTimeout' => 12,
                'redirect' => false,
                'privateIp' => false,
                'disableSslVerification' => false,
                'debugLevel' => 0,
                'bodyLengthMax' => 16777216,
            ]);
            $http->setHeader('Content-Type', 'application/json');
            $http->setHeader('Accept', $pdf ? 'application/pdf' : 'application/json');
            if ($uuid !== null) {
                $http->setHeader('Idempotency-Key', $uuid);
            }
            if ($bearer !== null) {
                $http->setHeader('Authorization', 'Bearer ' . $bearer);
            }
            $body = $http->post($url, json_encode((object)$payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            $responseStatus = $status = (int)$http->getStatus();
            $diagnostic->capture($http);
        } catch (\Throwable) {
            throw $diagnostic->failure($path, 'Не удалось выполнить запрос к Ozon.');
        }
        // Never propagate request/response bodies, tokens, customer data or HttpClient diagnostics.
        if ($body === false || $status < 200 || $status >= 300) {
            $reply = is_string($body) && strlen($body) <= 65536 ? json_decode($body, true, 16) : null;
            $hint = match ($status) {
                0 => 'Нет ответа сервера Ozon. Проверьте доступность сервиса.',
                400, 422 => 'Проверьте параметры запроса, данные получателя и отгрузки.',
                401, 403 => 'Ozon отклонил авторизацию. Проверьте права приложения и обновите доступ.',
                404 => 'Проверьте кабинет и номер объекта Ozon.',
                409 => 'Сверьте состояние заказа в кабинете Ozon перед повтором.',
                429 => 'Достигнут лимит запросов. Повторите проверку позднее.',
                default => 'Проверьте доступность сервиса Ozon.',
            };
            throw $diagnostic->failure($path, $hint, $status, is_array($reply) ? $reply : []);
        }
        if ($pdf) {
            if (!str_starts_with($body, '%PDF-')) {
                throw $diagnostic->failure($path, 'В ответе Ozon нет этикетки в формате PDF.');
            }
            return $body;
        }
        if (trim($body) === '' && in_array($path, ['/v1/posting/cancel', '/v1/posting/approve'], true)) {
            return [];
        }
        $decoded = json_decode($body, true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($decoded) || !empty($decoded['error'])) {
            throw $diagnostic->failure($path, 'Ozon вернул ошибку или некорректный ответ.', 0,
                is_array($decoded) ? $decoded : []);
        }
        return $decoded;
    }
}
