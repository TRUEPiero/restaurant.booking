<?php

use Bitrix\Main\Loader;
use Bitrix\Main\Web\Json;

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
IncludeModuleLangFile(__FILE__);
if (!$USER->IsAdmin() || !Loader::includeModule('restaurant.booking')) {
    $APPLICATION->AuthForm(GetMessage('RB_ACCESS_DENIED'));
}
$APPLICATION->SetTitle(GetMessage('RB_DASHBOARD_TITLE'));
$messages = [];
foreach (['DASHBOARD_TITLE', 'BOOKINGS', 'GUESTS', 'NEW', 'UNASSIGNED', 'CANCELED',
    'DYNAMICS', 'OCCUPANCY', 'FREE', 'WITHOUT_PLACE', 'WITHOUT_HALL', 'ALL_BOOKINGS',
    'DAYS', 'AT', 'EMPTY', 'ERROR', 'LOADING', 'PERIOD', 'HALL', 'BUSY', 'CLOSED', 'TOTAL'] as $key) {
    $messages[$key] = GetMessage('RB_' . $key);
}
$config = ['api' => 'booking_workspace_api.php?lang=' . LANGUAGE_ID,
    'messages' => $messages, 'listUrl' => 'booking_reservation_board.php?lang=' . LANGUAGE_ID];
$APPLICATION->SetAdditionalCSS('/local/css/restaurant.booking/admin/workspace.css');
$APPLICATION->SetAdditionalCSS('/local/css/restaurant.booking/date-time-picker.css?v=' . filemtime(__DIR__ . '/../include/css/date-time-picker.css'));
$APPLICATION->AddHeadScript('/local/js/restaurant.booking/vue.min.js');
$APPLICATION->AddHeadScript('/local/js/restaurant.booking/lang/' . (LANGUAGE_ID === 'en' ? 'en' : 'ru') . '/date-time-picker.js');
$APPLICATION->AddHeadScript('/local/js/restaurant.booking/date-time-picker.js?v=' . filemtime(__DIR__ . '/../include/js/date-time-picker.js'));
$APPLICATION->AddHeadScript('/local/js/restaurant.booking/admin/dashboard.js?v=' . filemtime(__DIR__ . '/../include/js/admin/dashboard.js'));
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';
?>
<script>window.bookingDashboardConfig = <?= Json::encode($config) ?>;</script>
<div id="booking-dashboard" class="rb-workspace" v-cloak>
    <header class="rb-heading"><h1><?= htmlspecialcharsbx(GetMessage('RB_TABS_LABEL')) ?></h1></header>
    <nav class="rb-booking-tabs" aria-label="<?= htmlspecialcharsbx(GetMessage('RB_TABS_LABEL')) ?>">
        <a href="booking_reservation_board.php?lang=<?= htmlspecialcharsbx(LANGUAGE_ID) ?>"><?= htmlspecialcharsbx(GetMessage('RB_TAB_LIST')) ?></a>
        <a href="booking_reservation_board.php?view=statistics&amp;lang=<?= htmlspecialcharsbx(LANGUAGE_ID) ?>" aria-current="page"><?= htmlspecialcharsbx(GetMessage('RB_TAB_STATISTICS')) ?></a>
    </nav>
    <div class="rb-toolbar"><label>{{ t('PERIOD') }}<select v-model.number="days" @change="loadDashboard"><option :value="7">7 {{ t('DAYS') }}</option><option :value="30">30 {{ t('DAYS') }}</option></select></label><span v-if="data">{{ data.from }} — {{ data.to }}</span></div>
    <p v-if="error" class="rb-alert rb-error" role="alert">{{ error }}</p><p v-if="loading">{{ t('LOADING') }}</p>
    <section v-if="data" class="rb-metrics"><a v-for="card in cards" :key="card.key" class="rb-panel rb-metric" :href="card.url"><span>{{ card.label }}</span><strong>{{ data.metrics[card.key] }}</strong><small class="rb-direction rb-direction-diagonal rb-metric-direction" aria-hidden="true"></small></a></section>
    <div class="rb-layout"><section class="rb-panel rb-chart-panel"><div class="rb-section-heading"><h2>{{ t('DYNAMICS') }}</h2></div><div v-if="data && data.metrics.total" class="rb-chart" role="group" :aria-label="t('DYNAMICS')"><a v-for="day in data.series" :key="day.date" class="rb-chart-column" :href="link({from: day.date, to: day.date})" :title="day.date + ': ' + day.count"><span>{{ day.count || '' }}</span><i :style="{height: Math.max(3, day.count / maxCount * 100) + '%'}"></i><small>{{ day.date.slice(5) }}</small></a></div><div v-else class="rb-empty">{{ t('EMPTY') }}</div></section><aside class="rb-panel rb-occupancy"><div class="rb-section-heading"><h2>{{ t('OCCUPANCY') }}</h2></div><div class="rb-picker-field"><span class="rb-picker-label">{{ t('AT') }}</span><rb-date-time-picker v-model="occupancyAt" @change="loadOccupancy"></rb-date-time-picker></div><a v-for="hall in occupancy.halls" :key="hall.id" class="rb-hall rb-hall-link" :href="hallUrl(hall.id)"><div><strong>{{ hall.name }}</strong><span>{{ hall.busy }} / {{ hall.total }}</span></div><div class="rb-progress"><i :style="{width: hall.total ? (hall.busy / hall.total * 100) + '%' : '0%'}"></i></div><small>{{ t('FREE') }}: {{ hall.free }} · {{ t('CLOSED') }}: {{ hall.closed }} · {{ t('WITHOUT_PLACE') }}: {{ hall.unassigned }}</small></a><p v-if="occupancy.withoutHall">{{ t('WITHOUT_HALL') }}: {{ occupancy.withoutHall }}</p></aside></div>
</div>
<?php require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
