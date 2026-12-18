<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\Context;
use Bitrix\Main\Page\Asset;
use Bitrix\Sale\Order;
use Bitrix\Sale\Shipment;
use RuntimeException;
use Throwable;

final class Orders
{
    public const STATES = [
        'READY' => 'Ожидает проверки',
        'CREATING' => 'Создание начато. Если номер не появился, сверьтесь с Ozon',
        'UNCERTAIN' => 'Нет подтверждения создания. Сверьте заказ в Ozon',
        'CREATED' => 'Заказ создан',
        'APPROVING' => 'Проверить подтверждение сборки',
        'APPROVED' => 'Сборка подтверждена',
        'CANCELLING' => 'Ожидаем подтверждения отмены',
        'CANCELLED' => 'Отмена подтверждена Ozon',
        'DELIVERED' => 'Доставлено',
        'MULTI' => 'Несколько посылок',
        'PARTIAL' => 'Часть доставлена, часть отменена',
    ];

    private const POSTING_STATUSES = [
        'unknown' => 'Статус не определён',
        'created' => 'Отправление создано',
        'forming' => 'Идёт сборка',
        'forming_failed' => 'Ошибка сборки',
        'ready_for_shipping' => 'Готово к отгрузке',
        'in_container' => 'В грузоместе',
        'acceptance_in_progress' => 'Идёт приёмка',
        'on_way' => 'В пути',
        'not_accepted_to_delivery' => 'Не принято в сортировочном центре',
        'in_delivery_point' => 'В пункте выдачи',
        'in_courier_service' => 'У курьера',
        'delivered' => 'Доставлено',
        'canceled' => 'Отменено',
    ];
    private const CANCELLATION_STATUSES = ['Подтверждена', 'Отклонена', 'На подтверждении', 'Ожидает обработки'];

    public static function onAdminContextMenuShow(&$items): void
    {
        global $APPLICATION;
        $page = basename($APPLICATION->GetCurPage());
        if (!is_array($items) || !in_array($page, ['sale_order_view.php', 'sale_order_edit.php', 'sale_order_create.php'], true)) {
            return;
        }
        try {
            if (!Access::canUse()) {
                return;
            }
            $id = (int)Context::getCurrent()->getRequest()->getQuery('ID');
            $new = $page === 'sale_order_create.php' || ($page === 'sale_order_edit.php' && $id < 1);
            if ($new) {
                if (!Access::canWrite()) {
                    return;
                }
                $query = '&new_order=Y';
            } else {
                if ($id < 1 || !Access::canView($id)) {
                    return;
                }
                $rows = Shipments::page($id, 1)['rows'];
                if (!$rows && !Manage::candidates($id)) {
                    return;
                }
                $query = '&order_id=' . $id . (count($rows) === 1 ? '&shipment_id=' . (int)$rows[0]['SHIPMENT_ID'] : '');
            }
            $assets = Asset::getInstance();
            $assets->addCss('/local/modules/chestnov.ozondelivery/assets/admin-orders.css');
            $assets->addJs('/local/modules/chestnov.ozondelivery/assets/admin-orders.js');
            $items[] = [
                'TEXT' => $new ? 'Выбрать ПВЗ Ozon' : 'Ozon Доставка',
                'TITLE' => $new ? 'Выбрать пункт выдачи Ozon для нового заказа' : 'Управление отправлениями Ozon для заказа №' . $id,
                'LINK' => '/bitrix/admin/chestnov_ozon_orders.php?lang=' . rawurlencode(LANGUAGE_ID)
                    . $query . '&from_order=Y',
            ];
        } catch (Throwable) {
            // A missing module table must never interrupt the standard sale order screen.
        }
    }

    private static function shipment(array $row): array
    {
        $order = Order::load((int)$row['ORDER_ID']);
        $shipment = $order?->getShipmentCollection()->getItemById((int)$row['SHIPMENT_ID']);
        if (!$shipment instanceof Shipment || $shipment->isSystem()
            || Checkout::accountId($shipment) !== (int)$row['ACCOUNT_ID']) {
            throw new RuntimeException('Отгрузка отсутствует или служба доставки изменилась.');
        }
        return [$order, $shipment];
    }

    private static function recipient(Order $order, array $row): array
    {
        $props = $order->getPropertyCollection();
        $read = static fn($prop) => $prop && is_scalar($prop->getValue()) ? trim((string)$prop->getValue()) : '';
        $get = static fn(string $code) => $read($props->getItemByOrderPropertyCode($code));
        $phone = Phone::normalize($read($props->getPhone()) ?: ($get('PHONE') ?: $row['PHONE']));
        $first = $get('FIRST_NAME') ?: $get('NAME');
        $last = $get('LAST_NAME');
        if (!$first || !$last) {
            $fio = $get('FIO') ?: $read($props->getPayerName());
            [$last, $first] = array_pad(preg_split('/\s+/u', $fio, 3) ?: [], 2, '');
        }
        if (!$first || !$last || !$phone) {
            throw new RuntimeException('Заполните имя, фамилию и телефон получателя в заказе.');
        }
        $recipient = ['first_name' => $first, 'last_name' => $last, 'phone' => $phone];
        $email = $read($props->getUserEmail()) ?: $get('EMAIL');
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $recipient['email'] = $email;
        }
        return $recipient;
    }

    private static function prepare(array $row): array
    {
        if ($row['STATE'] !== 'READY' || !empty($row['OZON_NUMBER'])) {
            throw new RuntimeException('Создание для этой отгрузки уже запрашивали.');
        }
        if (empty($row['POINT_ID'])) {
            throw new RuntimeException('Укажите адрес доставки или ПВЗ Ozon для этой отгрузки.');
        }
        [$order, $shipment] = self::shipment($row);
        if ($order->isCanceled() || $shipment->getField('CANCELED') === 'Y' || $shipment->getField('DEDUCTED') === 'Y'
            || trim((string)$shipment->getField('TRACKING_NUMBER')) !== '') {
            throw new RuntimeException('Проверьте отмену заказа, состояние отгрузки и существующий трек-номер.');
        }
        if ($order->getCurrency() !== 'RUB' || !$order->isPaid()
            || round((float)$order->getSumPaid(), 2) < round((float)$order->getPrice(), 2)) {
            throw new RuntimeException('Для создания заказа в Ozon необходима полная оплата в рублях.');
        }
        $accountId = (int)$row['ACCOUNT_ID'];
        $account = Accounts::get($accountId);
        $mode = $account['MODE'] ?? 'seller';
        $items = Cargo::fromShipment($shipment, $accountId);
        $recipient = self::recipient($order, $row);
        $price = (float)$shipment->getPrice();
        $destination = str_starts_with($row['POINT_ID'], 'courier-') ? Courier::fromRow($row) : null;
        if (($destination !== null) !== Manage::isCourier($shipment)) {
            throw new RuntimeException('Способ доставки изменился. Проверьте адрес.');
        }
        $checkout = Delivery::checkout($accountId, $items, $row['POINT_ID'], $recipient['phone'], $destination);
        $checkout['map_point_id'] = $row['POINT_ID'];
        $checkout['shipment_id'] = (int)$row['SHIPMENT_ID'];
        if (!empty($checkout['email_required']) && empty($recipient['email'])) {
            throw new RuntimeException('Для этого заказа Ozon требует корректный email покупателя.');
        }
        $payload = Delivery::createPayload((int)$row['ORDER_ID'], $items, $checkout, $recipient, $price);
        $parcel = $mode === 'business' ? [
            'boxes' => $payload['postings'],
            'dimensions' => $payload['postings'][0]['dimensions'],
            'declared' => $payload['postings'][0]['declared_value'],
            'cutoff' => $payload['postings'][0]['cutoff_at'] ?? '',
            'cost' => $checkout['cost'] ?? null,
            'insurance' => $checkout['insurance'] ?? null,
            'eta' => $checkout['eta'] ?? '',
        ] : null;
        $fingerprint = hash('sha256', json_encode([$row['REVISION'], $accountId, $mode, $row['POINT_ID'],
            $items, $price, $recipient, $payload, $parcel], JSON_THROW_ON_ERROR));
        return compact('items', 'price', 'recipient', 'mode', 'payload', 'fingerprint', 'account', 'parcel');
    }

    /** Only the digest returns with the form. Rebuild all monetary fields server-side. */
    public static function preview(array $row): array
    {
        $data = self::prepare($row);
        unset($data['payload'], $data['account']);
        return $data;
    }

    private static function uuid(string $seller, array $row): string
    {
        $seed = implode('/', ['chestnov.ozondelivery', $seller, $row['ORDER_ID'], $row['SHIPMENT_ID']]);
        $hex = sha1(hex2bin('6ba7b8119dad11d180b400c04fd430c8') . $seed);
        $hex[12] = '5';
        $hex[16] = dechex((hexdec($hex[16]) & 3) | 8);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(substr($hex, 0, 32), 4));
    }

    public static function create(array $row, string $confirmation): string
    {
        $data = self::prepare($row);
        if (!hash_equals($data['fingerprint'], $confirmation)) {
            throw new RuntimeException('Данные заказа или условия Ozon изменились. Проверьте их заново.');
        }
        $business = $data['mode'] === 'business';
        $uuid = $business ? self::uuid((string)$data['account']['SELLER_ID'], $row) : null;
        $count = $business ? count($data['payload']['postings']) : 0;
        $claimData = ['MODE' => $data['mode'], 'FINGERPRINT' => $confirmation];
        if ($business) {
            $claimData['POSTINGS'] = json_encode(['expected'=>$count], JSON_THROW_ON_ERROR);
        }
        $claim = Shipments::change($row, 'CREATING', $claimData);
        try {
            $result = $business
                ? Api::post((int)$row['ACCOUNT_ID'], '/v1/order/create', $data['payload'], $uuid)
                : Api::post((int)$row['ACCOUNT_ID'], '/v2/order/create', $data['payload']);
            $number = trim((string)($result['order_number'] ?? ''));
            if (!self::validNumber($number) || !empty($result['error'])) {
                throw new RuntimeException('Ответ не содержит подтверждённого номера заказа.');
            }
            if ($business) {
                $byId = [];
                foreach ($result['postings'] ?? [] as $part) {
                    $index = (int)($part['request_id'] ?? ($count === 1 ? 1 : 0));
                    $expected = $data['payload']['postings'][$index - 1] ?? null;
                    if (!$expected || isset($byId[$index]) || !self::validNumber($part['posting_number'] ?? null)
                        || (!empty($part['posting_external_id']) && $expected['posting_external_id'] !== $part['posting_external_id'])) {
                        throw new RuntimeException('Некорректный номер посылки.');
                    }
                    $byId[$index] = $part['posting_number'];
                }
                if (count(array_unique($byId)) !== $count) {
                    throw new RuntimeException('Ozon вернул не все номера посылок.');
                }
                ksort($byId);
            }
        } catch (Throwable $e) {
            // A timeout or HTTP 200 without a number is ambiguous. Do not retry a write.
            if ($e instanceof RuntimeException && in_array($e->getCode(), [400, 401, 403, 422], true)) {
                Shipments::change($claim, 'READY');
                throw $e;
            }
            Shipments::change($claim, 'UNCERTAIN');
            throw new RuntimeException('Ozon не подтвердил номер заказа. Повтор заблокирован. Сверьте заказ в кабинете Ozon.');
        }
        $postings = [];
        foreach (($result['postings'] ?? []) as $posting) {
            if (!$business && is_string($posting) && $posting !== '') {
                $postings[] = $posting;
            } elseif (is_array($posting) && !empty($posting['posting_number'])) {
                $postings[] = (string)$posting['posting_number'];
            }
        }
        if ($business) {
            $postings = array_values($byId);
        }
        $saved = Shipments::change($claim, $count > 1 ? 'MULTI' : 'CREATED', [
            'OZON_NUMBER' => $number, 'POSTINGS' => json_encode(array_values(array_unique($postings)), JSON_THROW_ON_ERROR),
        ]);
        self::syncTracking($saved);
        return $number;
    }

    /** Local retry only. Never submit to Ozon again if saving the Bitrix order failed. */
    public static function syncTracking(array $row): void
    {
        if (empty($row['OZON_NUMBER']) || in_array($row['STATE'], ['CANCELLED', 'CANCELLING'], true)) {
            throw new RuntimeException('Нет действующего номера для записи.');
        }
        [$order, $shipment] = self::shipment($row);
        $tracking = trim((string)$shipment->getField('TRACKING_NUMBER'));
        if ($tracking === $row['OZON_NUMBER']) {
            return;
        }
        if ($tracking !== '') {
            throw new RuntimeException('В отгрузке уже записан другой номер. Заказ Ozon сохранён в модуле.');
        }
        $change = $shipment->setField('TRACKING_NUMBER', $row['OZON_NUMBER']);
        if (!$change->isSuccess() || $change->getWarningMessages()) {
            throw new RuntimeException('Не удалось установить трек-номер. Повторите запись номера.');
        }
        $save = $order->save();
        if (!$save->isSuccess() || $save->getWarningMessages()) {
            throw new RuntimeException('Заказ Ozon создан. Проверьте запись номера в отгрузке Битрикса.');
        }
    }

    public static function posting(array $row): string
    {
        $numbers = json_decode((string)($row['POSTINGS'] ?? ''), true);
        if ($row['MODE'] !== 'business' || !is_array($numbers) || count($numbers) !== 1
            || !self::validNumber($numbers[0] ?? null)) {
            throw new RuntimeException('Нет единственного номера отправления Ozon для этой операции.');
        }
        return (string)$numbers[0];
    }

    private static function validNumber(mixed $number): bool
    {
        return is_string($number) && preg_match('/^[a-zA-Z0-9._\/-]{1,100}$/D', $number) === 1;
    }

    public static function isTerminal(array $row): bool
    {
        return in_array($row['STATE'], ['CANCELLED', 'DELIVERED', 'PARTIAL'], true)
            || in_array(strtolower((string)($row['REMOTE_STATUS'] ?? '')), ['delivered','canceled','cancelled','partially_delivered','Подтверждена'], true);
    }

    public static function canCancel(array $row): bool
    {
        return !empty($row['OZON_NUMBER']) && in_array($row['STATE'], ['CREATED', 'APPROVED'], true)
            && !self::isTerminal($row)
            && !in_array(strtolower((string)($row['REMOTE_STATUS'] ?? '')), ['in_courier_service', 'unknown','partial_delivery'], true);
    }

    public static function canRefresh(array $row): bool
    {
        return !empty($row['OZON_NUMBER']) && !self::isTerminal($row)
            && ($row['STATE'] === 'CANCELLING' || ($row['MODE'] === 'seller' && $row['STATE'] === 'CREATED')
                || ($row['MODE'] === 'business' && in_array($row['STATE'], ['CREATED', 'APPROVING', 'APPROVED','MULTI'], true)));
    }

    private static function actionable(array $row): void
    {
        if (!self::canCancel($row)) {
            throw new RuntimeException('Действие недоступно при текущем состоянии отправления.');
        }
    }

    public static function approve(array $row): void
    {
        self::actionable($row);
        $posting = self::posting($row);
        if ($row['STATE'] !== 'CREATED') {
            throw new RuntimeException('Сборка уже подтверждена.');
        }
        $claim = Shipments::change($row, 'APPROVING');
        try {
            Api::post((int)$row['ACCOUNT_ID'], '/v1/posting/approve', ['posting_number' => $posting]);
        } catch (RuntimeException $error) {
            if (in_array($error->getCode(), [400, 401, 403, 422], true)) {
                Shipments::change($claim, 'CREATED');
            }
            throw $error;
        }
        // A successful HTTP response only starts assembly. Wait for ready_for_shipping.
    }

    public static function reasons(array $row): array
    {
        self::actionable($row);
        if ($row['MODE'] === 'business') {
            self::posting($row);
            return [];
        }
        $id = (int)$row['ACCOUNT_ID'];
        $request = ['order_number' => $row['OZON_NUMBER']];
        $check = Api::post($id, '/v1/order/cancel/check', $request);
        if (($check['cancellable'] ?? null) !== true) {
            throw new RuntimeException('Сейчас Ozon не разрешает отмену.');
        }
        $reply = Api::post($id, '/v1/cancel-reason/list-by-order', $request);
        $reasons = [];
        foreach (($reply['reasons'] ?? []) as $reason) {
            $key = (int)($reason['id'] ?? 0);
            if ($key > 0) {
                $reasons[$key] = (string)($reason['name'] ?? ('№ ' . $key));
            }
        }
        if (!$reasons) {
            throw new RuntimeException('Ozon не вернул доступных причин отмены.');
        }
        return $reasons;
    }

    public static function cancel(array $row, int $reason): void
    {
        $reasons = self::reasons($row);
        $details = [];
        if ($row['MODE'] === 'business') {
            $path = '/v1/posting/cancel';
            $data = ['posting_number' => self::posting($row)];
            // An open confirmation form can outlive the last poll and even the delivery.
            $remote = self::readStatus((int)$row['ACCOUNT_ID'], $data['posting_number']);
            [$state, $details] = self::verifiedStatus($row, $remote);
            if ($state !== $row['STATE'] || !self::canCancel($details + $row)) {
                Shipments::change($row, $state, $details);
                throw new RuntimeException('Статус отправления изменился. Проверьте его перед отменой.');
            }
        } else {
            if (!isset($reasons[$reason])) {
                throw new RuntimeException('Выберите действующую причину отмены Ozon.');
            }
            $path = '/v1/order/cancel';
            $data = ['order_number' => $row['OZON_NUMBER'], 'reason_id' => $reason];
        }
        $claim = Shipments::change($row, 'CANCELLING', $details);
        try {
            $response = Api::post((int)$row['ACCOUNT_ID'], $path, $data);
            if (($response['result'] ?? $response['success'] ?? null) === false) {
                throw new RuntimeException('Ozon отказал в отмене.', 422);
            }
        } catch (Throwable $e) {
            if ($e instanceof RuntimeException && in_array($e->getCode(), [400, 401, 403, 422], true)) {
                Shipments::change($claim, $row['STATE']);
                throw $e;
            }
            throw new RuntimeException('Не получен ответ на отмену. Уточните статус в Ozon.');
        }
    }

    public static function statusTitle(string $status): string
    {
        return self::POSTING_STATUSES[strtolower($status)] ?? (in_array($status, self::CANCELLATION_STATUSES, true)
            ? $status : SellerTracking::title($status));
    }

    public static function stateForStatus(string $mode, string $status, string $state = 'CREATED'): string
    {
        if ($mode === 'seller') {
            return match ($status) {
                'delivered'=>'DELIVERED', 'cancelled'=>'CANCELLED', 'partially_delivered'=>'PARTIAL',
                'Подтверждена' => 'CANCELLED',
                'Отклонена' => 'CREATED',
                'На подтверждении', 'Ожидает обработки' => 'CANCELLING',
                default => throw new RuntimeException('Неизвестный статус отмены Ozon.'),
            };
        }
        $code = strtolower($status);
        if ($mode !== 'business' || !isset(self::POSTING_STATUSES[$code])) {
            throw new RuntimeException('Неизвестный статус отправления Ozon.');
        }
        // A delivery can complete while a cancellation request is still pending.
        if ($code === 'delivered' || $code === 'canceled') {
            return $code === 'delivered' ? 'DELIVERED' : 'CANCELLED';
        }
        if ($state === 'CANCELLING') {
            return $state;
        }
        return match ($code) {
            'forming_failed' => 'CREATED',
            'forming' => 'APPROVING',
            'created', 'unknown' => $state,
            default => 'APPROVED',
        };
    }

    /** Seller exposes cancellation progress here, not the delivery state of a mixed FBO/FBS order. */
    public static function readStatus(int $accountId, string $number): array
    {
        if (!self::validNumber($number)) {
            throw new RuntimeException('Проверьте номер Ozon.');
        }
        $mode = Accounts::get($accountId)['MODE'];
        if ($mode === 'business') {
            return self::readPostings($accountId, [$number])[$number]
                ?? throw new RuntimeException('Ozon не вернул данные указанного отправления.');
        }
        if ($mode !== 'seller') {
            throw new RuntimeException('Неизвестный тип кабинета Ozon.');
        }
        $reply = Api::post($accountId, '/v1/order/cancel/status', ['order_number' => $number]);
        $status = $reply['state'] ?? null;
        if (!in_array($status, self::CANCELLATION_STATUSES, true)) {
            throw new RuntimeException('Статус отмены Ozon не получен.');
        }
        return ['status' => $status, 'delivery_at' => '', 'order_number' => $number];
    }

    /** @internal One Delivery API call per account. Do not retain addresses or recipient data. */
    public static function readPostings(int $accountId, array $numbers): array
    {
        if (!$numbers || count($numbers) > 100 || array_filter($numbers, [self::class, 'validNumber']) !== $numbers) {
            throw new RuntimeException('Проверьте список отправлений Ozon.');
        }
        $numbers = array_values(array_unique($numbers));
        $reply = Api::post($accountId, '/v1/posting/info', ['posting_numbers' => $numbers]);
        $result = $seen = [];
        foreach (is_array($reply['postings'] ?? null) ? $reply['postings'] : [] as $item) {
            $number = $item['posting_number'] ?? null;
            if (!in_array($number, $numbers, true)) {
                continue;
            }
            if (isset($seen[$number])) {
                unset($result[$number]);
                continue;
            }
            $seen[$number] = true;
            $status = $item['status'] ?? null;
            $deliveryAt = $item['delivery_at'] ?? '';
            if (!is_string($status) || !isset(self::POSTING_STATUSES[strtolower($status)])
                || !self::validNumber($item['order_number'] ?? null)
                || !is_string($deliveryAt) || strlen($deliveryAt) > 80
                || ($deliveryAt !== '' && !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)$/D', $deliveryAt))) {
                continue;
            }
            $point = $item['delivery']['delivery_point_id'] ?? '';
            $result[$number] = [
                'status' => strtolower($status), 'delivery_at' => $deliveryAt,
                'order_number' => $item['order_number'], 'posting_number' => $number,
                'posting_external_id' => is_string($item['posting_external_id'] ?? null) ? $item['posting_external_id'] : '',
                'order_external_id' => is_string($item['order_external_id'] ?? null) ? $item['order_external_id'] : '',
                'delivery_point_id' => is_scalar($point) ? (string)$point : '',
            ];
        }
        return $result;
    }

    private static function verifiedStatus(array $row, array $remote): array
    {
        if (!self::canRefresh($row) || ($remote['order_number'] ?? null) !== $row['OZON_NUMBER']
            || ($row['MODE'] === 'business' && ($remote['posting_number'] ?? null) !== self::posting($row))) {
            throw new RuntimeException('Ответ Ozon не соответствует текущей отгрузке.');
        }
        $status = $remote['status'];
        $state = self::stateForStatus($row['MODE'], $status, $row['STATE']);
        $details = ['REMOTE_STATUS' => $status];
        if ($row['MODE'] === 'business' && $remote['delivery_at'] !== '') {
            $details['DELIVERY_AT'] = $remote['delivery_at'];
        }
        return [$state, $details];
    }

    /** @internal Update the module binding using its original revision. No Sale or payment changes. */
    public static function applyStatus(array $row, array $remote): bool
    {
        [$state, $details] = self::verifiedStatus($row, $remote);
        if ($state === $row['STATE'] && !array_diff_assoc($details, $row)) {
            return false;
        }
        $updated = Shipments::change($row, $state, $details);
        StatusMap::schedule($updated);
        return true;
    }

    public static function refresh(array $row): string
    {
        if (!self::canRefresh($row)) {
            throw new RuntimeException('Проверка недоступна при текущем состоянии отправления.');
        }
        if ($row['MODE'] === 'seller' && $row['STATE'] === 'CREATED') {
            Tracking::seller($row);
            return (string)Shipments::find((int)$row['SHIPMENT_ID'])['REMOTE_STATUS'];
        }
        if ($row['STATE'] === 'MULTI') {
            $info = self::readPostings((int)$row['ACCOUNT_ID'], Tracking::data($row)['numbers']);
            Tracking::business($row, $info);
            return (string)Shipments::find((int)$row['SHIPMENT_ID'])['REMOTE_STATUS'];
        }
        $number = $row['MODE'] === 'business' ? self::posting($row) : $row['OZON_NUMBER'];
        $remote = self::readStatus((int)$row['ACCOUNT_ID'], $number);
        self::applyStatus($row, $remote);
        return $remote['status'];
    }
}
