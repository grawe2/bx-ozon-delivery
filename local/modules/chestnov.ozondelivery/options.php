<?php
declare(strict_types=1);

defined('B_PROLOG_INCLUDED') && B_PROLOG_INCLUDED === true || die();
global $USER, $APPLICATION;
if (!$USER || !$USER->IsAdmin() || (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !check_bitrix_sessid())) {
    return;
}

$module_id = 'chestnov.ozondelivery';
$ozonRights = new CAdminTabControl('ozonGroupAccess', [
    ['DIV' => 'ozon_access', 'TAB' => 'Доступ', 'TITLE' => 'Права групп на отправления Ozon'],
]);
$ozonRights->Begin();
?>
<form method="post" action="<?= htmlspecialcharsbx($APPLICATION->GetCurPage()) ?>?mid=<?= urlencode($module_id) ?>&amp;lang=<?= urlencode(LANGUAGE_ID) ?>">
    <?php $ozonRights->BeginNextTab(); ?>
    <tr><td colspan="2">
        <p>Оставьте доступ по умолчанию закрытым. Назначайте права сотрудникам магазина по группам.</p>
        <p>Сотруднику также нужны права обработки заказов в интернет-магазине, доступ к сайту и статусу заказа.
            Просмотр разрешает скачивать этикетки с данными получателей.
            Управлять подключениями Ozon и правами групп может только администратор.</p>
    </td></tr>
    <?php
    // The standard letter-based rights editor renders and checks the Bitrix session field.
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/admin/group_rights.php';
    $ozonRights->Buttons();
    ?>
    <input type="submit" name="Update" value="Сохранить" class="adm-btn-save">
    <?php $ozonRights->End(); ?>
</form>
