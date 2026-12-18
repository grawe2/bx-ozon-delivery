<?php
namespace Chestnov\OzonDelivery;

use Bitrix\Main\Error;
use Bitrix\Sale\Delivery\CalculationResult;
use Bitrix\Sale\Delivery\Services\Base;
use Bitrix\Sale\Shipment;

class Handler extends Base
{
    protected $handlerCode = 'CHESTNOV_OZON_DELIVERY';

    public static function getClassTitle()
    {
        return 'Ozon Доставка (Chestnov)';
    }

    public static function getClassDescription()
    {
        return 'Выдача предоплаченного заказа в ПВЗ или доставка курьером Ozon Seller.';
    }

    protected function getConfigStructure()
    {
        $choices = ['0' => 'Выберите подключение'];
        foreach (Accounts::all() as $account) {
            $choices[$account['ID']] = $account['NAME'] . ' (' . $account['MODE'] . ', ' . $account['SELLER_ID'] . ')';
        }
        return ['MAIN' => [
            'TITLE' => 'Доставка Ozon',
            'ITEMS' => [
                'KIND' => ['TYPE'=>'ENUM', 'NAME'=>'Способ получения', 'DEFAULT'=>'pickup',
                    'OPTIONS'=>['pickup'=>'В пункте выдачи', 'courier'=>'Курьером (Seller, требуется ключ Яндекс Карт)']],
                'ACCOUNT_ID' => ['TYPE'=>'ENUM', 'NAME'=>'Кабинет Ozon', 'OPTIONS'=>$choices, 'REQUIRED'=>'Y', 'DEFAULT'=>'0'],
                'TARIFF' => ['TYPE'=>'ENUM', 'NAME'=>'Тариф после выбора ПВЗ',
                    'OPTIONS'=>['fixed'=>'Фиксированный', 'ozon'=>'По расчёту Ozon (только для бизнеса)'], 'DEFAULT'=>'fixed'],
                'PRICE' => ['TYPE'=>'NUMBER', 'NAME'=>'Стоимость до выбора ПВЗ или фиксированный тариф, ₽', 'MIN'=>0, 'STEP'=>'0.01', 'DEFAULT'=>0],
                'BOX_LIMIT' => ['TYPE'=>'NUMBER', 'NAME'=>'Максимум единиц товара в посылке (Бизнес). 0 — одна посылка',
                    'MIN'=>0, 'STEP'=>1, 'DEFAULT'=>0],
                'YANDEX_KEY' => ['TYPE'=>'STRING', 'NAME'=>'Ключ JavaScript API Яндекс Карт 2.1 для карты и поиска города', 'DEFAULT'=>''],
            ],
        ]];
    }

    protected function calculateConcrete(Shipment $shipment)
    {
        $result = new CalculationResult();
        $config = $this->config['MAIN'] ?? [];
        try {
            $account = (int)($config['ACCOUNT_ID'] ?? 0);
            $price = str_replace(',', '.', (string)($config['PRICE'] ?? '0'));
            if ($account < 1 || !is_numeric($price) || (float)$price < 0 || $this->getCurrency() !== 'RUB') {
                throw new \DomainException('Проверьте кабинет и тариф Ozon в рублях.');
            }
            $dynamic = ($config['TARIFF'] ?? '') === 'ozon';
            $courier = ($config['KIND'] ?? '') === 'courier';
            if ($courier && (Delivery::business($account) || trim((string)($config['YANDEX_KEY'] ?? '')) === '')) {
                throw new \DomainException('Для курьера выберите Ozon Seller и укажите ключ Яндекс Карт.');
            }
            if ($dynamic && !Delivery::business($account)) {
                throw new \DomainException('Для Ozon Seller выберите фиксированный тариф.');
            }
            $price = round((float)$price, 2);
            if (!(defined('ADMIN_SECTION') && ADMIN_SECTION === true)
                && !$shipment->getCollection()->getOrder()->getId()) {
                $marker = Checkout::capture($shipment, (int)$this->getId(), $account, (string)($config['YANDEX_KEY'] ?? ''), $dynamic, $courier);
                $result->setDescription($marker);
                if ($dynamic) {
                    $price = Checkout::selectedPrice($shipment, (int)$this->getId()) ?? $price;
                }
            } elseif ($dynamic && $shipment->getId() && $shipment->getField('BASE_PRICE_DELIVERY') !== null) {
                // Do not replace an agreed tariff when a saved order is recalculated.
                $price = (float)$shipment->getField('BASE_PRICE_DELIVERY');
            }
            $result->setDeliveryPrice($price);
        } catch (\Throwable $e) {
            $result->addError(new Error($e instanceof \DomainException
                ? $e->getMessage() : 'Сейчас доставка Ozon недоступна.'));
        }
        return $result;
    }
}
