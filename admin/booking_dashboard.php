<?php
use Restaurant\Booking\StaffAccess;


use Bitrix\Main\Loader;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\BookingAnalytics;

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
IncludeModuleLangFile(__FILE__);
$access = Loader::includeModule('restaurant.booking') ? StaffAccess::current() : null;
$restaurants = $access ? $access->restaurants(StaffAccess::DIRECTOR) : [];
if (!$restaurants) {
    $APPLICATION->AuthForm(GetMessage('RB_ACCESS_DENIED'));
    return;
}
$APPLICATION->SetTitle(GetMessage('RB_DASHBOARD_TITLE'));
$messages = [];
foreach (['DASHBOARD_TITLE', 'BOOKINGS', 'GUESTS', 'NEW', 'UNASSIGNED', 'CANCELED',
    'DYNAMICS', 'OCCUPANCY', 'FREE', 'WITHOUT_PLACE', 'WITHOUT_HALL', 'ALL_BOOKINGS',
    'DAYS', 'AT', 'EMPTY', 'ERROR', 'LOADING', 'PERIOD', 'HALL', 'BUSY', 'CLOSED', 'TOTAL'] as $key) {
    $messages[$key] = GetMessage('RB_' . $key);
}

$allowAll = true;
$defaultId = $allowAll && count($restaurants) > 1 ? 0 : (int)array_key_first($restaurants);
$restaurantId = (int)($_GET['restaurant_id'] ?? $defaultId);
if (!isset($restaurants[$restaurantId]) && !($allowAll && !$restaurantId)) {
    $APPLICATION->AuthForm(GetMessage('ACCESS_DENIED'));
    return;
}
$today = $restaurantId ? \Restaurant\Booking\RestaurantService::now($restaurantId) : BookingAnalytics::clock();
$config = ['api' => 'booking_workspace_api.php?lang=' . LANGUAGE_ID . '&restaurant_id=' . $restaurantId,
    'now' => $today->format('Y-m-d\TH:i'),
    'reports' => BookingAnalytics::messages(), 'sessid' => bitrix_sessid(),
    'from' => $today->modify('-6 days')->format('Y-m-d'), 'to' => $today->format('Y-m-d'),
    'messages' => $messages, 'listUrl' => 'booking_reservation_board.php?lang=' . LANGUAGE_ID . '&restaurant_id=' . $restaurantId];
$APPLICATION->SetAdditionalCSS('/local/css/restaurant.booking/admin/workspace.css');
$APPLICATION->SetAdditionalCSS('/local/css/restaurant.booking/admin/analytics.css');
$APPLICATION->SetAdditionalCSS('/local/css/restaurant.booking/date-time-picker.css?v=' . filemtime(__DIR__ . '/../include/css/date-time-picker.css'));
$APPLICATION->AddHeadScript('/local/js/restaurant.booking/vue.min.js');
$pickerLocale = 'lang/' . (LANGUAGE_ID === 'en' ? 'en' : 'ru') . '/date-time-picker.js';
$APPLICATION->AddHeadScript('/local/js/restaurant.booking/' . $pickerLocale . '?v=' . filemtime(__DIR__ . '/../include/js/' . $pickerLocale));
$APPLICATION->AddHeadScript('/local/js/restaurant.booking/date-time-picker.js?v=' . filemtime(__DIR__ . '/../include/js/date-time-picker.js'));
$APPLICATION->AddHeadScript('/local/js/restaurant.booking/admin/workspace.js?v=' . filemtime(__DIR__ . '/../include/js/admin/workspace.js'));
foreach (['konva.min.js', 'admin/map-themes.js', 'admin/map-background.js', 'map-labels.js', 'hall-map.js', 'admin/analytics.js'] as $script) {
    $APPLICATION->AddHeadScript('/local/js/restaurant.booking/' . $script . '?v=' . filemtime(__DIR__ . '/../include/js/' . $script));
}
$APPLICATION->AddHeadScript('/local/js/restaurant.booking/admin/dashboard.js?v=' . filemtime(__DIR__ . '/../include/js/admin/dashboard.js'));
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';
require __DIR__ . '/../include/restaurant-filter.php';
?>
<div id="booking-dashboard" class="rb-workspace" v-cloak
    data-booking-config="<?= htmlspecialcharsbx(Json::encode($config)) ?>">
    <header class="rb-heading"><h1><?= htmlspecialcharsbx(GetMessage('RB_TABS_LABEL')) ?></h1></header>
    <nav class="rb-booking-tabs" aria-label="<?= htmlspecialcharsbx(GetMessage('RB_TABS_LABEL')) ?>">
        <a href="booking_reservation_board.php?lang=<?= htmlspecialcharsbx(LANGUAGE_ID) ?>&amp;restaurant_id=<?= $restaurantId ?>"><?= htmlspecialcharsbx(GetMessage('RB_TAB_LIST')) ?></a>
        <a href="booking_reservation_board.php?view=statistics&amp;lang=<?= htmlspecialcharsbx(LANGUAGE_ID) ?>&amp;restaurant_id=<?= $restaurantId ?>" aria-current="page"><?= htmlspecialcharsbx(GetMessage('RB_TAB_STATISTICS')) ?></a>
    </nav>
    <div class="rb-report-tabs">
        <button type="button" class="rb-button" :aria-pressed="String(!reports)" @click="reports = false">{{ t('OVERVIEW') }}</button>
        <button type="button" class="rb-button" :aria-pressed="String(reports)" @click="reports = true">{{ t('REPORTS') }}</button>
    </div>
    <booking-reports v-if="reports"></booking-reports>
    <template v-else>
    <period-picker :days="days" :data="data" @change="loadDashboard"></period-picker>
    <p v-if="error" class="rb-alert rb-error" role="alert">{{ error }}</p><p v-if="loading">{{ t('LOADING') }}</p>
    <metric-cards :data="data" :link="link"></metric-cards>
    <div class="rb-layout">
        <daily-chart :data="data" :link="link"></daily-chart>
        <hall-occupancy :t="t" :at="occupancyAt" :occupancy="occupancy" :hall-url="hallUrl" @change="loadOccupancy"></hall-occupancy>
    </div>
    </template>
</div>
<?php require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
