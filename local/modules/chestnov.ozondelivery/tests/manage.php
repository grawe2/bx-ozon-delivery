<?php
declare(strict_types=1);

// Сценарий из карточки заказа. Битрикс, каталог и HTTP заменены локальными данными.
namespace {
    if (PHP_SAPI !== 'cli' || defined('B_PROLOG_INCLUDED')) {
        exit;
    }
    define('ADMIN_SECTION', true);
    putenv('CHESTNOV_OZON_GEOCODER_KEY');
    function check_bitrix_sessid(): bool { return true; }

    function check(bool $ok, string $message): void
    {
        if (!$ok) throw new LogicException($message);
    }

    function rejects(callable $action, string $message): void
    {
        try {
            $action();
        } catch (DomainException|RuntimeException $error) {
            check(str_contains($error->getMessage(), $message), $error->getMessage());
            return;
        }
        throw new LogicException("Ожидался отказ ($message)");
    }

    final class Rows
    {
        public function __construct(private array $values) {}
        public function fetch(): array|false { return array_shift($this->values) ?? false; }
    }
    final class Result
    {
        public function __construct(private bool $ok = true) {}
        public function isSuccess(): bool { return $this->ok; }
        public function getWarningMessages(): array { return []; }
    }
    final class CEventLog
    {
        public static array $events = [];
        public static function Add(array $fields): void { self::$events[] = $fields; }
    }
    final class CMain
    {
        public static string $right = 'W';
        public static function GetUserRight(string $module): string { return $module === 'sale' ? 'W' : self::$right; }
    }
    final class CSaleOrder
    {
        public static bool $edit = true;
        public static function CanUserViewOrder(int $id): bool { return true; }
        public static function CanUserUpdateOrder(int $id, array $groups, string $site = ''): bool
        {
            return $id === 0 ? $site === 's1' : self::$edit;
        }
    }
    $USER = new class {
        public bool $admin = false;
        public function IsAdmin(): bool { return $this->admin; }
        public function IsAuthorized(): bool { return true; }
        public function GetUserGroupArray(): array { return [5]; }
    };
}

namespace Bitrix\Main {
    final class Loader
    {
        public static function includeModule(string $id): bool { return $id === 'sale'; }
    }
    final class Context
    {
        public static array $post = [];
        public static function getCurrent(): self { return new self(); }
        public function getRequest(): self { return $this; }
        public function getPost(string $key): mixed { return self::$post[$key] ?? null; }
    }
    final class Event
    {
        public function __construct(private array $fields) {}
        public function getParameter(string $key): mixed { return $this->fields[$key] ?? null; }
    }
    final class EventResult
    {
        public const ERROR = 2;
        public function __construct(public int $type, public mixed $data, public string $module) {}
    }
    final class Application
    {
        public static array $locks = [];
        public static int $commits = 0, $rollbacks = 0;
        public static function getConnection(): self { return new self(); }
        public function lock(string $name, int $seconds): bool
        {
            if (isset(self::$locks[$name])) return false;
            return self::$locks[$name] = true;
        }
        public function unlock(string $name): void { unset(self::$locks[$name]); }
        public function startTransaction(): void { check((bool)self::$locks, 'Запись без блокировки'); }
        public function commitTransaction(): void { ++self::$commits; }
        public function rollbackTransaction(): void { ++self::$rollbacks; }
    }
}

namespace Bitrix\Main\Config {
    final class Configuration
    {
        public static string $key = '';
        public static function getValue(string $name): array
        {
            check($name === 'chestnov_ozondelivery', 'Не тот раздел настроек');
            return ['geocoder_key'=>self::$key];
        }
    }
    final class Option
    {
        public static function get(string $module, string $key, string $default): string { return $default; }
    }
}

namespace Bitrix\Main\Web {
    final class HttpClient
    {
        public static array $requests = [];
        public static string $body = '';
        public static int $status = 200;
        public function __construct(array $settings)
        {
            check(!$settings['redirect'] && !$settings['disableSslVerification'] && !$settings['debugLevel']
                && !$settings['privateIp'] && $settings['bodyLengthMax'] <= 131072, 'Параметры запроса геокодера');
        }
        public function get(string $url): string
        {
            check(str_starts_with($url, 'https://geocode-maps.yandex.ru/v1/?'), 'Адрес геокодера');
            parse_str(parse_url($url, PHP_URL_QUERY), $params);
            self::$requests[] = $params;
            if (self::$status === 0) throw new \RuntimeException('Transport failure '.$url);
            return self::$body;
        }
        public function getStatus(): int { return self::$status; }
    }
}

namespace Bitrix\Main\ORM\Data {
    class DataManager
    {
        private static array $rows = [];
        public static function getByPrimary(int $id): \Rows
        {
            return new \Rows(isset(self::$rows[$id]) ? [self::$rows[$id]] : []);
        }
        public static function getCount(array $filter): int
        {
            return count(array_filter(self::$rows, static fn($row) => $row['ACCOUNT_ID'] === $filter['=ACCOUNT_ID']
                && $row['OZON_NUMBER'] === $filter['=OZON_NUMBER']));
        }
        public static function add(array $row): \Result
        {
            check(!isset(self::$rows[$row['SHIPMENT_ID']]), 'Повторная вставка');
            self::$rows[$row['SHIPMENT_ID']] = $row;
            return new \Result();
        }
        public static function update(int $id, array $fields): \Result
        {
            self::$rows[$id] = $fields + self::$rows[$id];
            return new \Result();
        }
    }
}

namespace Bitrix\Sale\Delivery\Services {
    final class Manager
    {
        public static string $active = 'Y';
        public static function getById(int $id): array|false
        {
            if ($id === 124) {
                return ['ID'=>124, 'NAME'=>'Курьер', 'ACTIVE'=>'Y', 'CLASS_NAME'=>'\Chestnov\OzonDelivery\Handler',
                    'CONFIG'=>['MAIN'=>['ACCOUNT_ID'=>8, 'KIND'=>'courier']]];
            }
            if ($id !== 123) return false;
            return ['ID'=>123, 'NAME'=>'Ozon', 'ACTIVE'=>self::$active, 'CLASS_NAME'=>'\Chestnov\OzonDelivery\Handler',
                'CONFIG'=>['MAIN'=>['ACCOUNT_ID'=>7]]];
        }
    }
    final class Table
    {
        public static function getList(array $params): \Rows
        {
            $service = Manager::getById(123);
            $filter = $params['filter'];
            check($filter['=ACTIVE'] === 'Y' && in_array($service['CLASS_NAME'], $filter['@CLASS_NAME'], true), 'Службы');
            return new \Rows([$service, Manager::getById(124)]);
        }
    }
}

namespace Bitrix\Sale\Location {
    final class LocationTable
    {
        public static function getPathToNodeByCode(string $code, array $params): \Rows
        {
            check($code === 'MSK', 'Неизвестный город');
            return new \Rows([['DEPTH_LEVEL'=>1, 'PLACE_NAME'=>'Москва', 'PLACE_TYPE'=>'CITY']]);
        }
    }
}

namespace Bitrix\Sale {
    use Bitrix\Main\Event;
    use Chestnov\OzonDelivery\Checkout;

    final class ResultError
    {
        public function __construct(public string $message, public string $code) {}
    }
    final class Property
    {
        public function __construct(private string $value) {}
        public function getValue(): string { return $this->value; }
        public function setValue(string $value): \Result { $this->value = $value; return new \Result(); }
    }
    final class Shipment
    {
        public array $fields = [];
        public int $quantity = 1;
        public function __construct(public int $id = 0, private int $delivery = 123) {}
        public function getId(): int { return $this->id; }
        public function getDeliveryId(): int { return $this->delivery; }
        public function isSystem(): bool { return false; }
        public function getPrice(): float { return 100.0; }
        public function getField(string $key): string { return $this->fields[$key] ?? ''; }
        public function setField(string $key, string $value): \Result
        {
            $this->fields[$key] = $value;
            return new \Result();
        }
    }
    final class Shipments extends \ArrayObject
    {
        public function getItemById(int $id): ?Shipment
        {
            foreach ($this as $shipment) if ($shipment->id === $id) return $shipment;
            return null;
        }
    }
    final class Order
    {
        private static array $saved = [];
        public Shipments $shipments;
        public Property $address;
        public string $location = '';
        public bool $canSave = true;
        public int $id = 0;
        public function __construct(public string $site = 's1')
        {
            $this->shipments = new Shipments([new Shipment()]);
            $this->address = new Property('Исходный адрес');
        }
        public function persist(int $id, int $sid): void
        {
            $this->id = $id;
            $this->shipments[0]->id = $sid;
            self::$saved[$id] = $this;
        }
        public static function load(int $id): ?self { return self::$saved[$id] ?? null; }
        public static function getList(array $params): \Rows
        {
            $rows = [];
            foreach ($params['filter']['@ID'] as $id) {
                if (isset(self::$saved[$id])) $rows[] = ['ID'=>$id, 'LID'=>self::$saved[$id]->site];
            }
            return new \Rows($rows);
        }
        public function getId(): int { return $this->id; }
        public function getSiteId(): string { return $this->site; }
        public function isCanceled(): bool { return false; }
        public function getShipmentCollection(): Shipments { return $this->shipments; }
        public function getPropertyCollection(): self { return $this; }
        public function getPhone(): Property { return new Property('8 (000) 000-00-00'); }
        public function getAddress(): Property { return $this->address; }
        public function getUserEmail(): Property { return new Property('test@example.invalid'); }
        public function getDeliveryLocation(): Property { return new Property($this->location); }
        public function getItemByOrderPropertyCode(string $code): ?Property
        {
            return in_array($code, ['FIRST_NAME','LAST_NAME'], true) ? new Property('Тест') : null;
        }
        public function getCurrency(): string { return 'RUB'; }
        public function isPaid(): bool { return true; }
        public function getPrice(): float { return 200.0; }
        public function getSumPaid(): float { return 200.0; }
        public function save(): \Result
        {
            $event = new Event(['ENTITY'=>$this, 'IS_NEW'=>false]);
            check(Checkout::beforeSave($event) === null, 'Повторная проверка при записи трека');
            if ($this->canSave) Checkout::afterSave($event);
            return new \Result($this->canSave);
        }
    }
}

namespace Chestnov\OzonDelivery {
    use Bitrix\Sale\Shipment;

    final class Accounts
    {
        public static function get(int $id): array
        {
            if ($id === 8) return ['MODE'=>'seller', 'SELLER_ID'=>'124'];
            check($id === 7, 'Неверный кабинет');
            return ['MODE'=>'business', 'METHOD_ID'=>9, 'SELLER_ID'=>'123'];
        }
    }
    final class Cargo
    {
        public static function fromShipment(Shipment $shipment, int $account): array
        {
            return [['offer_id'=>'test-item', 'quantity'=>$shipment->quantity, 'price'=>['units'=>100, 'nanos'=>0],
                'dimensions'=>['length_mm'=>30,'width_mm'=>20,'height_mm'=>10,'weight_g'=>200]]];
        }
    }
    final class Points
    {
        public static function info(int $account, array $ids): array
        {
            check($account === 7 && count($ids) === 1, 'Неверный запрос ПВЗ');
            $id = (string)$ids[0];
            if ($id === '99') $id = '98'; // Несовпадающий ответ справочника.
            return [['id'=>$id, 'address'=>'Адрес '.$id, 'name'=>'ПВЗ '.$id]];
        }
    }
    final class Api
    {
        public static array $posting = [], $writes = [], $batchReplies = [];
        public static int $calls = 0;
        public static function post(int $account, string $path, array $data, ?string $uuid = null): array
        {
            if ($account === 8) {
                check(!\Bitrix\Main\Application::$locks, 'Проверка курьера под блокировкой');
                ++self::$calls;
                if ($path === '/v1/delivery/check') {
                    check($data === ['client_phone'=>'70000000000'], 'Проверка получателя курьера');
                    return ['is_possible'=>true];
                }
                check($path === '/v2/delivery/checkout', 'Запрос Seller');
                check($data['delivery_type'] === ['courier'=>['coordinates'=>['latitude'=>55.751, 'longitude'=>37.612]]],
                    'В расчёт переданы лишние сведения или неверные координаты');
                return ['splits'=>[['items'=>$data['items'], 'delivery_method'=>[
                    'id'=>18, 'delivery_type'=>'COURIER', 'timeslots'=>[['timeslot_id'=>7,
                        'logistic_date_range'=>['from'=>'2027-01-01T10:00:00Z', 'to'=>'2027-01-01T12:00:00Z'],
                        'client_date_range'=>['to'=>'2027-01-03T11:00:00Z'],
                    ]],
                ]]]];
            }
            check($account === 7 && !\Bitrix\Main\Application::$locks, 'Запрос под блокировкой или чужой кабинет');
            ++self::$calls;
            switch ($path) {
                case '/v1/delivery/check-client':
                    check($data === ['phone_number'=>'+70000000000'], 'Проверка телефона');
                    return ['can_be_delivered'=>true];
                case '/v1/order/checkout':
                    check($data['postings'][0]['shipment_method_id'] === 9, 'Метод отгрузки');
                    return ['results'=>[['request_id'=>1, 'posting'=>['estimated_delivery_days'=>2,
                        'estimated_delivery_cost'=>['amount'=>'80.50', 'currency_code'=>'RUB']]]]];
                case '/v1/order/create':
                    self::$writes[] = $data;
                    throw new \RuntimeException('Имитация обрыва связи');
                case '/v1/posting/info':
                    if (self::$batchReplies) {
                        $key = implode(',', $data['posting_numbers']);
                        check(isset(self::$batchReplies[$key]), 'Неожиданные номера '.$key);
                        return ['postings'=>self::$batchReplies[$key]];
                    }
                    if (array_is_list(self::$posting)) {
                        check($data === ['posting_numbers'=>['post-C','post-B']], 'Номера обеих посылок');
                        return ['postings'=>self::$posting];
                    }
                    check($data === ['posting_numbers'=>['post-A']], 'Номер отправления');
                    return ['postings'=>[self::$posting]];
                default:
                    throw new \LogicException('Непредусмотренный запрос '.$path);
            }
        }
    }
}

namespace {
    use Bitrix\Main\{Application, Context, Event, EventResult};
    use Bitrix\Main\Config\Configuration;
    use Bitrix\Main\Web\HttpClient;
    use Bitrix\Sale\{Order, Shipment};
    use Bitrix\Sale\Delivery\Services\Manager;
    use Chestnov\OzonDelivery\{Api, Batch, Checkout, Courier, Manage, Orders, Shipments, Tracking};

    foreach (['access','audit','phone','business','courier','delivery','checkout','manage','shipments','tracking','statusmap','orders','batch','sellertracking'] as $file) {
        require __DIR__.'/../lib/'.$file.'.php';
    }
    function createOrder(int $id, int $sid): Order
    {
        $order = new Order();
        $event = new Event(['ENTITY'=>$order, 'IS_NEW'=>true]);
        $error = Checkout::beforeSave($event);
        check(!$error, $error?->data->message ?? 'Ошибка проверки');
        check(!Shipments::find($sid), 'Преждевременная запись');
        $order->persist($id, $sid);
        Checkout::afterSave($event);
        Checkout::afterSave($event);
        check(!in_array('CHESTNOV_OZON_BIND', array_column(CEventLog::$events, 'AUDIT_TYPE_ID'), true), 'Ошибка привязки');
        return $order;
    }

    // В новой карточке проверяются права, сайт, служба и фактически возвращённый ПВЗ.
    Context::$post = ['CHESTNOV_OZON_MANUAL'=>'123:41'];
    CMain::$right = 'R';
    check(!Manage::services(), 'Читатель видит выбор службы');
    check(Checkout::beforeSave(new Event(['ENTITY'=>new Order()]))?->type === EventResult::ERROR, 'Права записи');
    CMain::$right = 'W';
    check(Checkout::beforeSave(new Event(['ENTITY'=>new Order('s2')]))?->type === EventResult::ERROR, 'Чужой сайт');
    Manager::$active = 'N';
    check(Checkout::beforeSave(new Event(['ENTITY'=>new Order()]))?->type === EventResult::ERROR, 'Отключённая служба');
    Manager::$active = 'Y';
    check(Manage::search(0, 0, 123, '', '41')[0]['id'] === '41', 'Поиск по номеру ПВЗ');
    rejects(fn()=>Manage::search(0, 0, 999, '', '41'), 'службу');
    foreach (['999:41', '123:99', '123:0', ['123:41'], [], '0'] as $invalid) {
        Context::$post = ['CHESTNOV_OZON_MANUAL'=>$invalid];
        check(Checkout::beforeSave(new Event(['ENTITY'=>new Order()]))?->type === EventResult::ERROR, 'Подмена выбора');
    }
    Context::$post = ['order'=>['CHESTNOV_OZON_MANUAL'=>'123:41']];
    $order = createOrder(10, 11);
    $shipment = $order->shipments[0];
    $row = Shipments::find(11);
    check($row['POINT_ID'] === '41' && $row['STATE'] === 'READY' && $row['REVISION'] === 1
        && $row['ORDER_ID'] === 10 && $row['ACCOUNT_ID'] === 7 && $order->address->getValue() === 'Адрес 41', 'Новый заказ');
    check(!Manage::candidates(10), 'Привязанная отгрузка в списке свободных');

    // Проверка не меняет заказ. Перед записью пересчитываются товары и условия доставки.
    $before = Api::$calls;
    CSaleOrder::$edit = false;
    rejects(fn()=>Manage::choose(10, 11, 1, '42', null), 'права');
    rejects(fn()=>Manage::search(10, 11, 123, '', '42'), 'права');
    CSaleOrder::$edit = true;
    rejects(fn()=>Manage::choose(10, 12, 1, '42', null), 'отгрузки');
    check(Api::$calls === $before, 'Запрос до проверки прав');
    $preview = Manage::choose(10, 11, 1, '42', null);
    $digest = $preview['digest'];
    check($preview['price'] === 100.0 && $preview['estimate'] === 80.5 && $preview['eta'] === '2 дн.', 'Расчёт ПВЗ');
    rejects(fn()=>Manage::choose(10, 11, 1, '43', $digest), 'изменились');
    $shipment->quantity = 2;
    rejects(fn()=>Manage::choose(10, 11, 1, '42', $digest), 'изменились');
    $shipment->quantity = 1;
    rejects(fn()=>Manage::choose(10, 11, 0, '42', $digest), 'изменилась');
    check(Shipments::find(11) === $row && $order->address->getValue() === 'Адрес 41', 'Изменение без подтверждения');
    $order->canSave = false;
    rejects(fn()=>Manage::choose(10, 11, 1, '42', $digest), 'сохранить адрес');
    check(Shipments::find(11) === $row && Application::$rollbacks === 1, 'Не отменена транзакция');
    $order->canSave = true;
    $order->address->setValue('Адрес 41'); // Перечитываем адрес после неудачной записи.
    Manage::choose(10, 11, 1, '42', $digest);
    $ready = Shipments::find(11);
    check($ready['REVISION'] === 2 && $ready['POINT_ID'] === '42' && $order->address->getValue() === 'Адрес 42'
        && Application::$commits === 1 && !Api::$writes, 'Смена ПВЗ');
    rejects(fn()=>Manage::choose(10, 11, 1, '42', $digest), 'изменилась');

    // У курьера до сохранения заказа нет привязки. Адрес задаётся в конкретной отгрузке.
    $courierOrder = new Order();
    $courierOrder->location = 'MSK';
    $courierOrder->shipments[0] = new Shipment(0, 124);
    check(Manage::services() === [123=>'Ozon'], 'Курьер попал в выбор ПВЗ');
    rejects(fn()=>Manage::search(0, 0, 124, '', '41'), 'службу');
    Context::$post = ['CHESTNOV_OZON_MANUAL'=>'124:41'];
    $courierEvent = new Event(['ENTITY'=>$courierOrder, 'IS_NEW'=>true]);
    check(Checkout::beforeSave($courierEvent)?->type === EventResult::ERROR, 'ПВЗ привязан к курьеру');
    Context::$post = [];
    check(Checkout::beforeSave($courierEvent) === null, 'Создание черновика курьера');
    $courierOrder->persist(40, 41);
    Checkout::afterSave($courierEvent);
    $courierDraft = Shipments::find(41);
    check($courierDraft['POINT_ID'] === '' && Manage::courierOrder(40, 41)
        && !Manage::courierOrder(10, 11) && !Manage::courierOrder(10, 41), 'Определение курьерской службы');
    $destination = ['city'=>'Москва', 'street'=>'Тестовая', 'house_number'=>'15', 'apartment'=>'90',
        'latitude'=>'55,751', 'longitude'=>'37.612'];
    $calls = Api::$calls;
    $lookup = static fn()=>Manage::locate(40, 41, 1, ['latitude'=>'7','longitude'=>'9','phone'=>'private'] + $destination);
    check(!Courier::canLocate(), 'Без серверного ключа доступен только ручной ввод');
    rejects($lookup, 'не настроен');
    Configuration::$key = 'server-only-key';
    check(Courier::canLocate(), 'Ключ в конфигурации Битрикса');
    rejects(fn()=>Manage::locate(40, 41, 2, $destination), 'изменилась');
    rejects(fn()=>Manage::locate(10, 11, 2, $destination), 'курьерской доставки');
    rejects(fn()=>Manage::locate(40, 41, 1, ['city'=>'Другой'] + $destination), 'Город');
    rejects(fn()=>Manage::locate(40, 41, 1, ['house_number'=>''] + $destination), 'номер дома');
    CSaleOrder::$edit = false;
    rejects($lookup, 'права');
    CSaleOrder::$edit = true;
    check(!HttpClient::$requests, 'Недопустимый запрос передан геокодеру');
    $geoMeta = ['kind'=>'house', 'precision'=>'exact', 'Address'=>[
        'country_code'=>'RU', 'formatted'=>'Россия, Москва, Тестовая улица, 15',
        'Components'=>[['kind'=>'locality','name'=>'МОСКВА']],
    ]];
    $geoResponse = static function (array $metadata, int $count = 1, string $position = '37.612 55.751') {
        $object = ['Point'=>['pos'=>$position], 'metaDataProperty'=>['GeocoderMetaData'=>$metadata]];
        return json_encode(['response'=>['GeoObjectCollection'=>[
            'metaDataProperty'=>['GeocoderResponseMetaData'=>['found'=>(string)$count]],
            'featureMember'=>array_fill(0, $count, ['GeoObject'=>$object]),
        ]]], JSON_THROW_ON_ERROR);
    };
    foreach ([0, 403, 429] as $status) {
        HttpClient::$status = $status;
        rejects($lookup, 'Поиск Яндекса недоступен');
    }
    HttpClient::$status = 200;
    foreach (['not-json', $geoResponse($geoMeta, 0), $geoResponse($geoMeta, 2),
        $geoResponse(['precision'=>'near'] + $geoMeta), $geoResponse(['kind'=>'street'] + $geoMeta),
        $geoResponse(['Address'=>['country_code'=>'KZ', 'formatted'=>'Другой дом']] + $geoMeta),
        $geoResponse($geoMeta, 1, '37.612')] as $bad) {
        HttpClient::$body = $bad;
        rejects($lookup, 'точный адрес');
    }
    HttpClient::$body = $geoResponse($geoMeta, 1, '37.612 91.0');
    rejects($lookup, 'расположение');
    $differentCity = $geoMeta;
    $differentCity['Address']['Components'][0]['name'] = 'Другой город';
    HttpClient::$body = $geoResponse($differentCity);
    rejects($lookup, 'другой населённый пункт');
    HttpClient::$body = $geoResponse($geoMeta);
    $suggestion = $lookup();
    check($suggestion['formatted'] === $geoMeta['Address']['formatted']
        && $suggestion['courier']['coordinates'] === ['latitude'=>55.751, 'longitude'=>37.612]
        && $suggestion['courier']['apartment'] === '90', 'Широта, долгота и квартира после поиска');
    check(end(HttpClient::$requests) === ['apikey'=>'server-only-key', 'lang'=>'ru_RU', 'format'=>'json', 'results'=>'2',
        'geocode'=>'Россия, Москва, Тестовая, д. 15'], 'В геокодер переданы лишние данные');
    check(Api::$calls === $calls && Shipments::find(41) === $courierDraft, 'Поиск отправил запрос в Ozon или записал адрес');
    $suggestionId = Courier::id($suggestion['courier']);
    rejects(fn()=>Manage::choose(40, 41, 1, $suggestionId, null, ['street'=>'Другая'] + $destination), 'изменился');
    Configuration::$key = '';
    rejects(fn()=>Manage::choose(40, 41, 1, '42', null), 'способ доставки');
    rejects(fn()=>Manage::choose(10, 11, 2, '', null, $destination), 'способ доставки');
    rejects(fn()=>Manage::search(40, 41, 124, '', '41'), 'курьера');
    rejects(fn()=>Manage::choose(40, 41, 1, '', null, ['city'=>'Другое'] + $destination), 'Город');
    rejects(fn()=>Manage::choose(40, 41, 1, '', null, ['latitude'=>'91'] + $destination), 'расположение');
    rejects(fn()=>Manage::choose(40, 41, 1, '', null, ['house_number'=>''] + $destination), 'номер дома');
    check(Api::$calls === $calls, 'Некорректный адрес отправлен в Ozon');
    $courierPreview = Manage::choose(40, 41, 1, $suggestionId, null, $destination);
    check(Shipments::find(41) === $courierDraft && $courierOrder->address->getValue() === 'Исходный адрес',
        'Адрес записан до подтверждения');
    $courierId = $courierPreview['id'];
    $courierDigest = $courierPreview['digest'];
    rejects(fn()=>Manage::choose(40, 41, 1, $courierId, $courierDigest, ['apartment'=>'91'] + $destination), 'изменился');
    rejects(fn()=>Manage::choose(40, 41, 1, '', $courierDigest, ['apartment'=>'91'] + $destination), 'изменились');
    Manage::choose(40, 41, 1, $courierId, $courierDigest, $destination);
    $courierRow = Shipments::find(41);
    check(Courier::fromRow($courierRow) === $courierPreview['courier'] && $courierRow['REVISION'] === 2
        && $courierOrder->address->getValue() === 'Москва, Тестовая, д. 15, кв. 90', 'Адрес курьера не сохранён');
    $newAddress = ['apartment'=>''] + $destination;
    $change = Manage::choose(40, 41, 2, '', null, $newAddress);
    Manage::choose(40, 41, 2, $change['id'], $change['digest'], $newAddress);
    check(!isset(Courier::fromRow(Shipments::find(41))['apartment'])
        && $courierOrder->address->getValue() === 'Москва, Тестовая, д. 15' && !Api::$writes, 'Смена адреса курьера');
    check(!str_contains(end(CEventLog::$events)['DESCRIPTION'], 'Тестовая'), 'Адрес в журнале');

    // Ответ на создание потерян. Восстановление сверяется с тем, что реально ушло в запросе.
    $fingerprint = Orders::preview($ready)['fingerprint'];
    rejects(fn()=>Orders::create($ready, $fingerprint), 'Повтор заблокирован');
    $lost = Shipments::find(11);
    check($lost['STATE'] === 'UNCERTAIN' && !Manage::canRecover($lost), 'Восстановление сотрудником');
    rejects(fn()=>Orders::create($lost, $fingerprint), 'уже запрашивали');
    rejects(fn()=>Manage::recover($lost, 'A-1', 'post-A'), 'состояние');
    rejects(fn()=>Manage::choose(10, 11, $lost['REVISION'], '42', $digest), 'изменилась');
    $USER->admin = true;
    check(Manage::canRecover($lost), 'Восстановление администратором');
    $creating = ['STATE'=>'CREATING', 'UPDATED_AT'=>time()] + $lost;
    check(!Manage::canRecover($creating) && Manage::canRecover(['UPDATED_AT'=>time()-601] + $creating), 'Таймаут');
    $sent = Api::$writes[0];
    check($sent['postings'][0]['posting_external_id'] === '10-11-1', 'Внешний ID');
    $reply = ['posting_number'=>'post-A', 'order_number'=>'A-1', 'status'=>'ready_for_shipping',
        'order_external_id'=>$sent['order_external_id'], 'posting_external_id'=>$sent['postings'][0]['posting_external_id'],
        'delivery'=>['delivery_point_id'=>$sent['delivery']['delivery_point']['delivery_point_id']]];
    foreach ([['posting_external_id'=>'10-12-1'], ['posting_external_id'=>null],
        ['order_number'=>'A-2'], ['delivery'=>['delivery_point_id'=>41]]] as $mismatch) {
        Api::$posting = $mismatch + $reply;
        rejects(fn()=>Manage::recover($lost, 'A-1', 'post-A'), 'не совпали');
        check(Shipments::find(11) === $lost && !$shipment->getField('TRACKING_NUMBER'), 'Подмена при восстановлении');
    }
    Api::$posting = $reply;
    rejects(fn()=>Manage::recover(['REVISION'=>$lost['REVISION']-1] + $lost, 'A-1', 'post-A'), 'изменилась');
    check(Shipments::find(11) === $lost && !Application::$locks, 'Восстановление по устаревшей версии');
    Manage::recover($lost, 'A-1', 'post-A');
    $saved = Shipments::find(11);
    check($saved['STATE'] === 'APPROVED' && Orders::posting($saved) === 'post-A' && $saved['OZON_NUMBER'] === 'A-1'
        && $shipment->getField('TRACKING_NUMBER') === 'A-1' && !Manage::canRecover($saved), 'Номер и статус Ozon');
    check(str_contains(end(CEventLog::$events)['DESCRIPTION'], 'MANUAL_RECOVERY'), 'Журнал восстановления');

    // У заказа без выбора есть запись в списке. Дозаполняем её после присвоения ID.
    Context::$post = [];
    $draft = createOrder(20, 21);
    $pending = Shipments::find(21);
    check($pending && $pending['POINT_ID'] === '' && $pending['REVISION'] === 1, 'Не сохранён черновик');
    $calls = Api::$calls;
    rejects(fn()=>Orders::preview($pending), 'ПВЗ');
    check(Api::$calls === $calls, 'Черновик без ПВЗ не требует запросов к Ozon');
    Context::$post = ['CHESTNOV_OZON_MANUAL'=>'123:41'];
    $multi = new Order();
    $multi->shipments[] = new Shipment(32);
    $event = new Event(['ENTITY'=>$multi,'IS_NEW'=>true]);
    check(Checkout::beforeSave($event) === null, 'Несколько отгрузок Ozon');
    $multi->persist(30, 31);
    Checkout::afterSave($event);
    check(Shipments::find(31)['POINT_ID'] === '' && Shipments::find(32)['POINT_ID'] === ''
        && Api::$calls === $calls, 'Одна точка не должна попасть во все отгрузки');
    Context::$post = [];
    $draft->shipments[] = new Shipment(22);
    $draft->shipments[] = new Shipment(23, 999);
    check(Manage::candidates(20) === [22], 'Отбор свободных отгрузок');
    $point = Manage::choose(20, 21, 1, '42', null);
    rejects(fn()=>Manage::choose(20, 21, 1, '42', $digest), 'изменились');
    rejects(fn()=>Manage::choose(20, 22, 0, '42', $point['digest']), 'изменились');
    check(!Shipments::find(22), 'Привязка по подтверждению другой отгрузки');
    Manage::choose(20, 21, 1, '42', $point['digest']);
    check(Shipments::find(21)['POINT_ID'] === '42' && $draft->address->getValue() === 'Исходный адрес',
        'Общий адрес нескольких отгрузок');
    Shipments::bind(20, 21, 7, ['pending'=>true, 'id'=>'']);
    check(Shipments::find(21)['POINT_ID'] === '42', 'Черновик перезаписал заполненный ПВЗ');
    $free = Manage::choose(20, 22, 0, '43', null);
    Manage::choose(20, 22, 0, '43', $free['digest']);
    check(Shipments::find(22)['REVISION'] === 1 && !Manage::candidates(20), 'Привязка свободной отгрузки');
    $second = Shipments::change(Shipments::find(21), 'UNCERTAIN', ['MODE'=>'business']);
    Api::$posting = ['order_external_id'=>'20-21', 'posting_external_id'=>'20-21-1'] + $reply;
    rejects(fn()=>Manage::recover($second, 'A-1', 'post-A'), 'уже привязан');
    check(Shipments::find(21) === $second && !Application::$locks && count(Api::$writes) === 1, 'Дубль или блокировка');
    $boxes = Shipments::change($second, 'UNCERTAIN', ['POSTINGS'=>'{"expected":2}']);
    $left = ['posting_number'=>'post-B','posting_external_id'=>'20-21-1','order_external_id'=>'20-21','order_number'=>'A-2'] + $reply;
    $right = ['posting_number'=>'post-C','posting_external_id'=>'20-21-2','status'=>'created'] + $left;
    rejects(fn()=>Manage::recover($boxes,'A-2','post-C'), 'Ожидается 2');
    rejects(fn()=>Manage::recover($boxes,'A-2','post-C,post-C'), 'Ожидается 2');
    Api::$posting = [$left,['posting_external_id'=>'20-21-1']+$right];
    rejects(fn()=>Manage::recover($boxes,'A-2','post-C, post-B'), 'не совпали');
    check(Shipments::find(21)===$boxes,'Не привязывать посылки с повторяющимся внешним номером');
    Api::$posting = [$left,$right];
    Manage::recover($boxes,'A-2','post-C, post-B');
    $after = Shipments::find(21);
    check($after['STATE']==='MULTI' && $after['REMOTE_STATUS']==='mixed'
        && Tracking::data($after)['numbers']===['post-B','post-C'] && Tracking::allowed($after,'post-B','label')
        && Tracking::allowed($after,'post-C','approve') && count(Api::$writes)===1,'Восстановление обеих посылок без повторной отправки');
    // Проверяем всю цепочку Batch -> Orders -> Tracking -> Shipments без подмены этих классов.
    $runBatch = static function (string $action, array $selection): array {
        return Batch::handle(new class($action, $selection) {
            public function __construct(private string $action, private array $selection) {}
            public function isPost(): bool { return true; }
            public function getPost(string $name): mixed
            {
                return ['batch_action'=>$this->action, 'batch_selection'=>$this->selection][$name] ?? null;
            }
        });
    };
    $calls = Api::$calls;
    $selection = [21=>(string)$after['REVISION'], 11=>(string)$saved['REVISION']];
    foreach (['review','labels','cancel','create'] as $action) {
        check(isset($runBatch($action, $selection)['error']), 'Лишняя групповая операция '.$action);
    }
    check(isset($runBatch('refresh', [21=>'1'])['error']) && Api::$calls===$calls, 'Устаревшая ревизия MULTI');
    Api::$batchReplies = ['post-B,post-C'=>[['status'=>'on_way']+$right], 'post-A'=>[['status'=>'on_way']+$reply]];
    $batch = $runBatch('refresh', $selection);
    check(!$batch['results'][21]['ok'] && $batch['results'][11]['ok'] && Shipments::find(21) === $after
        && Shipments::find(11)['REMOTE_STATUS']==='on_way', 'Неполный ответ не должен менять MULTI или блокировать соседние строки');
    $selection[11] = (string)Shipments::find(11)['REVISION'];
    Api::$batchReplies['post-B,post-C'][] = ['status'=>'in_delivery_point'] + $left;
    $batch = $runBatch('refresh', $selection);
    $fresh = Shipments::find(21);
    check($batch['results'][21]['ok'] && $batch['results'][11]['ok'] && $fresh['STATE']==='MULTI'
        && $fresh['REMOTE_STATUS']==='mixed' && $fresh['REVISION']===$after['REVISION']+1
        && Tracking::data($fresh)['details']===['post-B'=>'in_delivery_point','post-C'=>'on_way']
        && count(Api::$writes)===1, 'Статусы обеих посылок и одиночной отгрузки');
    echo "OK manage: ПВЗ, курьер, геокодер, ревизии, восстановление, групповое обновление MULTI.\n";
}
