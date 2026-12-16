<?php

use Bitrix\Main\Context;
use Bitrix\Main\Loader;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\CrmCatalog;
use Restaurant\Booking\CrmClient;
use Restaurant\Booking\CrmSettings;

define('ADMIN_AJAX_MODE', true);
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
IncludeModuleLangFile(__FILE__);
header('Content-Type: application/json; charset=UTF-8');

try {
    if (!$USER->IsAdmin() || !Loader::includeModule('restaurant.booking')) {
        http_response_code(403);
        throw new \RuntimeException(GetMessage('RB_ACCESS_DENIED'));
    }
    $request = Context::getCurrent()->getRequest();
    if ($request->getRequestMethod() !== 'POST' || !check_bitrix_sessid()) {
        http_response_code(403);
        throw new \RuntimeException(GetMessage('RB_SESSION_EXPIRED'));
    }
    $webhook = trim((string)$request->getPost('webhook'));
    if ($webhook === '') {
        $restaurantId = (int)$request->getPost('restaurant_id');
        \Restaurant\Booking\RestaurantService::find($restaurantId);
        $webhook = CrmSettings::webhook($restaurantId);
    }
    if ($webhook === '') {
        throw new \InvalidArgumentException(GetMessage('RB_WEBHOOK_REQUIRED'));
    }
    $catalog = (new CrmCatalog(new CrmClient($webhook)))->get();
    echo Json::encode(['ok' => true, 'data' => $catalog]);
} catch (\InvalidArgumentException $error) {
    http_response_code(400);
    echo Json::encode(['ok' => false, 'error' => $error->getMessage()]);
} catch (\Throwable $error) {
    if (http_response_code() < 400) {
        http_response_code(502);
    }
    echo Json::encode(['ok' => false, 'error' => GetMessage('RB_CATALOG_FAILED')]);
}
exit;
