<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Config\Option;
use Bitrix\Sale\Delivery\Services\Table as DeliveryTable;
use RuntimeException;

final class Accounts
{
    public const ADMIN_PATH = '/bitrix/admin/chestnov_ozon_accounts.php?lang=ru';
    private const STATE_KEY = 'chestnov.ozondelivery.oauth';
    private const PUBLIC_FIELDS = ['ID', 'NAME', 'SELLER_ID', 'CLIENT_ID', 'MAPPING', 'EXPIRES_AT', 'MODE', 'METHOD_ID'];

    public static function install(): void
    {
        $db = Application::getConnection();
        $table = AccountTable::getTableName();
        if (!$db->isTableExists($table)) {
            AccountTable::getEntity()->createDbTable();
        }
        $columns = ['SELLER_ID', 'MODE'];
        if (!$db->isIndexExists($table, $columns)) {
            $db->createIndex($table, 'ux_chestnov_ozon_seller', $columns, null, $db::INDEX_UNIQUE);
        }
    }

    public static function uninstall(): void
    {
        $db = Application::getConnection();
        if ($db->isTableExists(AccountTable::getTableName())) {
            $db->dropTable(AccountTable::getTableName());
        }
    }

    public static function all(): array
    {
        $rows = AccountTable::getList(['select' => self::PUBLIC_FIELDS, 'order' => ['ID' => 'ASC']]);
        $result = [];
        while ($row = $rows->fetch()) {
            $result[(int)$row['ID']] = self::metadata($row);
        }
        return $result;
    }

    public static function get(int $id): array
    {
        $row = AccountTable::getList(['select' => self::PUBLIC_FIELDS, 'filter' => ['=ID' => $id]])->fetch();
        if (!$row) {
            throw new RuntimeException('Кабинет Ozon не найден.');
        }
        return self::metadata($row);
    }

    private static function metadata(array $row): array
    {
        $row['ID'] = (int)$row['ID'];
        $row['METHOD_ID'] = (int)$row['METHOD_ID'];
        $row['EXPIRES_AT'] = (int)$row['EXPIRES_AT'];
        $row['MAPPING'] = json_decode((string)$row['MAPPING'], true) ?: [];
        return $row;
    }

    /** Seller ID is immutable. Replacing the private application invalidates the tokens. */
    public static function save(int $id, string $seller, string $name, string $client, string $secret,
        array $mapping, string $mode, int $methodId): int
    {
        if (!in_array($mode, ['seller', 'business'], true) || ($mode === 'business' && $methodId < 1)) {
            throw new RuntimeException('Выберите режим подключения и укажите ID метода отгрузки для доставки для бизнеса.');
        }
        if (!preg_match('/^[1-9][0-9]{0,19}$/D', $seller) || $id < 0
            || $name === '' || mb_strlen($name) > 150
            || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $client)
            || strlen($secret) > 4096) {
            throw new RuntimeException('Проверьте название, Seller ID, Client ID и секрет приложения.');
        }
        $fields = [
            'MODE' => $mode, 'METHOD_ID' => $mode === 'business' ? (string)$methodId : '0',
            'NAME' => $name, 'SELLER_ID' => $seller, 'CLIENT_ID' => $client,
            'MAPPING' => json_encode($mapping, JSON_THROW_ON_ERROR),
        ];
        return self::locked($id, static function () use ($id, $seller, $client, $secret, $fields) {
            if ($id) {
                $row = self::get($id);
                if ($row['SELLER_ID'] !== $seller || $row['MODE'] !== $fields['MODE']) {
                    throw new RuntimeException('Для другого режима или Seller ID создайте отдельный кабинет.');
                }
            } elseif (AccountTable::getList(['select' => ['ID'], 'filter' => ['=SELLER_ID' => $seller, '=MODE' => $fields['MODE']]])->fetch()) {
                throw new RuntimeException('Кабинет с таким Seller ID уже существует.');
            }
            if ($secret !== '') {
                $fields['CREDENTIALS'] = self::encrypt($fields, ['secret' => $secret]);
                $fields['EXPIRES_AT'] = 0;
            } elseif (!$id || $row['CLIENT_ID'] !== $client) {
                throw new RuntimeException('Введите Client Secret для этого приложения.');
            }
            $result = $id ? AccountTable::update($id, $fields) : AccountTable::add($fields);
            if (!$result->isSuccess()) {
                throw new RuntimeException('Не удалось сохранить кабинет Ozon.');
            }
            if ($id && $row['MODE'] === 'business' && $row['METHOD_ID'] !== (int)$fields['METHOD_ID']) {
                BusinessPoints::reset($id);
            }
            return $id ?: (int)$result->getId();
        });
    }

    public static function delete(int $id): void
    {
        self::locked($id, static function () use ($id) {
            $row = self::get($id);
            if (Shipments::hasAccount($id)) {
                throw new RuntimeException('Удаление невозможно. В этом кабинете есть отгрузки.');
            }
            $services = DeliveryTable::getList([
                'select' => ['CONFIG'], 'filter' => ['@CLASS_NAME' => [Handler::class, '\\' . Handler::class]],
            ]);
            while ($service = $services->fetch()) {
                if ((int)($service['CONFIG']['MAIN']['ACCOUNT_ID'] ?? 0) === $id) {
                    throw new RuntimeException('Сначала отвяжите кабинет в настройках службы доставки.');
                }
            }
            if ($row['MODE'] === 'business') {
                BusinessPoints::reset($id);
            }
            if (!AccountTable::delete($id)->isSuccess()) {
                throw new RuntimeException('Не удалось удалить кабинет Ozon.');
            }
        });
    }

    public static function callback(): string
    {
        $host = getenv('CHESTNOV_OZON_HOST') ?: Option::get('main', 'server_name', '');
        if (!$host || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new RuntimeException('Укажите домен сайта без протокола в настройках главного модуля или CHESTNOV_OZON_HOST.');
        }
        return 'https://' . $host . self::ADMIN_PATH;
    }

    public static function beginAuthorization(int $id, int $userId): string
    {
        $account = self::get($id);
        if ($account['MODE'] !== 'seller') {
            throw new RuntimeException('В этом режиме используется авторизация по ключам приложения.');
        }
        $callback = self::callback();
        $state = bin2hex(random_bytes(32));
        Application::getInstance()->getSession()->set(self::STATE_KEY, [
            'nonce' => $state, 'created' => time(), 'uid' => $userId,
            'id' => $id, 'client' => $account['CLIENT_ID'], 'callback' => $callback,
        ]);
        return 'https://seller.ozon.ru/app/appstore/oauth/authorize?' . http_build_query([
            'response_type' => 'code', 'access_type' => 'offline', 'prompt' => 'select_company',
            'state' => $state, 'client_id' => $account['CLIENT_ID'], 'redirect_uri' => $callback,
            'scope' => 'seller-api.ozon-logistics',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function finishAuthorization(int $userId, string $state, string $code): int
    {
        $session = Application::getInstance()->getSession();
        $flow = $session->get(self::STATE_KEY);
        if (!is_array($flow) || $userId < 1 || $flow['uid'] !== $userId || $flow['created'] < time() - 600
            || $state === '' || !hash_equals($flow['nonce'], $state) || self::callback() !== $flow['callback']) {
            throw new RuntimeException('Запрос авторизации устарел или не соответствует текущему сеансу.');
        }
        $session->remove(self::STATE_KEY);
        if ($code === '' || strlen($code) > 4096) {
            throw new RuntimeException('Ozon не передал код. Проверьте согласие на доступ.');
        }
        self::locked($flow['id'], static function () use ($flow, $code) {
            $row = self::record($flow['id']);
            if ($row['CLIENT_ID'] !== $flow['client']) {
                throw new RuntimeException('Приложение изменилось. Повторите авторизацию.');
            }
            self::exchange($row, [
                'grant_type' => 'authorization_code', 'redirect_uri' => $flow['callback'], 'code' => $code,
            ]);
        });
        return $flow['id'];
    }

    /** @internal A rejected token can be replaced by another worker while we wait for the lock. */
    public static function accessToken(int $id, ?string $rejected = null, bool $force = false): string
    {
        $usable = static fn(array $row): bool => !$force && $row['EXPIRES_AT'] > time() + 90
            && isset($row['keys']['access']) && $row['keys']['access'] !== $rejected;
        if (!$force && $usable($row = self::record($id))) {
            return $row['keys']['access'];
        }
        return self::locked($id, static function () use ($id, $usable) {
            $row = self::record($id);
            if ($usable($row)) {
                return $row['keys']['access'];
            }
            if ($row['MODE'] === 'business') {
                return self::exchange($row, [
                    'grant_type' => 'client_credentials',
                    'scope' => ['delivery-api.delivery', 'delivery-api.delivery-point', 'delivery-api.order', 'delivery-api.posting'],
                ]);
            }
            if (empty($row['keys']['refresh'])) {
                throw new RuntimeException('Авторизуйте кабинет в Ozon.');
            }
            return self::exchange($row, ['grant_type' => 'refresh_token', 'refresh_token' => $row['keys']['refresh']]);
        });
    }

    private static function exchange(array $row, array $grant): string
    {
        $tokens = Api::grant($row['CLIENT_ID'], $row['keys']['secret'], $grant, $row['SELLER_ID']);
        $tokens['secret'] = $row['keys']['secret'];
        $result = AccountTable::update($row['ID'], [
            'CREDENTIALS' => self::encrypt($row, $tokens), 'EXPIRES_AT' => $tokens['until'],
        ]);
        if (!$result->isSuccess()) {
            throw new RuntimeException('Не удалось сохранить полученный токен.');
        }
        return $tokens['access'];
    }

    private static function locked(int $id, callable $operation): mixed
    {
        $db = Application::getConnection();
        $key = 'chestnov.ozondelivery.account.' . $id;
        if (!$db->lock($key, 5)) {
            throw new RuntimeException('Кабинет Ozon занят. Повторите запрос немного позже.');
        }
        try {
            return $operation();
        } finally {
            $db->unlock($key);
        }
    }

    private static function key(): string
    {
        $secret = getenv('CHESTNOV_OZON_KEY') ?: (Configuration::getValue('crypto')['crypto_key'] ?? '');
        if (!is_string($secret) || strlen($secret) < 32 || !extension_loaded('openssl')) {
            throw new RuntimeException('Требуются OpenSSL и постоянный ключ CHESTNOV_OZON_KEY или crypto.crypto_key длиной от 32 символов.');
        }
        return hash_hkdf('sha256', $secret, 32, 'chestnov.ozondelivery/v1');
    }

    private static function encrypt(array $row, array $values): string
    {
        $nonce = random_bytes(12);
        $data = openssl_encrypt(json_encode($values, JSON_THROW_ON_ERROR), 'aes-256-gcm', self::key(),
            OPENSSL_RAW_DATA, $nonce, $tag, $row['MODE'] . '/' . $row['SELLER_ID'] . '/' . $row['CLIENT_ID']);
        if ($data === false) {
            throw new RuntimeException('Не удалось зашифровать ключи Ozon.');
        }
        return base64_encode($nonce . $tag . $data);
    }

    private static function record(int $id): array
    {
        $row = AccountTable::getById($id)->fetch();
        if (!$row) {
            throw new RuntimeException('Кабинет Ozon не найден.');
        }
        $raw = base64_decode($row['CREDENTIALS'], true);
        $json = false;
        if ($raw !== false && strlen($raw) > 28) {
            $json = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA,
                substr($raw, 0, 12), substr($raw, 12, 16), $row['MODE'] . '/' . $row['SELLER_ID'] . '/' . $row['CLIENT_ID']);
        }
        if ($json === false) {
            throw new RuntimeException('Не удалось прочитать данные доступа Ozon. Проверьте ключ шифрования.');
        }
        $row['keys'] = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        return $row;
    }
}
