<?php
declare(strict_types=1);

use Chestnov\OzonDelivery\Access;
use Chestnov\OzonDelivery\Batch;
use Chestnov\OzonDelivery\Orders;

// Included only by the orders list, outside the order popup.
if (!isset($list, $esc, $url, $orderId, $page) || !Access::canUse()) {
    return;
}
$batchUrl ??= $url(['order_id' => $orderId, 'page' => $page]);
?>
<?php if (!empty($batch['error'])): ?>
    <p role="alert" class="adm-info-message adm-info-message-red"><?= $esc($batch['error']) ?></p>
<?php endif; ?>
<?php foreach ($batch['results'] ?? [] as $batchId => $result): ?>
    <p role="status" class="<?= $result['ok'] ? 'adm-info-message adm-info-message-green' : 'adm-info-message adm-info-message-red' ?>">
        Отгрузка №<?= (int)$batchId ?> · <?= $esc($result['text']) ?>
    </p>
<?php endforeach; ?>
<?php if (!empty($batch['review'])): ?>
    <form method="post" action="<?= $esc($batchUrl) ?>">
        <?= bitrix_sessid_post() ?>
        <input type="hidden" name="batch_action" value="approve">
        <input type="hidden" name="batch_nonce" value="<?= $esc($batch['nonce']) ?>">
        <h3>Проверьте отправления перед подтверждением сборки</h3>
        <ul>
            <?php foreach ($batch['review'] as $selected): ?>
                <li>Заказ №<?= (int)$selected['ORDER_ID'] ?> · отгрузка №<?= (int)$selected['SHIPMENT_ID'] ?>
                    · отправление Ozon <?= $esc(Orders::posting($selected)) ?></li>
            <?php endforeach; ?>
        </ul>
        <label><input type="checkbox" name="batch_confirm" value="Y" required> Подтверждаю сборку всех перечисленных отправлений в Ozon</label>
        <button type="submit" class="ui-btn ui-btn-success">Передать подтверждение в Ozon</button>
        <a href="<?= $esc($batchUrl) ?>">Вернуться без отправки</a>
    </form>
<?php endif; ?>
<?php if (isset($grid)) return; ?>
<form id="ch-oz-batch" method="post" action="<?= $esc($batchUrl) ?>">
    <?= bitrix_sessid_post() ?>
    <p>Отметьте до <?= Batch::LIMIT ?> отгрузок одного типа на этой странице.
        Этикетки доступны для готовых к отгрузке отправлений Ozon Доставки для бизнеса.</p>
    <?php if (Access::canWrite()): ?>
        <button type="submit" class="adm-btn" name="batch_action" value="refresh">Обновить статусы</button>
        <button type="submit" class="adm-btn" name="batch_action" value="review">Проверить перед сборкой</button>
    <?php endif; ?>
    <button type="submit" class="adm-btn" name="batch_action" value="labels">Скачать этикетки ZIP</button>
</form>
