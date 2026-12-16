<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}
\CJSCore::RegisterExt('restaurant_booking_vue', ['js' => '/local/js/restaurant.booking/vue.min.js']);
\CJSCore::RegisterExt('restaurant_booking_pickers', [
    'js' => [
        '/local/js/restaurant.booking/lang/' . (LANGUAGE_ID === 'en' ? 'en' : 'ru') . '/date-time-picker.js',
        '/local/js/restaurant.booking/date-time-picker.js?v=' . filemtime($_SERVER['DOCUMENT_ROOT'] . '/local/js/restaurant.booking/date-time-picker.js'),
    ],
    'rel' => ['restaurant_booking_vue'],
]);
\CJSCore::RegisterExt('restaurant_booking_konva', ['js' => '/local/js/restaurant.booking/konva.min.js']);
\CJSCore::RegisterExt('restaurant_booking_map_background', [
    'js' => [
        '/local/js/restaurant.booking/admin/map-themes.js?v=' . filemtime($_SERVER['DOCUMENT_ROOT'] . '/local/js/restaurant.booking/admin/map-themes.js'),
        '/local/js/restaurant.booking/admin/map-background.js?v=' . filemtime($_SERVER['DOCUMENT_ROOT'] . '/local/js/restaurant.booking/admin/map-background.js'),
        '/local/js/restaurant.booking/map-labels.js?v=' . filemtime($_SERVER['DOCUMENT_ROOT'] . '/local/js/restaurant.booking/map-labels.js'),
        '/local/js/restaurant.booking/hall-map.js?v=' . filemtime($_SERVER['DOCUMENT_ROOT'] . '/local/js/restaurant.booking/hall-map.js'),
    ],
    'rel' => ['restaurant_booking_konva', 'restaurant_booking_vue'],
]);
$componentPath = $this->getComponent()->getPath();
$asset = static function (string $file) use ($componentPath): string {
    return $componentPath . '/assets/' . $file . '?v=' . filemtime(__DIR__ . '/assets/' . $file);
};
\CJSCore::RegisterExt('restaurant_booking_form', [
    'js' => array_map($asset, [
        'components/fields.js', 'availability.js', 'requests.js', 'dialog.js', 'submission.js', 'booking.js',
    ]),
    'rel' => ['restaurant_booking_pickers', 'restaurant_booking_map_background'],
]);
\CJSCore::Init(['restaurant_booking_form']);
$APPLICATION->SetAdditionalCSS('/local/css/restaurant.booking/date-time-picker.css?v=' . filemtime($_SERVER['DOCUMENT_ROOT'] . '/local/css/restaurant.booking/date-time-picker.css'));
$APPLICATION->SetAdditionalCSS($asset('booking.css'));

IncludeModuleLangFile(__FILE__);
$messageKeys = [
    'FEATURES', 'CLEAR_FILTER', 'FILTER_RESET', 'NO_MATCHES',
    'TITLE', 'INTRO', 'CONTACTS', 'NAME', 'PHONE', 'GUESTS', 'DATE', 'TIME', 'SELECT_DATE',
    'SELECT_TIME', 'PREVIOUS_MONTH', 'NEXT_MONTH', 'SCHEDULE', 'ALL_DAY', 'NEXT_DAY',
    'TIME_STEP', 'NO_TABLE_DURATION', 'CHECKING', 'PLACE', 'HALL', 'NO_HALL', 'DURATION',
    'ZOOM_IN', 'ZOOM_OUT', 'CENTER', 'CAPACITY', 'SELECTED_COUNT', 'COMMENT',
    'COMMENT_HINT', 'SUBMIT', 'SUBMITTING', 'CLOSE', 'TABLES_LIST', 'TABLE_FREE',
    'TABLE_BUSY', 'TABLE_CLOSED', 'TABLE_SELECTED', 'TABLE_UNKNOWN', 'TABLE_CHECKING', 'CHOOSE_DATETIME',
    'MAP_MISSING', 'MAP_ERROR', 'REQUEST_ERROR', 'NAME_ERROR', 'PHONE_ERROR',
    'GUESTS_ERROR', 'DATE_ERROR', 'TIME_ERROR', 'AVAILABILITY_ERROR', 'SUCCESS_TABLE',
    'SUCCESS_REQUEST', 'HOUR', 'MINUTE', 'NO_SLOTS', 'BOOKING_SUMMARY',
    'SEAT_ONE', 'SEAT_FEW', 'SEAT_MANY', 'VIEW_MAP', 'VIEW_LIST', 'BUSY_PERIOD', 'BUSY_UNTIL', 'CLOSED_PERIOD',
    'WAITLIST_ACTION', 'WAITLIST_HINT', 'WAITLIST_SUCCESS', 'WAITLIST_CAPACITY', 'HALL_SELECTION_CHANGED',
    'MAP_LABEL_EXIT', 'MAP_LABEL_BAR', 'MAP_LABEL_HOST',
];
if (!empty($templateOptions['mapModal'])) {
    $messageKeys = array_diff($messageKeys, [
        'CONTACTS', 'NO_TABLE_DURATION', 'PLACE', 'SELECTED_COUNT', 'TABLES_LIST',
        'SUCCESS_REQUEST', 'BOOKING_SUMMARY', 'VIEW_MAP', 'VIEW_LIST',
    ]);
}
$messages = [];
foreach (array_merge($messageKeys, $templateKeys) as $key) {
    $messages[$key] = (string)GetMessage('RB_' . $key);
}
$data = $templateOptions + [
    'halls' => $arResult['HALLS'],
    'userName' => $arResult['USER_NAME'],
    'userPhone' => $arResult['USER_PHONE'],
    'bookingSettings' => $arResult['BOOKING_SETTINGS'],
    'endpoint' => $componentPath . '/ajax.php',
    'sessid' => bitrix_sessid(),
    'messages' => $messages,
    'locale' => LANGUAGE_ID,
    'serverUtcOffsetMinutes' => $arResult['OFFSET'],
    'restaurantId' => $arResult['RESTAURANT_ID'],
    'restaurantContext' => $arResult['CONTEXT'],
];
$config = htmlspecialcharsbx(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
