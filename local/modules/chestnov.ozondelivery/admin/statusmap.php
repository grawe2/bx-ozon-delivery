<?php
declare(strict_types=1);

use Chestnov\OzonDelivery\StatusMap;
if (!defined('B_PROLOG_INCLUDED') || !B_PROLOG_INCLUDED || !$USER->IsAdmin()) return;
$ozonRules = StatusMap::rules();
$ozonStatuses = StatusMap::statuses();
?>
    <p>По умолчанию правила выключены. Выберите исходный и новый статус для нужного этапа. Для отключения очистите оба поля.</p>
    <p>Правило сработает после обновления данных Ozon, когда все отгрузки оплаченного заказа достигнут одного этапа.
        Смена статуса может запустить уведомления и автоматизацию магазина. Оплата и признак отмены не меняются.</p>
    <form method="post" action="<?= $h($base) ?>">
        <?= bitrix_sessid_post() ?>
        <input type="hidden" name="operation" value="status_map">
        <div class="main-grid-container"><table class="main-grid-table">
            <thead><tr class="main-grid-row main-grid-row-head">
                <td class="main-grid-cell-head">Этап Ozon</td><td class="main-grid-cell-head">Только из статуса Битрикса</td><td class="main-grid-cell-head">Перевести в статус</td>
            </tr></thead>
            <tbody>
            <?php foreach (StatusMap::PHASES as $phaseKey=>$phaseName): ?>
                <tr class="main-grid-row main-grid-row-body"><td class="main-grid-cell-content"><?= $h($phaseName) ?></td>
                <?php foreach (['from'=>'Из', 'to'=>'В'] as $side=>$sideLabel): ?>
                    <td class="main-grid-cell-content">
                        <div class="ui-ctl ui-ctl-dropdown ui-ctl-after-icon ui-ctl-w100">
                            <div class="ui-ctl-after ui-ctl-icon-angle"></div>
                            <select class="ui-ctl-element" name="status_map[<?= $phaseKey ?>][<?= $side ?>]" aria-label="<?= $h($sideLabel.' · '.$phaseName) ?>">
                            <option value="">Не выбрано</option>
                            <?php foreach ($ozonStatuses as $statusId=>$statusName): ?>
                                <option value="<?= $h($statusId) ?>" <?= ($ozonRules[$phaseKey][$side] ?? '') === (string)$statusId ? 'selected' : '' ?>><?= $h('['.$statusId.'] '.$statusName) ?></option>
                            <?php endforeach; ?>
                            </select>
                        </div>
                    </td>
                <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <p><button class="ui-btn ui-btn-success" type="submit">Сохранить правила</button></p>
    </form>
