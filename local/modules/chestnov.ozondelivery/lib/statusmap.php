<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Sale\Order;
use Bitrix\Sale\OrderStatus;
use RuntimeException;
use Throwable;

/** An opt-in order transition requires agreement of all non-system shipments. */
final class StatusMap
{
    public const PHASES = [
        'packing'=>'На сборке', 'ready'=>'Готово к отгрузке', 'transit'=>'В пути',
        'point'=>'В пункте выдачи', 'courier'=>'У курьера', 'delivered'=>'Доставлено',
        'cancelled'=>'Отмена подтверждена Ozon',
    ];
    private const KEY = 'sale_status_rules';

    public static function statuses(): array
    {
        return OrderStatus::getAllStatusesNames('ru');
    }

    public static function rules(): array
    {
        return json_decode(Option::get(Audit::MODULE, self::KEY, '{}'), true) ?: [];
    }

    public static function save(mixed $input): void
    {
        global $USER;
        if (!$USER || !$USER->IsAdmin() || !is_array($input)) {
            throw new RuntimeException('Настройка статусов доступна администратору.');
        }
        $list = self::statuses();
        $rules = [];
        foreach (self::PHASES as $key=>$name) {
            $from = $input[$key]['from'] ?? null;
            $to = $input[$key]['to'] ?? null;
            if ($from === '' && $to === '') {
                continue;
            }
            if (!is_string($from) || !is_string($to) || !isset($list[$from], $list[$to]) || $from === $to) {
                throw new RuntimeException('Для этапа «'.$name.'» выберите два разных статуса или очистите оба поля.');
            }
            $rules[$key] = compact('from','to');
        }
        Option::set(Audit::MODULE, self::KEY, json_encode($rules, JSON_THROW_ON_ERROR));
        Audit::write('STATUS_RULES', 0, 0);
    }

    private static function phase(array $row): string
    {
        if (empty($row['OZON_NUMBER'])) {
            return '';
        }
        if ($row['STATE'] === 'DELIVERED') return 'delivered';
        if ($row['STATE'] === 'CANCELLED') return 'cancelled';
        if (!in_array($row['STATE'], ['CREATED','APPROVING','APPROVED','MULTI'], true)) return '';
        $info = Tracking::data($row);
        if ($info['pending']) return '';
        $stage = $row['REMOTE_STATUS'] ?? '';
        if ($row['MODE'] === 'seller' && $stage === 'delivering') {
            $sub = array_unique(array_values($info['substatuses']));
            if (count($sub) === 1 && count($info['substatuses']) === count($info['numbers'])) {
                $stage = match (reset($sub)) {
                    'posting_in_pickup_point'=>'in_delivery_point', 'posting_in_courier_service'=>'in_courier_service',
                    default=>$stage,
                };
            }
        }
        return match ($stage) {
            'forming','awaiting_packaging'=>'packing',
            'ready_for_shipping','awaiting_deliver'=>'ready',
            'delivering','on_way','sent_by_seller','driver_pickup'=>'transit',
            'in_delivery_point'=>'point', 'in_courier_service'=>'courier',
            default=>'',
        };
    }

    public static function schedule(array $row): void
    {
        try {
            $phase = self::phase($row);
            if (!$phase || !isset(self::rules()[$phase])) {
                return;
            }
            $id = (int)$row['ORDER_ID'];
            $name = '\\'.self::class.'::agent('.$id.');';
            // The one-shot agent always rechecks the latest bindings and rules.
            \CAgent::AddAgent($name, Audit::MODULE, 'N', 60, '', 'Y', '', 100, false, false);
        } catch (Throwable) {
            Audit::write('STATUS_MAP', 0, (int)$row['ORDER_ID'], 'SCHEDULE_FAILED');
        }
    }

    public static function agent(int $id): string
    {
        try {
            if ($id < 1 || !Loader::includeModule('sale')) {
                return '';
            }
            $rules = self::rules();
            if (!$rules) return '';
            $order = Order::load($id);
            if (!$order || $order->isCanceled() || !$order->isPaid()) return '';
            $phase = null;
            foreach ($order->getShipmentCollection() as $shipment) {
                if ($shipment->isSystem()) continue;
                $row = Shipments::find((int)$shipment->getId());
                if (!$row || (int)$row['ORDER_ID'] !== $id || (int)$row['ACCOUNT_ID'] !== Checkout::accountId($shipment)) {
                    return '';
                }
                $current = self::phase($row);
                if (!$current || ($phase !== null && $phase !== $current)) return '';
                $phase = $current;
            }
            $rule = $rules[$phase] ?? null;
            if (!$rule || $order->getField('STATUS_ID') !== $rule['from'] || !isset(self::statuses()[$rule['to']])) {
                return '';
            }
            $result = $order->setField('STATUS_ID', $rule['to']);
            if (!$result->isSuccess() || $result->getWarningMessages()) {
                throw new RuntimeException();
            }
            $result = $order->save();
            if (!$result->isSuccess() || $result->getWarningMessages()) {
                throw new RuntimeException();
            }
            Audit::write('STATUS_MAP', 0, $id);
        } catch (Throwable) {
            Audit::write('STATUS_MAP', 0, $id, 'SALE_SAVE_FAILED');
        }
        return '';
    }
}
