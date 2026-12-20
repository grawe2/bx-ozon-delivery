<?php
declare(strict_types=1);

use Chestnov\OzonDelivery\Access;
use Chestnov\OzonDelivery\Audit;
use Chestnov\OzonDelivery\Batch;
use Chestnov\OzonDelivery\Orders;
use Chestnov\OzonDelivery\StatusSync;

if (!defined('B_PROLOG_INCLUDED') || !B_PROLOG_INCLUDED || !isset($grid, $list, $url) || !Access::canUse()) return;
$agentInfo = CAgent::GetList([], ['MODULE_ID'=>Audit::MODULE, 'NAME'=>'\\'.StatusSync::class.'::agent();'])->Fetch();
$write = Access::canWrite();
$batchUrl = $url(['order_id'=>$orderId, $grid->id=>'page-'.$list['page']]);
?>
<form class="ch-oz-toolbar" id="ch-oz-batch" method="post" action="<?=$esc($batchUrl)?>"
      data-oz-selection="<?=$esc($grid->id)?>" data-limit="<?=Batch::LIMIT?>">
    <?=bitrix_sessid_post()?>
    <span hidden data-oz-values></span>
    <?php if ($write): ?>
        <button type="button" class="ui-btn ui-btn-primary ui-btn-dropdown" data-oz-menu="ozDelivery">Оформить доставку</button>
        <a hidden data-oz-item href="#ch-oz-order-search">По номеру заказа Битрикса</a>
        <a hidden data-oz-item href="/bitrix/admin/sale_order_create.php?lang=<?=$esc(LANGUAGE_ID)?>">Создать заказ в Битриксе</a>
    <?php endif; ?>
    <?php if ($USER->IsAdmin()): ?>
        <a class="ui-btn ui-btn-light-border ui-btn-icon-setting" href="chestnov_ozon_accounts.php?lang=<?=$esc(LANGUAGE_ID)?>" title="Подключения и настройки" aria-label="Подключения и настройки"></a>
    <?php endif; ?>
    <?php if ($write): ?>
        <button type="submit" class="ui-btn ui-btn-light-border" name="batch_action" value="refresh">Обновить статусы</button>
    <?php endif; ?>
    <?php if (!empty($agentInfo['LAST_EXEC'])): ?>
        <span class="ch-oz-last-run">Последний запуск агента&nbsp; <?=$esc($agentInfo['LAST_EXEC'])?></span>
    <?php endif; ?>
    <span class="ch-oz-spacer"></span>
    <?php if ($write): ?>
        <button type="submit" class="ui-btn ui-btn-light-border" name="batch_action" value="review">Проверить сборку</button>
    <?php endif; ?>
    <button type="submit" class="ui-btn ui-btn-light-border" name="batch_action" value="labels" title="Скачать этикетки выбранных отгрузок в ZIP">Скачать этикетки</button>
    <span hidden role="alert">Выберите от 1 до <?=Batch::LIMIT?> отгрузок одного типа.</span>
</form>
<?php if ($write): ?>
<form class="ch-oz-order-search" id="ch-oz-order-search" method="get" action="chestnov_ozon_orders.php" hidden>
    <input type="hidden" name="lang" value="<?=$esc(LANGUAGE_ID)?>">
    <label>ID заказа Битрикса <input type="number" min="1" name="order_id" required value="<?=$orderId ?: ''?>"></label>
    <button type="submit" class="ui-btn ui-btn-primary">Открыть отгрузки</button>
    <button type="button" class="ui-btn ui-btn-link" onclick="this.form.hidden=true">Отмена</button>
</form>
<?php endif; ?>
<?php
require __DIR__.'/batch.php';
$rows = [];
foreach ($list['rows'] as $entry) {
    $id = (int)$entry['SHIPMENT_ID'];
    $order = (int)$entry['ORDER_ID'];
    $detail = $url(['shipment_id'=>$id, 'order_id'=>$order]);
    $orderUrl = '/bitrix/admin/sale_order_view.php?ID='.$order.'&lang='.LANGUAGE_ID;
    $rows[] = [
        'id'=>$id.'_'.(int)$entry['REVISION'],
        'columns'=>[
            'SHIPMENT_ID'=>'<a href="'.$esc($detail).'">№'.$id.'</a>',
            'ORDER_ID'=>'<a href="'.$esc($orderUrl).'">'.$order.'</a>',
            'UPDATED_AT'=>!empty($entry['UPDATED_AT']) ? $esc(ConvertTimeStamp((int)$entry['UPDATED_AT'], 'FULL')) : '—',
            'ADDRESS'=>$esc($entry['ADDRESS'] ?: $entry['POINT_ID']),
            'OZON_NUMBER'=>$esc($entry['OZON_NUMBER'] ?: '—'),
            'STATE'=>$esc($state($entry)),
            'REMOTE_STATUS'=>!empty($entry['REMOTE_STATUS']) ? $esc(Orders::statusTitle($entry['REMOTE_STATUS'])) : '—',
            'ACCOUNT_ID'=>(int)$entry['ACCOUNT_ID'],
            'POINT_ID'=>$esc($entry['POINT_ID']),
        ],
        'actions'=>[
            ['text'=>'Открыть отгрузку', 'href'=>$detail, 'default'=>true],
            ['text'=>'Открыть заказ в Битриксе', 'href'=>$orderUrl],
        ],
    ];
}
$grid->show($rows, $list['page'], $list['pages'], $list['total'], true);
