<?php
$moduleRoot = is_dir($_SERVER['DOCUMENT_ROOT'] . '/local/modules/restaurant.booking')
    ? $_SERVER['DOCUMENT_ROOT'] . '/local/modules/restaurant.booking'
    : $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/restaurant.booking';
require $moduleRoot . '/admin/booking_reservation_board.php';
