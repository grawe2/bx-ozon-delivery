<?php
defined('B_PROLOG_INCLUDED') && B_PROLOG_INCLUDED === true || die();
global $USER;
if (!$USER || !\Bitrix\Main\Loader::includeModule('chestnov.ozondelivery')
    || !\Bitrix\Main\Loader::includeModule('sale') || !\Chestnov\OzonDelivery\Access::canUse()) {
    return false;
}

return [
    'parent_menu'=>'global_menu_store',
    'section'=>'chestnov_ozondelivery',
    'sort'=>460,
    'text'=>'Ozon Доставка',
    'title'=>'Пункты выдачи и отправления Ozon',
    'icon'=>'sale_menu_icon',
    'page_icon'=>'sale_page_icon',
    'items_id'=>'menu_chestnov_ozondelivery',
    'items'=>[
        [
            'text'=>'Отправления', 'title'=>'Заказы и операции Ozon',
            'url'=>'chestnov_ozon_orders.php?lang=' . LANGUAGE_ID,
        ],
        ...($USER->IsAdmin() ? [[
            'text'=>'Подключения', 'title'=>'Кабинеты, артикулы и пункты выдачи',
            'url'=>'chestnov_ozon_accounts.php?lang=' . LANGUAGE_ID,
        ]] : []),
    ],
];
