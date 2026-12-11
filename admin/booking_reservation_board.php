<?php

use Bitrix\Main\Loader;
use Bitrix\Main\Web\Json;

if (($_GET['view'] ?? '') === 'statistics') {
    require __DIR__ . '/booking_dashboard.php';
    return;
}

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
IncludeModuleLangFile(__FILE__);
if (!$USER->IsAdmin() || !Loader::includeModule('restaurant.booking')) {
    $APPLICATION->AuthForm(GetMessage('RB_ACCESS_DENIED'));
}
$APPLICATION->SetTitle(GetMessage('RB_BOARD_TITLE'));
$messages = [];
foreach (['SEARCH', 'FROM', 'TO', 'HALL', 'STATUS', 'UNASSIGNED', 'ALL', 'WITHOUT_HALL',
    'RESET', 'FOUND', 'VISIT', 'GUEST', 'PHONE', 'TABLES', 'NO_TABLE', 'NO_RESULTS',
    'DETAIL', 'COMMENT', 'USER', 'CREATED', 'CLOSE', 'ASSIGN', 'ASSIGN_HALL', 'NO_AVAILABLE',
    'SAVE', 'OCCUPANCY', 'BUSY', 'CLOSED', 'FREE', 'TOTAL', 'WITHOUT_PLACE', 'LOADING', 'ERROR',
    'PREVIOUS', 'NEXT', 'SORT', 'START_SORT', 'CREATED_SORT', 'APPLY', 'AT', 'DASHBOARD',
    'SUCCESS', 'NO_COMMENT', 'GUEST_USER', 'CHOOSE_TABLE', 'ACTIVE_STATUSES', 'GUEST_STATUSES',
    'CRM', 'CRM_NOT_REQUIRED', 'CRM_PENDING', 'CRM_SENDING', 'CRM_SENT', 'CRM_ERROR', 'CRM_RETRY',
    'SOURCE', 'SOURCE_PUBLIC', 'SOURCE_PHONE', 'SOURCE_WALK_IN', 'SOURCE_WAITLIST', 'NO_CONTACT', 'NO_PHONE'] as $key) {
    $messages[$key] = GetMessage('RB_' . $key);
}
$config = [
    'api' => 'booking_workspace_api.php?lang=' . LANGUAGE_ID,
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
$APPLICATION->AddHeadScript('/local/js/restaurant.booking/admin/reservation-board.js?v=' . filemtime(__DIR__ . '/../include/js/admin/reservation-board.js'));
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';
?>
<script>window.bookingBoardConfig = <?= Json::encode($config) ?>;</script>
<div id="booking-board" class="rb-workspace" v-cloak>
    <header class="rb-heading"><h1><?= htmlspecialcharsbx(GetMessage('RB_TABS_LABEL')) ?></h1></header>
    <nav class="rb-booking-tabs" aria-label="<?= htmlspecialcharsbx(GetMessage('RB_TABS_LABEL')) ?>">
        <a href="booking_reservation_board.php?lang=<?= htmlspecialcharsbx(LANGUAGE_ID) ?>" aria-current="page"><?= htmlspecialcharsbx(GetMessage('RB_TAB_LIST')) ?></a>
        <a href="booking_reservation_board.php?view=statistics&amp;lang=<?= htmlspecialcharsbx(LANGUAGE_ID) ?>"><?= htmlspecialcharsbx(GetMessage('RB_TAB_STATISTICS')) ?></a>
    </nav>
    <section class="rb-panel rb-filters">
        <label>{{ t('SEARCH') }}<input v-model.trim="filters.search" type="search" @keyup.enter="applyFilters"></label>
        <div class="rb-picker-field"><span class="rb-picker-label">{{ t('FROM') }}</span><rb-date-picker v-model="filters.from"></rb-date-picker></div>
        <div class="rb-picker-field"><span class="rb-picker-label">{{ t('TO') }}</span><rb-date-picker v-model="filters.to"></rb-date-picker></div>
        <label>{{ t('HALL') }}<select v-model="filters.hall"><option value="">{{ t('ALL') }}</option><option value="none">{{ t('WITHOUT_HALL') }}</option><option v-for="hall in halls" :key="hall.id" :value="String(hall.id)">{{ hall.name }}</option></select></label>
        <label>{{ t('STATUS') }}<select v-model="filters.status" @change="filters.statusGroup = ''"><option value="">{{ t('ALL') }}</option><option v-for="(name, id) in statuses" :key="id" :value="String(id)">{{ name }}</option></select><small v-if="filters.statusGroup">{{ filters.statusGroup === 'guests' ? t('GUEST_STATUSES') : t('ACTIVE_STATUSES') }}</small></label>
        <label class="rb-check"><input v-model="filters.unassigned" type="checkbox" true-value="Y" false-value=""><span>{{ t('UNASSIGNED') }}</span></label>
        <div class="rb-filter-actions"><button class="rb-button rb-primary" type="button" @click="applyFilters">{{ t('APPLY') }}</button><button class="rb-button" type="button" @click="resetFilters">{{ t('RESET') }}</button></div>
    </section>
    <p v-if="error" class="rb-alert rb-error" role="alert">{{ error }}</p><p v-if="notice" class="rb-alert rb-success" role="status">{{ notice }}</p>
    <div class="rb-layout"><main class="rb-panel rb-list">
        <div class="rb-section-heading rb-list-heading"><h2>{{ t('FOUND') }}: {{ total }}</h2><div class="rb-list-tools"><span v-if="loading">{{ t('LOADING') }}</span><label>{{ t('SORT') }}<select v-model="filters.sort" @change="applyFilters"><option value="START_AT">{{ t('START_SORT') }}</option><option value="CREATED_AT">{{ t('CREATED_SORT') }}</option></select></label></div></div>
        <div v-if="!loading && !items.length" class="rb-empty">{{ t('NO_RESULTS') }} <button class="rb-link-button" @click="resetFilters">{{ t('RESET') }}</button></div>
        <div v-else class="rb-table-wrap"><table class="rb-table"><thead><tr><th>ID</th><th>{{ t('VISIT') }}</th><th>{{ t('GUEST') }}</th><th>{{ t('HALL') }} / {{ t('TABLES') }}</th><th>{{ t('STATUS') }}</th><th>{{ t('CRM') }}</th></tr></thead><tbody><tr v-for="item in items" :key="item.id" tabindex="0" @click="openDetail(item.id)" @keyup.enter="openDetail(item.id)"><td><strong>#{{ item.id }}</strong><small>{{ item.created }}</small></td><td>{{ item.start }}<small>{{ item.end }}</small></td><td>{{ item.name || t('NO_CONTACT') }}<small>{{ item.phone || t('NO_PHONE') }} · {{ item.guests }}</small><small>{{ sourceName(item) }}</small></td><td>{{ item.hallName || t('WITHOUT_HALL') }}<small :class="{'rb-warning': !item.tables.length}">{{ tableNames(item) }}</small></td><td><span class="rb-status" :class="'rb-status-' + item.status">{{ statuses[item.status] }}</span></td><td>{{ crmLabel(item.crm.status) }}</td></tr></tbody></table></div>
        <div class="rb-pagination"><button class="rb-button" :disabled="page <= 1 || loading" @click="goPage(page - 1)">{{ t('PREVIOUS') }}</button><span>{{ page }} / {{ pageCount }}</span><button class="rb-button" :disabled="page >= pageCount || loading" @click="goPage(page + 1)">{{ t('NEXT') }}</button></div>
    </main><aside class="rb-panel rb-occupancy"><div class="rb-section-heading"><h2>{{ t('OCCUPANCY') }}</h2></div><div class="rb-picker-field"><span class="rb-picker-label">{{ t('AT') }}</span><rb-date-time-picker v-model="occupancyAt" @change="loadOccupancy"></rb-date-time-picker></div><div v-for="hall in occupancy.halls" :key="hall.id" class="rb-hall"><div><strong>{{ hall.name }}</strong><span>{{ hall.busy }} / {{ hall.total }}</span></div><div class="rb-progress"><i :style="{width: hall.total ? (hall.busy / hall.total * 100) + '%' : '0%'}"></i></div><small>{{ t('FREE') }}: {{ hall.free }} · {{ t('CLOSED') }}: {{ hall.closed }} · {{ t('WITHOUT_PLACE') }}: {{ hall.unassigned }}</small></div><p v-if="occupancy.withoutHall">{{ t('WITHOUT_HALL') }}: {{ occupancy.withoutHall }}</p></aside></div>
    <div v-if="detail" class="rb-overlay" @click.self="closeDetail"><section class="rb-drawer" role="dialog" aria-modal="true"><div class="rb-section-heading"><h2>#{{ detail.id }} · {{ detail.name || t('NO_CONTACT') }}</h2><button class="rb-icon-button" :aria-label="t('CLOSE')" @click="closeDetail">×</button></div><dl class="rb-details"><dt>{{ t('SOURCE') }}</dt><dd>{{ sourceName(detail) }}</dd><dt>{{ t('PHONE') }}</dt><dd>{{ detail.phone || t('NO_PHONE') }}</dd><dt>{{ t('GUEST') }}</dt><dd>{{ detail.guests }}</dd><dt>{{ t('VISIT') }}</dt><dd>{{ detail.start }} – {{ detail.end }}</dd><dt>{{ t('HALL') }}</dt><dd>{{ detail.hallName || t('WITHOUT_HALL') }}</dd><dt>{{ t('TABLES') }}</dt><dd>{{ tableNames(detail) }}</dd><dt>{{ t('USER') }}</dt><dd>{{ detail.userName || t('GUEST_USER') }}</dd><dt>{{ t('CREATED') }}</dt><dd>{{ detail.created }}</dd><dt>{{ t('COMMENT') }}</dt><dd class="rb-comment">{{ detail.comment || t('NO_COMMENT') }}</dd><dt>{{ t('CRM') }}</dt><dd>{{ crmLabel(detail.crm.status) }}<span v-if="detail.crm.error"> · {{ detail.crm.error }}</span><div v-for="(url, type) in detail.crm.links" :key="type"><a :href="url" target="_blank" rel="noopener noreferrer">{{ type }} <span class="rb-direction rb-direction-diagonal" aria-hidden="true"></span></a></div><button v-if="detail.crm.status === 'error'" class="rb-button" :disabled="saving" @click="retryCrm">{{ t('CRM_RETRY') }}</button></dd></dl><div class="rb-actions"><button v-for="status in detail.transitions" :key="status" class="rb-button" :disabled="saving" @click="changeStatus(status)">{{ statuses[status] }}</button></div><div v-if="!detail.tables.length && detail.transitions.length" class="rb-assignment"><h3>{{ t('ASSIGN') }}</h3><label>{{ t('ASSIGN_HALL') }}<select v-model="assignHall" @change="loadAvailable"><option value="">{{ t('HALL') }}</option><option v-for="hall in halls" :key="hall.id" :value="String(hall.id)">{{ hall.name }}</option></select></label><p v-if="assignHall && !available.length">{{ t('NO_AVAILABLE') }}</p><label v-for="table in available" :key="table.id" class="rb-table-option"><input v-model="selectedTables" type="checkbox" :value="table.id"><span>{{ table.name }} · {{ table.capacity }}</span></label><button class="rb-button rb-primary" :disabled="saving || !selectedTables.length" @click="assignTables">{{ t('SAVE') }}</button></div></section></div>
</div>
<?php require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
