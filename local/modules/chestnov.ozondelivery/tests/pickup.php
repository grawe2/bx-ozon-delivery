<?php
declare(strict_types=1);

// Автономный сценарий оформления заказа. Сеть и база Битрикса не используются.
namespace {
    if (PHP_SAPI !== 'cli' || defined('B_PROLOG_INCLUDED')) {
        exit;
    }

    final class CJSCore
    {
        public static function Init(array $extensions): void {}
    }

    final class CEventLog
    {
        public static array $events = [];
        public static function Add(array $fields): void { self::$events[] = $fields; }
    }

    final class PickupRows
    {
        public function __construct(private array $rows) {}
        public function fetch(): array|false { return array_shift($this->rows) ?? false; }
    }

    final class PickupResult
    {
        public function __construct(private bool $ok = true) {}
        public function isSuccess(): bool { return $this->ok; }
    }
}

namespace Bitrix\Main {
    class Error
    {
        public function __construct(public string $message, public string $code = '') {}
    }

    final class Context
    {
        public static array $post = [];
        public static function getCurrent(): self { return new self(); }
        public function getRequest(): self { return $this; }
        public function getPost(string $name): mixed { return self::$post[$name] ?? null; }
    }

    final class Event
    {
        public function __construct(private array $fields) {}
        public function getParameter(string $key): mixed { return $this->fields[$key] ?? null; }
    }

    final class EventResult
    {
        public const SUCCESS = 1, ERROR = 2;
        public function __construct(public int $type, public mixed $data, public string $module) {}
    }

    final class Loader
    {
        public static function includeModule(string $id): bool { return in_array($id, ['catalog', 'iblock'], true); }
    }

    final class Application
    {
        public static array $locks = [];
        public static function getConnection(): self { return new self(); }
        public function lock(string $name, int $seconds): bool
        {
            if (isset(self::$locks[$name])) return false;
            return self::$locks[$name] = true;
        }
        public function unlock(string $name): void { unset(self::$locks[$name]); }
    }
}

namespace Bitrix\Main\ORM\Data {
    class DataManager
    {
        public static array $saved = [];
        public static function getByPrimary(int $id): \PickupRows
        {
            return new \PickupRows(isset(self::$saved[$id]) ? [self::$saved[$id]] : []);
        }
        public static function add(array $row): \PickupResult
        {
            self::$saved[$row['SHIPMENT_ID']] = $row;
            return new \PickupResult();
        }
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

namespace Bitrix\Sale\Delivery {
    final class CalculationResult
    {
        public array $errors = [];
        public float $price = 0;
        public string $description = '';
        public function setDeliveryPrice(float $price): void { $this->price = $price; }
        public function setDescription(string $text): void { $this->description = $text; }
        public function addError(\Bitrix\Main\Error $error): void { $this->errors[] = $error; }
    }
}

namespace Bitrix\Sale\Delivery\Services {
    abstract class Base
    {
        public function __construct(protected array $config, private string $currency = 'RUB') {}
        public function getId(): int { return 123; }
        public function getCurrency(): string { return $this->currency; }
        public function calculate(\Bitrix\Sale\Shipment $shipment): \Bitrix\Sale\Delivery\CalculationResult
        {
            return $this->calculateConcrete($shipment);
        }
    }

    final class Manager
    {
        public static array $row = [];
        public static function getById(int $id): array|false
        {
            return match ($id) {
                123 => self::$row,
                321 => ['CLASS_NAME' => '\\Other\\Service', 'ACTIVE' => 'Y'],
                default => false,
            };
        }
    }
}

namespace Bitrix\Sale\Location {
    final class LocationTable
    {
        public static function getPathToNodeByCode(string $code, array $query): \PickupRows
        {
            if (($query['filter']['=NAME.LANGUAGE_ID'] ?? '') !== 'ru') {
                throw new \LogicException('Requested location language');
            }
            $region = ['DEPTH_LEVEL'=>2, 'PLACE_TYPE'=>'REGION', 'PLACE_NAME'=>'Свердловская область'];
            $country = ['DEPTH_LEVEL'=>1, 'PLACE_TYPE'=>'COUNTRY', 'PLACE_NAME'=>'Россия'];
            return new \PickupRows(match ($code) {
                'EKB' => [
                    ['DEPTH_LEVEL'=>4, 'PLACE_TYPE'=>'STREET', 'PLACE_NAME'=>'Улица покупателя'],
                    ['DEPTH_LEVEL'=>3, 'PLACE_TYPE'=>'CITY', 'PLACE_NAME'=>'Екатеринбург'],
                    $region, $country,
                ],
                'VLG' => [
                    $country, $region,
                    ['DEPTH_LEVEL'=>3, 'PLACE_TYPE'=>'VILLAGE', 'PLACE_NAME'=>'Село "Новое"'],
                ],
                'REG' => [$country, $region],
                default => [],
            });
        }

        public static function getList(array $query): \PickupRows
        {
            return new \PickupRows(($query['filter']['=CODE'] ?? '') === 'EKB'
                ? [['LATITUDE' => '56.84', 'LONGITUDE' => '60.60']] : []);
        }
    }
}

namespace Bitrix\Catalog {
    final class ProductTable
    {
        public static function getList(array $params): \PickupRows
        {
            return new \PickupRows([['ID'=>101, 'WEIGHT'=>200, 'WIDTH'=>20, 'HEIGHT'=>10, 'LENGTH'=>150]]);
        }
    }
}

namespace Bitrix\Iblock {
    final class ElementTable
    {
        public static bool $missingOffer = false;
        public static function getList(array $query): \PickupRows
        {
            return new \PickupRows(array_map(static fn($id) => [
                'ID' => $id, 'IBLOCK_ID' => 51, 'XML_ID' => self::$missingOffer ? '' : 'sku-' . $id,
            ], $query['filter']['@ID']));
        }
    }
}

namespace Bitrix\Sale {
    final class ResultError extends \Bitrix\Main\Error {}

    final class Property
    {
        public function __construct(private int $id, public string $value) {}
        public function getPropertyId(): int { return $this->id; }
        public function getValue(): string { return $this->value; }
        public function setValue(string $value): \PickupResult
        {
            $this->value = $value;
            return new \PickupResult();
        }
    }

    final class Order
    {
        public int $id = 0;
        public array $shipments = [];
        public array $props;
        public function __construct(public string $site = 's1')
        {
            $this->props = [
                'PHONE' => new Property(11, '8 (999) 555-23-23'),
                'EMAIL' => new Property(12, 'buyer@example.test'),
                'DELIVERY_ADDRESS' => new Property(13, 'улица покупателя'),
                'LOCATION' => new Property(14, 'EKB'),
            ];
        }
        public function getId(): int { return $this->id; }
        public function getSiteId(): string { return $this->site; }
        public function getShipmentCollection(): array { return $this->shipments; }
        public function getPropertyCollection(): self { return $this; }
        public function getDeliveryLocation(): Property { return $this->props['LOCATION']; }
        public function getPhone(): Property { return $this->props['PHONE']; }
        public function getUserEmail(): Property { return $this->props['EMAIL']; }
        public function getItemByOrderPropertyCode(string $code): ?Property { return $this->props[$code] ?? null; }
    }

    final class Shipment
    {
        public int $id = 0;
        public int $quantity = 2;
        public float $price = 100.25;
        public function __construct(private Order $order, public int $delivery = 123, private bool $system = false)
        {
            $order->shipments[] = $this;
        }
        public function getId(): int { return $this->id; }
        public function getDeliveryId(): int { return $this->delivery; }
        public function isSystem(): bool { return $this->system; }
        public function getCollection(): self { return $this; }
        public function getOrder(): Order { return $this->order; }
        public function getShipmentItemCollection(): array { return [$this]; }
        public function getBasketItem(): self { return $this; }
        public function getQuantity(): int { return $this->quantity; }
        public function getProductId(): int { return 101; }
        public float $basePrice = 0;
        public function getField(string $name): mixed { return $name === 'BASE_PRICE_DELIVERY' ? $this->basePrice : 'Коронка'; }
        public function getPrice(): float { return $this->price; }
        public function getCurrency(): string { return 'RUB'; }
    }
}

namespace Chestnov\OzonDelivery {
    use Bitrix\Main\Application;
    use Bitrix\Main\Context;
    use Bitrix\Main\Event;
    use Bitrix\Main\EventResult;
    use Bitrix\Main\Page\Asset;
    use Bitrix\Sale\Delivery\Services\Manager;
    use Bitrix\Sale\Order;
    use Bitrix\Sale\Shipment;

    final class Accounts
    {
        public static bool $business = false;
        public static function get(int $id): array
        {
            if ($id !== 7) throw new \LogicException('Неверный кабинет продавца');
            return self::$business ? ['MODE'=>'business','METHOD_ID'=>912] : ['MODE' => 'seller', 'MAPPING' => [51 => 'XML_ID']];
        }
    }

    final class BusinessPoints
    {
        public static function info(int $account, array $ids): array
        {
            return [['id'=>'42', 'name'=>'ПВЗ 42', 'address'=>'Площадь 1', 'hours'=>'10–20']];
        }
    }

    final class Api
    {
        public static array $calls = [];
        public static string $deliveryType = 'PVZ';
        public static function post(int $account, string $endpoint, array $params): array
        {
            same($account, 7);
            self::$calls[] = [$endpoint, $params];
            return match ($endpoint) {
                '/v1/delivery/check-client' => ['can_be_delivered'=>true],
                '/v1/order/checkout' => ['results'=>[['request_id'=>1, 'posting'=>[
                    'estimated_delivery_days'=>2, 'estimated_delivery_cost'=>['currency_code'=>'RUB','amount'=>'236.91'],
                    'estimated_insurance_cost'=>['currency_code'=>'RUB','amount'=>'7.50'],
                ]]]],
                '/v1/delivery/check' => ['is_possible' => false],
                '/v1/delivery/map' => ['clusters' => [[
                    'coordinate' => ['lat' => 56.9, 'long' => 60.7], 'map_point_ids' => ['42'],
                ]]],
                '/v1/delivery/point/info' => ['points' => [[
                    'enabled' => true, 'delivery_method' => [
                        'map_point_id' => 42, 'address' => 'Екатеринбург, дом 15', 'name' => 'ПВЗ 42',
                        'coordinates' => ['lat' => 56.9, 'long' => 60.7],
                    ],
                ]]],
                '/v2/delivery/checkout' => ['splits' => [[
                    'items' => [['offer_id' => 'sku-101', 'quantity' => 2]],
                    'delivery_method' => ['id' => 5, 'delivery_type'=>self::$deliveryType, 'timeslots' => [[
                        'timeslot_id' => 6, 'logistic_date_range' => ['from'=>'2030-01-07T08:00:00Z', 'to' => '2030-01-07T10:00:00Z'],
                        'client_date_range' => ['to' => '2030-01-08T10:00:00Z'],
                    ]]],
                ]]],
                default => throw new \LogicException('Неожиданный запрос ' . $endpoint),
            };
        }
    }

    foreach (['phone', 'courier', 'delivery', 'business', 'cargo', 'points', 'shipments', 'checkout', 'handler'] as $name) {
        require __DIR__ . '/../lib/' . $name . '.php';
    }

    function same(mixed $actual, mixed $expected): void
    {
        if ($actual !== $expected) {
            throw new \RuntimeException('Несовпадение: ' . var_export([$actual, $expected], true));
        }
    }

    function request(string $action, array $options = []): array
    {
        return Checkout::pickup($options + [
            'action' => $action, 'delivery' => '123', 'site' => 's1', 'location' => 'EKB',
            'phone' => '79995552323', 'ids' => '["42"]', 'point' => '42',
        ]);
    }

    function blocked(string $action, array $options = []): void
    {
        try {
            request($action, $options);
        } catch (\DomainException) {
            return;
        }
        throw new \RuntimeException('Не отклонён запрос ' . $action);
    }

    function refused(Event $event): void
    {
        $result = Checkout::beforeSave($event);
        same($result?->type, EventResult::ERROR);
        same($result->data->code, 'CHESTNOV_OZON_PICKUP');
    }

    date_default_timezone_set('UTC');
    $_SESSION = [];
    $connection = ['MAIN' => ['ACCOUNT_ID' => 7, 'PRICE' => '125,45', 'YANDEX_KEY' => 'A"&B']];
    Manager::$row = ['CONFIG' => $connection, 'CLASS_NAME' => '\\' . Handler::class, 'ACTIVE' => 'Y'];
    $handler = new Handler($connection);
    $order = new Order();
    $shipment = new Shipment($order);
    new Shipment($order, 123, true);
    new Shipment($order, 321);
    $new = new Event(['ENTITY' => $order, 'IS_NEW' => true]);
    $old = new Event(['ENTITY' => $order, 'IS_NEW' => false]);
    $foreign = new Order();
    new Shipment($foreign, 321);
    same(Checkout::beforeSave(new Event(['ENTITY' => $foreign])), null);
    same(Checkout::beforeSave(new Event(['ENTITY' => null])), null);
    same(Checkout::handlers()->type, EventResult::SUCCESS);
    blocked('restore');
    refused($new);
    same(count((new Handler($connection, 'USD'))->calculate($shipment)->errors), 1);
    $order->props['LOCATION']->value = 'REG';
    same(str_contains($handler->calculate($shipment)->description, 'data-city=""'), true);
    $order->props['LOCATION']->value = 'VLG';
    $village = $handler->calculate($shipment)->description;
    same(str_contains($village, 'data-city="Россия, Свердловская область, Село &quot;Новое&quot;"'), true);
    same(str_contains($village, 'data-lat=""'), true);
    $order->props['LOCATION']->value = 'EKB';
    \Bitrix\Iblock\ElementTable::$missingOffer = true;
    same(count($handler->calculate($shipment)->errors), 1);
    $failed = ['JS_DATA'=>['DELIVERY'=>[123=>['ID'=>123],321=>['ID'=>321]]]];
    $params = [];
    Checkout::onJsData($failed, $params);
    same(array_keys($failed['JS_DATA']['DELIVERY']), [321]);
    \Bitrix\Iblock\ElementTable::$missingOffer = false;
    $calc = $handler->calculate($shipment);
    same($calc->errors, []);
    same($calc->price, 125.45);
    same(str_contains($calc->description, 'Улица покупателя'), false);
    foreach (['class="chestnov-ozon"', 'data-delivery="123"', 'data-site="s1"', 'data-location="EKB"',
              'data-city="Россия, Свердловская область, Екатеринбург"',
              'data-phone-id="11"', 'data-email-id="12"', 'data-address-id="13"', 'data-location-id="14"',
              'data-key="A&quot;&amp;B"', 'data-lat="56.84"', 'data-lon="60.6"'] as $attribute) {
        same(str_contains($calc->description, $attribute), true);
    }
    $js = ['JS_DATA' => ['DELIVERY' => [123 => ['DESCRIPTION' => 'ПВЗ'], 321 => ['DESCRIPTION' => 'Другой']]]];
    $parameters = [];
    Checkout::onJsData($js, $parameters);
    Checkout::onJsData($js, $parameters);
    same($js['JS_DATA']['DELIVERY'][123]['DESCRIPTION'], 'ПВЗ' . $calc->description);
    same($js['JS_DATA']['DELIVERY'][321]['DESCRIPTION'], 'Другой');
    same($js['JS_DATA']['DELIVERY'][123]['LOGOTIP_SRC'], '/local/modules/chestnov.ozondelivery/assets/pickup.svg');
    same(isset($js['JS_DATA']['DELIVERY'][321]['LOGOTIP_SRC']), false);
    same(count(Asset::$files), 2);
    same(request('restore'), ['point' => null]);
    blocked('check', ['site' => 's2']);
    blocked('check', ['delivery' => '321']);
    blocked('check', ['location' => 'MSK']);
    blocked('select');
    blocked('points');
    same(Api::$calls, []);

    same(request('check'), ['emailRequired' => true]);
    blocked('points', ['phone' => '79995550000']);
    blocked('points', ['ids' => '{"not":"list"}']);
    $map = request('map', ['south' => '56', 'west' => '60', 'north' => '57', 'east' => '61', 'zoom' => '12']);
    same($map['clusters'][0]['ids'], ['42']);
    same(request('points')['points'][0]['address'], 'Екатеринбург, дом 15');
    blocked('select', ['point' => '43']);
    $picked = request('select', ['account' => '99', 'address' => 'Подмена', 'items' => [['quantity' => 4]]]);
    same($picked['point'], [
        'id' => '42', 'address' => 'Екатеринбург, дом 15', 'name' => 'ПВЗ 42',
        'phone' => '79995552323', 'hours' => '', 'description' => '',
        'eta' => 'до 08.01.2030', 'emailRequired' => true,
    ]);
    $last = end(Api::$calls);
    same($last[0], '/v2/delivery/checkout');
    same($last[1]['items'], [['offer_id' => 'sku-101', 'quantity' => 2]]);
    same($last[1]['delivery_type']['pick_up']['map_point_id'], 42);
    $handler->calculate($shipment);
    same(request('restore'), $picked);
    $savedSession = $_SESSION;
    request('clear', ['point'=>'43']);
    same(request('restore'), $picked);
    request('clear');
    same(request('restore'), ['point'=>null]);
    $_SESSION = $savedSession;
    $_SESSION['chestnov.ozondelivery.checkout']['s1'][123]['expires'] = time() - 3;
    same(request('restore'), ['point' => null]);
    Context::$post = ['CHESTNOV_OZON_POINT' => '42'];
    refused($new);
    $_SESSION = $savedSession;
    $_SESSION['chestnov.ozondelivery.checkout']['s1'][123]['until'] = time() - 3;
    blocked('restore');
    $_SESSION = $savedSession;
    Context::$post = [];
    refused($new);
    Context::$post = ['CHESTNOV_OZON_POINT' => '43'];
    refused($new);
    Context::$post = ['CHESTNOV_OZON_POINT' => '42'];
    foreach (['PHONE' => '79995550000', 'LOCATION' => 'MSK', 'EMAIL' => 'invalid'] as $code => $wrong) {
        $property = $order->props[$code];
        $was = $property->value;
        $property->value = $wrong;
        refused($new);
        $property->value = $was;
    }
    Manager::$row['ACTIVE'] = 'N';
    blocked('restore');
    refused($new);
    Manager::$row['ACTIVE'] = 'Y';
    Manager::$row['CONFIG']['MAIN']['ACCOUNT_ID'] = 8;
    blocked('restore');
    refused($new);
    Manager::$row['CONFIG'] = $connection;
    $shipment->quantity = 3;
    refused($new);
    $handler->calculate($shipment);
    same(request('restore'), ['point' => null]);
    $_SESSION = $savedSession;
    $shipment->quantity = 2;
    $shipment->price = 99;
    refused($new);
    $shipment->price = 100.25;
    $order->site = 's2';
    refused($new);
    $order->site = 's1';
    Context::$post = ['order'=>['CHESTNOV_OZON_POINT'=>'42']];
    same(Checkout::beforeSave($new), null);
    Context::$post = ['CHESTNOV_OZON_POINT'=>'42'];
    same(Checkout::beforeSave($new), null);
    same($order->props['DELIVERY_ADDRESS']->value, 'Екатеринбург, дом 15');
    same(ShipmentRecordTable::$saved, []);
    $order->id = 900;
    $shipment->id = 901;
    Checkout::afterSave($old);
    same(ShipmentRecordTable::$saved, []);
    Checkout::afterSave($new);
    same(array_keys(ShipmentRecordTable::$saved), [901]);
    $link = Shipments::find(901);
    same($link['ORDER_ID'], 900);
    same($link['ACCOUNT_ID'], 7);
    same($link['POINT_ID'], '42');
    same($link['STATE'], 'READY');
    same($link['ADDRESS'], 'Екатеринбург, дом 15');
    same(Application::$locks, []);
    same(\CEventLog::$events, []);
    blocked('restore');
    Context::$post = [];
    same(Checkout::beforeSave($old), null);
    Checkout::afterSave($new);
    same($handler->calculate($shipment)->description, '');
    same(Shipments::find(901), $link);
    blocked('restore');
    $_SESSION = [];
    $connection['MAIN']['TARIFF'] = 'ozon';
    Manager::$row['CONFIG'] = $connection;
    $auto = new Handler($connection);
    $order = new Order();
    $shipment = new Shipment($order);
    $event = new Event(['ENTITY'=>$order,'IS_NEW'=>true]);
    same(count($auto->calculate($shipment)->errors), 1);
    Accounts::$business = true;
    same($auto->calculate($shipment)->price, 125.45);
    request('check');
    same(request('select')['point']['costText'], '236,91 ₽');
    same($auto->calculate($shipment)->price, 236.91);
    Context::$post = ['CHESTNOV_OZON_POINT'=>'42','price'=>'0'];
    $shipment->basePrice = 125.45;
    refused($event);
    $shipment->basePrice = 236.91;
    same(Checkout::beforeSave($event), null);
    request('clear');
    same($auto->calculate($shipment)->price, 125.45);
    refused($event);
    request('select');
    $shipment->quantity = 4;
    same($auto->calculate($shipment)->price, 125.45);
    refused($event);
    $shipment->quantity = 2;
    same($auto->calculate($shipment)->price, 236.91);
    same(Checkout::beforeSave($event), null);
    request('clear');
    $shipment->quantity = 4;
    $auto->calculate($shipment);
    $shipment->quantity = 2;
    same($auto->calculate($shipment)->price, 125.45);
    same(request('restore'), ['point'=>null]);
    // Курьер Seller. Передаём строки из формы checkout.js, без полей выбора ПВЗ.
    $_SESSION = Context::$post = Api::$calls = [];
    $connection['MAIN']['TARIFF'] = 'fixed';
    $connection['MAIN']['KIND'] = 'courier';
    Manager::$row['CONFIG'] = $connection;
    $courier = new Handler($connection);
    $order = new Order();
    $shipment = new Shipment($order);
    $event = new Event(['ENTITY'=>$order, 'IS_NEW'=>true]);
    same(count($courier->calculate($shipment)->errors), 1); // Бизнес.
    Accounts::$business = false;
    $noKey = $connection;
    $noKey['MAIN']['YANDEX_KEY'] = '  ';
    same(count((new Handler($noKey))->calculate($shipment)->errors), 1);
    $fields = [
        'city'=>'Екатеринбург', 'street'=>'Тестовая', 'house_number'=>'15к2', 'apartment'=>'90',
        'latitude'=>'56.8351333816', 'longitude'=>'60.631422',
    ];
    $post = static function (string $action, array $values = []): array {
        $body = $values + ['action'=>$action, 'delivery'=>'123', 'site'=>'s1', 'location'=>'EKB',
            'sessid'=>'test-session', 'phone'=>'79995552323'];
        parse_str(http_build_query($body), $input);
        return Checkout::pickup($input);
    };
    Manager::$row['CONFIG']['MAIN']['KIND'] = 'pickup';
    $handler->calculate($shipment);
    $post('check');
    blocked('courier', $fields); // В режиме ПВЗ нельзя выбрать адрес курьера.
    Manager::$row['CONFIG'] = $connection;
    $calc = $courier->calculate($shipment);
    same($calc->errors, []);
    same($calc->price, 125.45);
    same(str_contains($calc->description, 'data-kind="courier"'), true);
    same(str_contains($calc->description, 'data-city="Россия, Свердловская область, Екатеринбург"'), true);
    same($post('restore'), ['point'=>null]);
    blocked('courier', $fields);
    same($post('check'), ['emailRequired'=>true]);
    $checked = $_SESSION;
    $before = count(Api::$calls);
    foreach (['map','points','city','select'] as $operation) {
        blocked($operation);
    }
    foreach ([
        ['phone'=>'79995550000'], ['location'=>'VLG'], ['city'=>'Москва'], ['street'=>' '],
        ['house_number'=>''], ['apartment'=>str_repeat('1', 51)], ['latitude'=>'0'], ['latitude'=>'91'],
        ['longitude'=>'-181'], ['longitude'=>'abc'], ['latitude'=>''], ['street'=>str_repeat('Я', 201)],
    ] as $invalid) {
        $_SESSION = $checked; // Проверяем каждую ошибку независимо от ограничения частоты.
        blocked('courier', $invalid + $fields);
        same($post('restore'), ['point'=>null]);
    }
    same(count(Api::$calls), $before);
    $_SESSION = $checked;
    blocked('courier', $fields); // Ozon вернул PVZ вместо COURIER.
    same(end(Api::$calls)[0], '/v2/delivery/checkout');
    same($post('restore'), ['point'=>null]);
    Api::$deliveryType = 'COURIER';
    $withoutApartment = $post('courier', ['apartment'=>''] + $fields)['point'];
    same(isset($withoutApartment['courier']['apartment']), false);
    same($withoutApartment['address'], 'Екатеринбург, Тестовая, д. 15к2');
    $picked = $post('courier', $fields);
    $destination = [
        'country'=>'Россия', 'city'=>'Екатеринбург', 'street'=>'Тестовая', 'house_number'=>'15к2',
        'apartment'=>'90', 'coordinates'=>['latitude'=>56.8351334, 'longitude'=>60.631422],
    ];
    $point = $picked['point'];
    $id = $point['id'];
    same(preg_match('/^courier-[a-f0-9]{16}$/D', $id), 1);
    same($id !== $withoutApartment['id'], true);
    same($point['courier'], $destination);
    same($point['kind'], 'courier');
    same($point['address'], 'Екатеринбург, Тестовая, д. 15к2, кв. 90');
    same($point['phone'], '79995552323');
    same($point['emailRequired'], true);
    same($point['eta'], 'до 08.01.2030');
    same(end(Api::$calls), ['/v2/delivery/checkout', [
        'buyer_phone'=>'79995552323', 'delivery_schema'=>'MIX',
        'delivery_type'=>['courier'=>['coordinates'=>$destination['coordinates']]],
        'items'=>[['offer_id'=>'sku-101', 'quantity'=>2]],
    ]]);
    $courier->calculate($shipment);
    $post('clear', ['point'=>$withoutApartment['id']]);
    same($post('restore'), $picked);
    $confirmed = $_SESSION;
    Context::$post = ['CHESTNOV_OZON_POINT'=>$id];
    $post('clear', ['point'=>$id, 'phone'=>'']);
    same($post('restore'), ['point'=>null]);
    refused($event);
    $_SESSION = $confirmed;
    foreach (['42', $withoutApartment['id'], [$id], ''] as $wrong) {
        Context::$post = ['CHESTNOV_OZON_POINT'=>$wrong];
        refused($event);
    }
    Context::$post = ['order'=>['CHESTNOV_OZON_POINT'=>$id]];
    Manager::$row['CONFIG']['MAIN']['KIND'] = 'pickup';
    refused($event);
    Manager::$row['CONFIG'] = $connection;
    foreach (['PHONE'=>'79995550000', 'LOCATION'=>'VLG', 'EMAIL'=>''] as $code=>$wrong) {
        $was = $order->props[$code]->value;
        $order->props[$code]->value = $wrong;
        refused($event);
        $order->props[$code]->value = $was;
    }
    $shipment->quantity = 3;
    refused($event);
    $shipment->quantity = 2;
    same($order->props['DELIVERY_ADDRESS']->value, 'улица покупателя');
    $order->props['DELIVERY_ADDRESS']->value = 'Подмена адреса в форме';
    $before = count(Api::$calls);
    same(Checkout::beforeSave($event), null);
    same($order->props['DELIVERY_ADDRESS']->value, $point['address']);
    same(Shipments::find(903), null);
    $order->id = 902;
    $shipment->id = 903;
    Checkout::afterSave($event);
    $savedCourier = Shipments::find(903);
    same($savedCourier['ORDER_ID'], 902);
    same($savedCourier['POINT_ID'], $id);
    same($savedCourier['ADDRESS'], $point['address']);
    same($savedCourier['STATE'], 'READY');
    same(Courier::fromRow($savedCourier), $destination);
    same(Shipments::find(901), $link);
    same(count(Api::$calls), $before);
    same(Application::$locks, []);
    same(\CEventLog::$events, []);
    blocked('restore');
    echo "OK: ПВЗ и курьер Seller, расчёт, сессия, подмена, адрес и координаты, сохранение и привязка к отгрузке.\n";
}
