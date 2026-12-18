<?php
declare(strict_types=1);

// Offline request/response fixtures only. No Bitrix bootstrap or Ozon credentials.
namespace Bitrix\Sale {
    if (PHP_SAPI !== 'cli' || defined('B_PROLOG_INCLUDED')) {
        exit;
    }

    final class Order
    {
        public static ?\DateTimeImmutable $date;
        public static function getList(array $params): self
        {
            if ($params !== ['select' => ['DATE_INSERT'], 'filter' => ['=ID' => 80], 'limit' => 1]) {
                throw new \LogicException('Only the date of the current order should be loaded');
            }
            return new self();
        }
        public function fetch(): array|false
        {
            return self::$date ? ['DATE_INSERT' => self::$date] : false;
        }
    }
}

namespace Chestnov\OzonDelivery {
    use Bitrix\Sale\Order;
    use RuntimeException;

    require __DIR__ . '/../lib/sellertracking.php';
    const FBO = '/v3/posting/fbo/list';
    const FBS = '/v4/posting/fbs/list';

    final class Api
    {
        public static array $queue = [];
        public static array $calls = [];
        public static function post(int $account, string $path, array $data): array
        {
            check($account === 7 && in_array($path, [FBO, FBS], true), 'Unexpected account or HTTP route');
            check(array_keys($data) === ['filter', 'cursor', 'limit', 'sort_dir']
                && $data['limit'] === 100 && $data['sort_dir'] === 'ASC', 'Minimal paginated request');
            $filter = $data['filter'];
            check(array_keys($filter) === ['order_numbers', 'since', 'to'] && $filter['order_numbers'] === ['OX-80'],
                'Filter on the order, never just known postings');
            $period = strtotime($filter['to']) - strtotime($filter['since']);
            check($period > 0 && $period <= 365 * 86400 && str_ends_with($filter['since'], 'Z'), 'UTC interval is at most one year');
            self::$calls[] = [$path, $data['cursor'], $filter['since'], $filter['to']];
            $reply = array_shift(self::$queue);
            if ($reply instanceof RuntimeException) {
                throw $reply;
            }
            if (!is_array($reply)) {
                throw new \LogicException('Unexpected API request');
            }
            return $reply;
        }
    }

    function check(bool $result, string $message): void
    {
        if (!$result) {
            throw new \LogicException($message);
        }
    }
    function posting(string $number, string $status, string $sub = ''): array
    {
        return [
            'order_number' => 'OX-80', 'posting_number' => $number, 'status' => $status, 'substatus' => $sub,
            'customer' => ['name' => 'Must not be retained'],
        ];
    }
    function page(array $postings = [], string $cursor = ''): array
    {
        return ['postings' => $postings, 'has_next' => $cursor !== '', 'cursor' => $cursor];
    }
    function read(array $responses, array $overrides = []): array
    {
        Api::$calls = [];
        Api::$queue = $responses;
        $result = SellerTracking::read($overrides + [
            'ORDER_ID' => 80, 'ACCOUNT_ID' => 7, 'MODE' => 'seller', 'OZON_NUMBER' => 'OX-80', 'POSTINGS' => '[]',
        ]);
        check(Api::$queue === [], 'Did not read all pages or schemes');
        return $result;
    }
    function reject(array $responses, array $overrides = []): RuntimeException
    {
        try {
            read($responses, $overrides);
        } catch (RuntimeException $error) {
            return $error;
        }
        throw new \LogicException('Expected an invalid or incomplete response to be rejected');
    }

    Order::$date = new \DateTimeImmutable('-4 days');
    $a = posting('A-100', 'delivered', 'posting_received');
    $b = posting('B-200', 'cancelled');
    $c = posting('C-300', 'delivering', 'posting_in_pickup_point');
    $d = posting('D-400', 'awaiting_packaging');
    $mixed = read([page([$c], 'page-2'), page([$a]), page([$d], 'page-2'), page([$b])], ['POSTINGS' => '["C-300"]']);
    check(array_column(Api::$calls, 0) === [FBO, FBO, FBS, FBS]
        && array_column(Api::$calls, 1) === ['', 'page-2', '', 'page-2'], 'Cursors are independent per scheme');
    check($mixed === [
        'status' => 'partial_delivery',
        'postings' => ['A-100', 'B-200', 'C-300', 'D-400'],
        'details' => ['A-100' => 'delivered', 'B-200' => 'cancelled', 'C-300' => 'delivering', 'D-400' => 'awaiting_packaging'],
        'substatuses' => ['A-100' => 'posting_received', 'C-300' => 'posting_in_pickup_point'],
    ], 'Discover missing postings, retain only statuses, sort deterministically');
    check(SellerTracking::title('posting_in_pickup_point') === 'В пункте выдачи', 'Russian substatus');
    check(read([page([$a]), page()])['status'] === 'delivered', 'Only FBO');
    check(read([page(), page([$b])])['status'] === 'cancelled', 'Only FBS');
    check(read([page([$a]), page([$b])])['status'] === 'partially_delivered', 'Mixed terminal states');
    check(read([page([$c]), page([$d])])['status'] === 'mixed', 'Mixed active states');
    check(read([page(), page([posting('D', 'awaiting registration')])])['status'] === 'awaiting_registration',
        'Normalize registration spelling from the specification');
    $parent = posting('P-1', 'cancelled_from_split_pending');
    check(read([page(), page([$parent, $a + ['parent_posting_number' => 'P-1']])])['status'] === 'delivered',
        'A parent split into a delivered shipment is not a cancellation');
    reject([page(), page([$parent])]);
    reject([page([$a]), page()], ['POSTINGS' => '["A-100","MISSING"]']);
    reject([page(), page()]);
    reject([page([$a]), page([$a])]);
    reject([page([['order_number' => 'OTHER'] + $a])]);
    reject([page([['posting_number' => ''] + $a])]);
    reject([page([['status' => 'unrecognized'] + $a])]);
    reject([page([$a]), ['postings' => []]]);
    reject([page([$a]), ['postings' => [], 'has_next' => 'false']]);
    reject([page([$a]), ['has_next' => true, 'postings' => [$b]]]);
    reject([page([$a]), page([], 'truncated')]);
    reject([page([$a], 'loop'), page([$b], 'loop')]);
    reject([page([$a]), ['error' => 'rejected'] + page()]);
    $denied = reject([page([$a]), new RuntimeException('private upstream text', 403)]);
    check($denied->getCode() === 403 && str_contains($denied->getMessage(), 'FBS')
        && !str_contains($denied->getMessage(), 'private'), 'A missing scope cannot cause a false delivered status');
    $trace = reject([new RuntimeException('HTTP 403 · x-o3-trace-id 1122334455abcdef. private message', 403)]);
    check(str_contains($trace->getMessage(), '1122334455abcdef') && !str_contains($trace->getMessage(), 'private'),
        'Preserve only the safe trace ID when explaining the required permissions');
    $overflow = [];
    foreach (range(1, 11) as $page) {
        $overflow[] = page([posting('N-' . $page, 'delivering')], 'cursor-' . $page);
    }
    reject($overflow);
    check(count(Api::$calls) === 10, 'Bounded cursor pagination');
    foreach (['MODE' => 'business', 'ACCOUNT_ID' => 0, 'OZON_NUMBER' => '?', 'POSTINGS' => '{}'] as $field => $bad) {
        reject([], [$field => $bad]);
    }
    Order::$date = new \DateTimeImmutable('-420 days');
    $past = read([page([$a]), page(), page(), page([$c])]);
    check(Api::$calls[0][3] === Api::$calls[1][2] && $past['status'] === 'partial_delivery', 'Search multiple annual windows without gaps');
    Order::$date = null;
    reject([]);
    echo "sellertracking OK\n";
}
