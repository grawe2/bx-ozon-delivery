<?php
declare(strict_types=1);

use Bitrix\Main\Context;
use Bitrix\Main\Loader;
use Chestnov\OzonDelivery\Api;
use Chestnov\OzonDelivery\Orders;
use Chestnov\OzonDelivery\Shipments;

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
global $USER, $APPLICATION;
if (!$USER->IsAdmin()) {
    http_response_code(403);
    $APPLICATION->AuthForm('Доступ разрешён только администраторам.');
    exit;
}
if (!Loader::includeModule('sale') || !Loader::includeModule('chestnov.ozondelivery')) {
    ShowError('Для работы требуются модули «Интернет-магазин» и «Ozon Доставка».');
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
    return;
}

header('Referrer-Policy: no-referrer');
header('Cache-Control: private, no-store');
$request = Context::getCurrent()->getRequest();
$esc = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$orderId = max(0, (int)$request->getQuery('order_id'));
$shipmentId = max(0, (int)$request->getQuery('shipment_id'));
$page = max(1, (int)$request->getQuery('page'));
$popup = $request->getQuery('popup') === 'Y';
if ($popup) {
    $APPLICATION->RestartBuffer();
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    if (!$orderId || !$request->isAjaxRequest()) {
        http_response_code(400);
        exit;
    }
}
$scope = $popup ? ['popup' => 'Y', 'order_id' => $orderId] : [];
$url = static fn(array $params = []): string => '/bitrix/admin/chestnov_ozon_orders.php?'
    . http_build_query(['lang' => LANGUAGE_ID] + $scope + $params);
$updated = false;
$row = null;
$list = null;
$message = '';
$error = '';
$preview = null;
$reasons = null;
$showApproval = false;
try {
    if ($shipmentId > 0) {
        $row = Shipments::find($shipmentId);
        if (!$row || ($orderId && $orderId !== (int)$row['ORDER_ID'])) {
            $row = null;
            throw new RuntimeException('Привязка отгрузки Ozon не найдена.');
        }
        $orderId = (int)$row['ORDER_ID'];
    }
    if ($request->isPost()) {
        if (!$row || !check_bitrix_sessid() || (int)$request->getPost('shipment_id') !== $shipmentId) {
            throw new RuntimeException('Запрос отклонён. Обновите страницу и повторите действие.');
        }
        if ((int)$request->getPost('revision') !== (int)$row['REVISION']) {
            throw new RuntimeException('Данные уже изменились. Проверьте текущее состояние отгрузки.');
        }
        $action = $request->getPost('operation');
        if (in_array($action, ['create', 'approve', 'cancel'], true) && $request->getPost('confirm') !== 'Y') {
            throw new RuntimeException('Подтвердите действие с указанным заказом.');
        }
        switch ($action) {
            case 'preview':
                $preview = Orders::preview($row);
                break;
            case 'create':
                $message = 'Заказ Ozon №' . Orders::create($row, (string)$request->getPost('digest')) . ' создан.';
                break;
            case 'sync':
                Orders::syncTracking($row);
                $message = 'Номер Ozon записан в отгрузке.';
                break;
            case 'confirm_approve':
                Orders::posting($row);
                $showApproval = true;
                break;
            case 'approve':
                Orders::approve($row);
                $message = 'Подтверждение сборки отправлено в Ozon.';
                break;
            case 'reasons':
                $reasons = Orders::reasons($row);
                break;
            case 'cancel':
                Orders::cancel($row, (int)$request->getPost('reason'));
                $message = 'Запрос отправлен. Проверьте статус отмены до возврата средств.';
                break;
            case 'refresh':
                $message = 'Статус Ozon — ' . Orders::refresh($row);
                break;
            case 'label':
                if ($row['STATE'] !== 'APPROVED' || strtolower((string)($row['REMOTE_STATUS'] ?? '')) !== 'ready_for_shipping') {
                    throw new RuntimeException('Этикетка недоступна для этой отгрузки.');
                }
                $pdf = Api::label((int)$row['ACCOUNT_ID'], Orders::posting($row));
                if (!str_starts_with($pdf, '%PDF-')) {
                    throw new RuntimeException('Ozon не вернул этикетку в формате PDF.');
                }
                $APPLICATION->RestartBuffer();
                header('Content-Type: application/pdf');
                header('Content-Disposition: attachment; filename="ozon-' . $shipmentId . '.pdf"');
                header('Cache-Control: private, no-store');
                header('X-Content-Type-Options: nosniff');
                echo $pdf;
                exit;
            default:
                throw new RuntimeException('Неизвестное действие.');
        }
        $updated = in_array($action, ['create', 'cancel', 'sync', 'approve', 'refresh'], true);
    }
    if (!$shipmentId) {
        $list = Shipments::page($orderId, $page);
    }
} catch (Throwable $e) {
    $error = in_array(get_class($e), [RuntimeException::class, DomainException::class], true)
        ? $e->getMessage() : 'Не удалось обработать запрос. Сверьте статус в Ozon и проверьте настройки модуля.';
}
if ($row && $request->isPost()) {
    try {
        $row = Shipments::find($shipmentId);
    } catch (Throwable) {
        $row = null;
        $error = 'Не удалось обновить состояние. Проверьте кабинет Ozon перед повтором.';
    }
}
if (!$popup) {
    $APPLICATION->SetTitle($row ? 'Ozon Доставка · отгрузка №' . $shipmentId : 'Ozon Доставка · заказы');
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';
    echo '<link rel="stylesheet" href="/local/modules/chestnov.ozondelivery/assets/admin-orders.css">';
}
$state = static fn(array $data): string => Orders::STATES[$data['STATE']] ?? 'Требуется проверка';
?>
<div class="ch-oz-orders" data-order-id="<?= $orderId ?>" data-shipment-id="<?= $shipmentId ?>" data-updated="<?= $updated ? 'Y' : 'N' ?>">
<?php if (!$popup): ?>
    <a href="<?= $esc($url()) ?>">Все отгрузки Ozon</a>
    <?php if ($orderId): ?>
        · <a href="/bitrix/admin/sale_order_view.php?ID=<?= $orderId ?>&amp;lang=<?= $esc(LANGUAGE_ID) ?>">Заказ №<?= $orderId ?> в Битриксе</a>
    <?php endif; ?>
<?php elseif ($shipmentId): ?>
    <a href="<?= $esc($url()) ?>">← Отгрузки заказа №<?= $orderId ?></a>
<?php endif; ?>
<?php if ($error): ?><p role="alert" class="ch-oz-warning"><?= $esc($error) ?></p><?php endif; ?>
<?php if ($message): ?><p role="status" class="ch-oz-success"><?= $esc($message) ?></p><?php endif; ?>
<?php if ($list): ?>
    <p>Найдено отгрузок — <?= (int)$list['total'] ?></p>
    <?php if (!$popup): ?>
    <form method="get" action="/bitrix/admin/chestnov_ozon_orders.php">
        <input type="hidden" name="lang" value="<?= $esc(LANGUAGE_ID) ?>">
        <label>ID заказа Битрикса <input type="number" min="1" name="order_id" value="<?= $orderId ?: '' ?>"></label>
        <button type="submit" class="adm-btn">Найти</button>
    </form>
    <?php endif; ?>
    <div class="ch-oz-table"><table><thead><tr><th>Заказ</th><th>Отгрузка</th><th>Пункт выдачи</th><th>Номер Ozon</th><th>Состояние</th></tr></thead>
    <tbody>
    <?php foreach ($list['rows'] as $entry): ?>
        <tr><td>№<?= (int)$entry['ORDER_ID'] ?></td>
            <td><a href="<?= $esc($url(['shipment_id' => (int)$entry['SHIPMENT_ID']])) ?>">№<?= (int)$entry['SHIPMENT_ID'] ?> · Открыть</a></td>
            <td><?= $esc($entry['ADDRESS'] ?: $entry['POINT_ID']) ?></td>
            <td><?= $esc($entry['OZON_NUMBER'] ?: '—') ?></td><td><?= $esc($state($entry)) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php if ($list['page'] > 1): ?><a href="<?= $esc($url(['order_id' => $orderId, 'page' => $list['page'] - 1])) ?>">← Назад</a><?php endif; ?>
    Страница <?= $list['page'] ?> из <?= $list['pages'] ?>
    <?php if ($list['page'] < $list['pages']): ?><a href="<?= $esc($url(['order_id' => $orderId, 'page' => $list['page'] + 1])) ?>">Вперёд →</a><?php endif; ?>
<?php elseif ($row):
    $business = $row['MODE'] === 'business';
    $postings = json_decode((string)$row['POSTINGS'], true) ?: [];
    $begin = static function (string $operation) use ($row, $shipmentId, $esc, $url) {
        echo '<form method="post" data-operation="' . $esc($operation) . '" action="' . $esc($url(['shipment_id' => $shipmentId])) . '">',
            bitrix_sessid_post(),
            '<input type="hidden" name="shipment_id" value="', $shipmentId, '">',
            '<input type="hidden" name="revision" value="', (int)$row['REVISION'], '">',
            '<input type="hidden" name="operation" value="', $esc($operation), '">';
    };
    $finish = static function (string $caption, string $confirm = '') use ($esc) {
        if ($confirm !== '') {
            echo '<label><input type="checkbox" name="confirm" value="Y" required> ', $esc($confirm), '</label>';
        }
        echo '<button type="submit" class="adm-btn">', $esc($caption), '</button></form>';
    };
    $actionButton = static function (string $operation, string $caption) use ($begin, $finish) {
        $begin($operation);
        $finish($caption);
    };
?>
    <div class="ch-oz-card">
        <div class="ch-oz-card-title"><strong>Отгрузка №<?= $shipmentId ?></strong>
            <span class="ch-oz-state"><?= $esc($state($row)) ?></span>
        </div>
        <p>Кабинет №<?= (int)$row['ACCOUNT_ID'] ?> · ПВЗ <?= $esc($row['POINT_ID']) ?> · <?= $esc($row['NAME']) ?></p>
        <p><?= $esc($row['ADDRESS']) ?> <?= $esc($row['ETA']) ?></p>
        <?php if ($row['OZON_NUMBER']): ?>
            <p>Заказ Ozon <strong>№<?= $esc($row['OZON_NUMBER']) ?></strong></p>
            <?php if ($postings): ?><p>Отправления из ответа Ozon · <?= $esc(implode(', ', $postings)) ?></p><?php endif; ?>
            <?php if (!empty($row['REMOTE_STATUS'])): ?><p>Последний статус Ozon · <?= $esc($row['REMOTE_STATUS']) ?></p><?php endif; ?>
            <?php if (!empty($row['DELIVERY_AT'])): ?><p>Дата доставки по данным Ozon · <?= $esc($row['DELIVERY_AT']) ?></p><?php endif; ?>
        <?php endif; ?>
    </div>
    <?php if ($preview):
        $buyer = $preview['recipient']; ?>
        <h3>Проверьте получателя и состав отгрузки</h3>
        <p><?= $esc($buyer['last_name'] . ' ' . $buyer['first_name']) ?> · <?= $esc($buyer['phone']) ?> <?= $esc($buyer['email'] ?? '') ?></p>
        <table><thead><tr><th><?= $preview['parcel'] ? 'Товар' : 'Артикул Ozon' ?></th><th>Кол-во</th><th>Цена за единицу</th></tr></thead><tbody>
        <?php foreach ($preview['items'] as $item): ?>
            <tr><td><?= $esc($item['description'] ?? $item['offer_id']) ?></td><td><?= (int)$item['quantity'] ?></td>
                <td><?= number_format((float)$item['price']['units'] + (int)$item['price']['nanos'] / 1e9, 2, ',', ' ') ?> ₽</td></tr>
        <?php endforeach; ?></tbody></table>
        <p>Стоимость доставки в заказе · <?= number_format($preview['price'], 2, ',', ' ') ?> ₽</p>
        <?php if ($parcel = $preview['parcel']):
            $box = $parcel['dimensions'];
            $money = static function ($amount) use ($esc) {
                if (!is_array($amount)) {
                    return $esc($amount);
                }
                $value = $amount['amount'] ?? ((float)($amount['units'] ?? 0) + (int)($amount['nanos'] ?? 0) / 1e9);
                return $esc($value . ' ' . ($amount['currency_code'] ?? 'RUB'));
            }; ?>
            <div class="ch-oz-card">
                <strong>Посылка · проверьте размер с учётом упаковки</strong>
                <p><?= (int)$box['length_mm'] ?> × <?= (int)$box['width_mm'] ?> × <?= (int)$box['height_mm'] ?> мм · <?= (int)$box['weight_g'] ?> г</p>
                <p>Объявленная стоимость · <?= $money($parcel['declared']) ?></p>
                <?php if ($parcel['cost'] !== null): ?><p>Расчёт Ozon за доставку · <?= $money($parcel['cost']) ?></p><?php endif; ?>
                <?php if ($parcel['insurance'] !== null): ?><p>Расчёт Ozon за страхование · <?= $money($parcel['insurance']) ?></p><?php endif; ?>
                <?php if ($parcel['cutoff']): ?><p>Передать в Ozon до <?= $esc($parcel['cutoff']) ?></p><?php endif; ?>
                <?php if ($parcel['eta']): ?><p>Ожидаемый срок доставки · <?= $esc($parcel['eta']) ?></p><?php endif; ?>
            </div>
        <?php endif; ?>
        <?php $begin('create'); ?>
        <input type="hidden" name="digest" value="<?= $esc($preview['fingerprint']) ?>">
        <?php $finish('Создать заказ в Ozon', 'Подтверждаю отправку отгрузки №' . $shipmentId . ' с этими данными в Ozon.'); ?>
    <?php elseif (is_array($reasons)):
        $begin('cancel');
        if (!$business): ?>
            <label>Причина отмены <select name="reason" required><option value="">Выберите причину</option>
                <?php foreach ($reasons as $id => $title): ?><option value="<?= (int)$id ?>"><?= $esc($title) ?></option><?php endforeach; ?>
            </select></label>
        <?php endif;
        $finish('Отменить в Ozon', 'Подтверждаю отмену заказа Ozon №' . $row['OZON_NUMBER'] . ' со всеми отправлениями.'); ?>
    <?php elseif ($showApproval):
        $begin('approve');
        $finish('Подтвердить сборку', 'Отправление ' . Orders::posting($row) . ' собрано и готово к передаче.');
    elseif ($row['STATE'] === 'READY'):
        $actionButton('preview', 'Проверить и подготовить заказ');
    else:
        if (in_array($row['STATE'], ['CREATED', 'APPROVED'], true)) {
            $actionButton('sync', 'Записать номер в отгрузку');
            if ($business && $row['STATE'] === 'CREATED') {
                $actionButton('confirm_approve', 'Сборка');
            }
            if ($business && $row['STATE'] === 'APPROVED' && strtolower((string)($row['REMOTE_STATUS'] ?? '')) === 'ready_for_shipping') {
                $actionButton('label', 'Скачать этикетку PDF');
            }
            $actionButton('reasons', 'Перейти к отмене');
        }
        if (($business && !empty($row['OZON_NUMBER'])) || $row['STATE'] === 'CANCELLING') {
            $actionButton('refresh', $business ? 'Проверить отправление' : 'Проверить статус отмены');
        }
    endif; ?>
    <?php if ($preview || is_array($reasons) || $showApproval): ?>
        <a class="ch-oz-back" href="<?= $esc($url(['shipment_id' => $shipmentId])) ?>">Вернуться без изменений</a>
    <?php endif; ?>
    <?php if (!empty($row['OZON_NUMBER'])): ?>
        <p class="ch-oz-footnote">Отмена в Ozon не изменяет заказ Битрикса. Возвращайте средства только после подтверждения отмены.</p>
    <?php endif; ?>
<?php endif; ?>
</div>
<?php
if ($popup) {
    exit;
}
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
