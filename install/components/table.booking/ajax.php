<?php
define('STOP_STATISTICS', true);
define('NO_KEEP_STATISTIC', 'Y');
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Loader;
use Restaurant\Booking\ReservationService;

header('Content-Type: application/json; charset=UTF-8');
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !check_bitrix_sessid()) {
        throw new \RuntimeException('Недопустимый запрос.');
    }
    if (!Loader::includeModule('restaurant.booking')) {
        throw new \RuntimeException('Модуль бронирования недоступен.');
    }
    $request = \Bitrix\Main\Context::getCurrent()->getRequest();
    $action = (string)$request->getPost('action');
    $hallId = (int)$request->getPost('hall_id');

    switch ($action) {
        case "availability":
            $start = ReservationService::parseStart($request->getPost('start_at'));
            $result = array('busy_table_ids' => ReservationService::busyTableIds(
                $hallId,
                $start,
                $request->getPost('duration_minutes') ?: ReservationService::DEFAULT_DURATION_MINUTES
            ));
            break;
        
        case "create":

            $ids = $request->getPost('table_ids');
            if ($ids === null) {
                $ids = [];
            }
            if (!is_array($ids)) {
                throw new \InvalidArgumentException('Некорректный список столиков.');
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
            throw new \InvalidArgumentException('Неизвестное действие.');
    }
    echo json_encode(array('success' => true, 'data' => $result), JSON_UNESCAPED_UNICODE);
} catch (\Throwable $error) {
    $knownError = $error instanceof \DomainException || $error instanceof \InvalidArgumentException;
    http_response_code($error instanceof \DomainException ? 409 : ($knownError ? 400 : 500));
    echo json_encode(array(
        'success' => false,
        'error' => $knownError ? $error->getMessage() : 'Не удалось обработать запрос. Попробуйте позже.',
    ), JSON_UNESCAPED_UNICODE);
}
