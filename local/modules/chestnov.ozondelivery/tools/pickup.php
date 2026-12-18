<?php
declare(strict_types=1);

use Bitrix\Main\Context;
use Bitrix\Main\Loader;
use Chestnov\OzonDelivery\Checkout;

define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_CHECK', true);
define('PUBLIC_AJAX_MODE', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

global $APPLICATION;
$APPLICATION->RestartBuffer();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
try {
    $request = Context::getCurrent()->getRequest();
    if (!$request->isPost() || !$request->isAjaxRequest() || !check_bitrix_sessid()) {
        http_response_code(403);
        throw new DomainException('Обновите страницу для проверки сеанса.');
    }
    if (!Loader::includeModule('sale') || !Loader::includeModule('chestnov.ozondelivery')) {
        throw new RuntimeException();
    }
    $input = $request->getPostList()->toArray();
    foreach ($input as $key=>$value) {
        $maxBytes = match ($key) { 'ids'=>4096, 'street'=>800, 'city'=>640, default=>320 };
        if (!is_string($value) || strlen($value) > $maxBytes) {
            throw new DomainException('Проверьте параметры запроса.');
        }
    }
    $result = ['ok'=>true] + Checkout::pickup($input);
} catch (DomainException $e) {
    $result = ['ok'=>false, 'error'=>$e->getMessage()];
} catch (Throwable) {
    $result = ['ok'=>false, 'error'=>'Не удалось получить данные Ozon. Повторите попытку позднее.'];
}
echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
\CMain::FinalActions();
exit;
