<?php
defined('B_PROLOG_INCLUDED') && B_PROLOG_INCLUDED === true || die();
global $APPLICATION;
?>
<form method="post" action="<?=htmlspecialcharsbx($APPLICATION->GetCurPage())?>">
    <?=bitrix_sessid_post()?>
    <input type="hidden" name="lang" value="<?=htmlspecialcharsbx(LANGUAGE_ID)?>">
    <input type="hidden" name="id" value="chestnov.ozondelivery">
    <input type="hidden" name="uninstall" value="Y">
    <input type="hidden" name="step" value="2">
    <p>При удалении отключатся обработчики и обновление ПВЗ. Заказы в Ozon останутся действующими.</p>
    <p><label><input type="checkbox" name="drop_ozon_data" value="Y">
        Удалить кабинеты, ключи, справочник ПВЗ и связи с отправлениями без возможности восстановления</label></p>
    <input type="submit" class="adm-btn-save" value="Удалить модуль">
</form>
