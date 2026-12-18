<?php
declare(strict_types=1);

// CLI only. StatusMap and Tracking run without a database, Bitrix bootstrap or network.
namespace {
    if (PHP_SAPI !== 'cli' || defined('B_PROLOG_INCLUDED')) {
        exit;
    }

    final class CAgent
    {
        public static array $calls = [];
        public static bool $fail = false;
        public static function AddAgent(string $name, string $module, string $period, int $interval, ...$args): int
        {
            if (self::$fail) {
                throw new RuntimeException('private-agent-message');
            }
            self::$calls[] = [$name, $module, $period, $interval];
            return count(self::$calls);
        }
    }
}

namespace Bitrix\Main {
    final class Loader
    {
        public static bool $sale = true;
        public static function includeModule(string $module): bool { return $module === 'sale' && self::$sale; }
    }
}

namespace Bitrix\Main\Config {
    final class Option
    {
        public static array $store = [];
        public static function get(string $module, string $name, string $default): string
        {
            return self::$store[$module][$name] ?? $default;
        }
        public static function set(string $module, string $name, string $value): void
        {
            self::$store[$module][$name] = $value;
        }
    }
}

namespace Bitrix\Sale {
    final class OrderStatus
    {
        public static array $names = ['N'=>'Новый', 'P'=>'Оплачен', 'R'=>'Готов', 'F'=>'Выполнен', 'X'=>'Проверить отмену'];
        public static function getAllStatusesNames(string $lang): array { return self::$names; }
    }

    final class Shipment
    {
        public function __construct(private int $id, public int $account, private bool $system = false) {}
        public function isSystem(): bool { return $this->system; }
        public function getId(): int { return $this->id; }
    }

    final class Result
    {
        public function __construct(private bool $ok, private bool $warning = false) {}
        public function isSuccess(): bool { return $this->ok; }
        public function getWarningMessages(): array { return $this->warning ? ['private-sale-warning'] : []; }
    }

    final class Order
    {
        public static ?self $current = null;
        public bool $paid = true;
        public bool $canceled = false;
        public string $status = 'P';
        public array $shipments;
        public array $writes = [];
        public int $saves = 0;
        public bool $saveFails = false;
        public bool $setWarning = false;
        public function __construct()
        {
            $this->shipments = [new Shipment(9, 0, true), new Shipment(11, 1)];
        }
        public static function load(int $id): ?self { return $id === 80 ? self::$current : null; }
        public function isPaid(): bool { return $this->paid; }
        public function isCanceled(): bool { return $this->canceled; }
        public function getShipmentCollection(): array { return $this->shipments; }
        public function getField(string $name): string { return $name === 'STATUS_ID' ? $this->status : ''; }
        public function setField(string $name, string $value): Result
        {
            $this->writes[] = [$name, $value];
            return new Result(true, $this->setWarning);
        }
        public function save(): Result
        {
            ++$this->saves;
            if (!$this->saveFails) {
                $this->status = end($this->writes)[1];
            }
            return new Result(!$this->saveFails);
        }
    }
}

namespace Chestnov\OzonDelivery {
    use Bitrix\Main\Loader;
    use Bitrix\Sale\Order;
    use Bitrix\Sale\OrderStatus;
    use Bitrix\Sale\Shipment;
    use CAgent;
    use RuntimeException;

    final class Audit
    {
        public const MODULE = 'chestnov.ozondelivery';
        public static array $events = [];
        public static function write(string $event, int $account, int $order, string $result = 'OK'): void
        {
            self::$events[] = [$event, $account, $order, $result];
        }
    }
    final class Checkout
    {
        public static function accountId(Shipment $shipment): int { return $shipment->account; }
    }
    final class Shipments
    {
        public static array $rows = [];
        public static function find(int $id): ?array { return self::$rows[$id] ?? null; }
    }

    require __DIR__ . '/../lib/tracking.php';
    require __DIR__ . '/../lib/statusmap.php';

    function check(bool $ok, string $message): void
    {
        if (!$ok) {
            throw new \LogicException($message);
        }
    }
    function rules(string $phase = '', string $from = 'P', string $to = 'R'): array
    {
        $result = array_fill_keys(array_keys(StatusMap::PHASES), ['from'=>'', 'to'=>'']);
        if ($phase !== '') {
            $result[$phase] = compact('from', 'to');
        }
        return $result;
    }
    function denied(mixed $values): void
    {
        $old = StatusMap::rules();
        try {
            StatusMap::save($values);
        } catch (RuntimeException) {
            check(StatusMap::rules() === $old, 'Rejected configuration must not overwrite previous rules');
            return;
        }
        throw new \LogicException('Expected invalid rule to be rejected');
    }
    function binding(string $mode, string $state, string $remote, array $postings = ['P1']): array
    {
        return [
            'ACCOUNT_ID'=>1, 'ORDER_ID'=>80, 'SHIPMENT_ID'=>11, 'MODE'=>$mode, 'STATE'=>$state,
            'OZON_NUMBER'=>'OX-80', 'REMOTE_STATUS'=>$remote, 'POSTINGS'=>json_encode($postings, JSON_THROW_ON_ERROR),
        ];
    }
    function fixture(array $row): Order
    {
        CAgent::$calls = [];
        Shipments::$rows = [11 => $row];
        return Order::$current = new Order();
    }
    function unchanged(Order $order, string $reason): void
    {
        check(StatusMap::agent(80) === '' && $order->saves === 0 && !$order->writes, $reason);
    }
    $USER = new class {
        public bool $admin = false;
        public function IsAdmin(): bool { return $this->admin; }
    };
    $delivered = binding('business', 'DELIVERED', 'delivered');
    $order = fixture($delivered);
    StatusMap::schedule($delivered);
    check(!StatusMap::rules() && !CAgent::$calls, 'Disabled by default');
    unchanged($order, 'No rules, no order changes');
    denied(rules('delivered'));
    $USER->admin = true;
    StatusMap::save(rules('delivered', 'P', 'F'));
    check(StatusMap::rules() === ['delivered'=>['from'=>'P','to'=>'F']], 'Only configured rules are persisted');
    denied(null);
    denied(rules('delivered', 'P', 'P'));
    denied(rules('delivered', '', 'F'));
    denied(rules('delivered', 'UNKNOWN', 'F'));
    denied(rules('delivered', 'P', 'UNKNOWN'));

    $both = ['numbers'=>['S1','S2'], 'details'=>['S1'=>'delivering','S2'=>'delivering']];
    foreach ([
        ['packing', binding('business', 'APPROVING', 'forming')],
        ['packing', binding('seller', 'CREATED', 'awaiting_packaging')],
        ['ready', binding('business', 'APPROVED', 'ready_for_shipping')],
        ['ready', binding('seller', 'CREATED', 'awaiting_deliver')],
        ['transit', binding('seller', 'CREATED', 'driver_pickup')],
        ['transit', binding('business', 'MULTI', 'on_way', ['numbers'=>['A','B'],'details'=>['A'=>'on_way','B'=>'on_way']])],
        ['point', binding('business', 'APPROVED', 'in_delivery_point')],
        ['point', binding('seller', 'CREATED', 'delivering', $both + [
            'substatuses'=>['S1'=>'posting_in_pickup_point','S2'=>'posting_in_pickup_point']])],
        ['courier', binding('seller', 'CREATED', 'delivering', $both + [
            'substatuses'=>['S1'=>'posting_in_courier_service','S2'=>'posting_in_courier_service']])],
        ['courier', binding('business', 'APPROVED', 'in_courier_service')],
        ['delivered', $delivered],
        ['cancelled', binding('seller', 'CANCELLED', 'Подтверждена')],
    ] as [$phase, $row]) {
        $target = match ($phase) { 'delivered'=>'F', 'cancelled'=>'X', default=>'R' };
        StatusMap::save(rules($phase, 'P', $target));
        $order = fixture($row);
        StatusMap::schedule($row);
        check(CAgent::$calls === [['\\Chestnov\\OzonDelivery\\StatusMap::agent(80);', Audit::MODULE, 'N', 60]]
            && !$order->writes, 'Defer the transition for ' . $phase);
        check(StatusMap::agent(80) === '' && $order->writes === [['STATUS_ID', $target]] && $order->saves === 1
            && $order->paid && !$order->canceled, 'Only STATUS_ID may change for ' . $phase);
        check(StatusMap::agent(80) === '' && count($order->writes) === 1 && $order->saves === 1,
            'A second agent cannot repeat an applied transition');
    }

    StatusMap::save(rules('point'));
    foreach ([
        binding('seller','CREATED','delivering', $both + ['substatuses'=>['S1'=>'posting_in_pickup_point']]),
        binding('seller','CREATED','delivering', $both + [
            'substatuses'=>['S1'=>'posting_in_pickup_point','S2'=>'posting_in_courier_service']]),
        binding('business','MULTI','in_delivery_point', ['numbers'=>['A','B'],'pending'=>['A'=>'cancel']]),
        binding('business','CANCELLING','in_delivery_point'),
        binding('seller','PARTIAL','partially_delivered'),
        binding('seller','CREATED','mixed'),
        binding('seller','CREATED','partial_delivery'),
        ['OZON_NUMBER'=>''] + binding('business','APPROVED','in_delivery_point'),
    ] as $uncertain) {
        $order = fixture($uncertain);
        StatusMap::schedule($uncertain);
        check(!CAgent::$calls, 'Inconclusive or pending parcels cannot establish arrival at the pickup point');
        unchanged($order, 'A queued transition also checks current parcel data');
    }

    StatusMap::save(rules('delivered', 'P', 'F'));
    $order = fixture($delivered);
    StatusMap::schedule($delivered);
    StatusMap::save(rules());
    unchanged($order, 'Rules disabled while the agent was queued');
    StatusMap::save(rules('delivered', 'P', 'F'));
    StatusMap::schedule($delivered);
    $order->shipments[] = new Shipment(12, 2);
    unchanged($order, 'Unbound non-system shipment blocks the transition');
    $second = ['SHIPMENT_ID'=>12,'ACCOUNT_ID'=>2] + binding('seller','DELIVERED','delivered');
    Shipments::$rows[12] = ['ORDER_ID'=>81] + $second;
    unchanged($order, 'Shipment bound to a different order');
    Shipments::$rows[12] = ['ACCOUNT_ID'=>3] + $second;
    unchanged($order, 'Delivery service now belongs to a different account');
    Shipments::$rows[12] = ['STATE'=>'CANCELLED','REMOTE_STATUS'=>'cancelled'] + $second;
    unchanged($order, 'Every real shipment must agree on one phase');
    Shipments::$rows[12] = $second;
    $order->canceled = true;
    unchanged($order, 'Order cancelled before agent execution');
    $order->canceled = false;
    $order->paid = false;
    unchanged($order, 'Payment no longer complete');
    $order->paid = true;
    $order->status = 'N';
    unchanged($order, 'Operator selected a different source status');
    $order->status = 'P';
    unset(OrderStatus::$names['F']);
    unchanged($order, 'Target status no longer exists');
    OrderStatus::$names['F'] = 'Выполнен';
    Loader::$sale = false;
    unchanged($order, 'Sale module unavailable');
    Loader::$sale = true;
    check(StatusMap::agent(80) === '' && $order->status === 'F' && $order->saves === 1,
        'Seller and Business deliveries agree across different accounts');
    check(end(Audit::$events) === ['STATUS_MAP',0,80,'OK'], 'Successful change logged without personal data');

    CAgent::$fail = true;
    StatusMap::schedule($delivered);
    check(end(Audit::$events) === ['STATUS_MAP',0,80,'SCHEDULE_FAILED'], 'Scheduling failure logged');
    CAgent::$fail = false;
    $order = fixture($delivered);
    $order->setWarning = true;
    check(StatusMap::agent(80) === '' && !$order->saves && end(Audit::$events)[3] === 'SALE_SAVE_FAILED',
        'A warning while setting STATUS_ID prevents saving');
    $order = fixture($delivered);
    $order->saveFails = true;
    check(StatusMap::agent(80) === '' && $order->status === 'P' && end(Audit::$events)[3] === 'SALE_SAVE_FAILED'
        && !str_contains(json_encode(Audit::$events), 'private-'), 'Failed saves are logged without raw errors');
    echo "statusmap OK\n";
}
