<?php
use Bitrix\Main\EventManager;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;
use Bitrix\Sale\Delivery\Services\Table as ServiceTable;
use Chestnov\OzonDelivery\Accounts;
use Chestnov\OzonDelivery\BusinessPoints;
use Chestnov\OzonDelivery\Checkout;
use Chestnov\OzonDelivery\Handler;
use Chestnov\OzonDelivery\Orders;
use Chestnov\OzonDelivery\Shipments;
use Chestnov\OzonDelivery\StatusSync;

defined('B_PROLOG_INCLUDED') && B_PROLOG_INCLUDED === true || die();
Loc::loadMessages(__FILE__);

class chestnov_ozondelivery extends CModule
{
    public $MODULE_ID = 'chestnov.ozondelivery';
    public $MODULE_VERSION;
    public $MODULE_VERSION_DATE;
    public $MODULE_NAME;
    public $MODULE_DESCRIPTION;
    public $MODULE_GROUP_RIGHTS = 'Y';
    public $PARTNER_NAME = 'Chestnov';
    public $PARTNER_URI = 'https://github.com/grawe2';
    private const EVENTS = [
        ['sale', 'onSaleDeliveryHandlersClassNamesBuildList', Checkout::class, 'handlers', false],
        ['sale', 'OnSaleComponentOrderJsData', Checkout::class, 'onJsData', true],
        ['sale', 'OnSaleOrderBeforeSaved', Checkout::class, 'beforeSave', false],
        ['sale', 'OnSaleOrderSaved', Checkout::class, 'afterSave', false],
        ['main', 'OnAdminContextMenuShow', Orders::class, 'onAdminContextMenuShow', true],
    ];
    private const PROXIES = [
        '/admin/chestnov_ozon_accounts.php',
        '/admin/chestnov_ozon_orders.php',
        '/tools/chestnov_ozon_pickup.php',
    ];

    public function __construct()
    {
        $arModuleVersion = [];
        include __DIR__ . '/version.php';
        $this->MODULE_VERSION = $arModuleVersion['VERSION'];
        $this->MODULE_VERSION_DATE = $arModuleVersion['VERSION_DATE'];
        $this->MODULE_NAME = Loc::getMessage('CHESTNOV_OZON_NAME') ?: 'Ozon Доставка';
        $this->MODULE_DESCRIPTION = Loc::getMessage('CHESTNOV_OZON_DESCRIPTION') ?: 'Доставка до ПВЗ Ozon';
    }

    public function GetModuleRightList()
    {
        return [
            'reference_id'=>['D','R','W'],
            'reference'=>['[D] Нет доступа', '[R] Просмотр и печать этикеток', '[W] Управление отправлениями'],
        ];
    }

    private function hooks($enable)
    {
        $manager = EventManager::getInstance();
        foreach (self::EVENTS as [$owner, $event, $class, $method, $compatible]) {
            $manager->unRegisterEventHandler($owner, $event, $this->MODULE_ID, $class, $method);
            if ($enable) {
                $register = $compatible ? 'registerEventHandlerCompatible' : 'registerEventHandler';
                $manager->$register($owner, $event, $this->MODULE_ID, $class, $method);
            }
        }
        CAgent::RemoveModuleAgents($this->MODULE_ID);
        if ($enable && !CAgent::AddAgent('\\' . BusinessPoints::class . '::agent();', $this->MODULE_ID, 'N', 60)) {
            throw new RuntimeException('Не удалось зарегистрировать обновление ПВЗ.');
        }
        if ($enable && !CAgent::AddAgent('\\' . StatusSync::class . '::agent();', $this->MODULE_ID, 'N', 300)) {
            throw new RuntimeException('Не удалось зарегистрировать проверку отправлений.');
        }
    }

    private function removeFiles($files)
    {
        foreach ($files as $relative) {
            $path = $_SERVER['DOCUMENT_ROOT'] . '/bitrix' . $relative;
            if (is_file($path) && hash_file('sha256', $path) === hash_file('sha256', __DIR__ . $relative)) {
                if (!unlink($path)) {
                    throw new RuntimeException('Не удалось удалить файл ' . $relative);
                }
            }
        }
    }

    public function DoInstall()
    {
        global $APPLICATION, $USER;
        if (!$USER->IsAdmin() || !check_bitrix_sessid()) {
            return false;
        }
        if (ModuleManager::isModuleInstalled($this->MODULE_ID)) {
            return true;
        }
        $created = [];
        $registered = false;
        try {
            if (PHP_VERSION_ID < 80200 || PHP_INT_SIZE < 8 || !extension_loaded('openssl') || !extension_loaded('mbstring')) {
                throw new RuntimeException('Нужны PHP 8.2 или выше, 64 бита, OpenSSL и mbstring.');
            }
            foreach (['sale','catalog','currency','iblock'] as $required) {
                if (!Loader::includeModule($required)) {
                    throw new RuntimeException('Установите и подключите модуль ' . $required . '.');
                }
            }
            require_once dirname(__DIR__) . '/include.php';
            foreach (self::PROXIES as $relative) {
                $file = $_SERVER['DOCUMENT_ROOT'] . '/bitrix' . $relative;
                if (is_file($file)) {
                    if (hash_file('sha256', $file) !== hash_file('sha256', __DIR__ . $relative)) {
                        throw new RuntimeException('Проверьте существующий файл /bitrix' . $relative);
                    }
                    continue;
                }
                if (!copy(__DIR__ . $relative, $file)) {
                    throw new RuntimeException('Нет доступа для установки /bitrix' . $relative);
                }
                $created[] = $relative;
            }
            Accounts::install();
            Shipments::install();
            BusinessPoints::install();
            ModuleManager::registerModule($this->MODULE_ID);
            $registered = true;
            $this->hooks(true);
            return true;
        } catch (Throwable $e) {
            if ($registered) {
                $this->hooks(false);
                ModuleManager::unRegisterModule($this->MODULE_ID);
            }
            // Pre-existing tables can contain a previous installation's data.
            $this->removeFiles($created);
            $APPLICATION->ThrowException('Установка Ozon Доставки прервана. ' . $e->getMessage());
            return false;
        }
    }

    public function DoUninstall()
    {
        global $APPLICATION, $USER;
        if (!$USER->IsAdmin() || !check_bitrix_sessid()) {
            return false;
        }
        try {
            if (!Loader::includeModule('sale') || !Loader::includeModule($this->MODULE_ID)) {
                throw new RuntimeException('Не удалось подключить модули для проверки служб доставки.');
            }
            if (ServiceTable::getCount(['@CLASS_NAME'=>[Handler::class, '\\' . Handler::class]])) {
                throw new RuntimeException('В разделе «Службы доставки» остались службы Ozon Доставка (Chestnov). Отвяжите их перед удалением модуля.');
            }
            if ((int)($_REQUEST['step'] ?? 0) !== 2 || $_SERVER['REQUEST_METHOD'] !== 'POST') {
                $APPLICATION->IncludeAdminFile(Loc::getMessage('CHESTNOV_OZON_REMOVE'), __DIR__ . '/uninstall.php');
                return false;
            }
            $this->hooks(false);
            $this->removeFiles(self::PROXIES);
            if (($_POST['drop_ozon_data'] ?? '') === 'Y') {
                BusinessPoints::uninstall();
                Shipments::uninstall();
                Accounts::uninstall();
            }
            ModuleManager::unRegisterModule($this->MODULE_ID);
            return true;
        } catch (Throwable $e) {
            $APPLICATION->ThrowException('Ошибка удаления Ozon Доставки. ' . $e->getMessage());
            return false;
        }
    }
}
