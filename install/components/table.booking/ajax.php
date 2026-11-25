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
            $result = array('busy_table_ids' => ReservationService::busyTableIds($hallId, $start));
            break;
        
        case "create":

            $ids = $request->getPost('table_ids');
            if (!is_array($ids)) {
                throw new \InvalidArgumentException('Выберите столики.');
            }
            $result = array('reservation_id' => ReservationService::create(
                $GLOBALS['USER']->GetID(),
                $hallId,
                $ids,
                $request->getPost('start_at'),
                $request->getPost('comment')
            ));

            break;

        default:
            throw new \InvalidArgumentException('Неизвестное действие.');
    }
    echo json_encode(array('success' => true, 'data' => $result), JSON_UNESCAPED_UNICODE);
} catch (\Throwable $error) {
    http_response_code($error instanceof \DomainException ? 409 : 400);
    echo json_encode(array('success' => false, 'error' => $error->getMessage()), JSON_UNESCAPED_UNICODE);
}
