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
        <div class="adm-list-table-wrap"><table class="adm-list-table">
            <thead><tr class="adm-list-table-header">
                <td class="adm-list-table-cell">Этап Ozon</td><td class="adm-list-table-cell">Только из статуса Битрикса</td><td class="adm-list-table-cell">Перевести в статус</td>
            </tr></thead>
            <tbody>
            <?php foreach (StatusMap::PHASES as $phaseKey=>$phaseName): ?>
                <tr class="adm-list-table-row"><td class="adm-list-table-cell"><?= $h($phaseName) ?></td>
                <?php foreach (['from'=>'Из', 'to'=>'В'] as $side=>$sideLabel): ?>
                    <td class="adm-list-table-cell">
                        <select name="status_map[<?= $phaseKey ?>][<?= $side ?>]" aria-label="<?= $h($sideLabel.' · '.$phaseName) ?>">
                            <option value="">Не выбрано</option>
                            <?php foreach ($ozonStatuses as $statusId=>$statusName): ?>
                                <option value="<?= $h($statusId) ?>" <?= ($ozonRules[$phaseKey][$side] ?? '') === (string)$statusId ? 'selected' : '' ?>><?= $h('['.$statusId.'] '.$statusName) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <p><button class="adm-btn-save" type="submit">Сохранить правила</button></p>
    </form>
