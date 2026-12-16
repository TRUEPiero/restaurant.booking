<?php
define('STOP_STATISTICS', true);
define('NO_KEEP_STATISTIC', 'Y');
$requestedLanguage = $_POST['language'] ?? null;
if (in_array($requestedLanguage, ['ru', 'en'], true)) {
    define('LANGUAGE_ID', $requestedLanguage);
}
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Restaurant\Booking\BookingFailure;
use Restaurant\Booking\BookingValidationException;
use Restaurant\Booking\PublicBookingError;
use Restaurant\Booking\ReservationService;
use Restaurant\Booking\ReservationAvailabilityService;
use Restaurant\Booking\ReservationInterval;
use Restaurant\Booking\WaitlistService;

header('Content-Type: application/json; charset=UTF-8');
Loc::loadMessages(__FILE__);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !check_bitrix_sessid()) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => Loc::getMessage('RB_AJAX_INVALID_REQUEST') ?: Loc::getMessage('RB_AJAX_GENERIC')], JSON_UNESCAPED_UNICODE);
    return;
}

$moduleLoaded = false;
try {
    $moduleLoaded = Loader::includeModule('restaurant.booking');
    if (!$moduleLoaded) {
        throw new \RuntimeException(Loc::getMessage('RB_AJAX_MODULE_MISSING'));
    }
    $request = \Bitrix\Main\Context::getCurrent()->getRequest();
    $token = $request->getPost('restaurant_context');
    $restaurantId = (int)$request->getPost('restaurant_id');
    if ($token === null && !$restaurantId) {
        $active = \Restaurant\Booking\RestaurantService::list(true);
        $restaurantId = count($active) === 1 ? (int)array_key_first($active) : 0;
    } else {
        try {
            $allowed = (new \Bitrix\Main\Security\Sign\Signer())->unsign((string)$token, 'restaurant.booking.address');
        } catch (\Bitrix\Main\Security\Sign\BadSignatureException $error) {
            $allowed = '';
        }
        if (!in_array((string)$restaurantId, explode(',', $allowed), true)) {
            $restaurantId = 0;
        }
    }
    if (!$restaurantId) {
        throw new BookingValidationException(BookingFailure::INVALID_REQUEST, Loc::getMessage('RB_AJAX_INVALID_REQUEST'));
    }
    \Restaurant\Booking\RestaurantService::find($restaurantId, true);
    $action = (string)$request->getPost('action');
    $hallId = (int)$request->getPost('hall_id');
    if ($hallId > 0) {
        ReservationService::validateHall($hallId, $restaurantId);
    }

    switch ($action) {
        case "availability":
            $dateValue = (string)$request->getPost('date');
            $dayStart = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateValue);
            if (!$dayStart || $dayStart->format('Y-m-d') !== $dateValue) {
                throw new BookingValidationException(
                    BookingFailure::INVALID_REQUEST,
                    Loc::getMessage('RB_AJAX_INVALID_REQUEST')
                );
            }
            $range = new ReservationInterval($dayStart, $dayStart->modify('+2 days'));
            $visit = null;
            if ($request->getPost('start_at')) {
                $start = ReservationService::parseStart($request->getPost('start_at'), $restaurantId);
                if ($start->format('Y-m-d') !== $dateValue) {
                    throw new BookingValidationException(
                        BookingFailure::INVALID_REQUEST,
                        Loc::getMessage('RB_AJAX_INVALID_REQUEST')
                    );
                }
                $duration = (int)($request->getPost('duration_minutes') ?: ReservationService::DEFAULT_DURATION_MINUTES);
                if ($duration <= 0) {
                    throw new BookingValidationException(
                        BookingFailure::INVALID_REQUEST,
                        Loc::getMessage('RB_AJAX_INVALID_REQUEST')
                    );
                }
                $visit = new ReservationInterval($start, $start->modify('+' . $duration . ' minutes'));
            }
            $result = (new ReservationAvailabilityService($range))->hallAvailability($hallId, $visit);
            break;

        case "waitlist_create":
            $result = ['waitlist_id' => WaitlistService::createPublic(
                $hallId,
                (int)$request->getPost('table_id'),
                $request->getPost('start_at'),
                $request->getPost('guest_count'),
                $request->getPost('name'),
                $request->getPost('phone'),
                $request->getPost('comment'),
                $restaurantId
            )];
            break;

        case "create":

            $ids = $request->getPost('table_ids');
            if ($ids === null) {
                $ids = [];
            }
            if (!is_array($ids)) {
                throw new BookingValidationException(
                    BookingFailure::TABLES_INVALID,
                    Loc::getMessage('RB_AJAX_TABLES_INVALID')
                );
            }
            $result = array('reservation_id' => ReservationService::create(
                $GLOBALS['USER']->GetID(),
                $hallId,
                $ids,
                $request->getPost('start_at'),
                $request->getPost('duration_minutes'),
                $request->getPost('name'),
                $request->getPost('phone'),
                $request->getPost('guest_count'),
                $request->getPost('comment'),
                $restaurantId
            ));

            break;

        default:
            throw new BookingValidationException(
                BookingFailure::UNKNOWN_ACTION,
                Loc::getMessage('RB_AJAX_UNKNOWN_ACTION')
            );
    }
    echo json_encode(array('success' => true, 'data' => $result), JSON_UNESCAPED_UNICODE);
} catch (\Throwable $error) {
    http_response_code($moduleLoaded ? PublicBookingError::status($error) : 500);
    echo json_encode([
        'success' => false,
        'error' => $moduleLoaded ? PublicBookingError::message($error) : Loc::getMessage('RB_AJAX_GENERIC'),
    ], JSON_UNESCAPED_UNICODE);
}
