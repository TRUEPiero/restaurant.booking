<?php

use Bitrix\Main\Loader;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\AdminReservationReadService as ReadService;
use Restaurant\Booking\BookingFailure;
use Restaurant\Booking\ReservationService;
use Restaurant\Booking\CrmSyncService;
use Restaurant\Booking\WaitlistService;
use Restaurant\Booking\AvailabilityService;

define('ADMIN_AJAX_MODE', true);
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
IncludeModuleLangFile(__FILE__);

header('Content-Type: application/json; charset=UTF-8');

try {
    if (!$USER->IsAdmin() || $APPLICATION->GetGroupRight('restaurant.booking') <= 'D' || !Loader::includeModule('restaurant.booking')) {
        http_response_code(403);
        throw new \RuntimeException(GetMessage('RB_ACCESS_DENIED'));
    }
    $request = \Bitrix\Main\Context::getCurrent()->getRequest();
    $action = (string)$request->get('action');
    $method = $request->getRequestMethod();
    $scope = $request->getQuery('restaurant_id');
    $restaurants = \Restaurant\Booking\RestaurantService::list();
    if ($scope === null && count($restaurants) === 1) {
        $scope = (string)array_key_first($restaurants);
    }
    $restaurantId = $scope === null ? 0 : (int)$scope;
    if (($scope !== null && (!is_string($scope) || !ctype_digit($scope)))
        || ($restaurantId && !isset($restaurants[$restaurantId]))) {
        throw new \InvalidArgumentException(GetMessage('RB_REQUEST_FAILED'));
    }
    if (!$restaurantId && !in_array($action, ['analytics_export', 'analytics', 'dashboard', 'detail', 'list', 'occupancy', 'halls'], true)) {
        throw new \InvalidArgumentException(GetMessage('RB_REQUEST_FAILED'));
    }
    if ($action === 'analytics_export') {
        if ($method !== 'POST' || !check_bitrix_sessid()) {
            http_response_code(403);
            throw new \RuntimeException(GetMessage('RB_SESSION_EXPIRED'));
        }
        $report = ReadService::analytics($request->getPostList()->toArray(), false, $restaurantId);
        $book = new \Restaurant\Booking\AnalyticsWorkbook();
        $binary = $book->build($report, \Restaurant\Booking\BookingAnalytics::messages());
        $APPLICATION->RestartBuffer();
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="booking.xlsx"');
        header('Cache-Control: private, no-store');
        echo $binary;
        exit;
    }
    if (in_array($action, ['assign', 'move', 'status', 'crm_retry', 'manual_create',
        'waitlist_create', 'waitlist_close', 'waitlist_book', 'waitlist_reschedule', 'table_closure_create'], true)) {
        if ($method !== 'POST' || !check_bitrix_sessid()) {
            http_response_code(403);
            throw new \RuntimeException(GetMessage('RB_SESSION_EXPIRED'));
        }
        if (in_array($action, ['assign', 'move', 'status', 'crm_retry'], true)) {
            $owner = \Restaurant\Booking\Repo\ReservationRepositoryTable::getList([
                'select' => ['RESTAURANT_ID'], 'filter' => ['=ID' => (int)$request->getPost('id')],
            ])->fetch();
            if (!$owner || (int)$owner['RESTAURANT_ID'] !== $restaurantId) {
                throw new \InvalidArgumentException(GetMessage('RB_REQUEST_FAILED'));
            }
        }
        if ($action === 'table_closure_create') {
            $confirmedIds = $request->getPost('confirmedIds');
            $data = AvailabilityService::createTableClosure(
                (int)$request->getPost('tableId'), (string)$request->getPost('start'),
                (string)$request->getPost('end'), trim((string)$request->getPost('reason')),
                is_array($confirmedIds) ? $confirmedIds : null, $restaurantId
            );
        } elseif ($action === 'waitlist_create') {
            $data = ['id' => WaitlistService::create(
                $request->getPost('start'), $request->getPost('guests'),
                $request->getPost('name'), $request->getPost('phone'),
                $request->getPost('comment'), 0, 0, $restaurantId
            )];
        } elseif ($action === 'waitlist_close') {
            WaitlistService::close((int)$request->getPost('id'), $restaurantId);
            $data = ['id' => (int)$request->getPost('id')];
        } elseif ($action === 'waitlist_reschedule') {
            WaitlistService::reschedule((int)$request->getPost('id'), $request->getPost('start'), $restaurantId);
            $data = ['id' => (int)$request->getPost('id')];
        } elseif ($action === 'waitlist_book') {
            $reservationId = ReservationService::createFromWaitlist(
                (int)$request->getPost('id'), (int)$request->getPost('hallId'),
                (int)$request->getPost('tableId'), $restaurantId
            );
            $data = ReadService::detail($reservationId, $restaurantId);
        } elseif ($action === 'manual_create') {
            $reservationId = ReservationService::createManual(
                (string)$request->getPost('source'),
                $request->getPost('hallId'),
                $request->getPost('tableIds') ?? [],
                $request->getPost('start'),
                $request->getPost('duration'),
                $request->getPost('name'),
                $request->getPost('phone'),
                $request->getPost('guests'),
                $request->getPost('comment'),
                (int)$request->getPost('groupOwner'), $restaurantId
            );
            $data = ReadService::detail($reservationId, $restaurantId);
        } elseif ($action === 'crm_retry') {
            CrmSyncService::retry((int)$request->getPost('id'));
        } elseif ($action === 'assign' || $action === 'move') {
            $interval = $action === 'move'
                ? ReservationService::parseVisitInterval($request->getPost('start'), $request->getPost('end'))
                : null;
            ReservationService::assignTables(
                $request->getPost('id'),
                $request->getPost('hallId'),
                $request->getPost('tableIds') ?? [],
                $action === 'move',
                $interval,
                $action === 'move' && $request->getPost('gesture') === 'Y'
                    ? (string)$request->getPost('expectedVisit') : null
            );
        } else {
            ReservationService::changeStatus((int)$request->getPost('id'), (int)$request->getPost('status'));
        }
        if (!in_array($action, ['manual_create', 'waitlist_create', 'waitlist_close', 'waitlist_book', 'waitlist_reschedule', 'table_closure_create'], true)) {
            $data = ReadService::detail($request->getPost('id'), $restaurantId);
            if ($request->getPost('includeJournal') === 'Y') {
                $data['journal'] = \Restaurant\Booking\IntegrationJournal::forReservation((int)$data['id']);
            }
        }
    } else {
        if ($method !== 'GET') {
            http_response_code(405);
            throw new \InvalidArgumentException(GetMessage('RB_METHOD_NOT_ALLOWED'));
        }
        switch ($action) {
            case 'list':
                $data = ReadService::listing($request->getQueryList()->toArray(), $restaurantId);
                break;
            case 'detail':
                $data = ReadService::detail($request->getQuery('id'), $restaurantId);
                $data['journal'] = \Restaurant\Booking\IntegrationJournal::forReservation((int)$data['id']);
                break;
            case 'occupancy':
                $data = ReadService::occupancy((string)$request->getQuery('at'), $restaurantId);
                break;
            case 'available':
                $data = ReadService::availableTables($request->getQuery('id'), $request->getQuery('hallId'), false, null, $restaurantId);
                break;
            case 'hostess':
                if ($request->getQuery('watch') === 'Y') {
                    \Restaurant\Booking\HostessUpdates::watch((int)$USER->GetID());
                }
                $data = ReadService::workspace($request->getQuery('hallId'), (string)$request->getQuery('at'), $restaurantId);
                break;
            case 'hostess_available':
                $interval = ReservationService::parseVisitInterval($request->getQuery('start'), $request->getQuery('end'));
                $data = ReadService::availableTables($request->getQuery('id'), $request->getQuery('hallId'), true, $interval, $restaurantId);
                break;
            case 'manual_available':
                $data = ReadService::manualAvailableTables(
                    $request->getQuery('hallId'), (string)$request->getQuery('start'),
                    $request->getQuery('duration'), (string)$request->getQuery('source'), $restaurantId
                );
                break;
            case 'analytics':
                $data = ReadService::analytics($request->getQueryList()->toArray(), true, $restaurantId);
                break;
            case 'dashboard':
                $data = ReadService::dashboard($request->getQuery('days'), $restaurantId);
                break;
            case 'halls':
                $data = ReadService::halls($restaurantId);
                break;
            default:
                http_response_code(400);
            throw new \InvalidArgumentException(GetMessage('RB_UNKNOWN_ACTION'));
        }
    }
    if (isset($data['restaurantId'])) {
        $data['capacityMode'] = \Restaurant\Booking\BookingSettings::get($data['restaurantId'])['CAPACITY_MODE'];
    }
    echo Json::encode(['ok' => true, 'data' => $data]);
} catch (BookingFailure $error) {
    http_response_code(400);
    echo Json::encode(['ok' => false, 'error' => $error->getMessage() ?: GetMessage('RB_REQUEST_FAILED')]);
} catch (\InvalidArgumentException | \DomainException $error) {
    http_response_code(400);
    echo Json::encode(['ok' => false, 'error' => $error->getMessage()]);
} catch (\Throwable $error) {
    if (http_response_code() < 400) {
        http_response_code(500);
    }
    echo Json::encode(['ok' => false, 'error' => GetMessage('RB_REQUEST_FAILED')]);
}

exit;
