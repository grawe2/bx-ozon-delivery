<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\Web\HttpClient;
use RuntimeException;

/** Per-request allowlist. Never retain the response body, free-form messages or unrelated headers. */
final class ApiDiagnostic
{
    private const HINTS = [
        'invalid_refresh_token'=>'Доступ отозван или истёк. Авторизуйте кабинет в Ozon заново.',
        'invalid_grant'=>'Доступ отозван или истёк. Авторизуйте кабинет в Ozon заново.',
        'invalid_client'=>'Проверьте Client ID и Client Secret приложения Ozon.',
        'invalid_scope'=>'Проверьте права приложения в Ozon и повторите авторизацию.',
        'unauthorized_client'=>'Проверьте тип частного приложения и разрешённый способ авторизации.',
        'ActiveInsuranceContractNotFound'=>'Проверьте наличие действующего договора страхования в Ozon.',
        'InternalError'=>'Внутренняя ошибка Ozon. Перед повтором сверьте статус отправления.',
        'OtherError'=>'Проверьте состояние отправления в Ozon. Если ошибка повторится, обратитесь в поддержку.',
        'PostingNotFound'=>'Проверьте кабинет и номер отправления Ozon.',
        'PostingIncorrectState'=>'Действие недоступно в текущем статусе. Обновите статус отправления.',
        'PostingOnAnotherWarehouse'=>'Сверьте склад отправления и метод отгрузки в Ozon.',
        'PERIOD_IS_TOO_LONG'=>'Сократите период поиска отправлений Ozon.',
        'OUT_OF_STOCK'=>'Проверьте остатки и количество товаров на складе Ozon.',
        'DELIVERY_UNAVAILABLE'=>'Проверьте доступность доставки для получателя и выбранного ПВЗ.',
        'INVALID_WEIGHT'=>'Проверьте вес товаров в граммах и общий вес посылки.',
        'NOT_FOUND_POINTS_DARK_STORES'=>'Проверьте доступность пунктов выдачи в выбранной зоне доставки.',
        'MIN_PRICE'=>'Проверьте минимальную стоимость заказа по условиям Ozon.',
        'INVALID_PVZ_FOR_KGT'=>'Выберите ПВЗ, принимающий крупногабаритные товары.',
        'NO_ROUTE'=>'Проверьте маршрут от склада до ПВЗ или выберите другой пункт.',
        'DELIVERY_SLOTS_NOT_FOUND'=>'Нет доступных интервалов доставки. Проверьте другой ПВЗ.',
        'DELIVERY_VARIANT_IS_CLOSING'=>'Вариант доставки закрывается. Повторите расчёт для другого ПВЗ.',
        'CAPACITY_LIMIT'=>'Достигнут лимит загрузки. Проверьте другой пункт или интервал доставки.',
    ];

    private string $code = '';
    private string $trace = '';

    public function reset(): void
    {
        // A read can be retried after refreshing the token. Never attribute the first trace to its retry.
        $this->code = $this->trace = '';
    }

    public function capture(HttpClient $http): void
    {
        try {
            $trace = $http->getHeaders()->get('x-o3-trace-id');
            if (is_string($trace) && preg_match(
                '/^(?=[0-9a-f-]*[a-f])(?:[0-9a-f]{16}|[0-9a-f]{32}|[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})$/iD',
                $trace
            )) {
                $this->trace = $trace;
            }
        } catch (\Throwable) {
            // Header access must not change the result of an otherwise successful operation.
        }
    }

    private static function knownCode(array $reply): string
    {
        $error = $reply['error'] ?? null;
        $nested = is_array($error) ? $error : [];
        $first = is_array($reply['errors'][0] ?? null) ? $reply['errors'][0] : [];
        $candidates = [
            $reply['code'] ?? null, $nested['code'] ?? null, $first['code'] ?? null, $error,
            $reply['error_code'] ?? null, $reply['message'] ?? null, $nested['message'] ?? null,
        ];
        foreach ($candidates as $code) {
            if (is_string($code) && isset(self::HINTS[$code])) {
                return $code;
            }
        }
        return '';
    }

    public function details(): string
    {
        return ($this->code === '' ? '' : ' · Ozon ' . $this->code)
            . ($this->trace === '' ? '' : ' · x-o3-trace-id ' . $this->trace);
    }

    /** Keep the exact RuntimeException type and HTTP code used by the order and retry handlers. */
    public function failure(string $path, string $fallback, int $status = 0, array $reply = []): RuntimeException
    {
        $this->code = self::knownCode($reply);
        $http = $status >= 100 && $status <= 599 ? ' · HTTP ' . $status : '';
        $hint = self::HINTS[$this->code] ?? $fallback;
        return new RuntimeException('POST ' . $path . $http . $this->details() . '. ' . $hint, $status);
    }
}
