<?php
defined('B_PROLOG_INCLUDED') && B_PROLOG_INCLUDED === true || die();
global $USER;
if (!$USER || !\Bitrix\Main\Loader::includeModule('chestnov.ozondelivery')
    || !\Bitrix\Main\Loader::includeModule('sale') || !\Chestnov\OzonDelivery\Access::canUse()) {
    return false;
}

// Bitrix reads admin/menu.php before building global sections. Register only for this request.
\Bitrix\Main\Page\Asset::getInstance()->addString(
    '<link rel="stylesheet" href="/local/modules/chestnov.ozondelivery/assets/admin-menu.css?v=142">',
    true
);
AddEventHandler('main', 'OnBuildGlobalMenu', static function (array &$sections): void {
    $sections['global_menu_chestnov_ozon'] = [
        'menu_id'=>'chestnov_ozon',
        'items_id'=>'global_menu_chestnov_ozon',
        'sort'=>1100,
        'text'=>'Ozon Доставка',
        'title'=>'Отправления и пункты выдачи Ozon',
        'url'=>'chestnov_ozon_orders.php?lang=' . LANGUAGE_ID,
        'items'=>[],
    ];
});

$common = ['parent_menu'=>'global_menu_chestnov_ozon', 'section'=>'chestnov_ozondelivery'];
$links = [
    $common + [
        'items_id'=>'menu_chestnov_ozon_orders', 'sort'=>10,
        'text'=>'Отправления', 'title'=>'Заказы и операции Ozon',
        'icon'=>'sale_menu_icon', 'page_icon'=>'sale_page_icon',
        'url'=>'chestnov_ozon_orders.php?lang=' . LANGUAGE_ID,
    ],
];
if ($USER->IsAdmin()) {
    $links[] = $common + [
        'items_id'=>'menu_chestnov_ozon_accounts', 'sort'=>20,
        'text'=>'Подключения', 'title'=>'Кабинеты, артикулы и пункты выдачи',
        'icon'=>'sys_menu_icon', 'page_icon'=>'sys_page_icon',
        'url'=>'chestnov_ozon_accounts.php?lang=' . LANGUAGE_ID,
    ];
}
return $links;
