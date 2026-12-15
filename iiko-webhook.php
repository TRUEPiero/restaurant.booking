<?php

use Bitrix\Main\Context;
use Bitrix\Main\Loader;
use Restaurant\Booking\Iiko\Webhook;

define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_CHECK', true);
define('PUBLIC_AJAX_MODE', true);
define('STOP_STATISTICS', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

$request = Context::getCurrent()->getRequest();
$status = 503;
try {
    if (!$request->isPost()) {
        $status = 405;
    } elseif (Loader::includeModule('restaurant.booking')) {
        $id = filter_var($request->getQuery('organization'), FILTER_VALIDATE_INT);
        $token = (string)$request->getHeader('Authorization');
        $body = file_get_contents('php://input', false, null, 0, Webhook::MAX_BYTES + 1);
        $status = Webhook::receive((int)$id, $token, (string)$body);
    }
} catch (Throwable $error) {
    AddMessage2Log('IIKO_INBOX_ERROR', 'restaurant.booking');
}
$APPLICATION->RestartBuffer();
http_response_code($status);
exit;
