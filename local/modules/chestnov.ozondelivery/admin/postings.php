<?php
declare(strict_types=1);

use Chestnov\OzonDelivery\Orders;
use Chestnov\OzonDelivery\Tracking;
if (!defined('B_PROLOG_INCLUDED') || !B_PROLOG_INCLUDED || !isset($tracking, $postings)) return;
?>
<div class="ch-oz-table">
    <table><thead><tr><th>Отправление Ozon</th><th>Состояние</th><?php if ($multi): ?><th>Действия с посылкой</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($postings as $partNumber):
        $status = $business && !$multi ? (string)($row['REMOTE_STATUS'] ?? '') : ($tracking['details'][$partNumber] ?? '');
        $substatus = $tracking['substatuses'][$partNumber] ?? '';
        if (!$business && $row['STATE'] === 'CANCELLED') {
            $status = 'cancelled';
            $substatus = '';
        }
        $waiting = $tracking['pending'][$partNumber] ?? ''; ?>
        <tr><td><?= $esc($partNumber) ?></td><td>
            <?= $status !== '' ? $esc(Orders::statusTitle($status)) : 'Ожидает проверки' ?>
            <?php if ($substatus): ?><br><?= $esc(Orders::statusTitle($substatus)) ?><?php endif; ?>
            <?php if ($waiting): ?><br>Запрошена <?= $waiting === 'approve' ? 'сборка' : 'отмена' ?><?php endif; ?>
        </td>
        <?php if ($multi): ?>
            <td>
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
