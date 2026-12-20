<?php
declare(strict_types=1);

use Chestnov\OzonDelivery\Accounts;
use Chestnov\OzonDelivery\AdminGrid;

if (!defined('B_PROLOG_INCLUDED') || !B_PROLOG_INCLUDED || !$USER->IsAdmin()) return;
$grid = new AdminGrid('ch_oz_accounts', [
    ['id'=>'MODE','name'=>'Подключение','type'=>'list','items'=>$modes,'default'=>true],
    ['id'=>'SELLER_ID','name'=>'Seller ID','default'=>true],
], AdminGrid::columns([
    'ID'=>'ID', 'NAME'=>'Кабинет', 'SELLER_ID'=>'Seller ID', 'MODE'=>'Подключение',
    'STATUS'=>'Доступ', 'EXPIRES_AT'=>'Срок действия', 'RENEWAL'=>'Обновление',
    'CATALOGS'=>'Инфоблоки', 'ACTIONS'=>'Действия',
], ['ID','NAME','SELLER_ID','MODE','EXPIRES_AT'], ['ID','CATALOGS','RENEWAL']), ['NAME'=>'ASC'], 20);
$result = Accounts::page($grid->value('FIND'), array_key_first($grid->sort), current($grid->sort),
    $grid->page(), false, $grid->value('MODE'), $grid->value('SELLER_ID'));
$states = Accounts::accessStates(array_keys($result['accounts']));
$rows = [];
foreach ($result['accounts'] as $account) {
    $id = (int)$account['ID'];
    $state = $states[$id] ?? [];
    $editUrl = $listUrl(['edit'=>$id]);
    ob_start();
    if (!empty($state['canCheck']) || !empty($state['canRenew'])): ?>
        <form method="post" action="<?=$h($listUrl())?>">
            <?=bitrix_sessid_post()?>
            <input type="hidden" name="from_list" value="Y">
            <input type="hidden" name="account_id" value="<?=$id?>">
            <button type="submit" class="ui-btn ui-btn-xs ui-btn-light-border" name="operation" value="<?=$state['canCheck'] ? 'probe' : 'refresh'?>">
                <?=$state['canCheck'] ? 'Проверить подключение' : ($state['expires'] ? 'Обновить токен' : 'Получить токен')?>
            </button>
        </form>
    <?php endif;
    if (empty($state['canRenew'])): ?>
        <a href="<?=$h($editUrl)?>"><?=!empty($state['readable']) ? 'Авторизовать в Ozon' : 'Настроить кабинет'?></a>
    <?php endif;
    $rows[] = [
        'id'=>$id,
        'columns'=>[
            'ID'=>$id, 'NAME'=>'<a href="'.$h($editUrl).'">'.$h($account['NAME']).'</a>',
            'SELLER_ID'=>$h($account['SELLER_ID']), 'MODE'=>$h($modes[$account['MODE']]),
            'STATUS'=>$h($state['status'] ?? 'Обновите список'),
            'EXPIRES_AT'=>$h(($state['expires'] ?? '') ?: '—')
                .(!empty($state['remaining']) ? '<br>Осталось '.$h($state['remaining']) : ''),
            'RENEWAL'=>$h($state['renewal'] ?? '—'),
            'CATALOGS'=>$account['MODE'] === 'business' ? '—' : count($account['MAPPING']),
            'ACTIONS'=>ob_get_clean(),
        ],
        'actions'=>[['text'=>'Изменить кабинет', 'href'=>$editUrl, 'default'=>true]],
    ];
}
$grid->show($rows, $result['page'], $result['pages'], $result['total'], false);
