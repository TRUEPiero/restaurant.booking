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
use Restaurant\Booking\ReservationService;
use Restaurant\Booking\AvailabilityService;
use Restaurant\Booking\WaitlistService;
use Restaurant\Booking\Repo\TableRepositoryTable;

header('Content-Type: application/json; charset=UTF-8');
Loc::loadMessages(__FILE__);
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !check_bitrix_sessid()) {
        throw new \InvalidArgumentException(Loc::getMessage('RB_AJAX_INVALID_REQUEST'));
    }
    if (!Loader::includeModule('restaurant.booking')) {
        throw new \RuntimeException(Loc::getMessage('RB_AJAX_MODULE_MISSING'));
    }
    $request = \Bitrix\Main\Context::getCurrent()->getRequest();
    $action = (string)$request->getPost('action');
    $hallId = (int)$request->getPost('hall_id');

    switch ($action) {
        case "availability":
            $dateValue = (string)$request->getPost('date');
            $dayStart = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateValue);
            if (!$dayStart || $dayStart->format('Y-m-d') !== $dateValue) {
                throw new \InvalidArgumentException(Loc::getMessage('RB_AJAX_INVALID_REQUEST'));
            }
            $dayEnd = $dayStart->modify('+2 days');
            $intervals = ReservationService::busyTableIntervalsForRange($hallId, $dayStart, $dayEnd);
            $tableIds = [];
            $tables = TableRepositoryTable::getList([
                'select' => ['ID'], 'filter' => ['=HALL_ID' => $hallId, '=ACTIVE' => 'Y'],
            ]);
            while ($table = $tables->fetch()) {
                $tableIds[] = (int)$table['ID'];
            }
            $closures = AvailabilityService::closures($tableIds, $dayStart, $dayEnd);
            $result = [
                'busy_table_ids' => [],
                'busy_table_intervals' => (object)$intervals,
                'closed_table_ids' => [],
                'closed_table_intervals' => (object)$closures,
            ];
            if ($request->getPost('start_at')) {
                $start = ReservationService::parseStart($request->getPost('start_at'));
                if ($start->format('Y-m-d') !== $dateValue) {
                    throw new \InvalidArgumentException(Loc::getMessage('RB_AJAX_INVALID_REQUEST'));
                }
                $duration = (int)($request->getPost('duration_minutes') ?: ReservationService::DEFAULT_DURATION_MINUTES);
                $end = $start->modify('+' . $duration . ' minutes');
                $startText = $start->format('Y-m-d\TH:i');
                $endText = $end->format('Y-m-d\TH:i');
                foreach ($intervals as $tableId => $tableIntervals) {
                    foreach ($tableIntervals as $interval) {
                        if ($interval['start_at'] < $endText && $interval['end_at'] > $startText) {
                            $result['busy_table_ids'][] = (int)$tableId;
                            break;
                        }
                    }
                }
                foreach ($closures as $tableId => $tableIntervals) {
                    foreach ($tableIntervals as $interval) {
                        if ($interval['start_at'] < $endText && $interval['end_at'] > $startText) {
                            $result['closed_table_ids'][] = (int)$tableId;
                            break;
                        }
                    }
                }
            }
            break;
        
        case "waitlist_create":
            $result = ['waitlist_id' => WaitlistService::createPublic(
                $hallId,
                (int)$request->getPost('table_id'),
                $request->getPost('start_at'),
                $request->getPost('guest_count'),
                $request->getPost('name'),
                $request->getPost('phone'),
                $request->getPost('comment')
            )];
            break;

        case "create":

            $ids = $request->getPost('table_ids');
            if ($ids === null) {
                $ids = [];
            }
            if (!is_array($ids)) {
                throw new \InvalidArgumentException(Loc::getMessage('RB_AJAX_TABLES_INVALID'));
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
                $request->getPost('comment')
            ));

            break;

        default:
            throw new \InvalidArgumentException(Loc::getMessage('RB_AJAX_UNKNOWN_ACTION'));
    }
    echo json_encode(array('success' => true, 'data' => $result), JSON_UNESCAPED_UNICODE);
} catch (\Throwable $error) {
    $knownError = $error instanceof \DomainException || $error instanceof \InvalidArgumentException;
    http_response_code($error instanceof \DomainException ? 409 : ($knownError ? 400 : 500));
    $messageKey = null;
    if (!$messageKey) {
        $localizedErrors = [
            Loc::getMessage('RB_RESERVATION_ERROR_START_REQUIRED') => 'RB_AJAX_START_REQUIRED',
            Loc::getMessage('RB_RESERVATION_ERROR_START_FUTURE') => 'RB_AJAX_START_FUTURE',
            Loc::getMessage('RB_RESERVATION_ERROR_DURATION_REQUIRED') => 'RB_AJAX_DURATION_REQUIRED',
            Loc::getMessage('RB_RESERVATION_ERROR_DURATION_INVALID') => 'RB_AJAX_DURATION_INVALID',
            Loc::getMessage('RB_RESERVATION_ERROR_TABLES_INVALID') => 'RB_AJAX_TABLES_INVALID',
            Loc::getMessage('RB_RESERVATION_ERROR_TABLES_DUPLICATE') => 'RB_AJAX_TABLES_DUPLICATE',
            Loc::getMessage('RB_RESERVATION_ERROR_HALL_UNAVAILABLE') => 'RB_AJAX_HALL_UNAVAILABLE',
            Loc::getMessage('RB_RESERVATION_ERROR_TABLE_UNAVAILABLE') => 'RB_AJAX_TABLE_UNAVAILABLE',
            Loc::getMessage('RB_RESERVATION_ERROR_HALL_REQUIRED') => 'RB_AJAX_HALL_REQUIRED',
            Loc::getMessage('RB_RESERVATION_ERROR_CONTACT_REQUIRED') => 'RB_AJAX_CONTACT_REQUIRED',
            Loc::getMessage('RB_RESERVATION_ERROR_NAME_INVALID') => 'RB_AJAX_NAME_INVALID',
            Loc::getMessage('RB_RESERVATION_ERROR_PHONE_INVALID') => 'RB_AJAX_PHONE_INVALID',
            Loc::getMessage('RB_RESERVATION_ERROR_GUESTS_REQUIRED') => 'RB_AJAX_GUESTS_INVALID',
            Loc::getMessage('RB_RESERVATION_ERROR_COMMENT_INVALID') => 'RB_AJAX_COMMENT_INVALID',
            Loc::getMessage('RB_RESERVATION_ERROR_COMMENT_TOO_LONG') => 'RB_AJAX_COMMENT_LONG',
            Loc::getMessage('RB_RESERVATION_ERROR_BOOKING_BUSY') => 'RB_AJAX_RETRY',
            Loc::getMessage('RB_RESERVATION_ERROR_TABLE_OCCUPIED') => 'RB_AJAX_CONFLICT',
            Loc::getMessage('RB_RESERVATION_ERROR_TABLE_CLOSED') => 'RB_AJAX_TABLE_CLOSED',
            Loc::getMessage('RB_RESERVATION_ERROR_WORKING_HOURS') => 'RB_AJAX_WORKING_HOURS',
            Loc::getMessage('RB_WAIT_CAPACITY_MISMATCH') => 'RB_AJAX_TABLE_UNAVAILABLE',
            Loc::getMessage('RB_WAIT_TABLE_FREE') => 'RB_AJAX_WAITLIST_FREE',
            Loc::getMessage('RB_WAIT_TABLE_CLOSED') => 'RB_AJAX_TABLE_CLOSED',
            Loc::getMessage('RB_WAIT_GUEST_COUNT_REQUIRED') => 'RB_AJAX_GUESTS_INVALID',
            Loc::getMessage('RB_WAIT_CONTACT_TOO_LONG') => 'RB_AJAX_COMMENT_LONG',
            Loc::getMessage('RB_WAIT_PHONE_INVALID') => 'RB_AJAX_PHONE_INVALID',
            Loc::getMessage('RB_WAIT_CONTACT_REQUIRED') => 'RB_AJAX_CONTACT_REQUIRED',
            Loc::getMessage('RB_WAIT_NAME_INVALID') => 'RB_AJAX_NAME_INVALID',
        ];
        $messageKey = $localizedErrors[$error->getMessage()] ?? null;
    }
    if (!$messageKey && $error->getMessage() === Loc::getMessage('RB_AJAX_WORKING_HOURS_SOURCE')) {
        $messageKey = 'RB_AJAX_WORKING_HOURS';
    }
    if (!$messageKey && $knownError && in_array($error->getMessage(), [
        Loc::getMessage('RB_AJAX_INVALID_REQUEST'),
        Loc::getMessage('RB_AJAX_TABLES_INVALID'),
        Loc::getMessage('RB_AJAX_UNKNOWN_ACTION'),
    ], true)) {
        $messageKey = array_search($error->getMessage(), [
            'RB_AJAX_INVALID_REQUEST' => Loc::getMessage('RB_AJAX_INVALID_REQUEST'),
            'RB_AJAX_TABLES_INVALID' => Loc::getMessage('RB_AJAX_TABLES_INVALID'),
            'RB_AJAX_UNKNOWN_ACTION' => Loc::getMessage('RB_AJAX_UNKNOWN_ACTION'),
        ], true);
    }
    if (!$messageKey && $error->getMessage() === Loc::getMessage('RB_AJAX_TIME_STEP_SOURCE')) {
        $messageKey = 'RB_AJAX_TIME_STEP';
    }
    echo json_encode(array(
        'success' => false,
        'error' => $knownError && $messageKey
            ? Loc::getMessage($messageKey)
            : Loc::getMessage('RB_AJAX_GENERIC'),
    ), JSON_UNESCAPED_UNICODE);
}
