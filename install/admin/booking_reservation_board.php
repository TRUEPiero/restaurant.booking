<?php
$moduleRoot = is_dir($_SERVER['DOCUMENT_ROOT'] . '/local/modules/truepiero.booking')
    ? $_SERVER['DOCUMENT_ROOT'] . '/local/modules/truepiero.booking'
    : $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/truepiero.booking';
require $moduleRoot . '/admin/booking_reservation_board.php';
