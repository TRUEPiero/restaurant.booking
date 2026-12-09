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
            $start = ReservationService::parseStart($request->getPost('start_at'));
            $intervals = ReservationService::busyTableIntervals(
                $hallId,
                $start,
                $request->getPost('duration_minutes') ?: ReservationService::DEFAULT_DURATION_MINUTES
            );
            $result = [
                'busy_table_ids' => array_map('intval', array_keys($intervals)),
                'busy_table_intervals' => (object)$intervals,
            ];
            $tableIds = [];
            $tables = TableRepositoryTable::getList([
                'select' => ['ID'], 'filter' => ['=HALL_ID' => $hallId, '=ACTIVE' => 'Y'],
            ]);
            while ($table = $tables->fetch()) {
                $tableIds[] = (int)$table['ID'];
            }
            $duration = (int)($request->getPost('duration_minutes') ?: ReservationService::DEFAULT_DURATION_MINUTES);
            $end = $start->modify('+' . $duration . ' minutes');
            $closures = AvailabilityService::closures($tableIds, $start, $end);
            $result['closed_table_ids'] = array_map('intval', array_keys($closures));
            $result['closed_table_intervals'] = (object)$closures;
            break;
        
        case "create":
            if (!$request->isHttps()) {
                throw new \InvalidArgumentException(Loc::getMessage('RB_AJAX_HTTPS_REQUIRED'));
            }
            header('Cache-Control: no-store, private');

            $ids = $request->getPost('table_ids');
            if ($ids === null) {
                $ids = [];
            }
            if (!is_array($ids)) {
                throw new \InvalidArgumentException(Loc::getMessage('RB_AJAX_TABLES_INVALID'));
            }
            $token = bin2hex(random_bytes(32));
            $reservationId = ReservationService::create(
                $GLOBALS['USER']->GetID(),
                $hallId,
                $ids,
                $request->getPost('start_at'),
                $request->getPost('duration_minutes'),
                $request->getPost('name'),
                $request->getPost('phone'),
                $request->getPost('guest_count'),
                $request->getPost('comment'),
                hash('sha256', $token)
            );
            $result = ['reservation_id' => $reservationId, 'guest_access' => $reservationId . '.' . $token];

            break;

        default:
            throw new \InvalidArgumentException(Loc::getMessage('RB_AJAX_UNKNOWN_ACTION'));
    }
    echo json_encode(array('success' => true, 'data' => $result), JSON_UNESCAPED_UNICODE);
} catch (\Throwable $error) {
    $knownError = $error instanceof \DomainException || $error instanceof \InvalidArgumentException;
    http_response_code($error instanceof \DomainException ? 409 : ($knownError ? 400 : 500));
    $errorMessages = [
        'Укажите дату и время брони.' => 'RB_AJAX_START_REQUIRED',
        'Время брони должно быть в будущем.' => 'RB_AJAX_START_FUTURE',
        'Выберите длительность брони.' => 'RB_AJAX_DURATION_REQUIRED',
        'Недопустимая длительность брони.' => 'RB_AJAX_DURATION_INVALID',
        'Некорректный список столиков.' => 'RB_AJAX_TABLES_INVALID',
        'Список столиков содержит дубликаты.' => 'RB_AJAX_TABLES_DUPLICATE',
        'Зал недоступен.' => 'RB_AJAX_HALL_UNAVAILABLE',
        'Один или несколько столиков недоступны.' => 'RB_AJAX_TABLE_UNAVAILABLE',
        'Выберите зал для выбранных столиков.' => 'RB_AJAX_HALL_REQUIRED',
        'Укажите имя и телефон.' => 'RB_AJAX_CONTACT_REQUIRED',
        'Укажите имя до 255 символов.' => 'RB_AJAX_NAME_INVALID',
        'Укажите корректный номер телефона.' => 'RB_AJAX_PHONE_INVALID',
        'Укажите количество гостей.' => 'RB_AJAX_GUESTS_INVALID',
        'Некорректный комментарий.' => 'RB_AJAX_COMMENT_INVALID',
        'Комментарий слишком длинный.' => 'RB_AJAX_COMMENT_LONG',
        'В данный момент выполняется бронирование. Попробуйте ещё раз.' => 'RB_AJAX_RETRY',
        'Выбранный столик уже занят на это время.' => 'RB_AJAX_CONFLICT',
        'Выбранный столик временно закрыт на это время.' => 'RB_AJAX_TABLE_CLOSED',
        'Весь визит должен проходить в рабочее время ресторана.' => 'RB_AJAX_WORKING_HOURS',
    ];
    $messageKey = $errorMessages[$error->getMessage()] ?? null;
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
    if (!$messageKey && strpos($error->getMessage(), 'Время начала должно соответствовать шагу ') === 0) {
        $messageKey = 'RB_AJAX_TIME_STEP';
    }
    echo json_encode(array(
        'success' => false,
        'error' => $knownError && $messageKey
            ? Loc::getMessage($messageKey)
            : Loc::getMessage('RB_AJAX_GENERIC'),
    ), JSON_UNESCAPED_UNICODE);
}
