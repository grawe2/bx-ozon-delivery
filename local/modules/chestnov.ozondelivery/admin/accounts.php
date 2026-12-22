<?php
declare(strict_types=1);

use Bitrix\Catalog\CatalogIblockTable;
use Bitrix\Iblock\IblockTable;
use Bitrix\Iblock\PropertyTable;
use Bitrix\Main\Application;
use Bitrix\Main\Context;
use Bitrix\Main\Loader;
use Chestnov\OzonDelivery\Accounts;
use Chestnov\OzonDelivery\AdminGrid;
use Chestnov\OzonDelivery\Api;
use Chestnov\OzonDelivery\BusinessPoints;
use Chestnov\OzonDelivery\GithubUpdate;
use Chestnov\OzonDelivery\StatusMap;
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
$view = $scalar($request->getQuery('view'));
if ($view !== 'matrix') {
    $view = 'list';
}
$query = mb_substr($scalar($request->getQuery('q')), 0, 100);
$sort = $scalar($request->getQuery('sort'));
$direction = $scalar($request->getQuery('direction'));
$page = max(1, (int)$scalar($request->getQuery('page')));
$catalogPage = max(1, (int)$scalar($request->getQuery('catalog_page')));
$listUrl = static function (array $changes = []) use ($base, &$view, &$query, &$sort, &$direction, &$page, &$catalogPage): string {
    $params = $changes + ['view'=>$view, 'q'=>$query, 'sort'=>$sort, 'direction'=>$direction,
        'page'=>$page, 'catalog_page'=>$catalogPage];
    return $base . '&' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
};
$callback = $request->getQuery('state') !== null || $request->getQuery('code') !== null || $request->getQuery('error') !== null;
$agent = '\\' . StatusSync::class . '::agent();';
$installed = (bool)CAgent::GetList([], ['MODULE_ID'=>Audit::MODULE, 'NAME'=>$agent])->Fetch();

if ($request->isPost() && in_array($request->getPost('operation'), ['test_business', 'test_seller'], true)) {
    $APPLICATION->RestartBuffer();
    header('Content-Type: application/json; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    try {
        if (!CMain::IsHTTPS() || !$request->isAjaxRequest() || !check_bitrix_sessid()) {
            throw new RuntimeException('Обновите страницу и повторите проверку по HTTPS.');
        }
        if ($request->getPost('operation') === 'test_seller') {
            $result = Api::testSeller((int)$scalar($request->getPost('account_id')));
        } else {
            if ($request->getPost('mode') !== 'business') {
                throw new RuntimeException('Для Seller сначала сохраните кабинет и авторизуйтесь в Ozon.');
            }
            $result = Accounts::testBusiness(
                (int)$scalar($request->getPost('account_id')),
                $scalar($request->getPost('seller_id')),
                (int)filter_var($request->getPost('method_id'), FILTER_VALIDATE_INT),
                $scalar($request->getPost('client_id')),
                $scalar($request->getPost('client_secret'))
            );
        }
    } catch (Throwable $e) {
        $result = ['ok'=>false, 'message'=>get_class($e) === RuntimeException::class
            ? $e->getMessage() : 'Не удалось проверить подключение к Ozon.'];
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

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
// Stay below the usual PHP limit of 1,000 submitted variables, including large SKU catalogs.
$catalogPages = max(1, (int)ceil(count($catalogs) / 40));
$catalogPage = min($catalogPage, $catalogPages);
$matrixCatalogs = array_slice($catalogs, ($catalogPage - 1) * 40, 40, true);

if (($request->isPost() && $request->getPost('operation') !== null) || $callback) {
    $message = '';
    $error = false;
    $checks = $returnList = [];
    $fromList = false;
    $continueUpdate = '';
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
            $fromList = $request->getPost('from_list') === 'Y' && in_array($action, ['probe','refresh'], true);
            $tab = match ($action) {
                'update_check', 'update_apply' => 'oz_update',
                'status_map' => 'oz_status',
                'maintenance' => 'oz_agent',
                default => '',
            };
            if ($tab !== '') $returnList['ozSettings_active_tab'] = $tab;
            switch ($action) {
                case 'prepare_key':
                    Accounts::prepareKey();
                    $message = 'Ключ шифрования Ozon готов. Теперь можно сохранить кабинет.';
                    break;
                case 'update_check':
                case 'update_apply':
                    $token = $scalar($request->getPost('release_token'));
                    $message = GithubUpdate::handle($action, $userId, $token, $request->getPost('confirm') === 'Y');
                    if ($action === 'update_apply' && GithubUpdate::plan($userId)) {
                        $continueUpdate = $token;
                    }
                    break;
                case 'status_map':
                    StatusMap::save($request->getPost('status_map'));
                    $message = 'Соответствия статусов сохранены.';
                    break;
                case 'matrix':
                    if ($view !== 'matrix' || $request->getPost('confirm') !== 'Y') {
                        throw new RuntimeException('Подтвердите изменения сопоставлений.');
                    }
                    $current = Accounts::page($query, $sort, $direction, $page, true);
                    $count = Accounts::saveMatrix($current['accounts'], $matrixCatalogs,
                        $request->getPost('mapping'), $request->getPost('version'), $request->getPost('common'));
                    $message = 'Изменено привязок — ' . $count . '.';
                    Audit::write('CATALOG_MAPPING', 0, 0);
                    break;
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
                        (int)filter_var($request->getPost('method_id'), FILTER_VALIDATE_INT),
                        $id ? $scalar($request->getPost('mapping_version')) : null
                    );
                    $message = 'Кабинет сохранён.';
                    break;
                case 'authorize':
                    $extendedFbs = $request->getPost('extended_fbs') === 'Y';
                    $list = ['q'=>$query, 'sort'=>$sort, 'direction'=>$direction, 'page'=>$page];
                    header('Location: ' . Accounts::beginAuthorization($id, $userId, $extendedFbs, $list), true, 303);
                    exit;
                case 'probe':
                    $checks = Api::checkConnection($id);
                    break;
                case 'refresh':
                    Accounts::accessToken($id, null, true);
                    $message = 'Кабинет №'.$id.'. Ozon предоставил новый токен доступа.';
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
            $id = Accounts::finishAuthorization($userId, $scalar($request->getQuery('state')),
                $scalar($request->getQuery('code')), $returnList);
            $message = 'Кабинет подключён к Ozon.';
        }
    } catch (Throwable $e) {
        $error = true;
        $message = get_class($e) === RuntimeException::class ? $e->getMessage() : 'Не удалось обработать запрос. Проверьте конфигурацию модуля.';
    }
    $session->set($flashKey, [$message, $error, $checks, $id, $continueUpdate]);
    $destination = $listUrl($returnList + ($view === 'list' && !$fromList && $id > 0 ? ['edit'=>$id] : []));
    header('Location: ' . $destination, true, 303);
    exit;
}

$notice = $session->get($flashKey);
$session->remove($flashKey);
$record = [];
if ($view === 'list' && $id) {
    try {
        $record = Accounts::get($id);
    } catch (RuntimeException $e) {
        $notice = ['Кабинет не найден. Обновите список.', true];
    }
}
$id = (int)($record['ID'] ?? 0);
$mode = $record['MODE'] ?? ($request->getQuery('mode') === 'business' ? 'business' : 'seller');
$modes = ['seller' => 'Ozon Seller (FBO/FBS)', 'business' => 'Ozon Доставка для бизнеса'];
$editing = $view === 'list' && ($id || isset($modes[$scalar($request->getQuery('mode'))]));
$sections = ['oz_status'=>'Статусы заказов', 'oz_agent'=>'Агент и журнал', 'oz_update'=>'Обновление'];
$section = $scalar($request->getQuery('ozSettings_active_tab'));
if (!isset($sections[$section]) || $editing || $view !== 'list') $section = '';
AdminGrid::load();
$APPLICATION->SetTitle(match (true) {
    $section !== '' => 'Ozon Доставка — ' . $sections[$section],
    $editing => ($id ? 'Изменение кабинета' : 'Новый кабинет') . ' · ' . $modes[$mode],
    $view === 'matrix' => 'Сопоставление каталогов Seller',
    default => 'Ozon Доставка — подключения',
});
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';
if (is_array($notice)) {
    if ($notice[0] !== '') {
        CAdminMessage::ShowMessage(['TYPE' => $notice[1] ? 'ERROR' : 'OK', 'MESSAGE' => $h($notice[0]), 'HTML' => false]);
    }
    foreach ($notice[2] ?? [] as $check) {
        CAdminMessage::ShowMessage(['TYPE'=>$check['ok'] ? 'OK' : 'ERROR',
            'MESSAGE'=>$h('Кабинет №'.(int)$notice[3].' · '.$check['message']), 'HTML'=>false]);
    }
}
$keyProblem = Accounts::keyProblem();
if ($keyProblem !== '' && !$section && $view === 'list') {
    if ($keyProblem !== Accounts::KEY_PENDING) {
        CAdminMessage::ShowMessage(['TYPE'=>'ERROR','MESSAGE'=>$h($keyProblem),'HTML'=>false]);
    }
    if (!$editing && $keyProblem === Accounts::KEY_PENDING): ?>
        <form class="ch-oz-toolbar" method="post" action="<?=$h($listUrl())?>">
            <?=bitrix_sessid_post()?>
            <button type="submit" class="ui-btn ui-btn-primary" name="operation" value="prepare_key">Создать ключ шифрования Ozon</button>
            <span>Модуль сохранит ключ вне корня сайта. При первом сохранении кабинета ключ создаётся автоматически.</span>
        </form>
    <?php endif;
}
$back = $listUrl(['view'=>'list']);
?>
<div class="ch-oz-toolbar">
    <?php if ($editing || $view === 'matrix' || $section): ?>
        <a class="ui-btn ui-btn-light-border" href="<?=$h($back)?>">К списку кабинетов</a>
    <?php else: ?>
        <button type="button" class="ui-btn ui-btn-primary ui-btn-dropdown" data-oz-menu="ozAccounts">Добавить кабинет</button>
        <?php foreach ($modes as $type=>$name): ?>
            <a hidden data-oz-item href="<?=$h($listUrl(['mode'=>$type]))?>"><?=$h($name)?></a>
        <?php endforeach; ?>
        <a class="ui-btn ui-btn-light-border ui-btn-icon-setting" href="<?=$h($listUrl(['ozSettings_active_tab'=>'oz_status']))?>" title="Настройки модуля" aria-label="Настройки модуля"></a>
        <a class="ui-btn ui-btn-light-border" href="<?=$h($listUrl(['view'=>'matrix','page'=>1]))?>">Сопоставить каталоги Seller</a>
    <?php endif; ?>
    <?php if ($section): ?>
        <?php foreach ($sections as $key=>$name): ?>
            <a class="ui-btn <?=$section === $key ? 'ui-btn-primary' : 'ui-btn-light-border'?>" href="<?=$h($listUrl(['ozSettings_active_tab'=>$key]))?>"><?=$h($name)?></a>
        <?php endforeach; ?>
    <?php elseif (!$editing && $view === 'list'): ?>
        <a class="ui-btn ui-btn-light-border" href="<?=$h($listUrl(['ozSettings_active_tab'=>'oz_agent']))?>">Агент и журнал</a>
        <a class="ui-btn ui-btn-light-border" href="<?=$h($listUrl(['ozSettings_active_tab'=>'oz_update']))?>">Обновление</a>
    <?php endif; ?>
</div>
<?php
if ($view === 'matrix') {
    echo '<div class="ch-oz-settings">';
    require __DIR__.'/accountlist.php';
    echo '</div>';
} elseif ($section) {
    echo '<div class="ch-oz-settings">';
    if ($section === 'oz_status') {
        require __DIR__.'/statusmap.php';
    } elseif ($section === 'oz_update') {
        require __DIR__.'/update.php';
    } else {
    ?>
    <strong><?= $installed ? 'Агент зарегистрирован' : 'Агент не зарегистрирован' ?></strong>
    <form method="post" action="<?=$h($listUrl())?>">
        <?=bitrix_sessid_post()?>
        <p>Агент проверяет отправления для бизнеса, отправления Seller по схемам FBO и FBS и запросы отмены. Каждые 5 минут агент Битрикса проверяет срок доступа и автоматически обновляет токен, если осталось до 10 минут. Если Ozon отозвал доступ, повторите авторизацию Seller.</p>
        <p>Запросы на изменение и ошибки попадают в
            <a href="/bitrix/admin/event_log.php?lang=<?=$h(LANGUAGE_ID)?>">журнал событий Битрикса</a>.
            Модуль — chestnov.ozondelivery. Тела запросов и ответов не записываются.</p>
        <label><input type="checkbox" name="log_reads" value="Y" <?= Option::get(Audit::MODULE, 'log_reads', 'N') === 'Y' ? 'checked' : '' ?>>
            Записывать также успешные запросы чтения (включая загрузку карты)</label>
        <p><button class="ui-btn ui-btn-success" type="submit" name="operation" value="maintenance"><?= $installed ? 'Сохранить настройки' : 'Зарегистрировать агент и сохранить' ?></button></p>
    </form>
    <?php
    }
    echo '</div>';
} elseif (!$editing) {
    require __DIR__.'/accountgrid.php';
} else {
    $accessStates = $id ? Accounts::accessStates([$id]) : [];
    ?>
<div class="ch-oz-settings">
<div class="ui-alert ui-alert-primary"><div class="ui-alert-message">
<?php if ($mode === 'seller'): ?>
    <p>В частном приложении Ozon укажите обратный адрес в точности как здесь.</p>
    <p><code><?php try { echo $h(Accounts::callback()); } catch (RuntimeException $e) { echo $h($e->getMessage()); } ?></code></p>
    <p>После сохранения нажмите «Авторизовать в Ozon» и выберите компанию с указанным Seller ID.</p>
<?php else: ?>
    <p>Введите данные приложения и нажмите «Проверить подключение». Проверка не сохраняет кабинет. После сохранения получите токен и загрузите ПВЗ.</p>
<?php endif; ?>
</div></div>
<?php if ($id && isset($accessStates[$id])): $accountState = $accessStates[$id]; ?>
    <p><strong><?=$h($accountState['status'])?></strong>
        <?php if ($accountState['expires']): ?> · Окончание срока <?=$h($accountState['expires'])?><?php endif; ?>
        <?php if ($accountState['remaining']): ?> · Осталось <?=$h($accountState['remaining'])?><?php endif; ?>
        · <?=$h($accountState['renewal'])?>
    </p>
    <form method="post" action="<?=$h($listUrl())?>">
        <?=bitrix_sessid_post()?>
        <input type="hidden" name="account_id" value="<?=$id?>">
        <?php if ($mode === 'seller' && $accountState['readable']): ?>
            <details>
                <summary>Права на отправления FBS</summary>
                <p>По умолчанию запрашивается только чтение FBS. Если для метода /v4/posting/fbs/list кабинет требует расширенных прав, сверьте настройки приложения в Ozon.</p>
                <label><input type="checkbox" name="extended_fbs" value="Y" autocomplete="off">
                    Запросить расширенный доступ seller-api.posting-fbs при этой авторизации. Он может разрешать изменение отправлений FBS.</label>
            </details>
            <button type="submit" class="ui-btn ui-btn-light-border" name="operation" value="authorize">Авторизовать в Ozon</button>
        <?php endif; ?>
        <?php if ($accountState['canRenew']): ?>
            <button type="submit" class="ui-btn ui-btn-light-border" name="operation" value="refresh">Получить новый токен</button>
        <?php endif; ?>
        <?php if ($mode === 'seller'): ?>
            <button type="button" class="ui-btn ui-btn-primary" data-oz-test="seller" title="Проверить сохранённый кабинет без изменения настроек">Проверить подключение</button>
            <div data-oz-result role="status" aria-live="polite" hidden><span class="ui-alert-message" style="white-space:pre-line"></span></div>
        <?php endif; ?>
        <?php if ($mode === 'business'): ?>
            <button type="submit" class="ui-btn ui-btn-light-border" name="operation" value="sync">Загрузить ещё ПВЗ</button>
            <p><?=$h(BusinessPoints::status($id))?></p>
        <?php endif; ?>
    </form>
<?php endif; ?>
<form action="<?=$h($listUrl())?>" method="post" autocomplete="off">
    <?=bitrix_sessid_post()?>
    <input type="hidden" name="operation" value="save">
    <input type="hidden" name="account_id" value="<?=$id?>">
    <?php if ($id): ?>
        <input type="hidden" name="mapping_version" value="<?=$h(Accounts::mappingVersion($record))?>">
    <?php endif; ?>
    <input type="hidden" name="mode" value="<?=$h($mode)?>">
    <h3>Параметры подключения</h3>
    <div class="ch-oz-fields">
        <label for="oz-name">Название</label>
        <div class="ui-ctl ui-ctl-textbox ui-ctl-w100">
            <input class="ui-ctl-element" id="oz-name" type="text" name="name" required maxlength="150" value="<?=$h($record['NAME'] ?? '')?>">
        </div>
        <label for="oz-seller">Seller ID</label>
        <div class="ui-ctl ui-ctl-textbox ui-ctl-w100">
            <input class="ui-ctl-element" id="oz-seller" type="text" name="seller_id" required pattern="[1-9][0-9]{0,19}" <?=$id ? 'readonly' : ''?> value="<?=$h($record['SELLER_ID'] ?? '')?>">
        </div>
        <?php if ($mode === 'business'): ?>
            <label for="oz-method">Метод отгрузки (shipment_method_id)</label>
            <div>
                <div class="ui-ctl ui-ctl-textbox ui-ctl-w100">
                    <input class="ui-ctl-element" id="oz-method" type="text" name="method_id" required pattern="[1-9][0-9]*" value="<?=$h($record['METHOD_ID'] ?? '')?>">
                </div>
                <small>После смены метода заново загрузите ПВЗ.</small>
            </div>
        <?php endif; ?>
        <label for="oz-client">Client ID (UUID)</label>
        <div class="ui-ctl ui-ctl-textbox ui-ctl-w100">
            <input class="ui-ctl-element" id="oz-client" type="text" name="client_id" required maxlength="36" value="<?=$h($record['CLIENT_ID'] ?? '')?>">
        </div>
        <label for="oz-secret">Client Secret</label>
        <div>
            <div class="ui-ctl ui-ctl-textbox ui-ctl-w100">
                <input class="ui-ctl-element" id="oz-secret" type="password" name="client_secret" autocomplete="new-password" <?=$id ? '' : 'required'?>>
            </div>
            <?php if ($id): ?><small>Оставьте пустым, чтобы сохранить секрет. Ввод нового секрета сбросит токен.</small><?php endif; ?>
        </div>
    </div>
    <?php if ($mode === 'business'): ?>
        <p>Для расчёта заполните в каталоге вес товаров в граммах и габариты в миллиметрах.</p>
    <?php elseif ($catalogs): ?>
        <h3>Артикул Ozon (offer_id) для товаров и торговых предложений</h3>
        <div class="ch-oz-fields">
        <?php foreach ($catalogs as $iblock => $catalog): ?>
            <label for="oz-map-<?=$iblock?>"><?=$h($catalog['name'])?> [<?=$iblock?>]</label>
            <div class="ui-ctl ui-ctl-after-icon ui-ctl-dropdown ui-ctl-w100">
                <div class="ui-ctl-after ui-ctl-icon-angle"></div>
                <select class="ui-ctl-element" id="oz-map-<?=$iblock?>" name="mapping[<?=$iblock?>]">
                    <option value="">Не использовать</option>
                    <?php foreach ($catalog['choices'] as $field => $label): ?>
                        <option value="<?=$h($field)?>" <?=($record['MAPPING'][$iblock] ?? null) === $field ? 'selected' : ''?>><?=$h($label)?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php if ($mode === 'business'): ?>
        <div data-oz-result role="status" aria-live="polite" hidden><span class="ui-alert-message"></span></div>
    <?php endif; ?>
    <button class="ui-btn ui-btn-success" type="submit">Сохранить кабинет</button>
    <?php if ($mode === 'business'): ?>
        <button type="button" class="ui-btn ui-btn-primary" data-oz-test title="Проверить ключи и доступ к ПВЗ без сохранения кабинета">Проверить подключение</button>
    <?php endif; ?>
    <a class="ui-btn ui-btn-light-border" href="<?=$h($back)?>">Отмена</a>
</form>
<?php if ($id): ?>
    <form method="post" action="<?=$h($listUrl())?>">
        <?=bitrix_sessid_post()?>
        <input type="hidden" name="account_id" value="<?=$id?>">
        <p><label><input type="checkbox" name="confirm" value="Y" required> Удалить из Битрикса кабинет и сохранённые ключи</label>
            <button class="ui-btn ui-btn-danger" name="operation" value="delete" type="submit">Удалить кабинет</button></p>
    </form>
<?php endif; ?>
</div>
<?php } ?>
<?php require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php'; ?>
