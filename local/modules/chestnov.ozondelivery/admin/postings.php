<?php
declare(strict_types=1);

use Chestnov\OzonDelivery\Orders;
use Chestnov\OzonDelivery\Tracking;
if (!defined('B_PROLOG_INCLUDED') || !B_PROLOG_INCLUDED || !isset($tracking, $postings)) return;
?>
<div class="adm-list-table-wrap ch-oz-table">
    <table class="adm-list-table"><thead><tr class="adm-list-table-header"><td class="adm-list-table-cell">Отправление Ozon</td><td class="adm-list-table-cell">Состояние</td><?php if ($multi): ?><td class="adm-list-table-cell">Действия с посылкой</td><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($postings as $partNumber):
        $status = $business && !$multi ? (string)($row['REMOTE_STATUS'] ?? '') : ($tracking['details'][$partNumber] ?? '');
        $substatus = $tracking['substatuses'][$partNumber] ?? '';
        if (!$business && $row['STATE'] === 'CANCELLED') {
            $status = 'cancelled';
            $substatus = '';
        }
        $waiting = $tracking['pending'][$partNumber] ?? ''; ?>
        <tr class="adm-list-table-row"><td class="adm-list-table-cell"><?= $esc($partNumber) ?></td><td class="adm-list-table-cell">
            <?= $status !== '' ? $esc(Orders::statusTitle($status)) : 'Ожидает проверки' ?>
            <?php if ($substatus): ?><br><?= $esc(Orders::statusTitle($substatus)) ?><?php endif; ?>
            <?php if ($waiting): ?><br>Запрошена <?= $waiting === 'approve' ? 'сборка' : 'отмена' ?><?php endif; ?>
        </td>
        <?php if ($multi): ?>
            <td class="adm-list-table-cell">
            <?php
            if (!$showApproval && !is_array($reasons)) {
                if ($editable && Tracking::allowed($row, $partNumber, 'approve')) {
                    $actionButton('confirm_approve', 'Сборка', $partNumber);
                }
                if (Tracking::allowed($row, $partNumber, 'label')) {
                    $actionButton('label', 'Скачать этикетку PDF', $partNumber);
                }
                if ($editable && Tracking::allowed($row, $partNumber, 'cancel')) {
                    $actionButton('reasons', 'Отменить посылку', $partNumber);
                }
            } ?>
            </td>
        <?php endif; ?>
        </tr>
    <?php endforeach; ?>
    </tbody></table>
</div>
