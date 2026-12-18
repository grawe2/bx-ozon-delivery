<?php
declare(strict_types=1);

use Bitrix\Catalog\CatalogIblockTable;
use Bitrix\Iblock\IblockTable;
use Bitrix\Iblock\PropertyTable;
use Bitrix\Main\Application;
use Bitrix\Main\Context;
use Bitrix\Main\Loader;
use Chestnov\OzonDelivery\Accounts;
use Chestnov\OzonDelivery\BusinessPoints;
use Chestnov\OzonDelivery\StatusSync;
use Chestnov\OzonDelivery\Audit;
use Bitrix\Main\Config\Option;

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
global $USER, $APPLICATION;
if (!$USER->IsAdmin()) {
    $APPLICATION->AuthForm('Управлять кабинетами Ozon может только администратор.');
    die();
}
foreach (['chestnov.ozondelivery', 'sale', 'iblock', 'catalog'] as $required) {
    if (!Loader::includeModule($required)) {
        die('Не удалось подключить модуль ' . htmlspecialcharsbx($required));
    }
}
header('Referrer-Policy: no-referrer');
header('Cache-Control: private, no-store');
$request = Context::getCurrent()->getRequest();
$session = Application::getInstance()->getSession();
$flashKey = 'chestnov.ozondelivery.notice';
$base = Accounts::ADMIN_PATH;
$userId = (int)$USER->GetID();
$h = static fn($value): string => htmlspecialcharsbx((string)$value);
$scalar = static fn($value): string => is_string($value) ? trim($value) : '';
$id = max(0, (int)$scalar($request->getQuery('edit')));
$callback = $request->getQuery('state') !== null || $request->getQuery('code') !== null || $request->getQuery('error') !== null;
$agent = '\\' . StatusSync::class . '::agent();';
$installed = (bool)CAgent::GetList([], ['MODULE_ID'=>Audit::MODULE, 'NAME'=>$agent])->Fetch();

// Only offer fields that belong to this particular catalog or SKU infoblock.
$catalogs = [];
$ids = array_column(CatalogIblockTable::getList(['select' => ['IBLOCK_ID']])->fetchAll(), 'IBLOCK_ID');
if ($ids) {
    $rows = IblockTable::getList([
        'select' => ['ID', 'NAME'], 'filter' => ['@ID' => $ids], 'order' => ['NAME' => 'ASC'],
    ]);
    while ($row = $rows->fetch()) {
        $catalogs[(int)$row['ID']] = [
            'name' => $row['NAME'],
            'choices' => ['ID' => 'ID элемента', 'XML_ID' => 'Внешний код (XML_ID)', 'CODE' => 'Символьный код (CODE)'],
        ];
    }
    $props = PropertyTable::getList([
        'select' => ['IBLOCK_ID', 'ID', 'NAME', 'CODE'],
        'filter' => ['@IBLOCK_ID' => $ids, '=ACTIVE' => 'Y', '=MULTIPLE' => 'N', '@PROPERTY_TYPE' => ['S', 'N']],
        'order' => ['SORT' => 'ASC', 'NAME' => 'ASC'],
    ]);
    while ($prop = $props->fetch()) {
        if (isset($catalogs[$prop['IBLOCK_ID']])) {
            $catalogs[$prop['IBLOCK_ID']]['choices'][(int)$prop['ID']] = $prop['NAME'] . ' [' . $prop['CODE'] . ', #' . $prop['ID'] . ']';
        }
    }
}

if ($request->isPost() || $callback) {
    $message = '';
    $error = false;
    try {
        if (!CMain::IsHTTPS()) {
            throw new RuntimeException('Для управления кабинетом откройте админку по HTTPS.');
        }
        if ($request->isPost()) {
            if (!check_bitrix_sessid()) {
                throw new RuntimeException('Сеанс истёк. Обновите страницу.');
            }
            $id = (int)$scalar($request->getPost('account_id'));
            $action = $scalar($request->getPost('operation'));
            switch ($action) {
                case 'maintenance':
                    if (!$installed && !CAgent::AddAgent($agent, Audit::MODULE, 'N', 300)) {
                        throw new RuntimeException('Не удалось подключить проверку статусов. Проверьте агентов Битрикса.');
                    }
                    Option::set(Audit::MODULE, 'log_reads', $request->getPost('log_reads') === 'Y' ? 'Y' : 'N');
                    $message = 'Настройки журнала сохранены. Агент проверки статусов зарегистрирован.';
                    break;
                case 'save':
                    $business = $scalar($request->getPost('mode')) === 'business';
                    $values = $business ? [] : $request->getPost('mapping');
                    if (!is_array($values ?? []) || (!$business && count($values ?? []) !== count($catalogs))) {
                        throw new RuntimeException('Получены не все настройки каталогов. Обновите страницу.');
                    }
                    $mapping = [];
                    foreach ($values ?? [] as $iblock => $source) {
                        if (!isset($catalogs[$iblock]) || !is_string($source)
                            || ($source !== '' && !isset($catalogs[$iblock]['choices'][$source]))) {
                            throw new RuntimeException('Выберите доступное поле артикула для каждого каталога.');
                        }
                        if ($source !== '') {
                            $mapping[$iblock] = ctype_digit($source) ? (int)$source : $source;
                        }
                    }
                    $id = Accounts::save(
                        $id, $scalar($request->getPost('seller_id')), $scalar($request->getPost('name')),
                        $scalar($request->getPost('client_id')), $scalar($request->getPost('client_secret')),
                        $mapping, $scalar($request->getPost('mode')),
                        (int)filter_var($request->getPost('method_id'), FILTER_VALIDATE_INT)
                    );
                    $message = 'Кабинет сохранён.';
                    break;
                case 'authorize':
                    header('Location: ' . Accounts::beginAuthorization($id, $userId), true, 303);
                    exit;
                case 'refresh':
                    Accounts::accessToken($id, null, true);
                    $message = 'Ozon предоставил новый токен доступа.';
                    break;
                case 'sync':
                    if (Accounts::get($id)['MODE'] !== 'business') {
                        throw new RuntimeException('Загрузка ПВЗ доступна только в режиме доставки для бизнеса.');
                    }
                    $message = BusinessPoints::sync($id);
                    $error = BusinessPoints::hasError($id);
                    break;
                case 'delete':
                    if ($request->getPost('confirm') !== 'Y') {
                        throw new RuntimeException('Подтвердите удаление кабинета.');
                    }
                    Accounts::delete($id);
                    $id = 0;
                    $message = 'Кабинет удалён с сайта. Отозвать доступ приложения можно в Ozon.';
                    break;
                default:
                    throw new RuntimeException('Неизвестная операция.');
            }
        } elseif ($request->getRequestMethod() === 'GET') {
            $id = Accounts::finishAuthorization($userId, $scalar($request->getQuery('state')), $scalar($request->getQuery('code')));
            $message = 'Кабинет подключён к Ozon.';
        }
    } catch (Throwable $e) {
        $error = true;
        $message = get_class($e) === RuntimeException::class ? $e->getMessage() : 'Не удалось обработать запрос. Проверьте конфигурацию модуля.';
    }
    $session->set($flashKey, [$message, $error]);
    header('Location: ' . $base . ($id > 0 ? '&edit=' . $id : ''), true, 303);
    exit;
}

$notice = $session->get($flashKey);
$session->remove($flashKey);
$accounts = Accounts::all();
$record = $accounts[$id] ?? [];
$id = (int)($record['ID'] ?? 0);
$mode = $record['MODE'] ?? ($request->getQuery('mode') === 'business' ? 'business' : 'seller');
$modes = ['seller' => 'Ozon Seller (FBO/FBS)', 'business' => 'Ozon Доставка для бизнеса'];
$APPLICATION->SetTitle('Кабинеты Ozon');
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';
if (is_array($notice)) {
    CAdminMessage::ShowMessage(['TYPE' => $notice[1] ? 'ERROR' : 'OK', 'MESSAGE' => $h($notice[0]), 'HTML' => false]);
}
?>
<details <?= $installed ? '' : 'open' ?>>
    <summary>Проверка отправлений и журнал · <?= $installed ? 'агент зарегистрирован' : 'подключите агент' ?></summary>
    <form method="post" action="<?=$h($base)?>">
        <?=bitrix_sessid_post()?>
        <p>Агент проверяет статусы доставки для бизнеса и ожидающие отмены Seller. Интервал между запусками — 5 минут.</p>
        <p>Запросы на изменение и ошибки попадают в
            <a href="/bitrix/admin/event_log.php?lang=<?=$h(LANGUAGE_ID)?>">журнал событий Битрикса</a>.
            Модуль — chestnov.ozondelivery. Тела запросов и ответов не записываются.</p>
        <label><input type="checkbox" name="log_reads" value="Y" <?= Option::get(Audit::MODULE, 'log_reads', 'N') === 'Y' ? 'checked' : '' ?>>
            Записывать также успешные запросы чтения (включая загрузку карты)</label>
        <p><button class="adm-btn" type="submit" name="operation" value="maintenance"><?= $installed ? 'Сохранить настройки' : 'Зарегистрировать агент и сохранить' ?></button></p>
    </form>
</details>
<div class="adm-list-table-wrap">
<table class="adm-list-table">
    <thead><tr class="adm-list-table-header">
        <?php foreach (['Кабинет', 'Seller ID', 'Подключение', 'Доступ', 'Привязано инфоблоков'] as $title): ?>
            <td class="adm-list-table-cell"><?=$h($title)?></td>
        <?php endforeach; ?>
    </tr></thead>
    <tbody>
    <?php foreach ($accounts as $account): ?>
        <tr class="adm-list-table-row">
            <td class="adm-list-table-cell"><a href="<?=$h($base)?>&amp;edit=<?=$account['ID']?>"><?=$h($account['NAME'])?></a></td>
            <td class="adm-list-table-cell"><?=$h($account['SELLER_ID'])?></td>
            <td class="adm-list-table-cell"><?=$h($modes[$account['MODE']])?></td>
            <td class="adm-list-table-cell"><?php
                if (!$account['EXPIRES_AT']) {
                    echo 'Токен ещё не получен';
                } elseif ($account['EXPIRES_AT'] > time()) {
                    echo 'До ' . $h(date('d.m.Y H:i', $account['EXPIRES_AT']));
                } else {
                    echo 'Обновление при следующем запросе';
                }
            ?></td>
            <td class="adm-list-table-cell"><?= $account['MODE'] === 'business' ? '—' : count($account['MAPPING']) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<p>
    <?php foreach ($modes as $key => $title): ?>
        <a class="adm-btn" href="<?=$h($base)?>&amp;mode=<?=$h($key)?>">Добавить <?=$h($title)?></a>
    <?php endforeach; ?>
</p>
<h2><?=$h($record['NAME'] ?? 'Новый кабинет')?> · <?=$h($modes[$mode])?></h2>
<?php if ($mode === 'seller'): ?>
    <p>В частном приложении Ozon укажите обратный адрес в точности как здесь.</p>
    <p><code><?php try { echo $h(Accounts::callback()); } catch (RuntimeException $e) { echo $h($e->getMessage()); } ?></code></p>
    <p>После сохранения нажмите «Авторизовать в Ozon» и выберите компанию с указанным Seller ID.</p>
<?php else: ?>
    <p>Введите данные частного приложения Ozon Доставки для бизнеса. После сохранения получите токен и загрузите пункты выдачи.</p>
<?php endif; ?>
<?php if ($id): ?>
    <form method="post" action="<?=$h($base)?>">
        <?=bitrix_sessid_post()?>
        <input type="hidden" name="account_id" value="<?=$id?>">
        <?php if ($mode === 'seller'): ?>
            <button type="submit" class="adm-btn" name="operation" value="authorize">Авторизовать в Ozon</button>
        <?php endif; ?>
        <?php if ($mode === 'business' || $record['EXPIRES_AT']): ?>
            <button type="submit" class="adm-btn" name="operation" value="refresh">Получить новый токен</button>
        <?php endif; ?>
        <?php if ($mode === 'business'): ?>
            <button type="submit" class="adm-btn" name="operation" value="sync">Загрузить ещё ПВЗ</button>
            <p><?=$h(BusinessPoints::status($id))?></p>
        <?php endif; ?>
    </form>
<?php endif; ?>
<form action="<?=$h($base)?>" method="post" autocomplete="off">
    <?=bitrix_sessid_post()?>
    <input type="hidden" name="operation" value="save">
    <input type="hidden" name="account_id" value="<?=$id?>">
    <input type="hidden" name="mode" value="<?=$h($mode)?>">
    <table class="adm-detail-content-table edit-table">
        <tr><td><label for="oz-name">Название</label></td><td><input id="oz-name" type="text" name="name" required maxlength="150" size="42" value="<?=$h($record['NAME'] ?? '')?>"></td></tr>
        <tr><td><label for="oz-seller">Seller ID</label></td><td><input id="oz-seller" type="text" name="seller_id" required pattern="[1-9][0-9]{0,19}" <?=$id ? 'readonly' : ''?> value="<?=$h($record['SELLER_ID'] ?? '')?>"></td></tr>
        <?php if ($mode === 'business'): ?>
            <tr><td><label for="oz-method">Метод отгрузки (shipment_method_id)</label></td>
                <td><input id="oz-method" type="text" name="method_id" required pattern="[1-9][0-9]*" value="<?=$h($record['METHOD_ID'] ?? '')?>"> При смене метода необходимо заново загрузить ПВЗ.</td></tr>
        <?php endif; ?>
        <tr><td><label for="oz-client">Client ID (UUID)</label></td><td><input id="oz-client" type="text" name="client_id" required maxlength="36" size="42" value="<?=$h($record['CLIENT_ID'] ?? '')?>"></td></tr>
        <tr><td><label for="oz-secret">Client Secret</label></td><td><input id="oz-secret" type="password" name="client_secret" autocomplete="new-password" size="42" <?=$id ? '' : 'required'?>>
            <?=$id ? 'Оставьте пустым, чтобы сохранить секрет. Ввод нового секрета сбросит токен.' : ''?></td></tr>
        <?php if ($mode === 'business'): ?>
            <tr><td colspan="2">Для расчёта заполните в каталоге вес товаров в граммах и габариты в миллиметрах.</td></tr>
        <?php else: ?>
        <tr class="heading"><td colspan="2">Артикул Ozon (offer_id) для товаров и торговых предложений</td></tr>
        <?php foreach ($catalogs as $iblock => $catalog): ?>
            <tr><td><label for="oz-map-<?=$iblock?>"><?=$h($catalog['name'])?> [<?=$iblock?>]</label></td>
                <td><select id="oz-map-<?=$iblock?>" name="mapping[<?=$iblock?>]">
                    <option value="">Не использовать</option>
                    <?php foreach ($catalog['choices'] as $field => $label): ?>
                        <option value="<?=$h($field)?>" <?=($record['MAPPING'][$iblock] ?? null) === $field ? 'selected' : ''?>><?=$h($label)?></option>
                    <?php endforeach; ?>
                </select></td></tr>
        <?php endforeach; ?>
        <?php endif; ?>
    </table>
    <button class="adm-btn-save" type="submit">Сохранить кабинет</button>
</form>
<?php if ($id): ?>
    <form method="post" action="<?=$h($base)?>">
        <?=bitrix_sessid_post()?>
        <input type="hidden" name="account_id" value="<?=$id?>">
        <p><label><input type="checkbox" name="confirm" value="Y" required> Удалить из Битрикса кабинет и сохранённые ключи</label>
            <button class="adm-btn" name="operation" value="delete" type="submit">Удалить кабинет</button></p>
    </form>
<?php endif; ?>
<?php require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php'; ?>
