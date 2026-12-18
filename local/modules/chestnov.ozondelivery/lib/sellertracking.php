<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\Loader;
use Bitrix\Sale\Order;
use RuntimeException;

/** MIX can span FBO and FBS. The create response alone is not a complete list of postings. */
final class SellerTracking
{
    private const PATHS = ['FBO' => '/v3/posting/fbo/list', 'FBS' => '/v4/posting/fbs/list'];
    private const PAGE_SIZE = 100;
    private const MAX_PAGES = 10;

    private const STATUSES = [
        'awaiting_registration' => 'Ожидает регистрации',
        'awaiting_verification' => 'Создано',
        'acceptance_in_progress' => 'Идёт приёмка',
        'awaiting_approve' => 'Ожидает подтверждения',
        'awaiting_packaging' => 'Ожидает упаковки',
        'awaiting_deliver' => 'Ожидает отгрузки',
        'arbitration' => 'Идёт спор',
        'client_arbitration' => 'Спор с покупателем',
        'delivering' => 'В пути',
        'driver_pickup' => 'Передано водителю',
        'not_accepted' => 'Не принято в сортировочном центре',
        'sent_by_seller' => 'Отправлено продавцом',
        'cancelled_from_split_pending' => 'Разделено на отправления',
        'delivered' => 'Доставлено',
        'cancelled' => 'Отменено',
    ];

    private const SUBSTATUSES = [
        'posting_split_pending' => 'Ожидает разделения',
        'posting_created' => 'Создано',
        'posting_packing' => 'На упаковке',
        'posting_transferring_to_delivery' => 'Передаётся в доставку',
        'posting_on_way_to_city' => 'В пути в город получателя',
        'posting_returned_to_warehouse' => 'Возвращено на склад',
        'posting_transferred_to_courier_service' => 'Передано курьерской службе',
        'posting_in_courier_service' => 'Курьер в пути',
        'posting_on_way_to_pickup_point' => 'В пути в пункт выдачи',
        'posting_in_pickup_point' => 'В пункте выдачи',
        'posting_delivered' => 'Доставлено курьером',
        'posting_received' => 'Получено в пункте выдачи',
        'posting_canceled' => 'Отменено',
        'posting_acceptance_in_progress' => 'Идёт приёмка',
        'posting_in_arbitration' => 'Идёт спор',
        'posting_in_client_arbitration' => 'Спор с покупателем',
        'posting_in_carriage' => 'В отгрузке',
        'posting_not_in_carriage' => 'Не добавлено в отгрузку',
        'posting_registered' => 'Зарегистрировано',
        'posting_awaiting_passport_data' => 'Ожидает паспортных данных',
        'posting_awaiting_registration' => 'Ожидает регистрации',
        'posting_registration_error' => 'Ошибка регистрации',
        'posting_conditionally_delivered' => 'Предположительно доставлено',
        'posting_driver_pick_up' => 'Передано водителю',
        'posting_not_in_sort_center' => 'Не принято в сортировочном центре',
        'ship_failed' => 'Ошибка упаковки',
    ];

    public static function title(string $status): string
    {
        return match ($status) {
            'mixed' => 'У отправлений разные статусы',
            'partial_delivery' => 'Часть доставлена, остальные ещё в работе',
            'partially_delivered' => 'Часть доставлена, остальные отменены',
            default => self::STATUSES[$status] ?? self::SUBSTATUSES[$status] ?? $status,
        };
    }

    private static function number(mixed $value): string
    {
        if (!is_string($value) || !preg_match('~^[A-Za-z0-9._/-]{1,100}$~D', $value)) {
            throw new RuntimeException('Проверьте номер заказа или отправления Ozon.');
        }
        return $value;
    }

    /** @return array{status:string,postings:list<string>,details:array,substatuses:array} */
    public static function read(array $row): array
    {
        $account = (int)($row['ACCOUNT_ID'] ?? 0);
        $order = (int)($row['ORDER_ID'] ?? 0);
        $number = self::number($row['OZON_NUMBER'] ?? null);
        $known = json_decode((string)($row['POSTINGS'] ?? '[]'));
        if (($row['MODE'] ?? '') !== 'seller' || min($account, $order) < 1 || !is_array($known)) {
            throw new RuntimeException('Не удалось определить отправления заказа Ozon Seller.');
        }
        foreach ($known as $posting) {
            self::number($posting);
        }
        if (!class_exists(Order::class) && !Loader::includeModule('sale')) {
            throw new RuntimeException('Недоступен модуль интернет-магазина.');
        }
        $record = Order::getList(['select' => ['DATE_INSERT'], 'filter' => ['=ID' => $order], 'limit' => 1])->fetch();
        $date = $record['DATE_INSERT'] ?? null;
        $created = is_object($date) && is_callable([$date, 'getTimestamp']) ? $date->getTimestamp() : 0;
        $now = time();
        if (!$created || $created > $now + 86400) {
            throw new RuntimeException('Не удалось определить дату создания заказа Битрикса.');
        }

        $details = $substatuses = $parents = [];
        foreach (array_keys(self::PATHS) as $scheme) {
            foreach (self::postings($account, $scheme, $number, $created - 86400, $now) as $posting) {
                $id = self::number($posting['posting_number'] ?? null);
                $code = $posting['status'] ?? null;
                if ($code === 'awaiting registration') {
                    $code = 'awaiting_registration';
                }
                if (($posting['order_number'] ?? null) !== $number || isset($details[$id])
                    || !is_string($code) || !isset(self::STATUSES[$code])) {
                    throw new RuntimeException('Номера или статусы отправлений Ozon не прошли проверку.');
                }
                $details[$id] = $code;
                $sub = $posting['substatus'] ?? null;
                if (is_string($sub) && isset(self::SUBSTATUSES[$sub])) {
                    $substatuses[$id] = $sub;
                }
                if (!empty($posting['parent_posting_number'])) {
                    $parent = self::number($posting['parent_posting_number']);
                    if ($parent !== $id) {
                        $parents[$parent] = true;
                    }
                }
            }
        }
        if (!$details || array_diff($known, array_keys($details))) {
            throw new RuntimeException('Ozon вернул не все известные отправления. Повторите проверку позже.');
        }
        ksort($details, SORT_STRING);
        ksort($substatuses, SORT_STRING);
        $postings = array_map('strval', array_keys($details));
        $status = self::aggregate($details, $parents);
        return compact('status', 'postings', 'details', 'substatuses');
    }

    private static function postings(int $account, string $scheme, string $number, int $from, int $now): \Generator
    {
        // Both list methods limit periods to one year. Never filter by known posting IDs.
        $budget = self::MAX_PAGES;
        do {
            $to = min($now, $from + 364 * 86400);
            $filter = [
                'order_numbers' => [$number],
                'since' => gmdate('Y-m-d\TH:i:s\Z', $from),
                'to' => gmdate('Y-m-d\TH:i:s\Z', $to),
            ];
            $cursor = '';
            $seen = [];
            do {
                if (--$budget < 0) {
                    throw new RuntimeException('Слишком много страниц отправлений Ozon. Проверьте заказ в кабинете.');
                }
                try {
                    $reply = Api::post($account, self::PATHS[$scheme], [
                        'filter' => $filter, 'cursor' => $cursor, 'limit' => self::PAGE_SIZE, 'sort_dir' => 'ASC',
                    ]);
                } catch (RuntimeException $error) {
                    if ($error->getCode() === 403) {
                        // Keep the validated correlation ID for support, never arbitrary upstream text.
                        $pattern = '/ · x-o3-trace-id ((?=[0-9a-f-]*[a-f])(?:[0-9a-f]{16}|[0-9a-f]{32}|[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}))\./i';
                        $trace = preg_match($pattern, $error->getMessage(), $match) ? ' · x-o3-trace-id ' . $match[1] : '';
                        throw new RuntimeException('POST ' . self::PATHS[$scheme] . ' · HTTP 403' . $trace
                            . '. Проверьте права на чтение отправлений ' . $scheme . ' и повторите авторизацию Ozon.', 403);
                    }
                    throw $error;
                }
                $items = $reply['postings'] ?? null;
                $next = $reply['has_next'] ?? null;
                if (!empty($reply['error']) || !is_bool($next) || !is_array($items) || !array_is_list($items)
                    || count($items) > self::PAGE_SIZE || ($next && !$items)) {
                    throw new RuntimeException('Ozon вернул неполную страницу отправлений ' . $scheme . '.');
                }
                yield from $items;
                $cursor = $reply['cursor'] ?? '';
                if ($next && (!is_string($cursor) || trim($cursor) === '' || strlen($cursor) > 4096 || isset($seen[$cursor]))) {
                    throw new RuntimeException('Не удалось получить следующую страницу отправлений Ozon.');
                }
                if ($next) {
                    $seen[$cursor] = true;
                }
            } while ($next);
            $from = $to;
        } while ($to < $now);
    }

    private static function aggregate(array $details, array $parents): string
    {
        // A superseded parent is not a customer cancellation.
        $codes = [];
        foreach ($details as $id => $code) {
            if ($code === 'cancelled_from_split_pending') {
                if (!isset($parents[$id])) {
                    throw new RuntimeException('Ozon ещё не вернул отправления после разделения заказа.');
                }
                continue;
            }
            $codes[$code] = true;
        }
        if (!$codes) {
            throw new RuntimeException('Не получены актуальные отправления Ozon.');
        }
        if (count($codes) === 1) {
            return array_key_first($codes);
        }
        if (isset($codes['delivered'])) {
            return count($codes) === 2 && isset($codes['cancelled']) ? 'partially_delivered' : 'partial_delivery';
        }
        return 'mixed';
    }
}
