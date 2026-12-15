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
    if ($action === 'analytics_export') {
        if ($method !== 'POST' || !check_bitrix_sessid()) {
            http_response_code(403);
            throw new \RuntimeException(GetMessage('RB_SESSION_EXPIRED'));
        }
        $report = ReadService::analytics($request->getPostList()->toArray(), false);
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
        if ($action === 'table_closure_create') {
            $confirmedIds = $request->getPost('confirmedIds');
            $data = AvailabilityService::createTableClosure(
                (int)$request->getPost('tableId'), (string)$request->getPost('start'),
                (string)$request->getPost('end'), trim((string)$request->getPost('reason')),
                is_array($confirmedIds) ? $confirmedIds : null
            );
        } elseif ($action === 'waitlist_create') {
            $data = ['id' => WaitlistService::create(
                $request->getPost('start'), $request->getPost('guests'),
                $request->getPost('name'), $request->getPost('phone'),
                $request->getPost('comment')
            )];
        } elseif ($action === 'waitlist_close') {
            WaitlistService::close((int)$request->getPost('id'));
            $data = ['id' => (int)$request->getPost('id')];
        } elseif ($action === 'waitlist_reschedule') {
            WaitlistService::reschedule((int)$request->getPost('id'), $request->getPost('start'));
            $data = ['id' => (int)$request->getPost('id')];
        } elseif ($action === 'waitlist_book') {
            $reservationId = ReservationService::createFromWaitlist(
                (int)$request->getPost('id'), (int)$request->getPost('hallId'),
                (int)$request->getPost('tableId')
            );
            $data = ReadService::detail($reservationId);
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
                (int)$request->getPost('groupOwner')
            );
            $data = ReadService::detail($reservationId);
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
            $data = ReadService::detail($request->getPost('id'));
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
                $data = ReadService::listing($request->getQueryList()->toArray());
                break;
            case 'detail':
                $data = ReadService::detail($request->getQuery('id'));
                $data['journal'] = \Restaurant\Booking\IntegrationJournal::forReservation((int)$data['id']);
                break;
            case 'occupancy':
                $data = ReadService::occupancy((string)$request->getQuery('at'));
                break;
            case 'available':
                $data = ReadService::availableTables($request->getQuery('id'), $request->getQuery('hallId'));
                break;
            case 'hostess':
                if ($request->getQuery('watch') === 'Y') {
                    \Restaurant\Booking\HostessUpdates::watch((int)$USER->GetID());
                }
                $data = ReadService::workspace($request->getQuery('hallId'), (string)$request->getQuery('at'));
                break;
            case 'hostess_available':
                $interval = ReservationService::parseVisitInterval($request->getQuery('start'), $request->getQuery('end'));
                $data = ReadService::availableTables($request->getQuery('id'), $request->getQuery('hallId'), true, $interval);
                break;
            case 'manual_available':
                $data = ReadService::manualAvailableTables(
                    $request->getQuery('hallId'), (string)$request->getQuery('start'),
                    $request->getQuery('duration'), (string)$request->getQuery('source')
                );
                break;
            case 'analytics':
                $data = ReadService::analytics($request->getQueryList()->toArray());
                break;
            case 'dashboard':
                $data = ReadService::dashboard($request->getQuery('days'));
                break;
            case 'halls':
                $data = ReadService::halls();
                break;
            default:
                http_response_code(400);
            throw new \InvalidArgumentException(GetMessage('RB_UNKNOWN_ACTION'));
        }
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
