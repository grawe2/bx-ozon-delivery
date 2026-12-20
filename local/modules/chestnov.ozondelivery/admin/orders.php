<?php
declare(strict_types=1);

use Bitrix\Main\Context;
use Bitrix\Main\Loader;
use Chestnov\OzonDelivery\Api;
use Chestnov\OzonDelivery\AdminGrid;
use Chestnov\OzonDelivery\Access;
use Chestnov\OzonDelivery\Audit;
use Chestnov\OzonDelivery\Batch;
use Chestnov\OzonDelivery\Manage;
use Chestnov\OzonDelivery\Orders;
use Chestnov\OzonDelivery\Shipments;
use Chestnov\OzonDelivery\Tracking;

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
global $USER, $APPLICATION;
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
$newOrder = $request->getQuery('new_order') === 'Y';
if (!Access::canUse() || ($orderId && !Access::canView($orderId))
    || ($newOrder && (!Access::canWrite() || $orderId || $shipmentId))) {
    http_response_code(403);
    $APPLICATION->AuthForm('Нет доступа к отправлениям этого заказа.');
    exit;
}
if ($popup) {
    $APPLICATION->RestartBuffer();
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    if ((!$orderId && !$newOrder) || !$request->isAjaxRequest()) {
        http_response_code(400);
        exit;
    }
}
$scope = ($popup ? ['popup' => 'Y'] : []) + ($newOrder ? ['new_order'=>'Y'] : ($popup ? ['order_id'=>$orderId] : []));
$url = static fn(array $params = []): string => '/bitrix/admin/chestnov_ozon_orders.php?'
    . http_build_query(['lang' => LANGUAGE_ID] + $scope + $params);
$grid = null;
$gridList = !$popup && !$shipmentId && !$newOrder && class_exists(AdminGrid::class);
$updated = false;
$row = null;
$list = null;
$message = '';
$error = '';
$preview = null;
$reasons = null;
$showApproval = false;
$batch = $choice = $found = $located = null;
$editable = false;
$candidates = $services = [];
$draft = false;
$scalar = static fn(string $name): string => is_string($v = $request->getPost($name)) ? trim($v) : '';
$delivery = (int)$scalar('service_id');
$action = $scalar('operation');
$city = $scalar('city');
$pointId = $scalar('point_id');
$number = $scalar('posting');
$courierOrder = $multi = false;
$addressFields = null;
try {
    if ($newOrder) {
        $services = Manage::services();
    }
    if ($shipmentId > 0) {
        $binding = Shipments::find($shipmentId);
        if (!$binding && $orderId && in_array($shipmentId, Manage::candidates($orderId), true)) {
            $draft = true;
            $binding = ['ORDER_ID'=>$orderId, 'SHIPMENT_ID'=>$shipmentId, 'STATE'=>'READY',
                'REVISION'=>0, 'POINT_ID'=>'', 'OZON_NUMBER'=>'', 'POSTINGS'=>'', 'MODE'=>''];
        }
        if (!$binding || ($orderId && $orderId !== (int)$binding['ORDER_ID']) || !Access::canView((int)$binding['ORDER_ID'])) {
            throw new RuntimeException('Привязка отгрузки Ozon не найдена.');
        }
        $row = $binding;
        $orderId = (int)$row['ORDER_ID'];
        $editable = Access::canEdit($orderId);
        $multi = Tracking::multi($row);
        $courierOrder = $row['STATE'] === 'READY' && $editable
            ? Manage::courierOrder($orderId, $shipmentId) : str_starts_with((string)$row['POINT_ID'], 'courier-');
        if ($courierOrder) {
            $addressFields = [];
            foreach (['city','street','house_number','apartment','latitude','longitude'] as $name) {
                $addressFields[$name] = $scalar($name);
            }
        }
    }
    if (!$popup && !$shipmentId && !$newOrder && $request->isPost() && $request->getPost('batch_action') !== null) {
        $batch = Batch::handle($request);
    } elseif ($request->isPost() && (!$gridList || $action !== '')) {
        if (!$newOrder && !$editable && $action !== 'label') {
            throw new RuntimeException('Для этой операции нужны права управления отправлениями и изменения заказа.');
        }
        if ((!$row && !$newOrder) || !check_bitrix_sessid() || $scalar('shipment_id') !== (string)$shipmentId) {
            throw new RuntimeException('Запрос отклонён. Обновите страницу и повторите действие.');
        }
        if ($scalar('revision') !== (string)($row['REVISION'] ?? 0)) {
            throw new RuntimeException('Данные уже изменились. Проверьте текущее состояние отгрузки.');
        }
        $pick = in_array($action, ['pick_search','pick_check','pick_save'], true);
        if (($newOrder && $action !== 'pick_search') || (!$newOrder && ($pick ? $row['STATE'] !== 'READY' : empty($row['POINT_ID'])))) {
            throw new RuntimeException('Операция недоступна для этой отгрузки.');
        }
        if (in_array($action, ['create', 'approve', 'cancel','pick_save','recover'], true) && $request->getPost('confirm') !== 'Y') {
            throw new RuntimeException('Подтвердите действие с указанным заказом.');
        }
        if ($multi && in_array($action, ['confirm_approve','approve','reasons','cancel','label'], true)) {
            $operation = ['confirm_approve'=>'approve', 'reasons'=>'cancel'][$action] ?? $action;
            if (!Tracking::allowed($row, $number, $operation)) {
                throw new RuntimeException('Обновите список посылок и проверьте доступность операции.');
            }
        }
        switch ($action) {
            case 'pick_search':
                if ($courierOrder) throw new RuntimeException('Для курьера укажите адрес.');
                $found = Manage::search($orderId, $shipmentId, $delivery, $city, $pointId);
                break;
            case 'pick_check':
                if ($scalar('locate_house') === 'Y') {
                    if (!$courierOrder) throw new RuntimeException('Выберите курьерскую доставку.');
                    $located = Manage::locate($orderId, $shipmentId, (int)$row['REVISION'], $addressFields);
                    break;
                }
                $choice = Manage::choose($orderId, $shipmentId, (int)$row['REVISION'], $pointId, null, $addressFields);
                break;
            case 'pick_save':
                Manage::choose($orderId, $shipmentId, (int)$row['REVISION'], $pointId, $scalar('digest'), $addressFields);
                $message = 'Адрес доставки сохранён. Стоимость в заказе не изменилась.';
                $draft = false;
                break;
            case 'recover':
                Manage::recover($row, $scalar('ozon_number'), $scalar('posting'));
                $message = 'Связь с Ozon восстановлена без повторного создания заказа.';
                break;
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
                if (!$multi) Orders::posting($row);
                $showApproval = true;
                break;
            case 'approve':
                if ($multi) Tracking::action($row, $number, 'approve');
                else Orders::approve($row);
                $message = 'Подтверждение сборки отправлено в Ozon.';
                break;
            case 'reasons':
                $reasons = $multi ? [] : Orders::reasons($row);
                break;
            case 'cancel':
                if ($multi) Tracking::action($row, $number, 'cancel');
                else Orders::cancel($row, (int)$request->getPost('reason'));
                $message = 'Запрос отправлен. Проверьте статус отмены до возврата средств.';
                break;
            case 'refresh':
                $message = 'Статус Ozon — ' . Orders::statusTitle(Orders::refresh($row));
                break;
            case 'label':
                if (!$multi && ($row['STATE'] !== 'APPROVED' || strtolower((string)($row['REMOTE_STATUS'] ?? '')) !== 'ready_for_shipping')) {
                    throw new RuntimeException('Этикетка недоступна для этой отгрузки.');
                }
                $pdf = Api::label((int)$row['ACCOUNT_ID'], $multi ? $number : Orders::posting($row));
                if (!str_starts_with($pdf, '%PDF-')) {
                    throw new RuntimeException('Ozon не вернул этикетку в формате PDF.');
                }
                $APPLICATION->RestartBuffer();
                header('Content-Type: application/pdf');
                $suffix = $multi ? '-' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $number) : '';
                header('Content-Disposition: attachment; filename="ozon-' . $shipmentId . $suffix . '.pdf"');
                header('Cache-Control: private, no-store');
                header('X-Content-Type-Options: nosniff');
                echo $pdf;
                exit;
            default:
                throw new RuntimeException('Неизвестное действие.');
        }
        $updated = in_array($action, ['create', 'cancel', 'sync', 'approve', 'refresh','pick_save','recover'], true);
        if ($updated && !in_array($action, ['pick_save', 'recover'], true)) {
            Audit::write('ADMIN_' . strtoupper($action), (int)$row['ACCOUNT_ID'], $orderId);
        }
    }
    if (!$shipmentId && !$newOrder) {
        if ($gridList) {
            $grid = new AdminGrid($orderId ? 'ch_oz_by_order' : 'ch_oz_shipments', [
                ['id'=>'ORDER_ID', 'name'=>'ID заказа', 'default'=>true],
                ['id'=>'SHIPMENT_ID', 'name'=>'№ отгрузки', 'default'=>true],
                ['id'=>'STATE', 'name'=>'Состояние', 'type'=>'list', 'items'=>Orders::STATES, 'default'=>true],
                ['id'=>'ACCOUNT_ID', 'name'=>'ID кабинета'],
            ], AdminGrid::columns([
                'SHIPMENT_ID'=>'№ отгрузки', 'ORDER_ID'=>'ID заказа', 'UPDATED_AT'=>'Изменено',
                'OZON_NUMBER'=>'№ Ozon', 'STATE'=>'Состояние', 'REMOTE_STATUS'=>'Статус Ozon',
                'ADDRESS'=>'Адрес доставки', 'ACCOUNT_ID'=>'ID кабинета', 'POINT_ID'=>'Код ПВЗ',
            ], ['SHIPMENT_ID','ORDER_ID','UPDATED_AT','OZON_NUMBER','STATE','ACCOUNT_ID'], ['ACCOUNT_ID','POINT_ID']),
                ['SHIPMENT_ID'=>'DESC'], Shipments::PAGE_SIZE);
            $search = [];
            foreach (['FIND','STATE','ORDER_ID','SHIPMENT_ID','ACCOUNT_ID'] as $field) {
                $search[$field] = $grid->value($field);
            }
            $page = $grid->page();
            $list = Shipments::page($orderId, $page, $search, $grid->sort);
        } else {
            $list = Shipments::page($orderId, $page);
        }
        if ($orderId) {
            $candidates = Manage::candidates($orderId);
        }
    }
} catch (Throwable $e) {
    if ($request->isPost()) {
        Audit::write('ADMIN_OPERATION', (int)($row['ACCOUNT_ID'] ?? 0), $orderId, 'FAILED');
    }
    $error = in_array(get_class($e), [RuntimeException::class, DomainException::class], true)
        ? $e->getMessage() : 'Не удалось обработать запрос. Сверьте статус в Ozon и проверьте настройки модуля.';
}
if ($row && !$draft && $request->isPost()) {
    try {
        $fresh = Shipments::find($shipmentId);
        if (!$fresh || (int)$fresh['ORDER_ID'] !== $orderId) {
            throw new RuntimeException();
        }
        $row = $fresh;
        $multi = Tracking::multi($row);
    } catch (Throwable) {
        $row = null;
        $error = 'Не удалось обновить состояние. Проверьте кабинет Ozon перед повтором.';
    }
}
if (!$popup) {
    if (class_exists(AdminGrid::class)) AdminGrid::load();
    $APPLICATION->SetTitle($newOrder ? 'Выбор ПВЗ Ozon' : ($row ? 'Ozon Доставка · отгрузка №' . $shipmentId : 'Отправления Ozon'));
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';
    if (!$gridList) echo '<link rel="stylesheet" href="/local/modules/chestnov.ozondelivery/assets/admin-orders.css">';
    if ($courierOrder && $editable) {
        echo '<script defer src="/local/modules/chestnov.ozondelivery/assets/admin-orders.js"></script>';
    }
}
$state = static fn(array $data): string => empty($data['POINT_ID']) ? 'Выберите адрес' : (Orders::STATES[$data['STATE']] ?? 'Требуется проверка');
?>
<div class="<?= $grid ? 'ch-oz-shipment-grid' : 'ch-oz-orders' ?>" data-order-id="<?= $orderId ?>" data-shipment-id="<?= $shipmentId ?>" data-updated="<?= $updated ? 'Y' : 'N' ?>">
<?php if (!$popup && !$newOrder): ?>
    <?php if ($orderId || $shipmentId): ?><a class="adm-btn" href="<?= $esc($url()) ?>">Все отгрузки Ozon</a><?php endif; ?>
    <?php if ($orderId): ?>
        <a class="adm-btn" href="/bitrix/admin/sale_order_view.php?ID=<?= $orderId ?>&amp;lang=<?= $esc(LANGUAGE_ID) ?>">Заказ №<?= $orderId ?> в Битриксе</a>
    <?php endif; ?>
<?php elseif ($shipmentId): ?>
    <a href="<?= $esc($url()) ?>">← Отгрузки заказа №<?= $orderId ?></a>
<?php endif; ?>
<?php if ($error): ?><p role="alert" class="adm-info-message adm-info-message-red"><?= $esc($error) ?></p><?php endif; ?>
<?php if ($message): ?><p role="status" class="adm-info-message adm-info-message-green"><?= $esc($message) ?></p><?php endif; ?>
<?php if ($list): ?>
    <?php if (!$grid && $list['total']): ?><p>Найдено отгрузок — <?= (int)$list['total'] ?></p><?php endif; ?>
    <?php foreach ($candidates as $candidate): ?>
        <p><a href="<?= $esc($url(['order_id'=>$orderId, 'shipment_id'=>$candidate])) ?>">Отгрузка №<?= $candidate ?> · указать адрес Ozon</a></p>
    <?php endforeach; ?>
    <?php if ($grid): ?>
        <?php require __DIR__.'/ordergrid.php'; ?>
    <?php else: ?>
    <?php if (!$popup): ?>
    <form class="adm-toolbar-panel" method="get" action="/bitrix/admin/chestnov_ozon_orders.php">
        <input type="hidden" name="lang" value="<?= $esc(LANGUAGE_ID) ?>">
        <label>ID заказа Битрикса <input type="number" min="1" name="order_id" value="<?= $orderId ?: '' ?>"></label>
        <button type="submit" class="adm-btn">Найти</button>
    </form>
    <?php if ($list['rows']) require __DIR__ . '/batch.php'; ?>
    <?php endif; ?>
    <?php if (!$list['rows']): ?>
    <p class="adm-info-message">Отгрузки Ozon не найдены.</p>
    <?php else: ?>
    <div class="adm-list-table-wrap ch-oz-table"><table class="adm-list-table"><thead><tr class="adm-list-table-header"><td class="adm-list-table-cell">Заказ</td><td class="adm-list-table-cell">Отгрузка</td><td class="adm-list-table-cell">Адрес доставки</td><td class="adm-list-table-cell">Номер Ozon</td><td class="adm-list-table-cell">Состояние</td></tr></thead>
    <tbody>
    <?php foreach ($list['rows'] as $entry): ?>
        <tr class="adm-list-table-row"><td class="adm-list-table-cell"><?php if (!$popup): ?><input type="checkbox" form="ch-oz-batch" name="batch_selection[<?= (int)$entry['SHIPMENT_ID'] ?>]" value="<?= (int)$entry['REVISION'] ?>" aria-label="Выбрать отгрузку №<?= (int)$entry['SHIPMENT_ID'] ?>"><?php endif; ?> №<?= (int)$entry['ORDER_ID'] ?></td>
            <td class="adm-list-table-cell"><a href="<?= $esc($url(['shipment_id' => (int)$entry['SHIPMENT_ID']])) ?>">№<?= (int)$entry['SHIPMENT_ID'] ?> · Открыть</a></td>
            <td class="adm-list-table-cell"><?= $esc($entry['ADDRESS'] ?: $entry['POINT_ID']) ?></td>
            <td class="adm-list-table-cell"><?= $esc($entry['OZON_NUMBER'] ?: '—') ?></td><td class="adm-list-table-cell"><?= $esc($state($entry)) ?>
                <?php if (!empty($entry['REMOTE_STATUS'])): ?><br><?= $esc(Orders::statusTitle($entry['REMOTE_STATUS'])) ?><?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php if ($list['page'] > 1): ?><a href="<?= $esc($url(['order_id' => $orderId, 'page' => $list['page'] - 1])) ?>">← Назад</a><?php endif; ?>
    Страница <?= $list['page'] ?><?= $list['total'] === null ? '' : ' из ' . $list['pages'] ?>
    <?php if ($list['page'] < $list['pages']): ?><a href="<?= $esc($url(['order_id' => $orderId, 'page' => $list['page'] + 1])) ?>">Вперёд →</a><?php endif; ?>
    <?php endif; ?>
    <?php endif; ?>
<?php elseif ($row || $newOrder):
    $business = ($row['MODE'] ?? '') === 'business';
    $tracking = Tracking::data($row ?? []);
    $postings = $tracking['numbers'];
    $begin = static function (string $operation, string $posting = '') use ($row, $shipmentId, $esc, $url) {
        echo '<form method="post" data-operation="' . $esc($operation) . '" action="' . $esc($url(['shipment_id' => $shipmentId, 'order_id'=>(int)($row['ORDER_ID'] ?? 0)])) . '">',
            bitrix_sessid_post(),
            '<input type="hidden" name="shipment_id" value="', $shipmentId, '">',
            '<input type="hidden" name="revision" value="', (int)($row['REVISION'] ?? 0), '">',
            '<input type="hidden" name="operation" value="', $esc($operation), '">';
        if ($posting !== '') echo '<input type="hidden" name="posting" value="', $esc($posting), '">';
    };
    $finish = static function (string $caption, string $confirm = '') use ($esc) {
        if ($confirm !== '') {
            echo '<label><input type="checkbox" name="confirm" value="Y" required> ', $esc($confirm), '</label>';
        }
        echo '<button type="submit" class="adm-btn">', $esc($caption), '</button></form>';
    };
    $actionButton = static function (string $operation, string $caption, string $posting = '') use ($begin, $finish) {
        $begin($operation, $posting);
        $finish($caption);
    };
?>
    <?php if (!$newOrder): ?>
    <div class="adm-detail-content ch-oz-card">
        <div class="ch-oz-card-title"><strong>Отгрузка №<?= $shipmentId ?></strong>
            <span class="ch-oz-state"><?= $esc($state($row)) ?></span>
        </div>
        <?php if (!empty($row['POINT_ID'])): ?>
        <p>Кабинет №<?= (int)$row['ACCOUNT_ID'] ?> · <?= $courierOrder ? 'Курьер Ozon' : 'ПВЗ '.$esc($row['POINT_ID']).' · '.$esc($row['NAME']) ?></p>
        <p><?= $esc($row['ADDRESS']) ?> <?= $esc($row['ETA']) ?></p>
        <?php else: ?><p>До отправки проверьте адрес доставки.</p><?php endif; ?>
        <?php if ($row['OZON_NUMBER']): ?>
            <p>Заказ Ozon <strong>№<?= $esc($row['OZON_NUMBER']) ?></strong></p>
            <?php if ($postings): require __DIR__.'/postings.php'; endif; ?>
            <?php if (!empty($row['REMOTE_STATUS'])): ?><p>Последний статус Ozon · <?= $esc(Orders::statusTitle($row['REMOTE_STATUS'])) ?></p><?php endif; ?>
            <?php if (!empty($row['DELIVERY_AT'])): ?><p>Дата доставки по данным Ozon · <?= $esc($row['DELIVERY_AT']) ?></p><?php endif; ?>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if ($newOrder || ($editable && !$preview && $row['STATE'] === 'READY')): ?>
        <?php require __DIR__ . '/picker.php'; ?>
    <?php endif; ?>
    <?php if ($newOrder || empty($row['POINT_ID'])): ?>
    <?php elseif (!$editable): ?>
        <p>Доступен просмотр отправления.</p>
        <?php if ($business && $row['STATE'] === 'APPROVED' && strtolower((string)($row['REMOTE_STATUS'] ?? '')) === 'ready_for_shipping') {
            $actionButton('label', 'Скачать этикетку PDF');
        } ?>
    <?php elseif ($preview):
        $buyer = $preview['recipient']; ?>
        <h3>Проверьте получателя и состав отгрузки</h3>
        <p><?= $esc($buyer['last_name'] . ' ' . $buyer['first_name']) ?> · <?= $esc($buyer['phone']) ?> <?= $esc($buyer['email'] ?? '') ?></p>
        <table class="adm-list-table"><thead><tr class="adm-list-table-header"><td class="adm-list-table-cell"><?= $preview['parcel'] ? 'Товар' : 'Артикул Ozon' ?></td><td class="adm-list-table-cell">Кол-во</td><td class="adm-list-table-cell">Цена за единицу</td></tr></thead><tbody>
        <?php foreach ($preview['items'] as $item): ?>
            <tr class="adm-list-table-row"><td class="adm-list-table-cell"><?= $esc($item['description'] ?? $item['offer_id']) ?></td><td class="adm-list-table-cell"><?= (int)$item['quantity'] ?></td>
                <td class="adm-list-table-cell"><?= number_format((float)$item['price']['units'] + (int)$item['price']['nanos'] / 1e9, 2, ',', ' ') ?> ₽</td></tr>
        <?php endforeach; ?></tbody></table>
        <p>Стоимость доставки в заказе · <?= number_format($preview['price'], 2, ',', ' ') ?> ₽</p>
        <?php if ($parcel = $preview['parcel']):
            $money = static function ($amount) use ($esc) {
                if (!is_array($amount)) {
                    return $esc($amount);
                }
                $value = $amount['amount'] ?? ((float)($amount['units'] ?? 0) + (int)($amount['nanos'] ?? 0) / 1e9);
                return $esc($value . ' ' . ($amount['currency_code'] ?? 'RUB'));
            }; ?>
            <div class="adm-detail-content ch-oz-card">
                <strong>Проверьте размеры с учётом упаковки</strong>
                <?php foreach ($parcel['boxes'] as $part): $box = $part['dimensions']; ?>
                <p><b>Посылка №<?= (int)$part['request_id'] ?></b> · <?= $esc($part['description']) ?></p>
                <p><?= (int)$box['length_mm'] ?> × <?= (int)$box['width_mm'] ?> × <?= (int)$box['height_mm'] ?> мм · <?= (int)$box['weight_g'] ?> г</p>
                <p>Объявленная стоимость · <?= $money($part['declared_value']) ?></p>
                <?php if (!empty($part['cutoff_at'])): ?><p>Передать в Ozon до <?= $esc($part['cutoff_at']) ?></p><?php endif; ?>
                <?php endforeach; ?>
                <?php if ($parcel['cost'] !== null): ?><p>Расчёт Ozon за доставку · <?= $money($parcel['cost']) ?></p><?php endif; ?>
                <?php if ($parcel['insurance'] !== null): ?><p>Расчёт Ozon за страхование · <?= $money($parcel['insurance']) ?></p><?php endif; ?>
                <?php if ($parcel['eta']): ?><p>Ожидаемый срок доставки · <?= $esc($parcel['eta']) ?></p><?php endif; ?>
            </div>
        <?php endif; ?>
        <?php $begin('create'); ?>
        <input type="hidden" name="digest" value="<?= $esc($preview['fingerprint']) ?>">
        <?php $finish('Создать заказ в Ozon', 'Подтверждаю отправку отгрузки №' . $shipmentId . ' с этими данными в Ozon.'); ?>
    <?php elseif (is_array($reasons)):
        $begin('cancel', $multi ? $number : '');
        if (!$business): ?>
            <label>Причина отмены <select name="reason" required><option value="">Выберите причину</option>
                <?php foreach ($reasons as $id => $title): ?><option value="<?= (int)$id ?>"><?= $esc($title) ?></option><?php endforeach; ?>
            </select></label>
        <?php endif;
        $finish('Отменить в Ozon', $multi ? 'Подтверждаю отмену только посылки №'.$number : 'Подтверждаю отмену заказа Ozon №' . $row['OZON_NUMBER'] . ' со всеми отправлениями.'); ?>
    <?php elseif ($showApproval):
        $begin('approve', $multi ? $number : '');
        $finish('Подтвердить сборку', 'Отправление ' . ($multi ? $number : Orders::posting($row)) . ' собрано и готово к передаче.');
    elseif ($row['STATE'] === 'READY'):
        if (!$choice && $found === null && !($courierOrder && $action === 'pick_check')):
            $actionButton('preview', 'Проверить и подготовить заказ');
        endif;
    elseif (Manage::canRecover($row)):
        $begin('recover'); ?>
        <h3>Восстановление связи с Ozon</h3>
        <p>Сверьте заказ в кабинете Ozon. Повторной отправки не будет.</p>
        <label>Номер заказа Ozon <input name="ozon_number" required maxlength="100" autocomplete="off"></label>
        <?php if ($business): ?>
            <label>Номера всех посылок через запятую <input name="posting" required maxlength="10200" autocomplete="off"></label>
        <?php else: ?>
            <p class="adm-info-message adm-info-message-red">Сверьте номер, получателя, товары и адрес доставки в Seller вручную. Модуль не может проверить принадлежность номера автоматически.</p>
        <?php endif;
        $finish('Привязать заказ', 'Сверил данные заказа Ozon с отгрузкой №' . $shipmentId . ' и подтверждаю привязку.');
    else:
        if ($row['STATE'] === 'MULTI') $actionButton('sync', 'Записать номер в отгрузку');
        if (in_array($row['STATE'], ['CREATED', 'APPROVED'], true)) {
            $actionButton('sync', 'Записать номер в отгрузку');
            if ($business && $row['STATE'] === 'CREATED' && Orders::canCancel($row)) {
                $actionButton('confirm_approve', 'Сборка');
            }
            if ($business && $row['STATE'] === 'APPROVED' && strtolower((string)($row['REMOTE_STATUS'] ?? '')) === 'ready_for_shipping') {
                $actionButton('label', 'Скачать этикетку PDF');
            }
            if (Orders::canCancel($row)) {
                $actionButton('reasons', 'Перейти к отмене');
            }
        }
        if (Orders::canRefresh($row)) {
            $actionButton('refresh', !$business && $row['STATE'] === 'CANCELLING' ? 'Проверить статус отмены' : 'Проверить отправление');
        }
    endif; ?>
    <?php if ($preview || is_array($reasons) || $showApproval): ?>
        <a class="adm-btn ch-oz-back" href="<?= $esc($url(['shipment_id' => $shipmentId, 'order_id'=>$orderId])) ?>">Вернуться без изменений</a>
    <?php endif; ?>
    <?php if (!empty($row['OZON_NUMBER'])): ?>
        <p class="ch-oz-footnote">После подтверждения отмены в Ozon модуль может обновить статус по правилам магазина. Отмену заказа Битрикса и возврат средств оформляйте отдельно.</p>
    <?php endif; ?>
<?php endif; ?>
</div>
<?php
if ($popup) {
    exit;
}
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
