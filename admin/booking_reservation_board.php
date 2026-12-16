<?php
use Restaurant\Booking\StaffAccess;


use Bitrix\Main\Loader;
use Bitrix\Main\Web\Json;

if (($_GET['view'] ?? '') === 'statistics') {
    require __DIR__ . '/booking_dashboard.php';
    return;
}

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
IncludeModuleLangFile(__FILE__);
$access = Loader::includeModule('restaurant.booking') ? StaffAccess::current() : null;
$restaurants = $access ? $access->restaurants(StaffAccess::MANAGER) : [];
if (!$restaurants) {
    $APPLICATION->AuthForm(GetMessage('RB_ACCESS_DENIED'));
    return;
}
$APPLICATION->SetTitle(GetMessage('RB_BOARD_TITLE'));
$messages = [];
foreach (['CAPACITY_WARNING', 'SEARCH', 'FROM', 'TO', 'HALL', 'STATUS', 'UNASSIGNED', 'ALL', 'WITHOUT_HALL',
    'RESET', 'FOUND', 'VISIT', 'GUEST', 'PHONE', 'TABLES', 'NO_TABLE', 'NO_RESULTS',
    'DETAIL', 'COMMENT', 'USER', 'CREATED', 'CLOSE', 'ASSIGN', 'ASSIGN_HALL', 'NO_AVAILABLE',
    'SAVE', 'OCCUPANCY', 'BUSY', 'CLOSED', 'FREE', 'TOTAL', 'WITHOUT_PLACE', 'LOADING', 'ERROR',
    'PREVIOUS', 'NEXT', 'SORT', 'START_SORT', 'CREATED_SORT', 'APPLY', 'AT', 'DASHBOARD',
    'SUCCESS', 'NO_COMMENT', 'GUEST_USER', 'CHOOSE_TABLE', 'ACTIVE_STATUSES', 'GUEST_STATUSES',
    'LOG', 'LOG_CREATE', 'LOG_UPDATE', 'LOG_QUEUE', 'LOG_RECOVER', 'LOG_SUCCESS', 'LOG_ERROR', 'LOG_ATTEMPT', 'LOG_VERSION', 'LOG_BITRIX24',
    'AMO_PAYMENT_REQUIRED', 'AMO_FORBIDDEN', 'LOG_AMOCRM', 'AMO_MULTIPLE', 'AMO_VERIFY', 'AMO_CONTACTS', 'AMO_LEADS', 'AMO_NOTES', 'CRM_HEADER',
    'CRM', 'CRM_NOT_REQUIRED', 'CRM_PENDING', 'CRM_SENDING', 'CRM_SENT', 'CRM_ERROR', 'CRM_RETRY',
    'SOURCE', 'SOURCE_PUBLIC', 'SOURCE_PHONE', 'SOURCE_WALK_IN', 'SOURCE_WAITLIST', 'NO_CONTACT', 'NO_PHONE'] as $key) {
    $messages[$key] = GetMessage('RB_' . $key);
}

$allowAll = true;
$defaultId = $allowAll && count($restaurants) > 1 ? 0 : (int)array_key_first($restaurants);
$restaurantId = (int)($_GET['restaurant_id'] ?? $defaultId);
if (!isset($restaurants[$restaurantId]) && !($allowAll && !$restaurantId)) {
    $APPLICATION->AuthForm(GetMessage('ACCESS_DENIED'));
    return;
}
$config = [
    'restaurantId' => $restaurantId,
    'board' => true,
    'canCrm' => $USER->IsAdmin(),
    'now' => ($restaurantId ? \Restaurant\Booking\RestaurantService::now($restaurantId)
        : \Restaurant\Booking\BookingAnalytics::clock())->format('Y-m-d\TH:i'),
    'api' => 'booking_workspace_api.php?lang=' . LANGUAGE_ID . '&restaurant_id=' . $restaurantId,
    'sessid' => bitrix_sessid(),
    'messages' => $messages,
    'statuses' => [
        1 => GetMessage('RB_STATUS_NEW'),
        2 => GetMessage('RB_STATUS_CANCELED'),
        3 => GetMessage('RB_STATUS_APPROVED'),
        4 => GetMessage('RB_STATUS_SUCCESS'),
        5 => GetMessage('RB_STATUS_FAILED'),
        \Restaurant\Booking\Repo\ReservationRepositoryTable::STATUS_ARRIVED => GetMessage('RB_STATUS_ARRIVED'),
    ],
    'lang' => LANGUAGE_ID,
];
$APPLICATION->SetAdditionalCSS('/local/css/restaurant.booking/admin/workspace.css');
$APPLICATION->SetAdditionalCSS('/local/css/restaurant.booking/date-time-picker.css?v=' . filemtime(__DIR__ . '/../include/css/date-time-picker.css'));
$APPLICATION->AddHeadScript('/local/js/restaurant.booking/vue.min.js');
$APPLICATION->AddHeadScript('/local/js/restaurant.booking/lang/' . (LANGUAGE_ID === 'en' ? 'en' : 'ru') . '/date-time-picker.js');
$APPLICATION->AddHeadScript('/local/js/restaurant.booking/date-time-picker.js?v=' . filemtime(__DIR__ . '/../include/js/date-time-picker.js'));
$APPLICATION->AddHeadScript('/local/js/restaurant.booking/admin/workspace.js?v=' . filemtime(__DIR__ . '/../include/js/admin/workspace.js'));
$APPLICATION->AddHeadScript('/local/js/restaurant.booking/admin/reservation-board.js?v=' . filemtime(__DIR__ . '/../include/js/admin/reservation-board.js'));
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';
require __DIR__ . '/../include/restaurant-filter.php';
?>
<div id="booking-board" class="rb-workspace" v-cloak
    data-booking-config="<?= htmlspecialcharsbx(Json::encode($config)) ?>">
    <header class="rb-heading"><h1><?= htmlspecialcharsbx(GetMessage('RB_TABS_LABEL')) ?></h1></header>
    <nav class="rb-booking-tabs" aria-label="<?= htmlspecialcharsbx(GetMessage('RB_TABS_LABEL')) ?>">
        <a href="booking_reservation_board.php?lang=<?= htmlspecialcharsbx(LANGUAGE_ID) ?>&amp;restaurant_id=<?= $restaurantId ?>" aria-current="page"><?= htmlspecialcharsbx(GetMessage('RB_TAB_LIST')) ?></a>
        <?php if ($access->has(StaffAccess::DIRECTOR)): ?>
        <a href="booking_reservation_board.php?view=statistics&amp;lang=<?= htmlspecialcharsbx(LANGUAGE_ID) ?>&amp;restaurant_id=<?= $access->allows(StaffAccess::DIRECTOR, $restaurantId) ? $restaurantId : 0 ?>"><?= htmlspecialcharsbx(GetMessage('RB_TAB_STATISTICS')) ?></a>
        <?php endif; ?>
    </nav>
    <board-filters :value="filters" :halls="halls" :statuses="statuses" @apply="applyFilters" @reset="resetFilters"></board-filters>
    <p v-if="error" class="rb-alert rb-error" role="alert">{{ error }}</p><p v-if="notice" class="rb-alert rb-success" role="status">{{ notice }}</p>
    <div class="rb-layout">
        <reservation-table :items="items" :total="total" :page="page" :loading="loading" :statuses="statuses"
            :sort="filters.sort" @sort="sortBy" @page="goPage" @open="openDetail" @reset="resetFilters"></reservation-table>
        <hall-occupancy :t="t" :at="occupancyAt" :occupancy="occupancy" @change="loadOccupancy"></hall-occupancy>
    </div>
    <reservation-drawer v-if="detailId" :key="detailId" :id="detailId" :halls="halls" :statuses="statuses"
        @error="error = $event" @close="detailId = null" @saved="refresh"></reservation-drawer>
</div>
<?php require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
