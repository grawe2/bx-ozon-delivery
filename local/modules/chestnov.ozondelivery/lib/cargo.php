<?php
namespace Chestnov\OzonDelivery;

use Bitrix\Main\Loader;
use Bitrix\Sale\Shipment;
use Bitrix\Iblock\ElementTable;
use Bitrix\Catalog\ProductTable;

final class Cargo
{
    public static function money(int $kopecks): array
    {
        if ($kopecks < 0) {
            throw new \DomainException('Сумма не может быть отрицательной.');
        }
        return ['currency_code' => 'RUB', 'units' => intdiv($kopecks,100), 'nanos' => ($kopecks % 100) * 10000000];
    }

    public static function fromShipment(Shipment $shipment, int $accountId, ?int $deliveryId = null): array
    {
        $rows = [];
        foreach ($shipment->getShipmentItemCollection() as $line) {
            $item = $line->getBasketItem();
            if (!$item || $line->getQuantity() <= 0) {
                continue;
            }
            $rows[] = [
                'id' => (int)$item->getProductId(), 'name' => (string)$item->getField('NAME'),
                'quantity' => (float)$line->getQuantity(), 'price' => (float)$item->getPrice(),
                'currency' => $item->getCurrency(),
            ];
        }
        return self::resolve($rows, $accountId, $deliveryId ?? (int)$shipment->getDeliveryId());
    }

    /** Fetch catalog data by batches, preserving the SKU actually ordered. */
    private static function resolve(array $rows, int $accountId, int $deliveryId): array
    {
        if (!$rows || count($rows) > 1000) {
            throw new \DomainException('Для доставки нужно от 1 до 1000 позиций.');
        }
        $account = Accounts::get($accountId);
        $business = $account['MODE'] === 'business';
        $ids = array_unique(array_column($rows,'id'));
        if (!Loader::includeModule('iblock') || !Loader::includeModule('catalog')) {
            throw new \RuntimeException('Недоступен модуль каталога.');
        }
        $byProduct = [];
        if ($business) {
            $config = \Bitrix\Sale\Delivery\Services\Manager::getById($deliveryId)['CONFIG']['MAIN'] ?? [];
            $limit = filter_var($config['BOX_LIMIT'] ?? 0, FILTER_VALIDATE_INT);
            if ($limit === false || $limit < 0) {
                throw new \DomainException('Укажите целое число товаров в посылке.');
            }
            $products = ProductTable::getList(['filter'=>['@ID'=>$ids], 'select'=>['ID','WEIGHT','WIDTH','HEIGHT','LENGTH']]);
            while ($p = $products->fetch()) {
                $byProduct[$p['ID']] = $p;
            }
        } else {
            $elements = ElementTable::getList(['filter'=>['@ID'=>$ids], 'select'=>['ID','IBLOCK_ID','XML_ID','CODE']]);
            $groups = [];
            while ($e = $elements->fetch()) {
                $ib = $e['IBLOCK_ID'];
                $field = $account['MAPPING'][$ib] ?? null;
                if (in_array($field, ['ID','CODE','XML_ID'],true)) {
                    $byProduct[$e['ID']] = trim((string)$e[$field]);
                } elseif ((int)$field > 0) {
                    $groups[$ib][$e['ID']] = [];
                }
            }
            foreach ($groups as $block => $entities) {
                $prop = (int)$account['MAPPING'][$block];
                \CIBlockElement::GetPropertyValuesArray($entities, $block, ['ID'=>array_keys($entities)], ['ID'=>[$prop],'ACTIVE'=>'Y']);
                foreach ($entities as $id=>$props) {
                    foreach ($props as $property) {
                        if ((int)$property['ID'] === $prop && is_scalar($property['VALUE'])) {
                            $byProduct[$id] = trim((string)$property['VALUE']);
                        }
                    }
                }
            }
        }
        $items = self::assemble($rows, $byProduct, $business);
        if ($business && $limit) {
            foreach ($items as &$item) {
                $item['box_limit'] = $limit;
            }
            unset($item);
        }
        return $items;
    }

    public static function assemble(array $rows, array $metadata, bool $business): array
    {
        $output = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $qty = (int)$row['quantity'];
            if ($qty < 1 || (float)$qty !== (float)$row['quantity'] || $qty > 1000000) {
                throw new \DomainException('Для Ozon требуется целое количество товара.');
            }
            if ($row['currency'] !== 'RUB' || (float)$row['price'] < 0) {
                throw new \DomainException('Доставка поддерживает цены в рублях.');
            }
            $amount = self::money((int)round($row['price']*100));
            $offer = $business ? (string)$id : ($metadata[$id] ?? '');
            if ($offer === '') {
                throw new \DomainException("Не задан артикул Ozon для товара №$id.");
            }
            if (isset($output[$offer])) {
                if ($output[$offer]['price'] !== $amount) {
                    throw new \DomainException('У одного артикула разные цены. Проверьте состав отгрузки.');
                }
                $output[$offer]['quantity'] += $qty;
                continue;
            }
            $item = ['offer_id'=>$offer,'quantity'=>$qty,'price'=>$amount];
            if ($business) {
                $item['description'] = trim($row['name']);
                $item['dimensions'] = [];
                foreach (['WEIGHT'=>'weight_g','LENGTH'=>'length_mm','WIDTH'=>'width_mm','HEIGHT'=>'height_mm'] as $key=>$name) {
                    $dim = (int)ceil((float)($metadata[$id][$key] ?? 0));
                    if ($dim < 1) {
                        throw new \DomainException("Укажите вес и все габариты товара №$id.");
                    }
                    $item['dimensions'][$name] = $dim;
                }
            }
            $output[$offer] = $item;
        }
        return array_values($output);
    }
}
