<?php

use Bitrix\Main\Loader;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\AmoConnection;

define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_CHECK', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: frame-ancestors 'none'");
if (!Loader::includeModule('truepiero.booking')) {
    http_response_code(503);
    exit;
}
$optionsPath = getLocalPath('modules/truepiero.booking/options.php');
if (!$optionsPath) {
    http_response_code(503);
    exit;
}
IncludeModuleLangFile($_SERVER['DOCUMENT_ROOT'] . $optionsPath);
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$webhook = $post && ($_GET['secrets'] ?? '') === 'Y';
try {
    $origin = AmoConnection::origin();
    if ($webhook) {
        $input = $_POST ?: Json::decode(file_get_contents('php://input', false, null, 0, 16384));
        AmoConnection::secrets($input);
        http_response_code(200);
        exit;
    }
    if (!AmoConnection::allowsBrowserRequest($_SERVER['REQUEST_METHOD'])) {
        http_response_code(403);
        exit;
    }
    if (!$post) {
        $id = AmoConnection::finish($_GET);
        header('Content-Type: text/html; charset=UTF-8');
        ?>
        <!doctype html>
        <meta charset="utf-8">
        <script>
        history.replaceState(null, '', location.pathname);
        if (window.opener && !window.opener.closed) {
            window.opener.postMessage({type: 'rb-amo-connected', restaurant: <?= (int)$id ?>}, location.origin);
            window.close();
        } else {
            location.replace('/bitrix/admin/settings.php?mid=truepiero.booking&restaurant_id=<?= (int)$id ?>&bookingSettings_active_tab=integrations');
        }
        </script>
        <?php
        exit;
    }
    $state = AmoConnection::start((int)($_POST['restaurant_id'] ?? 0));
    $callback = $origin . AmoConnection::ENDPOINT;
    $params = [
        'state' => $state, 'mode' => 'post_message', 'origin' => $origin,
        'name' => GetMessage('RB_AMO_NAME'), 'description' => GetMessage('RB_AMO_DESCRIPTION'),
        'redirect_uri' => $callback, 'secrets_uri' => $callback . '?secrets=Y',
        'logo' => $origin . $modulePath . '/include/images/booking_icon.png',
        'scopes[]' => 'crm',
    ];
    header('Location: https://www.amocrm.ru/oauth/?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986), true, 303);
    exit;
} catch (\Throwable $error) {
    http_response_code(400);
    if (!$webhook) {
        echo htmlspecialcharsbx(GetMessage(AmoConnection::messageKey($error)));
    }
    exit;
}
