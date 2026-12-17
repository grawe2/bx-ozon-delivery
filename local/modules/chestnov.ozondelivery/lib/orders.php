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
    ];

    public static function onAdminContextMenuShow(&$items): void
    {
        global $APPLICATION, $USER;
        if (!is_array($items) || !$USER || !$USER->IsAdmin()
            || !in_array(basename($APPLICATION->GetCurPage()), ['sale_order_view.php', 'sale_order_edit.php'], true)) {
            return;
        }
        try {
            $id = (int)Context::getCurrent()->getRequest()->getQuery('ID');
            if ($id < 1) {
                return;
            }
            $rows = Shipments::page($id, 1)['rows'];
            if (!$rows) {
                return;
            }
            $assets = Asset::getInstance();
            $assets->addCss('/local/modules/chestnov.ozondelivery/assets/admin-orders.css');
            $assets->addJs('/local/modules/chestnov.ozondelivery/assets/admin-orders.js');
            $items[] = [
                'TEXT' => 'Ozon Доставка',
                'TITLE' => 'Управление отправлениями Ozon для заказа №' . $id,
                'LINK' => '/bitrix/admin/chestnov_ozon_orders.php?lang=' . rawurlencode(LANGUAGE_ID)
                    . '&order_id=' . $id . (count($rows) === 1 ? '&shipment_id=' . (int)$rows[0]['SHIPMENT_ID'] : '')
                    . '&from_order=Y',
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
        $checkout = Delivery::checkout($accountId, $items, $row['POINT_ID'], $recipient['phone']);
        $checkout['map_point_id'] = $row['POINT_ID'];
        $checkout['shipment_id'] = (int)$row['SHIPMENT_ID'];
        if (!empty($checkout['email_required']) && empty($recipient['email'])) {
            throw new RuntimeException('Для этого заказа Ozon требует корректный email покупателя.');
        }
        $payload = Delivery::createPayload((int)$row['ORDER_ID'], $items, $checkout, $recipient, $price);
        $parcel = $mode === 'business' ? [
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
        $claim = Shipments::change($row, 'CREATING', ['MODE' => $data['mode'], 'FINGERPRINT' => $confirmation]);
        try {
            $result = $business
                ? Api::post((int)$row['ACCOUNT_ID'], '/v1/order/create', $data['payload'], $uuid)
                : Api::post((int)$row['ACCOUNT_ID'], '/v2/order/create', $data['payload']);
            $number = trim((string)($result['order_number'] ?? ''));
            if (!preg_match('/^[a-zA-Z0-9._\/-]{1,100}$/D', $number) || !empty($result['error'])) {
                throw new RuntimeException('Ответ не содержит подтверждённого номера заказа.');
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
        $saved = Shipments::change($claim, 'CREATED', [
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
        if ($row['MODE'] !== 'business' || !is_array($numbers) || count($numbers) !== 1 || empty($numbers[0])) {
            throw new RuntimeException('Нет единственного номера отправления Ozon для этой операции.');
        }
        return (string)$numbers[0];
    }

    private static function actionable(array $row): void
    {
        if (!in_array($row['STATE'], ['CREATED', 'APPROVED'], true) || empty($row['OZON_NUMBER'])) {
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
        if ($row['MODE'] === 'business') {
            $path = '/v1/posting/cancel';
            $data = ['posting_number' => self::posting($row)];
        } else {
            if (!isset($reasons[$reason])) {
                throw new RuntimeException('Выберите действующую причину отмены Ozon.');
            }
            $path = '/v1/order/cancel';
            $data = ['order_number' => $row['OZON_NUMBER'], 'reason_id' => $reason];
        }
        $claim = Shipments::change($row, 'CANCELLING');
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

    public static function refresh(array $row): string
    {
        if (empty($row['OZON_NUMBER'])) {
            throw new RuntimeException('Нет номера заказа Ozon.');
        }
        $id = (int)$row['ACCOUNT_ID'];
        $state = $row['STATE'];
        if ($row['MODE'] === 'business') {
            $posting = self::posting($row);
            $reply = Api::post($id, '/v1/posting/info', ['posting_numbers' => [$posting]]);
            foreach (($reply['postings'] ?? []) as $item) {
                if (($item['posting_number'] ?? '') === $posting) {
                    $status = $item['status'] ?? '';
                    $deliveryAt = $item['delivery_at'] ?? null;
                    break;
                }
            }
        } elseif ($state === 'CANCELLING') {
            $reply = Api::post($id, '/v1/order/cancel/status', ['order_number' => $row['OZON_NUMBER']]);
            $status = $reply['state'] ?? '';
        }
        if (!isset($status) || !is_string($status) || $status === '') {
            throw new RuntimeException('Статус Ozon не получен. Проверьте заказ в кабинете.');
        }
        $code = strtoupper($status);
        if (($row['MODE'] === 'business' && $code === 'CANCELED')
            || ($row['MODE'] !== 'business' && $status === 'Подтверждена')) {
            $state = 'CANCELLED';
        } elseif ($state === 'CANCELLING' && $row['MODE'] !== 'business' && $status === 'Отклонена') {
            $state = 'CREATED';
        } elseif ($row['MODE'] === 'business' && $state !== 'CANCELLING') {
            $state = match ($code) {
                'FORMING_FAILED' => 'CREATED',
                'FORMING' => 'APPROVING',
                'READY_FOR_SHIPPING', 'IN_CONTAINER', 'ACCEPTANCE_IN_PROGRESS', 'ON_WAY',
                'IN_DELIVERY_POINT', 'IN_COURIER_SERVICE', 'DELIVERED', 'NOT_ACCEPTED_TO_DELIVERY' => 'APPROVED',
                default => $state,
            };
        }
        $details = ['REMOTE_STATUS' => mb_substr($status, 0, 120)];
        if (isset($deliveryAt) && is_string($deliveryAt)) {
            $details['DELIVERY_AT'] = mb_substr($deliveryAt, 0, 80);
        }
        Shipments::change($row, $state, $details);
        return $status;
    }
}
