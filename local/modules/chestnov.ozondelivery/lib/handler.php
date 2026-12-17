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
        return 'Получение предоплаченного заказа в пункте выдачи Ozon.';
    }

    protected function getConfigStructure()
    {
        $choices = ['0' => 'Выберите подключение'];
        foreach (Accounts::all() as $account) {
            $choices[$account['ID']] = $account['NAME'] . ' (' . $account['MODE'] . ', ' . $account['SELLER_ID'] . ')';
        }
        return ['MAIN' => [
            'TITLE' => 'Доставка до ПВЗ',
            'ITEMS' => [
                'ACCOUNT_ID' => ['TYPE'=>'ENUM', 'NAME'=>'Кабинет Ozon', 'OPTIONS'=>$choices, 'REQUIRED'=>'Y', 'DEFAULT'=>'0'],
                'PRICE' => ['TYPE'=>'NUMBER', 'NAME'=>'Стоимость для покупателя, ₽', 'MIN'=>0, 'STEP'=>'0.01', 'DEFAULT'=>0],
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
            $result->setDeliveryPrice(round((float)$price, 2));
            if (!(defined('ADMIN_SECTION') && ADMIN_SECTION === true)
                && !$shipment->getCollection()->getOrder()->getId()) {
                $marker = Checkout::capture($shipment, (int)$this->getId(), $account, (string)($config['YANDEX_KEY'] ?? ''));
                $result->setDescription($marker);
            }
        } catch (\Throwable $e) {
            $result->addError(new Error($e instanceof \DomainException
                ? $e->getMessage() : 'Сейчас доставка в ПВЗ Ozon недоступна.'));
        }
        return $result;
    }
}
