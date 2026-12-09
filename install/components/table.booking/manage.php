<?php

use Bitrix\Main\Context;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\GuestReservationService;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Reservation;

define('STOP_STATISTICS', true);
define('NO_KEEP_STATISTIC', 'Y');
if (in_array($_GET['lang'] ?? null, ['ru', 'en'], true)) {
    define('LANGUAGE_ID', $_GET['lang']);
}
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

$request = Context::getCurrent()->getRequest();
if (!$request->isHttps()) {
    http_response_code(403);
    exit;
}

Loc::loadMessages(__FILE__);
$message = static function (string $key): string {
    return (string)Loc::getMessage('RB_MANAGE_' . $key);
};

$accountMode = $request->getQuery('view') === 'mine';
$userId = $accountMode && $GLOBALS['USER']->IsAuthorized() ? (int)$GLOBALS['USER']->GetID() : 0;
$assets = '/local/components/restaurant/table.booking';
if ($request->isPost()) {
    header('Content-Type: application/json; charset=UTF-8');
    $access = $request->getPost('access');
    $action = $request->getPost('action');

    try {
        if (!check_bitrix_sessid()) {
            http_response_code(403);
            echo Json::encode(['error' => $message('SESSION')]);
            exit;
        }
        if (!Loader::includeModule('restaurant.booking')) {
            throw new \RuntimeException('Booking module unavailable');
        }

        if ($accountMode && $userId <= 0) {
            http_response_code(403);
            echo Json::encode(['error' => $message('LOGIN_REQUIRED')]);
            exit;
        }
        if ($accountMode && $action === 'list') {
            $page = filter_var($request->getPost('page'), FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => 100000],
            ]) ?: 1;
            echo Json::encode(GuestReservationService::listForUser($userId, $page));
            exit;
        }

        $error = null;
        if ($action === 'cancel') {
            if ($request->getPost('confirm') !== 'Y') {
                http_response_code(400);
                echo Json::encode(['error' => $message('CONFIRM')]);
                exit;
            }
            try {
                GuestReservationService::cancel($access, $userId);
            } catch (\DomainException $exception) {
                http_response_code(409);
                $error = $message('UNAVAILABLE');
            }
        } elseif ($action !== 'view') {
            http_response_code(400);
            echo Json::encode(['error' => $message('ERROR')]);
            exit;
        }

        $data = GuestReservationService::details($access, $userId);
        if ($data === null) {
            http_response_code(404);
            echo Json::encode(['error' => $message('INVALID_LINK')]);
        } else {
            echo Json::encode(['booking' => $data, 'error' => $error]);
        }
    } catch (\Throwable $exception) {
        http_response_code(500);
        echo Json::encode(['error' => $message('ERROR')]);
    }
    exit;
}

if ($request->getRequestMethod() !== 'GET') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit;
}

if (!Loader::includeModule('restaurant.booking')) {
    http_response_code(503);
    exit;
}
$messages = [];
foreach (['TITLE', 'INVALID_LINK', 'ERROR', 'START', 'END', 'GUESTS', 'HALL', 'TABLES', 'STATUS',
    'NO_HALL', 'NO_TABLE', 'CANCEL', 'CONFIRM', 'KEEP', 'LOADING', 'CANCELED', 'MINE', 'EMPTY', 'LOGIN_REQUIRED', 'NEXT', 'PREVIOUS'] as $key) {
    $messages[$key] = $message($key);
}
$config = [
    'sessid' => bitrix_sessid(),
    'accountMode' => $accountMode,
    'signedIn' => $userId > 0,
    'messages' => $messages,
    'statuses' => [
        Reservation::STATUS_NEW => $message('NEW'),
        Reservation::STATUS_APPROVED => $message('APPROVED'),
        Reservation::STATUS_CANCELED => $message('CANCELED'),
        Reservation::STATUS_ARRIVED => $message('ARRIVED'),
        Reservation::STATUS_SUCCESS => $message('COMPLETED'),
        Reservation::STATUS_FAILED => $message('FAILED'),
    ],
];
?>
<!doctype html>
<html lang="<?= htmlspecialcharsbx(LANGUAGE_ID) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= htmlspecialcharsbx($messages[$accountMode ? 'MINE' : 'TITLE']) ?></title>
    <link rel="stylesheet" href="<?= $assets ?>/templates/.default/style.css">
    <script defer src="<?= $assets ?>/manage.js?v=<?= filemtime(__DIR__ . '/manage.js') ?>"></script>
</head>
<body>
<main id="guest-booking" class="restaurant-booking booking-management" data-config="<?= htmlspecialcharsbx(Json::encode($config)) ?>">
    <header class="booking-header"><h1><?= htmlspecialcharsbx($messages[$accountMode ? 'MINE' : 'TITLE']) ?></h1></header>
    <p data-notice role="status"><?= htmlspecialcharsbx($messages['LOADING']) ?></p>
    <noscript><?= htmlspecialcharsbx($messages['ERROR']) ?></noscript>
    <?php if ($accountMode): ?>
        <section class="booking-section" data-list hidden>
            <ul data-bookings></ul>
            <button type="button" class="booking-manage-button" data-previous hidden><?= htmlspecialcharsbx($messages['PREVIOUS']) ?></button>
            <button type="button" class="booking-manage-button" data-next hidden><?= htmlspecialcharsbx($messages['NEXT']) ?></button>
        </section>
    <?php endif; ?>
    <section class="booking-section" data-card hidden>
        <dl data-details></dl>
        <button type="button" class="booking-manage-button" data-cancel hidden><?= htmlspecialcharsbx($messages['CANCEL']) ?></button>
        <form data-confirm hidden>
            <p><?= htmlspecialcharsbx($messages['CONFIRM']) ?></p>
            <button type="submit" class="booking-manage-button"><?= htmlspecialcharsbx($messages['CANCEL']) ?></button>
            <button type="button" class="booking-manage-button" data-keep><?= htmlspecialcharsbx($messages['KEEP']) ?></button>
        </form>
    </section>
</main>
</body>
</html>
