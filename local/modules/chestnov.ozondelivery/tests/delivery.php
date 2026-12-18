<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

if (PHP_SAPI !== 'cli' || defined('B_PROLOG_INCLUDED')) {
    exit;
}
foreach (['delivery', 'phone', 'business', 'cargo', 'courier'] as $file) {
    require __DIR__ . '/../lib/' . $file . '.php';
}
final class Accounts
{
    public static function get(int $id): array
    {
        return ['MODE'=>$id === 1 ? 'seller' : 'business', 'METHOD_ID'=>912];
    }
}
final class Api
{
    public static array $responses = [];
    public static array $requests = [];
    public static function post(int $account, string $route, array $data): array
    {
        self::$requests[$route] = $data;
        return self::$responses[$route] ?? throw new \LogicException('Unexpected route ' . $route);
    }
}
function check(bool $ok, string $what): void
{
    if (!$ok) throw new \LogicException($what);
}
function denied(callable $fn): void
{
    try {
        $fn();
    } catch (\DomainException) {
        return;
    }
    throw new \LogicException('Invalid shipment accepted');
}
$recipient = ['phone'=>'8 (999) 555-23-23', 'first_name'=>'Иван', 'last_name'=>'Иванов'];
$one = ['id'=>10,'name'=>'Коронка','price'=>25.70,'quantity'=>2,'currency'=>'RUB'];
$two = ['id'=>20,'name'=>'Удлинитель','price'=>53.15,'quantity'=>1,'currency'=>'RUB'];
$rows = [$one, $two];
$codes = [10=>'A',20=>'B'];
denied(fn()=>Phone::normalize('+17185550123'));
denied(fn()=>Delivery::pointId('123.5'));
denied(fn()=>Delivery::pointId('9999999999999999999'));
denied(fn()=>Cargo::assemble($rows, [], false));
denied(fn()=>Cargo::assemble($rows, [10=>'A',20=>'A'], false));
denied(fn()=>Cargo::assemble([['quantity'=>1.5]+$one], $codes, false));
denied(fn()=>Cargo::assemble([['currency'=>'EUR']+$one], $codes, false));
$items = Cargo::assemble($rows, $codes, false);
check(Cargo::assemble([$one,$one],$codes,false)[0]['quantity'] === 4, 'SKU grouping');
check($items[0]['price'] === ['currency_code'=>'RUB','units'=>25,'nanos'=>700000000], 'Minor units');
$split = ['warehouse_id'=>55, 'commissions'=>[], 'delivery_method'=>[
    'id'=>6, 'delivery_type'=>'PVZ','timeslots'=>[[
        'timeslot_id'=>7, 'client_date_range'=>['to'=>'2027-01-03T08:00:00Z'],
        'logistic_date_range'=>['from'=>'2027-01-01T10:00:00Z','to'=>'2027-01-02T10:00:00Z'],
    ]],
]];
$first = $split + ['items'=>[['offer_id'=>'A','quantity'=>1]]];
$second = $split + ['items'=>[['offer_id'=>'A','quantity'=>1],['offer_id'=>'B','quantity'=>1]]];
denied(fn()=>Delivery::validate($items, [$first]));
denied(fn()=>Delivery::validate($items, [$first,$second,$second]));
denied(fn()=>Delivery::validate($items, [$first,['commissions'=>null]+$second]));
denied(fn()=>Delivery::validate($items, [['unavailable_reason'=>'OUT_OF_STOCK']+$first,$second]));
Api::$responses = [
    '/v1/delivery/check'=>['is_possible'=>false],
    '/v2/delivery/checkout'=>['splits'=>[$first,$second]],
];
$quote = Delivery::checkout(1, $items, '42', $recipient['phone']);
check($quote['email_required'] && $quote['eta'] === 'до 03.01.2027', 'Seller ETA');
denied(fn()=>Delivery::createPayload(1,$items,$quote,$recipient,0));
$recipient['email'] = 'test@example.invalid';
$payload = Delivery::createPayload(1,$items,$quote,$recipient,19.99);
check($payload['buyer']['email'] === $recipient['email'] && $payload['recipient']['recipient_phone'] === '79995552323', 'Buyer');
check($payload['delivery']['pick_up']['map_point_id'] === 42, 'Point');
check($payload['splits'][0]['delivery_method']['price'] === Cargo::money(1000)
    && $payload['splits'][1]['delivery_method']['price'] === Cargo::money(999), 'Delivery fee split');
$address = Courier::normalize(['city'=>'Екатеринбург','street'=>'улица Примерная','house_number'=>'12',
    'apartment'=>'34','latitude'=>56.84,'longitude'=>60.61], 'Россия, Екатеринбург');
$id = Courier::id($address);
denied(fn()=>Courier::normalize(['house_number'=>'']+$address));
denied(fn()=>Courier::normalize(['coordinates'=>['longitude'=>190,'latitude'=>56]]+$address));
denied(fn()=>Courier::normalize($address, 'Россия, Казань'));
denied(fn()=>Delivery::checkout(1,$items,'42',$recipient['phone'],$address));
denied(fn()=>Delivery::checkout(2,$items,$id,$recipient['phone'],$address));
denied(fn()=>Delivery::checkout(1,$items,$id,$recipient['phone'],$address));
foreach (Api::$responses['/v2/delivery/checkout']['splits'] as $i=>$part) {
    Api::$responses['/v2/delivery/checkout']['splits'][$i]['delivery_method']['delivery_type'] = 'COURIER';
}
denied(fn()=>Delivery::checkout(1,$items,'42',$recipient['phone']));
$home = Delivery::checkout(1,$items,$id,$recipient['phone'],$address);
check(Api::$requests['/v2/delivery/checkout']['delivery_type'] === ['courier'=>['coordinates'=>$address['coordinates']]],'Courier quote');
$homePayload = Delivery::createPayload(1,$items,$home,$recipient,19.99);
check($homePayload['delivery'] === ['courier'=>$address] && $homePayload['splits'][1]['delivery_method']['delivery_type']==='COURIER','Courier payload');
$meta = [10=>['WEIGHT'=>50,'WIDTH'=>3,'HEIGHT'=>5,'LENGTH'=>10],20=>['WEIGHT'=>20,'WIDTH'=>6,'HEIGHT'=>21,'LENGTH'=>4]];
denied(fn()=>Cargo::assemble($rows, [], true));
$items = Cargo::assemble($rows,$meta,true);
Api::$responses = [
    '/v1/delivery/check-client'=>['can_be_delivered'=>false],
    '/v1/order/checkout'=>['results'=>[['request_id'=>1,'posting'=>[
        'estimated_delivery_days'=>2,'cutoff_at'=>'2027-01-01T10:00:00Z',
    ]]]],
    '/v1/delivery-point/check-availability'=>['results'=>[
        ['request_id'=>1,'delivery_point_id'=>41,'error'=>['code'=>'closed']],
        ['request_id'=>1,'delivery_point_id'=>42],
    ]],
];
denied(fn()=>Delivery::checkout(2,$items,'42',$recipient['phone']));
Api::$responses['/v1/delivery/check-client']['can_be_delivered'] = true;
$available = Business::available(2, [['id'=>'41'],['id'=>'42']], $items);
check($available === [['id'=>'42']], 'Business availability');
$quote = Delivery::checkout(2, $items, '42', $recipient['phone']);
$payload = Delivery::createPayload(3,$items,$quote+['shipment_id'=>21],$recipient,5);
$parcel = $payload['postings'][0];
check($parcel['declared_value']['amount'] === '104.55' && $parcel['shipment_method_id'] === 912, 'Declared amount');
check($parcel['dimensions'] === ['weight_g'=>120,'length_mm'=>21,'width_mm'=>6,'height_mm'=>10], 'Stacking');
check($payload['recipient']['phone_number'] === '+79995552323' && $payload['order_external_id']==='3-21', 'Business recipient');
check($parcel['cutoff_at'] === '2027-01-01T10:00:00Z' && $quote['eta'] === '2 дн.', 'Business ETA');
check(Business::tariff(['cost'=>['amount'=>'1250.50','currency_code'=>'RUB']]) === 125050, 'Ozon fee');
check(Business::tariff(['cost'=>['amount'=>'0','currency_code'=>'RUB']]) === 0, 'Free delivery');
foreach (['', '-1', 'xx', '12.321'] as $bad) {
    denied(fn()=>Business::tariff(['cost'=>['amount'=>$bad,'currency_code'=>'RUB']]));
}
denied(fn()=>Business::tariff(['cost'=>['amount'=>'5','currency_code'=>'USD']]));
denied(fn()=>Business::tariff([]));
denied(fn()=>Business::quote($quote['request'], ['results'=>[['request_id'=>1,'error'=>['code'=>'no_route']]]]));
$boxed = array_map(fn($item)=>['box_limit'=>2]+$item, $items);
$req = Business::quoteRequest(array_reverse($boxed),42,$recipient['phone'],912);
check($req === Business::quoteRequest($boxed,42,$recipient['phone'],912),'Stable box layout');
check(array_column($req['postings'],'request_id') === [1,2], 'Box identifiers');
check(array_column(array_column($req['postings'],'declared_value'),'amount') === ['51.40','53.15']
    && array_column(array_column($req['postings'],'dimensions'),'weight_g') === [100,20], 'Box amounts and weights');
$rub = static fn(string $amount)=>['amount'=>$amount,'currency_code'=>'RUB'];
$a = ['request_id'=>1,'posting'=>['estimated_delivery_days'=>2,'estimated_delivery_cost'=>$rub('11.99'),'estimated_insurance_cost'=>$rub('0.01')]];
$b = ['request_id'=>2,'posting'=>['estimated_delivery_days'=>5,'estimated_delivery_cost'=>$rub('22.11'),'estimated_insurance_cost'=>$rub('0.99'),'cutoff_at'=>'2027-01-03T08:00:00Z']];
foreach ([[$a],[$a,$a],[$b,['error'=>['code'=>'closed']]+$a]] as $bad) {
    denied(fn()=>Business::quote($req,['results'=>$bad]));
}
$quote = Business::quote($req,['results'=>[$b,$a]]);
check($quote['eta']==='5 дн.' && Business::tariff($quote)===3410 && $quote['insurance']===$rub('1.00'),'Combined ETA, tariff and insurance');
$created = Delivery::createPayload(3,$boxed,$quote+['shipment_id'=>21],$recipient,34.10);
check(array_column($created['postings'],'posting_external_id') === ['3-21-1','3-21-2']
    && !isset($created['postings'][0]['cutoff_at']) && $created['postings'][1]['cutoff_at']===$b['posting']['cutoff_at']
    && str_contains($created['postings'][0]['description'],'Коронка × 2'),'Box identity, dates and contents');
denied(fn()=>Business::quoteRequest([['quantity'=>201]+$boxed[0]],42,$recipient['phone'],912));
check(Business::available(2,[['id'=>'42']],$boxed) === [],'All boxes required');
Api::$responses['/v1/delivery-point/check-availability']['results'][] = ['request_id'=>2,'delivery_point_id'=>42];
check(Business::available(2,[['id'=>'42']],$boxed) === [['id'=>'42']],'All boxes available');
echo "OK delivery: Seller pickup and courier, Business packaging, prices and multi-parcel payloads\n";
