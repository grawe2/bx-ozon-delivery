<?php
declare(strict_types=1);

namespace {
    if (PHP_SAPI !== 'cli' || defined('B_PROLOG_INCLUDED')) {
        exit;
    }
    define('B_PROLOG_INCLUDED', true);
    class CModule {}
    class CAgent {
        public static array $list = [];
        public static bool $fail = false;
        public static function RemoveModuleAgents($id) { unset(self::$list[$id]); }
        public static function AddAgent($name, $id, $periodic, $interval) {
            if (self::$fail) return false;
            self::$list[$id][] = $name;
            return 7;
        }
    }
    function check_bitrix_sessid(): bool { return true; }
    function verify(bool $ok, string $message): void {
        if (!$ok) throw new RuntimeException($message);
    }
}
namespace Bitrix\Main\Localization {
    class Loc {
        public static function loadMessages($path) {}
        public static function getMessage($key) { return $key; }
    }
}
namespace Bitrix\Main {
    class ModuleManager {
        public static array $modules = [];
        public static function isModuleInstalled($id) { return isset(self::$modules[$id]); }
        public static function registerModule($id) { self::$modules[$id] = true; }
        public static function unRegisterModule($id) { unset(self::$modules[$id]); }
    }
    class Loader {
        public static function includeModule($id) { return true; }
        public static function registerNamespace($name, $dir) {
            spl_autoload_register(static function ($class) use ($name, $dir) {
                if (str_starts_with($class, $name . '\\')) {
                    $file = $dir . '/' . strtolower(substr($class, strlen($name) + 1)) . '.php';
                    if (is_file($file)) require_once $file;
                }
            });
        }
    }
    class EventManager {
        public static array $events = [];
        public static function getInstance() { return new self(); }
        public function unRegisterEventHandler($own, $event, $id, $class, $method) { unset(self::$events[$event]); }
        public function registerEventHandler($own, $event, $id, $class, $method) {
            \verify(is_callable([$class, $method]), $class . '::' . $method);
            self::$events[$event] = $method;
        }
        public function registerEventHandlerCompatible(...$args) { $this->registerEventHandler(...$args); }
    }
    class Application {
        public static array $tables = [];
        public const INDEX_UNIQUE = 1;
        public static function getConnection() { return new self(); }
        public function isTableExists($name) { return isset(self::$tables[$name]); }
        public function dropTable($name) { unset(self::$tables[$name]); }
        public function isIndexExists($table, $columns) { return false; }
        public function createIndex($table, $name, $columns, $length = null, $type = null) {
            \verify($this->isTableExists($table), 'Index on missing table');
        }
    }
}
namespace Bitrix\Main\ORM\Data {
    class DataManager {
        public static function getEntity() { return new static(); }
        public function createDbTable() { \Bitrix\Main\Application::$tables[static::getTableName()] = true; }
    }
}
namespace Bitrix\Sale\Delivery\Services {
    class Table {
        public static int $count = 0;
        public static function getCount($filter) { return self::$count; }
    }
}
namespace {
    use Bitrix\Main\Application;
    use Bitrix\Main\EventManager;
    use Bitrix\Main\ModuleManager;
    use Bitrix\Sale\Delivery\Services\Table;

    $USER = new class { public function IsAdmin() { return true; } };
    $APPLICATION = new class {
        public string $error = '';
        public function ThrowException($error) { $this->error = $error; }
    };
    $tmp = sys_get_temp_dir() . '/chestnov_ozon_' . bin2hex(random_bytes(6));
    $_SERVER['DOCUMENT_ROOT'] = $tmp;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_REQUEST['step'] = 2;
    mkdir($tmp . '/bitrix/admin', 0700, true);
    mkdir($tmp . '/bitrix/tools', 0700, true);
    $files = ['admin/chestnov_ozon_accounts.php', 'admin/chestnov_ozon_orders.php', 'tools/chestnov_ozon_pickup.php'];
    require dirname(__DIR__) . '/install/index.php';
    $module = new chestnov_ozondelivery();
    try {
        $collision = $tmp . '/bitrix/' . $files[1];
        file_put_contents($collision, 'keep');
        verify(!$module->DoInstall() && file_get_contents($collision) === 'keep', 'Proxy conflict');
        unlink($collision);
        CAgent::$fail = true;
        verify(!$module->DoInstall() && !EventManager::$events && !ModuleManager::$modules, 'Rollback');
        CAgent::$fail = false;
        verify($module->DoInstall() && $module->DoInstall(), $APPLICATION->error);
        verify(count(EventManager::$events) === 5 && count(Application::$tables) === 4, 'Installation');
        foreach ($files as $file) {
            verify(file_exists($tmp . '/bitrix/' . $file), 'Missing public entry point');
        }
        verify(CAgent::$list[$module->MODULE_ID] === ['\\Chestnov\\OzonDelivery\\BusinessPoints::agent();',
            '\\Chestnov\\OzonDelivery\\StatusSync::agent();'], 'Agents');
        verify($module->MODULE_GROUP_RIGHTS === 'Y' && $module->GetModuleRightList()['reference_id'] === ['D','R','W'], 'Roles');
        Table::$count = 1;
        verify(!$module->DoUninstall() && ModuleManager::$modules && EventManager::$events, 'Service guard');
        Table::$count = 0;
        verify($module->DoUninstall() && count(Application::$tables) === 4, 'Preserve data');
        verify(!CAgent::$list && !EventManager::$events && !ModuleManager::$modules, 'Unregister');
        verify($module->DoInstall(), 'Reinstall');
        $_POST['drop_ozon_data'] = 'Y';
        verify($module->DoUninstall() && !Application::$tables, 'Confirmed data removal');
        foreach ($files as $file) {
            verify(!file_exists($tmp . '/bitrix/' . $file), 'Proxy cleanup');
        }
        echo "OK install: conflict, rollback, event callbacks, agent, preservation, reinstall, removal\n";
    } finally {
        foreach ($files as $file) {
            if (is_file($tmp . '/bitrix/' . $file)) unlink($tmp . '/bitrix/' . $file);
        }
        rmdir($tmp . '/bitrix/admin');
        rmdir($tmp . '/bitrix/tools');
        rmdir($tmp . '/bitrix');
        rmdir($tmp);
    }
}
