<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use RuntimeException;
use Throwable;

/** Old rows contain a plain array of numbers. Keep that format until more detail is available. */
final class Tracking
{
    public static function data(array $row): array
    {
        $raw = json_decode((string)($row['POSTINGS'] ?? ''), true);
        $raw = is_array($raw) ? $raw : [];
        $numbers = array_is_list($raw) ? $raw : ($raw['numbers'] ?? []);
        return [
            'numbers'=>array_values(array_filter($numbers, static fn($v)=>is_string($v) && $v !== '')),
            'details'=>$raw['details'] ?? [], 'substatuses'=>$raw['substatuses'] ?? [], 'pending'=>$raw['pending'] ?? [],
        ];
    }

    public static function multi(array $row): bool
    {
        return $row['MODE'] === 'business' && count(self::data($row)['numbers']) > 1;
    }

    public static function seller(array $row): bool
    {
        if ($row['MODE'] !== 'seller' || $row['STATE'] !== 'CREATED' || !Orders::canRefresh($row)) {
            throw new RuntimeException('Обновление отправлений Seller недоступно.');
        }
        $old = self::data($row);
        $input = ['POSTINGS'=>json_encode($old['numbers'], JSON_THROW_ON_ERROR)] + $row;
        $remote = SellerTracking::read($input);
        $status = $remote['status'];
        $state = match ($status) {
            'delivered'=>'DELIVERED', 'cancelled'=>'CANCELLED', 'partially_delivered'=>'PARTIAL',
            default=>'CREATED',
        };
        $info = ['numbers'=>$remote['postings'], 'details'=>$remote['details'],
            'substatuses'=>$remote['substatuses'] ?? [], 'pending'=>[]];
        return self::persist($row, $state, $status, $info);
    }

    public static function business(array $row, array $response): bool
    {
        $data = self::data($row);
        if (!self::multi($row) || !Orders::canRefresh($row)) {
            throw new RuntimeException('Нет посылок для обновления.');
        }
        $dates = [];
        foreach ($data['numbers'] as $number) {
            $entry = $response[$number] ?? null;
            if (!$entry || $entry['order_number'] !== $row['OZON_NUMBER'] || $entry['posting_number'] !== $number) {
                throw new RuntimeException('Ozon не подтвердил все номера посылок. Проверьте отправление.');
            }
            $status = $entry['status'];
            $data['details'][$number] = $status;
            if (!empty($entry['delivery_at'])) {
                $dates[] = $entry['delivery_at'];
            }
            $pending = $data['pending'][$number] ?? '';
            if (($pending === 'approve' && !in_array($status, ['created','unknown'], true))
                || in_array($status, ['delivered','canceled'], true)) {
                unset($data['pending'][$number]);
            }
        }
        $all = array_values(array_unique($data['details']));
        $status = count($all) === 1 ? $all[0] : 'mixed';
        if (!array_diff($all, ['delivered','canceled']) && count($all) > 1) {
            $status = 'partially_delivered';
        }
        $state = match ($status) {
            'delivered'=>'DELIVERED', 'canceled'=>'CANCELLED', 'partially_delivered'=>'PARTIAL',
            default=>'MULTI',
        };
        usort($dates, static fn($a,$b)=>strtotime($b) <=> strtotime($a));
        return self::persist($row, $state, $status, $data, $dates[0] ?? '');
    }

    private static function persist(array $row, string $state, string $status, array $info, string $date = ''): bool
    {
        $fields = ['REMOTE_STATUS'=>$status, 'POSTINGS'=>json_encode($info, JSON_THROW_ON_ERROR), 'DELIVERY_AT'=>$date];
        if ($row['STATE'] === $state && !array_diff_assoc($fields, $row)) {
            return false;
        }
        $updated = Shipments::change($row, $state, $fields);
        StatusMap::schedule($updated);
        return true;
    }

    public static function allowed(array $row, string $number, string $action): bool
    {
        $data = self::data($row);
        if (!self::multi($row) || $row['STATE'] !== 'MULTI' || !in_array($number, $data['numbers'], true)
            || isset($data['pending'][$number])) {
            return false;
        }
        $status = $data['details'][$number] ?? 'created';
        return match ($action) {
            'approve'=>in_array($status, ['created','forming_failed'], true),
            'label'=>$status === 'ready_for_shipping',
            'cancel'=>!in_array($status, ['delivered','canceled','in_courier_service','unknown','forming'], true),
            default=>false,
        };
    }

    /** Serialize requests per shipment. A lost response leaves only that parcel waiting for reconciliation. */
    public static function action(array $row, string $number, string $action): void
    {
        if (!in_array($action, ['approve','cancel'], true) || !self::allowed($row, $number, $action)) {
            throw new RuntimeException('Операция недоступна для выбранной посылки.');
        }
        $id = (int)$row['ACCOUNT_ID'];
        $remote = Orders::readStatus($id, $number);
        $data = self::data($row);
        if ($remote['order_number'] !== $row['OZON_NUMBER']
            || $remote['status'] !== ($data['details'][$number] ?? 'created')) {
            throw new RuntimeException('Посылка изменилась. Обновите статусы перед повтором.');
        }
        $data['pending'][$number] = $action;
        $claim = Shipments::change($row, 'MULTI', ['POSTINGS'=>json_encode($data, JSON_THROW_ON_ERROR)]);
        try {
            $reply = Api::post($id, '/v1/posting/'.$action, ['posting_number'=>$number]);
            if (($reply['result'] ?? $reply['success'] ?? null) === false) {
                throw new RuntimeException('Ozon отклонил действие с посылкой.', 422);
            }
        } catch (Throwable $e) {
            if ($e instanceof RuntimeException && in_array($e->getCode(), [400,401,403,422], true)) {
                Shipments::change($claim, 'MULTI', ['POSTINGS'=>$row['POSTINGS']]);
                throw $e;
            }
            throw new RuntimeException('Нет подтверждения операции. Сверьте посылку в Ozon и обновите статусы.');
        }
    }
}
