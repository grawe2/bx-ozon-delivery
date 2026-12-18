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

    private static function call(int $accountId, string $path, array $data, ?string $uuid): array|string
    {
        $error = null;
        try {
            return self::execute($accountId, $path, $data, $uuid);
        } catch (\Throwable $e) {
            $error = $e;
            throw $e;
        } finally {
            $write = in_array($path, self::WRITE_PATHS, true);
            if (in_array($path, self::PATHS['business'], true) || in_array($path, self::PATHS['seller'], true)) {
                Audit::request($path, $accountId, $write, $error);
            }
        }
    }

    private static function execute(int $accountId, string $path, array $data, ?string $uuid): array|string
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
            return self::request($url, $data, $token, $uuid);
        } catch (RuntimeException $error) {
            // Never replay an order creation or cancellation automatically.
            if ($error->getCode() !== 401 || in_array($path, self::WRITE_PATHS, true)) {
                throw $error;
            }
        }
        return self::request($url, $data, Accounts::accessToken($accountId, $token));
    }

    /** @internal Only invoked by Accounts while holding its per-account lock. */
    public static function grant(string $clientId, string $secret, array $grant, string $sellerId): array
    {
        try {
            $result = self::exchange($clientId, $secret, $grant, $sellerId);
            Audit::request('/oauth/token', 0, true, null);
            return $result;
        } catch (\Throwable $e) {
            Audit::request('/oauth/token', 0, true, $e);
            throw $e;
        }
    }

    private static function exchange(string $clientId, string $secret, array $grant, string $sellerId): array
    {
        $reply = self::request('https://xapi.ozon.ru/oauth/token', [
            'client_id' => $clientId,
            'client_secret' => $secret,
        ] + $grant);
        $access = $reply['access_token'] ?? null;
        $refresh = $reply['refresh_token'] ?? null;
        $expires = filter_var($reply['expires_in'] ?? null, FILTER_VALIDATE_INT);
        if (!is_string($access) || ($grant['grant_type'] !== 'client_credentials' && (!is_string($refresh) || $refresh === ''))
            || !preg_match('/^[A-Za-z0-9_-]+\.([A-Za-z0-9_-]+)\.[A-Za-z0-9_-]+$/D', $access, $parts)
            || $expires <= 0) {
            throw new RuntimeException('Ozon вернул неполные данные доступа. Повторите авторизацию.');
        }
        // Check consistency only on tokens received directly from the OAuth endpoint over TLS.
        // The user can select the wrong company in the Ozon consent screen.
        $payload = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $claims = $payload === false ? null : json_decode($payload, true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($claims)) {
            throw new RuntimeException('Ozon вернул некорректный токен доступа.');
        }
        $sub = (string)($claims['sub'] ?? '');
        if (($grant['grant_type'] !== 'client_credentials' || ctype_digit($sub)) && $sub !== $sellerId) {
            throw new RuntimeException('Выбран другой кабинет Ozon. Проверьте Seller ID и повторите авторизацию.');
        }
        // Seller API can express expiry as a UNIX timestamp instead of a TTL.
        $until = $expires <= 365 * 86400 ? time() + $expires : $expires;
        if (isset($claims['exp'])) {
            $until = min($until, (int)$claims['exp']);
        }
        if ($until <= time()) {
            throw new RuntimeException('Срок действия полученного токена уже истёк. Проверьте время сервера.');
        }
        return ['access' => $access, 'refresh' => $refresh, 'until' => $until];
    }

    private static function request(string $url, array $payload, ?string $bearer = null, ?string $uuid = null): array|string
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
            $status = (int)$http->getStatus();
        } catch (\Throwable) {
            throw new RuntimeException('Не удалось выполнить запрос к Ozon.');
        }
        // Never propagate request/response bodies, tokens, customer data or HttpClient diagnostics.
        if ($path === '/oauth/token' && is_string($body) && $status === 400) {
            $error = json_decode($body, true)['error'] ?? null;
            if ($error === 'invalid_refresh_token' || $error === 'invalid_grant') {
                throw new RuntimeException('Доступ отозван или истёк. Авторизуйте кабинет в Ozon заново.', $status);
            }
        }
        if ($status === 401 || $status === 403) {
            throw new RuntimeException('Ozon отклонил авторизацию. Проверьте права приложения и обновите доступ.', $status);
        }
        if ($body === false || $status < 200 || $status >= 300) {
            $reason = $status > 0 ? 'HTTP ' . $status : 'нет ответа сервера';
            $hint = match ($status) {
                400, 422 => 'Проверьте параметры запроса, данные получателя и отгрузки.',
                404 => 'Проверьте кабинет и номер объекта Ozon.',
                409 => 'Сверьте состояние заказа в кабинете Ozon перед повтором.',
                429 => 'Достигнут лимит запросов. Повторите проверку позднее.',
                default => 'Проверьте доступность сервиса Ozon.',
            };
            throw new RuntimeException('Ошибка запроса к Ozon (' . $reason . '). ' . $hint, $status);
        }
        if ($pdf) {
            if (!str_starts_with($body, '%PDF-')) {
                throw new RuntimeException('В ответе Ozon нет этикетки в формате PDF.');
            }
            return $body;
        }
        if (trim($body) === '' && in_array($path, ['/v1/posting/cancel', '/v1/posting/approve'], true)) {
            return [];
        }
        $decoded = json_decode($body, true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($decoded) || !empty($decoded['error'])) {
            throw new RuntimeException('Ozon вернул ошибку или некорректный ответ.');
        }
        return $decoded;
    }
}
