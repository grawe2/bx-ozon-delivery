<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Type\DateTime;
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

    /** One local read for the visible admin page. No key material leaves this method. */
    public static function accessStates(array $ids): array
    {
        global $USER;
        if (!$USER || !$USER->IsAdmin()) {
            throw new RuntimeException('Проверить срок доступа может только администратор.');
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return [];
        }
        $rows = AccountTable::getList([
            'select'=>['ID','MODE','SELLER_ID','CLIENT_ID','EXPIRES_AT','CREDENTIALS'],
            'filter'=>['@ID'=>$ids],
        ]);
        $states = [];
        $now = time();
        while ($row = $rows->fetch()) {
            $id = (int)$row['ID'];
            try {
                $keys = self::decrypt($row);
                $access = !empty($keys['access']);
                $refresh = !empty($keys['refresh']);
                unset($keys);
            } catch (\Throwable) {
                $states[$id] = [
                    'status'=>'Проверьте ключ шифрования', 'expires'=>'', 'remaining'=>'',
                    'renewal'=>'Данные недоступны', 'canCheck'=>false, 'canRenew'=>false, 'readable'=>false,
                ];
                continue;
            }
            $business = $row['MODE'] === 'business';
            $until = $access ? (int)$row['EXPIRES_AT'] : 0;
            $seconds = $until - $now;
            $states[$id] = [
                'status'=>match (true) {
                    !$access => $business ? 'Получите токен' : 'Нужна авторизация',
                    $seconds <= 0 => 'Срок истёк',
                    $seconds <= 90 => 'Срок истекает',
                    default => 'Срок не истёк',
                },
                'expires'=>$until > 0 ? DateTime::createFromTimestamp($until)->toString() : '',
                'remaining'=>$seconds > 0 ? self::remaining($seconds) : '',
                'renewal'=>$business ? 'По ключам приложения, refresh не нужен'
                    : ($refresh ? 'Refresh-токен сохранён' : 'Нет refresh-токена'),
                'canCheck'=>$seconds > 0, 'canRenew'=>$business || $refresh, 'readable'=>true,
            ];
        }
        return $states;
    }

    private static function remaining(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds.' сек.';
        }
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        return ($days ? $days.' дн. ' : '') . ($days || $hours ? $hours.' ч. ' : '') . $minutes.' мин.';
    }

    /** List fields only. Catalog mappings do not need OAuth data. */
    public static function page(string $query, string $sort, string $direction, int $page, bool $sellers = false, string $mode = '', string $sellerId = ''): array
    {
        $sort = in_array($sort, ['ID', 'NAME', 'SELLER_ID', 'MODE', 'EXPIRES_AT'], true) ? $sort : 'NAME';
        $direction = $direction === 'DESC' ? 'DESC' : 'ASC';
        $filter = $sellers ? ['=MODE'=>'seller'] : [];
        if (!$sellers && in_array($mode, ['seller','business'], true)) $filter['=MODE'] = $mode;
        if ($sellerId !== '') $filter['=SELLER_ID'] = $sellerId;
        $query = mb_substr(trim($query), 0, 100);
        if ($query !== '') {
            $filter[] = ['LOGIC'=>'OR', '%NAME'=>$query, '%SELLER_ID'=>$query];
        }
        $limit = $sellers ? 10 : 20;
        $total = (int)AccountTable::getCount($filter);
        $pages = max(1, (int)ceil($total / $limit));
        $page = max(1, min($pages, $page));
        $rows = AccountTable::getList([
            'select'=>['ID','NAME','SELLER_ID','MODE','EXPIRES_AT','MAPPING'], 'filter'=>$filter,
            'order'=>[$sort=>$direction] + ['ID'=>'ASC'], 'offset'=>($page-1)*$limit, 'limit'=>$limit,
        ]);
        $accounts = [];
        while ($row = $rows->fetch()) {
            $accounts[(int)$row['ID']] = self::metadata($row);
        }
        return compact('accounts','page','pages','total','sort','direction','query');
    }

    public static function mappingVersion(array $account): string
    {
        return hash('sha256', json_encode([(int)$account['ID'], $account['SELLER_ID'], $account['MAPPING']], JSON_THROW_ON_ERROR));
    }

    /** Validate the entire visible matrix before saving anything, including PHP input truncation. */
    public static function saveMatrix(array $accounts, array $catalogs, mixed $values, mixed $versions, mixed $common): int
    {
        if (!$catalogs || !$accounts || !is_array($values) || !is_array($versions)
            || count($values) !== count($accounts) || count($versions) !== count($accounts)
            || !is_array($common) || array_keys($common) !== array_keys($catalogs)) {
            throw new RuntimeException('Получены не все настройки. Проверьте список продавцов.');
        }
        $changes = [];
        foreach ($accounts as $id => $account) {
            if ($account['MODE'] !== 'seller' || !is_array($values[$id] ?? null)
                || count($values[$id]) !== count($catalogs) || ($versions[$id] ?? null) !== self::mappingVersion($account)) {
                throw new RuntimeException('Настройки изменились или не все данные получены. Обновите список продавцов.');
            }
            foreach ($catalogs as $block => $catalog) {
                $field = $common[$block] === 'keep' ? ($values[$id][$block] ?? null) : $common[$block];
                if ($field === 'keep') {
                    continue;
                }
                if (!is_string($field) || ($field !== '' && !isset($catalog['choices'][$field]))) {
                    throw new RuntimeException('Выберите поле артикула из соответствующего каталога.');
                }
                $selected = $field === '' ? null : (ctype_digit($field) ? (int)$field : $field);
                if (($account['MAPPING'][$block] ?? null) !== $selected) {
                    $changes[$id]['version'] = $versions[$id];
                    $changes[$id]['fields'][$block] = $selected;
                }
            }
        }
        return self::applyMappings($changes);
    }

    private static function applyMappings(array $changes): int
    {
        $count = 0;
        try {
            foreach ($changes as $id => $change) {
                $count += self::patchMapping($id, $change['version'], $change['fields']);
            }
        } catch (\Throwable $e) {
            throw new RuntimeException('Изменено привязок до остановки — ' . $count
                . '. Проверьте актуальные настройки и повторите оставшиеся изменения.', 0, $e);
        }
        return $count;
    }

    /** Only the selected catalog fields can change. Serialize with account edits and token refresh. */
    private static function patchMapping(int $id, string $version, array $fields): int
    {
        return self::locked($id, static function () use ($id, $version, $fields) {
            $row = AccountTable::getList([
                'select'=>['ID','SELLER_ID','MAPPING'], 'filter'=>['=ID'=>$id, '=MODE'=>'seller'],
            ])->fetch();
            $mapping = $row ? json_decode((string)$row['MAPPING'], true) : null;
            if (!is_array($mapping) || !hash_equals(self::mappingVersion(['MAPPING'=>$mapping] + $row), $version)) {
                throw new RuntimeException('Настройки кабинета изменились или недоступны. Проверьте сопоставления заново.');
            }
            $count = 0;
            foreach ($fields as $block => $field) {
                if (!is_int($block) || $block < 1 || ($field !== null && !in_array($field, ['ID','CODE','XML_ID'], true)
                    && (!is_int($field) || $field < 1))) {
                    throw new RuntimeException('Недопустимый источник артикула.');
                }
                if (($mapping[$block] ?? null) === $field) {
                    continue;
                }
                if ($field === null) {
                    unset($mapping[$block]);
                } else {
                    $mapping[$block] = $field;
                }
                ++$count;
            }
            if ($count && !AccountTable::update($id, ['MAPPING'=>json_encode($mapping, JSON_THROW_ON_ERROR)])->isSuccess()) {
                throw new RuntimeException('Не удалось сохранить сопоставления кабинета.');
            }
            return $count;
        });
    }

    private static function metadata(array $row): array
    {
        $row['ID'] = (int)$row['ID'];
        $row['METHOD_ID'] = (int)($row['METHOD_ID'] ?? 0);
        $row['EXPIRES_AT'] = (int)($row['EXPIRES_AT'] ?? 0);
        $mapping = json_decode((string)$row['MAPPING'], true);
        $row['MAPPING'] = is_array($mapping) ? $mapping : [];
        return $row;
    }

    /** Seller ID is immutable. Replacing the private application invalidates the tokens. */
    public const BUSINESS_GRANT = [
        'grant_type'=>'client_credentials',
        'scope'=>['delivery-api.delivery', 'delivery-api.delivery-point', 'delivery-api.order', 'delivery-api.posting'],
    ];
    private const CLIENT_PATTERN = '/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD';

    /** Test credentials without persisting a grant or changing the active connection. */
    public static function testBusiness(int $id, string $seller, int $method, string $client, string $secret): array
    {
        global $USER;
        if (!$USER || !$USER->IsAdmin()) {
            throw new RuntimeException('Проверить подключение может только администратор.');
        }
        if ($id < 0 || !preg_match('/^[1-9][0-9]{0,19}$/D', $seller)) {
            throw new RuntimeException('Проверьте Seller ID.');
        }
        if ($method < 1) throw new RuntimeException('Укажите ID метода отгрузки.');
        if (!preg_match(self::CLIENT_PATTERN, $client)) {
            throw new RuntimeException('Проверьте Client ID. Ожидается UUID.');
        }
        if ($id) {
            $saved = self::get($id);
            if ($saved['MODE'] !== 'business' || $saved['SELLER_ID'] !== $seller) {
                throw new RuntimeException('Проверьте тип кабинета и Seller ID.');
            }
            if ($secret === '') {
                $row = self::record($id);
                if ($row['CLIENT_ID'] !== $client) {
                    throw new RuntimeException('Введите Client Secret для нового Client ID.');
                }
                $secret = $row['keys']['secret'] ?? '';
            }
        }
        if ($secret === '' || strlen($secret) > 4096) {
            throw new RuntimeException('Введите Client Secret.');
        }
        return Api::testBusiness($client, $secret, $seller, $method);
    }

    public static function save(int $id, string $seller, string $name, string $client, string $secret,
        array $mapping, string $mode, int $methodId, ?string $mappingVersion = null): int
    {
        if (!in_array($mode, ['seller', 'business'], true) || ($mode === 'business' && $methodId < 1)) {
            throw new RuntimeException('Выберите режим подключения и укажите ID метода отгрузки для доставки для бизнеса.');
        }
        if (!preg_match('/^[1-9][0-9]{0,19}$/D', $seller) || $id < 0
            || $name === '' || mb_strlen($name) > 150
            || !preg_match(self::CLIENT_PATTERN, $client)
            || strlen($secret) > 4096) {
            throw new RuntimeException('Проверьте название, Seller ID, Client ID и секрет приложения.');
        }
        $fields = [
            'MODE' => $mode, 'METHOD_ID' => $mode === 'business' ? (string)$methodId : '0',
            'NAME' => $name, 'SELLER_ID' => $seller, 'CLIENT_ID' => $client,
            'MAPPING' => json_encode($mapping, JSON_THROW_ON_ERROR),
        ];
        return self::locked($id, static function () use ($id, $seller, $client, $secret, $fields, $mappingVersion) {
            if ($id) {
                $row = self::get($id);
                if ($row['SELLER_ID'] !== $seller || $row['MODE'] !== $fields['MODE']) {
                    throw new RuntimeException('Для другого режима или Seller ID создайте отдельный кабинет.');
                }
                if ($mappingVersion !== null && !hash_equals(self::mappingVersion($row), $mappingVersion)) {
                    throw new RuntimeException('Сопоставления изменились. Обновите страницу перед сохранением.');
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

    public static function beginAuthorization(int $id, int $userId, bool $extendedFbs = false, array $list = []): string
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
            'list' => array_intersect_key($list, array_flip(['q','sort','direction','page'])),
        ]);
        return 'https://seller.ozon.ru/app/appstore/oauth/authorize?' . http_build_query([
            'response_type' => 'code', 'access_type' => 'offline', 'prompt' => 'select_company',
            'state' => $state, 'client_id' => $account['CLIENT_ID'], 'redirect_uri' => $callback,
            'scope' => 'seller-api.ozon-logistics seller-api.posting-fbo '
                . ($extendedFbs ? 'seller-api.posting-fbs' : 'seller-api.posting-fbs-read-only'),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function finishAuthorization(int $userId, string $state, string $code, ?array &$list = null): int
    {
        $session = Application::getInstance()->getSession();
        $flow = $session->get(self::STATE_KEY);
        if (!is_array($flow) || $userId < 1 || $flow['uid'] !== $userId || $flow['created'] < time() - 600
            || $state === '' || !hash_equals($flow['nonce'], $state) || self::callback() !== $flow['callback']) {
            throw new RuntimeException('Запрос авторизации устарел или не соответствует текущему сеансу.');
        }
        $session->remove(self::STATE_KEY);
        $list = $flow['list'] ?? [];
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

    public static function renewExpiring(): void
    {
        $lead = 600;
        $rows = AccountTable::getList(['select' => ['ID', 'EXPIRES_AT']]);
        while ($row = $rows->fetch()) {
            $expires = (int)$row['EXPIRES_AT'];
            if ($expires <= 0 || $expires > time() + $lead) {
                continue;
            }
            try {
                self::accessToken((int)$row['ID'], lead: $lead);
            } catch (\Throwable) {
                Audit::write('TOKEN_RENEWAL', (int)$row['ID'], 0, 'RENEW_FAILED');
            }
        }
    }

    /** @internal A rejected token can be replaced by another worker while we wait for the lock. */
    public static function accessToken(int $id, ?string $rejected = null, bool $force = false, bool $readOnly = false, int $lead = 90): string
    {
        if ($readOnly) {
            $row = self::record($id);
            if (empty($row['keys']['access']) || (int)$row['EXPIRES_AT'] <= time()) {
                throw new RuntimeException('Для проверки нужен действующий токен. Обновите доступ в кабинете.');
            }
            return $row['keys']['access'];
        }
        $usable = static fn(array $row): bool => !$force && $row['EXPIRES_AT'] > time() + $lead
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
                return self::exchange($row, self::BUSINESS_GRANT);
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

    public const KEY_PENDING = 'При первом сохранении кабинета модуль создаст ключ шифрования Ozon.';

    private static function keyFile(): string
    {
        $root = $_SERVER['DOCUMENT_ROOT'] ?? '';
        $root = $root !== '' ? @realpath($root) : false;
        if (!$root || dirname($root) === $root) {
            throw new RuntimeException('Не определён корень сайта. Задайте CHESTNOV_OZON_KEY для сайта и cron.');
        }
        return dirname($root).'/.chestnov-ozon-'.substr(hash('sha256', basename($root)), 0, 16).'.key';
    }

    private static function key(bool $create = false): string
    {
        if (!extension_loaded('openssl') || !function_exists('openssl_encrypt') || !function_exists('openssl_decrypt')
            || !function_exists('openssl_get_cipher_methods') || !in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
            throw new RuntimeException('В PHP требуется OpenSSL с поддержкой AES-256-GCM. Проверьте расширения PHP на хостинге.');
        }
        $secret = getenv('CHESTNOV_OZON_KEY') ?: (Configuration::getValue('crypto')['crypto_key'] ?? '');
        $file = !empty($_SERVER['DOCUMENT_ROOT']) ? self::keyFile() : null;
        if (!is_string($secret) || strlen($secret) < 32 || ($file && @is_file($file))) {
            $file ??= self::keyFile();
            if (@is_link($file)) throw new RuntimeException('Файл ключа Ozon не должен быть ссылкой.');
            if (!@is_file($file)) {
                if (AccountTable::getCount([]) > 0) {
                    throw new RuntimeException('В базе есть кабинеты Ozon. Восстановите прежний ключ шифрования из резервной копии.');
                }
                if (!$create) throw new RuntimeException(self::KEY_PENDING);
                $data = bin2hex(random_bytes(32));
                $mask = umask(0077);
                try {
                    $handle = @fopen($file, 'xb');
                } finally {
                    umask($mask);
                }
                if (!$handle) {
                    throw new RuntimeException('Нет доступа для создания ключа вне корня сайта. Задайте CHESTNOV_OZON_KEY длиной от 32 символов для PHP и cron.');
                }
                try {
                    if (!@chmod($file, 0600) || @fwrite($handle, $data) !== 64 || !@fflush($handle)) {
                        throw new RuntimeException('Не удалось записать закрытый файл ключа Ozon. Проверьте доступ и свободное место.');
                    }
                } finally {
                    fclose($handle);
                }
            }
            if (DIRECTORY_SEPARATOR === '/' && ((@fileperms($file) ?: 0777) & 0077)) {
                throw new RuntimeException('Для файла ключа Ozon установите права 0600.');
            }
            $secret = @file_get_contents($file, false, null, 0, 65);
            if (!is_string($secret) || !preg_match('/^[a-f0-9]{64}$/D', $secret)) {
                throw new RuntimeException('Файл ключа Ozon недоступен или повреждён. Проверьте права и резервную копию.');
            }
        }
        return hash_hkdf('sha256', $secret, 32, 'chestnov.ozondelivery/v1');
    }

    public static function prepareKey(): void
    {
        global $USER;
        if (!$USER || !$USER->IsAdmin()) throw new RuntimeException('Требуются права администратора.');
        self::key(true);
    }

    public static function keyProblem(): string
    {
        try {
            self::key();
            return '';
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
    }

    private static function encrypt(array $row, array $values): string
    {
        $key = self::key(true);
        $nonce = random_bytes(12);
        $data = openssl_encrypt(json_encode($values, JSON_THROW_ON_ERROR), 'aes-256-gcm', $key,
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
        $row['keys'] = self::decrypt($row);
        return $row;
    }

    private static function decrypt(array $row): array
    {
        $raw = base64_decode((string)($row['CREDENTIALS'] ?? ''), true);
        $json = false;
        if ($raw !== false && strlen($raw) > 28) {
            $key = self::key();
            $json = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
                substr($raw, 0, 12), substr($raw, 12, 16), $row['MODE'] . '/' . $row['SELLER_ID'] . '/' . $row['CLIENT_ID']);
        }
        if ($json === false) {
            throw new RuntimeException('Не удалось прочитать данные доступа Ozon. Проверьте ключ шифрования.');
        }
        return json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    }
}
