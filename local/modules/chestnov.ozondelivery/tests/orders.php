<?php
declare(strict_types=1);

// Standalone CLI regression tests. No Bitrix bootstrap, credentials or network.
namespace Bitrix\Main {
    if (PHP_SAPI !== 'cli' || defined('B_PROLOG_INCLUDED')) {
        exit;
    }

    final class Context
    {
        public static int $orderId = 8;
        public static function getCurrent(): self { return new self(); }
        public function getRequest(): self { return $this; }
        public function getQuery(string $key): int { return $key === 'ID' ? self::$orderId : 0; }
    }

    final class Application
    {
        public static function getConnection(): self { return new self(); }
        public function lock(string $name, int $timeout): bool { return true; }
        public function unlock(string $name): void {}
    }
}

namespace Bitrix\Main\Page {
    final class Asset
    {
        public static array $files = [];
        public static function getInstance(): self { return new self(); }
        public function addJs(string $file): void { self::$files[] = $file; }
        public function addCss(string $file): void { self::$files[] = $file; }
    }
}

namespace Bitrix\Main\ORM\Data {
    class DataManager
    {
        private static array $db = [];
        public static function getCount(array $filter): int
        {
            return count(self::getList(['filter'=>$filter])->fetchAll());
        }
        public static function getList(array $params): object
        {
            $id = $params['filter']['=ORDER_ID'];
            return new class(array_values(array_filter(self::$db, fn($row) => $row['ORDER_ID'] === $id))) {
                public function __construct(private array $rows) {}
                public function fetchAll(): array { return $this->rows; }
            };
        }
        public static function getByPrimary(int $id): object
        {
            return new class(self::$db[$id] ?? false) {
                public function __construct(private array|false $row) {}
                public function fetch(): array|false { return $this->row; }
            };
        }
        public static function add(array $row): self
        {
            self::$db[$row['SHIPMENT_ID']] = $row;
            return new self();
        }
        public static function update(int $id, array $update): self
        {
            self::$db[$id] = $update + self::$db[$id];
            return new self();
        }
        public function isSuccess(): bool { return true; }
    }
}

namespace Bitrix\Sale {
    final class Shipment
    {
        public array $fields = [];
        public function __construct(public int $account) {}
        public function getField(string $name): string { return $this->fields[$name] ?? ''; }
        public function isSystem(): bool { return false; }
        public function getPrice(): float { return 49.90; }
        public function setField(string $key, string $value): self { $this->fields[$key] = $value; return $this; }
        public function isSuccess(): bool { return true; }
        public function getWarningMessages(): array { return []; }
    }

    final class Order
    {
        public static self $instance;
        public array $shipments = [];
        public bool $paid = true;
        public bool $saveFails = false;
        public string $email = 'test@example.invalid';
        public static function load(int $id): self { return self::$instance; }
        public function getShipmentCollection(): self { return $this; }
        public function getItemById(int $id): ?Shipment { return $this->shipments[$id] ?? null; }
        public function isCanceled(): bool { return false; }
        public function isPaid(): bool { return $this->paid; }
        public function getCurrency(): string { return 'RUB'; }
        public function getPrice(): float { return 149.90; }
        public function getSumPaid(): float { return $this->paid ? 149.90 : 0; }
        public function getPropertyCollection(): self { return $this; }
        public function getPhone(): ?self { return null; }
        public function getUserEmail(): self { return $this; }
        public function getValue(): string { return $this->email; }
        public function getItemByOrderPropertyCode(string $code): ?object
        {
            return $code === 'FIO' ? new class {
                public function getValue(): string { return 'Тестов Иван'; }
            } : null;
        }
        public function save(): self { return $this; }
        public function isSuccess(): bool { return !$this->saveFails; }
        public function getWarningMessages(): array { return []; }
    }
}

namespace Chestnov\OzonDelivery {
    use Bitrix\Sale\Order;
    use Bitrix\Sale\Shipment;
    use RuntimeException;

    final class Access
    {
        public static bool $visible = true;
        public static bool $write = true;
        public static function canUse(): bool { return $GLOBALS['USER']->IsAdmin(); }
        public static function canView(int $order): bool { return self::$visible; }
        public static function canWrite(): bool { return self::$write; }
    }

    final class Manage
    {
        public static function isCourier(Shipment $s): bool { return false; }
        public static array $available = [];
        public static function candidates(int $order): array { return self::$available[$order] ?? []; }
    }

    final class Api
    {
        public static array $requests = [];
        public static array $queue = [];
        public static function post(int $id, string $path, array $data, ?string $uuid = null): array
        {
            self::$requests[] = [$id, $path, $data, $uuid];
            $answer = array_shift(self::$queue);
            if (!$answer || $path !== $answer[0]) {
                throw new \LogicException('Unexpected API request ' . $path);
            }
            if ($answer[1] instanceof RuntimeException) {
                throw $answer[1];
            }
            return $answer[1];
        }
    }

    final class Accounts
    {
        public static function get(int $id): array { return ['MODE' => $id === 1 ? 'seller' : 'business', 'SELLER_ID' => '77']; }
    }
    final class Checkout
    {
        public static function accountId(Shipment $s): int { return $s->account; }
    }
    final class Cargo
    {
        public static int $qty = 1;
        public static int $limit = 0;
        public static function fromShipment(Shipment $shipment, int $account): array
        {
            return [[
                'quantity' => self::$qty, 'offer_id' => 'ABC', 'box_limit'=>self::$limit,
                'price' => ['units' => '100', 'nanos' => 0],
                'dimensions' => ['length_mm' => 200, 'width_mm' => 100, 'height_mm' => 50, 'weight_g' => 400],
            ]];
        }
    }
    final class Delivery
    {
        public static string $cutoff = '2027-01-03T11:00:00Z';

        public static function checkout(int $id, array $items, string $point, string $phone): array
        {
            if ($id === 2) {
                $request = Business::quoteRequest($items, (int)$point, $phone, 71);
                return Business::quote($request, [
                    'results' => array_map(static fn($box)=>['request_id' => $box['request_id'], 'posting' => [
                        'estimated_delivery_days' => 1, 'cutoff_at' => self::$cutoff,
                        'estimated_delivery_cost' => ['amount' => '125.20', 'currency_code' => 'RUB'],
                        'estimated_insurance_cost' => ['amount' => '15.40', 'currency_code' => 'RUB'],
                    ]], array_reverse($request['postings'])),
                ]);
            }
            return ['email_required' => true];
        }
        public static function createPayload(int $orderId, array $items, array $checkout, array $buyer, float $price): array
        {
            return !empty($checkout['business']) ? Business::createPayload($orderId, $items, $checkout, $buyer)
                : compact('orderId', 'items', 'checkout', 'buyer', 'price');
        }
    }

    final class SellerTracking
    {
        public static function read(array $row): array
        {
            return ['postings'=>['S-1','S-2'], 'status'=>'delivering',
                'details'=>['S-1'=>'delivering','S-2'=>'delivering']];
        }
    }

    require __DIR__ . '/../lib/audit.php';
    require __DIR__ . '/../lib/tracking.php';
    require __DIR__ . '/../lib/statusmap.php';
    require __DIR__ . '/../lib/shipments.php';
    require __DIR__ . '/../lib/orders.php';
    require __DIR__ . '/../lib/phone.php';
    require __DIR__ . '/../lib/business.php';

    function check(bool $ok, string $message): void
    {
        if (!$ok) {
            throw new \LogicException($message);
        }
    }
    function rejected(callable $fn): void
    {
        try {
            $fn();
        } catch (RuntimeException) {
            return;
        }
        throw new \LogicException('Expected an operation to be refused.');
    }

    $sale = Order::$instance = new Order();
    $point = ['id' => '90', 'address' => 'ПВЗ', 'phone' => '+79990000000'];
    foreach ([11 => 1, 12 => 2, 13 => 1, 14 => 1, 15 => 1] as $id => $account) {
        $sale->shipments[$id] = new Shipment($account);
        Shipments::bind(8, $id, $account, $point);
    }
    define('LANGUAGE_ID', 'ru');
    $APPLICATION = new class {
        public string $page = 'sale_order_view.php';
        public function GetCurPage(): string { return '/bitrix/admin/' . $this->page; }
    };
    $USER = new class {
        public bool $admin = false;
        public function IsAdmin(): bool { return $this->admin; }
    };
    $menu = [];
    Orders::onAdminContextMenuShow($menu);
    $USER->admin = true;
    $APPLICATION->page = 'sale_order.php';
    Orders::onAdminContextMenuShow($menu);
    $APPLICATION->page = 'sale_order_view.php';
    \Bitrix\Main\Context::$orderId = 99;
    Orders::onAdminContextMenuShow($menu);
    check(!$menu && !\Bitrix\Main\Page\Asset::$files, 'No popup outside linked admin orders');
    \Bitrix\Main\Context::$orderId = 8;
    Access::$visible = false;
    Orders::onAdminContextMenuShow($menu);
    check(!$menu && !\Bitrix\Main\Page\Asset::$files, 'Order rights are checked before displaying the popup');
    Access::$visible = true;
    Orders::onAdminContextMenuShow($menu);
    check(count($menu) === 1 && $menu[0]['LINK'] === '/bitrix/admin/chestnov_ozon_orders.php?lang=ru&order_id=8&from_order=Y',
        'Several shipments open a list for this order');
    check(\Bitrix\Main\Page\Asset::$files === [
        '/local/modules/chestnov.ozondelivery/assets/admin-orders.css',
        '/local/modules/chestnov.ozondelivery/assets/admin-orders.js',
    ], 'Order assets');
    foreach (\Bitrix\Main\Page\Asset::$files as $asset) {
        check(is_file(dirname(__DIR__) . '/assets/' . basename($asset)), 'Missing dialog asset');
    }
    $menu = [];
    Shipments::bind(9, 16, 1, $point);
    $APPLICATION->page = 'sale_order_edit.php';
    \Bitrix\Main\Context::$orderId = 9;
    Orders::onAdminContextMenuShow($menu);
    check(count($menu) === 1 && str_contains($menu[0]['LINK'], '&order_id=9&shipment_id=16&from_order=Y'),
        'A single shipment opens directly on the edit screen');
    $menu = [];
    \Bitrix\Main\Context::$orderId = 99;
    Manage::$available = [99 => [1]];
    Orders::onAdminContextMenuShow($menu);
    check(count($menu) === 1 && str_contains($menu[0]['LINK'], '&order_id=99&from_order=Y'),
        'Unbound shipments can be selected when a candidate exists');
    \Bitrix\Main\Context::$orderId = 0;
    foreach (['sale_order_create.php', 'sale_order_edit.php'] as $page) {
        $menu = [];
        $APPLICATION->page = $page;
        Access::$write = false;
        Orders::onAdminContextMenuShow($menu);
        check(!$menu, 'Read-only access does not offer creation');
        Access::$write = true;
        Orders::onAdminContextMenuShow($menu);
        check(count($menu) === 1 && str_contains($menu[0]['LINK'], '&new_order=Y&from_order=Y'),
            'New order pickup point selection');
    }
    $row = Shipments::find(11);
    $sale->paid = false;
    rejected(fn() => Orders::preview($row));
    $sale->paid = true;
    $sale->email = '';
    rejected(fn() => Orders::preview($row));
    $sale->email = 'test@example.invalid';
    $review = Orders::preview($row);
    Cargo::$qty++;
    rejected(fn() => Orders::create($row, $review['fingerprint']));
    Cargo::$qty--;
    check(!Api::$requests, 'No remote writes during preflight');
    Api::$queue[] = ['/v2/order/create', ['order_number' => 'A-1', 'postings'=>['S-1','S-2']]];
    Orders::create($row, $review['fingerprint']);
    check(json_decode(Shipments::find(11)['POSTINGS'], true) === ['S-1','S-2'], 'Preserve Seller posting numbers');
    check($sale->shipments[11]->getField('TRACKING_NUMBER') === 'A-1', 'Tracking number assigned');
    check($sale->shipments[12]->getField('TRACKING_NUMBER') === '', 'Second shipment untouched');
    check(Api::$requests[0][2]['checkout']['shipment_id'] === 11, 'Correct shipment in payload');
    rejected(fn() => Shipments::change($row, 'CREATING'));
    rejected(fn() => Orders::preview(Shipments::find(11)));
    Shipments::bind(8, 11, 2, ['id' => '100']);
    check(Shipments::find(11)['POINT_ID'] === '90', 'Cannot rebind a submitted shipment');
    check(Orders::refresh(Shipments::find(11)) === 'delivering', 'Seller status is available before cancellation');
    check(Tracking::data(Shipments::find(11))['details']['S-2'] === 'delivering', 'Store all posting statuses');
    $choices = [
        ['/v1/order/cancel/check', ['cancellable' => true]],
        ['/v1/cancel-reason/list-by-order', ['reasons' => [['id' => 508, 'name' => 'Пример']]]],
    ];
    Api::$queue = $choices;
    rejected(fn() => Orders::cancel(Shipments::find(11), 900));
    Api::$queue = [...$choices, ['/v1/order/cancel', ['message' => 'ok']],
        ['/v1/order/cancel/status', ['state' => 'На подтверждении']],
        ['/v1/order/cancel/status', ['state' => 'Подтверждена']]];
    Orders::cancel(Shipments::find(11), 508);
    rejected(fn() => Orders::cancel(Shipments::find(11), 508));
    Orders::refresh(Shipments::find(11));
    check(Shipments::find(11)['STATE'] === 'CANCELLING', 'No premature cancellation');
    Orders::refresh(Shipments::find(11));
    check(Shipments::find(11)['STATE'] === 'CANCELLED', 'Confirmed seller cancellation');

    $row = Shipments::find(12);
    Api::$queue = [
        ['/v1/order/create', ['order_number' => 'B-1', 'postings' => [['posting_number' => 'B-1-2']]]],
        ['/v1/posting/approve', []],
        ['/v1/posting/info', ['postings' => [['posting_number' => 'B-1-2', 'order_number' => 'B-1', 'status' => 'ready_for_shipping']]]],
        ['/v1/posting/info', ['postings' => [['posting_number' => 'B-1-2', 'order_number' => 'B-1', 'status' => 'ready_for_shipping']]]],
        ['/v1/posting/cancel', []],
        ['/v1/posting/info', ['postings' => [['posting_number' => 'B-1-2', 'order_number' => 'B-1', 'status' => 'canceled']]]],
    ];
    $review = Orders::preview($row);
    check($review['parcel']['cost']['amount'] === '125.20' && $review['parcel']['dimensions']['weight_g'] === 400,
        'Quotes include the price and dimensions');
    Delivery::$cutoff = '2027-01-04T11:00:00Z';
    rejected(fn() => Orders::create($row, $review['fingerprint']));
    Orders::create($row, Orders::preview($row)['fingerprint']);
    check((bool)preg_match('/^[0-9a-f-]{36}$/D', end(Api::$requests)[3]), 'Business idempotency key');
    Orders::approve(Shipments::find(12));
    rejected(fn() => Orders::approve(Shipments::find(12)));
    check(Shipments::find(12)['STATE'] === 'APPROVING', 'Wait for confirmation of assembly');
    Orders::refresh(Shipments::find(12));
    check(Shipments::find(12)['STATE'] === 'APPROVED', 'Ready to print a label');
    Orders::cancel(Shipments::find(12), 0);
    Orders::refresh(Shipments::find(12));
    check(Shipments::find(12)['STATE'] === 'CANCELLED', 'Confirmed business cancellation');
    foreach ([13 => new RuntimeException('Timeout'), 14 => ['message' => 'no order_number']] as $id => $failure) {
        Api::$queue[] = ['/v2/order/create', $failure];
        $row = Shipments::find($id);
        rejected(fn() => Orders::create($row, Orders::preview($row)['fingerprint']));
        check(Shipments::find($id)['STATE'] === 'UNCERTAIN', 'Ambiguous reply prevents re-submission');
        rejected(fn() => Orders::preview(Shipments::find($id)));
    }
    $sale->saveFails = true;
    Api::$queue[] = ['/v2/order/create', ['order_number' => 'A-2']];
    $row = Shipments::find(15);
    rejected(fn() => Orders::create($row, Orders::preview($row)['fingerprint']));
    $sale->saveFails = false;
    $sale->shipments[15] = new Shipment(1);
    Orders::syncTracking(Shipments::find(15));
    check($sale->shipments[15]->getField('TRACKING_NUMBER') === 'A-2', 'Local retry without duplicate');
    check(Api::$queue === [] && count(Api::$requests) === 17, 'All requests match the expected routes');
    check(Orders::stateForStatus('business', 'forming_failed', 'APPROVING') === 'CREATED', 'Assembly can be retried after failure');
    check(Orders::stateForStatus('business', 'delivered', 'CANCELLING') === 'DELIVERED', 'Delivery beats a pending cancellation');
    check(Orders::stateForStatus('seller', 'Отклонена', 'CANCELLING') === 'CREATED', 'Seller cancellation refused');
    check(Orders::statusTitle('in_delivery_point') === 'В пункте выдачи', 'Russian status');
    rejected(fn() => Orders::readStatus(2, 'B-1/??'));
    $remote = ['posting_number' => 'B-2-1', 'order_number' => 'B-2', 'posting_external_id' => '8-17-1',
        'delivery' => ['delivery_point_id' => 90, 'full_address' => 'ignored'],
        'status' => 'in_courier_service', 'delivery_at' => '2027-01-07T12:30:00Z'];
    $answer = static fn(array ...$entries) => ['/v1/posting/info', ['postings' => $entries]];
    Api::$queue[] = $answer($remote);
    $read = Orders::readStatus(2, 'B-2-1');
    check($read['order_number'] === 'B-2' && $read['posting_external_id'] === '8-17-1'
        && $read['delivery_point_id'] === '90' && !isset($read['delivery']), 'Read identifiers without address data');
    foreach ([$answer($remote, $remote), $answer(['posting_number' => 'other'] + $remote),
        $answer(['status' => 'bad'] + $remote), $answer(['delivery_at' => 'bad'] + $remote)] as $invalid) {
        Api::$queue[] = $invalid;
        rejected(fn() => Orders::readStatus(2, 'B-2-1'));
    }
    Shipments::bind(8, 17, 2, $point);
    $binding = Shipments::change(Shipments::find(17), 'APPROVED', [
        'OZON_NUMBER' => 'B-2', 'POSTINGS' => '["B-2-1"]', 'MODE' => 'business',
    ]);
    Api::$queue[] = $answer(['order_number' => 'other'] + $remote);
    rejected(fn() => Orders::refresh($binding));
    check(Shipments::find(17) === $binding, 'Mismatched order number refused');
    Api::$queue[] = $answer($remote);
    rejected(fn() => Orders::cancel($binding, 0));
    $binding = Shipments::find(17);
    check(!Orders::canCancel($binding) && Orders::canRefresh($binding), 'Courier shipment is no longer cancellable');
    check($binding['DELIVERY_AT'] === $remote['delivery_at'], 'Delivery date stored');
    Api::$queue[] = $answer($remote);
    Orders::refresh($binding);
    check(Shipments::find(17) === $binding, 'Unchanged status preserves form revision');
    Api::$queue[] = $answer(['status' => 'delivered'] + $remote);
    Orders::refresh($binding);
    $binding = Shipments::find(17);
    check($binding['STATE'] === 'DELIVERED' && Orders::isTerminal($binding), 'Terminal delivery recorded');
    rejected(fn() => Orders::refresh($binding));
    rejected(fn() => Orders::cancel($binding, 0));
    check(Api::$queue === [], 'No writes for terminal shipments');
    Cargo::$qty = 2;
    Cargo::$limit = 1;
    $sale->shipments[21] = new Shipment(2);
    Shipments::bind(8,21,2,$point);
    $row = Shipments::find(21);
    $preview = Orders::preview($row);
    check(count($preview['parcel']['boxes'])===2 && $preview['parcel']['cost']['amount']==='250.40','Combined quote');
    $p1 = ['request_id'=>1,'posting_number'=>'B-3-1','posting_external_id'=>'8-21-1','order_number'=>'B-3'];
    $p2 = ['request_id'=>2,'posting_number'=>'B-3-2','posting_external_id'=>'8-21-2','order_number'=>'B-3'];
    Api::$queue[] = ['/v1/order/create',['order_number'=>'B-3','postings'=>[$p2,$p1]]];
    Orders::create($row,$preview['fingerprint']);
    $row = Shipments::find(21);
    check($row['STATE']==='MULTI' && Tracking::data($row)['numbers']===['B-3-1','B-3-2'] && !Orders::canCancel($row),'Ordered by box ID');
    rejected(fn()=>Orders::approve($row));
    rejected(fn()=>Orders::cancel($row,0));
    rejected(fn()=>Tracking::action($row,'B-3-9','approve'));
    Api::$queue[] = $answer($p1+['status'=>'created']);
    Api::$queue[] = ['/v1/posting/approve',[]];
    Tracking::action($row,'B-3-1','approve');
    $row = Shipments::find(21);
    check(end(Api::$requests)[2]===['posting_number'=>'B-3-1'] && Tracking::allowed($row,'B-3-2','approve'),'Only first parcel approved');
    rejected(fn()=>Tracking::action($row,'B-3-1','approve'));
    Api::$queue[] = $answer($p1+['status'=>'ready_for_shipping']);
    rejected(fn()=>Orders::refresh($row));
    check(Shipments::find(21)===$row,'Incomplete response leaves state untouched');
    Api::$queue[] = $answer($p2+['status'=>'created'],$p1+['status'=>'ready_for_shipping']);
    Orders::refresh($row);
    $row = Shipments::find(21);
    check(Tracking::allowed($row,'B-3-1','label') && !Tracking::allowed($row,'B-3-2','label'),'Only first label ready');
    Api::$queue[] = $answer($p2+['status'=>'created']);
    Api::$queue[] = ['/v1/posting/cancel',new RuntimeException('Timeout')];
    rejected(fn()=>Tracking::action($row,'B-3-2','cancel'));
    $row = Shipments::find(21);
    check(end(Api::$requests)[2]===['posting_number'=>'B-3-2'] && Tracking::allowed($row,'B-3-1','label'),'Only second parcel cancellation requested');
    rejected(fn()=>Tracking::action($row,'B-3-2','cancel'));
    Api::$queue[] = $answer($p1+['status'=>'delivered'],$p2+['status'=>'canceled']);
    Orders::refresh($row);
    $row = Shipments::find(21);
    check($row['STATE']==='PARTIAL' && !Tracking::data($row)['pending'] && Orders::isTerminal($row) && !Api::$queue,'Partial delivery is terminal');
    $sale->shipments[22] = new Shipment(2);
    Shipments::bind(8,22,2,$point);
    $row = Shipments::find(22);
    Api::$queue[] = ['/v1/order/create',['order_number'=>'B-4','postings'=>[['request_id'=>1,'posting_number'=>'B-4-1']]]];
    rejected(fn()=>Orders::create($row,Orders::preview($row)['fingerprint']));
    $row = Shipments::find(22);
    check($row['STATE']==='UNCERTAIN' && json_decode($row['POSTINGS'],true)['expected']===2,'Missing creation result blocks duplicate');
    rejected(fn()=>Orders::preview($row));
    echo "orders OK\n";
}
