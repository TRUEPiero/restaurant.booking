<?php
use Restaurant\Booking\StaffAccess;


use Bitrix\Main\Loader;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Reservation;

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
IncludeModuleLangFile(__FILE__);
$access = Loader::includeModule('restaurant.booking') ? StaffAccess::current() : null;
$restaurants = $access ? $access->restaurants(StaffAccess::HOSTESS) : [];
if (!$restaurants) {
    $APPLICATION->AuthForm(GetMessage('RB_HOSTESS_DENIED'));
    return;
}

$messages = [];
foreach (['CAPACITY_WARNING', 'TITLE', 'OVERVIEW', 'DATE', 'TIME', 'HALL', 'MAP', 'VISITS', 'UNASSIGNED', 'GUESTS',
    'FREE', 'BUSY', 'BUSY_UNTIL', 'CLOSED', 'ZOOM_IN', 'ZOOM_OUT', 'RESET_VIEW', 'TABLE_VISITS', 'SEATS', 'NO_MAP', 'NO_VISITS', 'NO_TABLES', 'LOADING', 'ERROR',
    'CHOOSE', 'EDIT', 'SAVE', 'VISIT_START', 'VISIT_DATE', 'VISIT_TIME', 'VISIT_END', 'WITHOUT_HALL', 'INVALID_INTERVAL', 'INVALID_VISIT_TIME', 'CANCEL', 'CLOSE', 'SAVED', 'APPROVE_VISIT', 'CANCEL_VISIT', 'ARRIVE', 'NO_SHOW', 'COMPLETE',
    'NEW_BOOKING', 'WALK_IN', 'CREATE', 'NAME', 'PHONE', 'COMMENT', 'DURATION', 'MINUTES', 'AVAILABLE_TABLES', 'SELECT_TABLE', 'SELECT_AVAILABLE_TABLE', 'NO_CONTACT', 'CREATED',
    'SOURCE_PUBLIC', 'SOURCE_PHONE', 'SOURCE_WALK_IN', 'SOURCE_WAITLIST', 'MAP_VIEW', 'LIST_VIEW', 'TABLE_VIEWS', 'TIMELINE_VIEW',
    'TIMELINE_START', 'TIMELINE_MATCH', 'TIMELINE_BOOK', 'NO_HALL_TABLES', 'WALK_IN_NOW', 'SELECTED_TABLE_UNAVAILABLE',
    'WAITLIST', 'WAITLIST_ADD', 'WAITLIST_EMPTY', 'WAITLIST_CREATED', 'WAITLIST_CLOSED', 'WAITLIST_CLOSE', 'WAITLIST_CLOSE_CONFIRM',
    'WAITLIST_MATCHES', 'WAITLIST_BOOK', 'WAITLIST_DURATION', 'WAITLIST_HISTORY', 'WAITLIST_BOOKED_STATUS', 'WAITLIST_CLOSED_STATUS',
    'WAITLIST_PREFERRED', 'WAITLIST_NO_TABLE', 'WAITLIST_CHOOSE_TABLE', 'WAITLIST_CHANGE_TIME', 'WAITLIST_TIME_SAVED',
    'CLOSE_TABLE', 'CLOSURE_START', 'CLOSURE_END', 'CLOSURE_REASON', 'CLOSURE_WARNING', 'CLOSURE_CONFIRM', 'CLOSURE_SAVED', 'RELOAD',
    'DAY_UNIT', 'HOUR_UNIT', 'MINUTE_UNIT',
    'POS_OPEN', 'POS_STALE', 'NOW', 'STALE', 'DENIED', 'REMAINING', 'NEXT_IN', 'FULL', 'EXIT_FULL', 'MOVE_VISIT', 'MOVE_CONFLICT', 'FROM_PLACE', 'TO_PLACE',
    'MAP_LABEL_EXIT', 'MAP_LABEL_BAR', 'MAP_LABEL_HOST'] as $key) {
    $messages[$key] = GetMessage('RB_HOSTESS_' . $key);
}


$defaultId = (int)array_key_first($restaurants);
$restaurantId = (int)($_GET['restaurant_id'] ?? $defaultId);
if (!isset($restaurants[$restaurantId])) {
    $APPLICATION->AuthForm(GetMessage('ACCESS_DENIED'));
    return;
}
$now = \Restaurant\Booking\RestaurantService::now($restaurantId);

$pull = \Restaurant\Booking\HostessUpdates::watch((int)$USER->GetID(), $restaurantId);
if ($pull) {
    \Bitrix\Main\UI\Extension::load('pull.client');
}
$config = [
    'pull' => $pull,
    'restaurantId' => $restaurantId,
    'canBrowse' => $access->allows(StaffAccess::MANAGER, $restaurantId),
    'restaurants' => array_column($restaurants, 'LABEL', 'ID'),
    'capacityMode' => \Restaurant\Booking\BookingSettings::get($restaurantId ?: 1)['CAPACITY_MODE'],
    'api' => 'booking_workspace_api.php?lang=' . LANGUAGE_ID . '&restaurant_id=' . $restaurantId,
    'sessid' => bitrix_sessid(),
    'now' => $now->format('Y-m-d\TH:i'),
    'messages' => $messages,
    'statuses' => [
        Reservation::STATUS_NEW => GetMessage('RB_HOSTESS_STATUS_NEW'),
        Reservation::STATUS_APPROVED => GetMessage('RB_HOSTESS_STATUS_APPROVED'),
        Reservation::STATUS_ARRIVED => GetMessage('RB_HOSTESS_STATUS_ARRIVED'),
        Reservation::STATUS_CANCELED => GetMessage('RB_HOSTESS_STATUS_CANCELED'),
        Reservation::STATUS_SUCCESS => GetMessage('RB_HOSTESS_STATUS_SUCCESS'),
        Reservation::STATUS_FAILED => GetMessage('RB_HOSTESS_STATUS_FAILED'),
    ],
    'actions' => [
        Reservation::STATUS_APPROVED => 'APPROVE_VISIT',
        Reservation::STATUS_CANCELED => 'CANCEL_VISIT',
        Reservation::STATUS_ARRIVED => 'ARRIVE',
        Reservation::STATUS_FAILED => 'NO_SHOW',
        Reservation::STATUS_SUCCESS => 'COMPLETE',
    ],
];

$APPLICATION->SetTitle($messages['TITLE']);
foreach (['workspace', 'hostess'] as $style) {
    $cssPath = __DIR__ . '/../include/css/admin/' . $style . '.css';
    $APPLICATION->SetAdditionalCSS('/local/css/restaurant.booking/admin/' . $style . '.css?v=' . filemtime($cssPath));
}
$pickerCss = __DIR__ . '/../include/css/date-time-picker.css';
$APPLICATION->SetAdditionalCSS('/local/css/restaurant.booking/date-time-picker.css?v=' . filemtime($pickerCss));
$scripts = [
    'vue.min.js', 'konva.min.js', 'admin/map-themes.js', 'admin/map-background.js', 'map-labels.js', 'hall-map.js',
    'admin/workspace.js', 'admin/hostess-live.js', 'admin/hostess-forms.js', 'admin/hostess-visits.js', 'admin/hostess-tables.js',
    'admin/hostess-move.js',
];
foreach ($scripts as $script) {
    $scriptPath = __DIR__ . '/../include/js/' . $script;
    $APPLICATION->AddHeadScript('/local/js/restaurant.booking/' . $script . '?v=' . filemtime($scriptPath));
}
$pickerScript = __DIR__ . '/../include/js/date-time-picker.js';
$APPLICATION->AddHeadScript('/local/js/restaurant.booking/lang/' . (LANGUAGE_ID === 'en' ? 'en' : 'ru') . '/date-time-picker.js');
$APPLICATION->AddHeadScript('/local/js/restaurant.booking/date-time-picker.js?v=' . filemtime($pickerScript));
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';
IncludeModuleLangFile(__DIR__ . '/../include/restaurant-filter.php');
?>
<div id="booking-hostess" class="rb-workspace" :class="{'rb-expanded': expanded, 'rb-moving': moving}" v-cloak
    data-booking-config="<?= htmlspecialcharsbx(Json::encode($config)) ?>">
    <p v-if="denied" class="rb-alert rb-error" role="alert">{{ t('DENIED') }}</p>
    <template v-else>
    <header class="rb-heading">
        <h1>{{ t('TITLE') }}</h1>
        <?php if ($access->allows(StaffAccess::DIRECTOR, $restaurantId)): ?>
        <a class="rb-button" href="booking_reservation_board.php?view=statistics&amp;lang=<?= htmlspecialcharsbx(LANGUAGE_ID) ?>&amp;restaurant_id=<?= $restaurantId ?>">{{ t('OVERVIEW') }}</a>
        <?php endif; ?>
        <button type="button" class="rb-button rb-screen-toggle" :aria-pressed="String(expanded)" @click="toggleScreen"
            :title="t(expanded ? 'EXIT_FULL' : 'FULL')" :aria-label="t(expanded ? 'EXIT_FULL' : 'FULL')">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path :d="expanded ? 'M3 9h6V3 M15 3v6h6 M21 15h-6v6 M9 21v-6H3' : 'M9 3H3v6 M15 3h6v6 M21 15v6h-6 M9 21H3v-6'"/>
            </svg>
        </button>
    </header>
    <shift-filter :date="date" :time="time" :hall-id="hallId" :halls="halls" :map-view="mapView"
        :live="live" @now="showNow" @filter="changeFilter" @create="openCreate" @waitlist="openWaitlist">
        <?php if (count($restaurants) > 1): ?>
            <label class="rb-hostess-filter-hall"><?= GetMessage('RB_ADDRESS') ?>
                <select @change="changeRestaurant" :value="restaurantId">
                    <option v-for="(label, id) in restaurants" :key="id" :value="Number(id)">{{ label }}</option>
                </select>
            </label>
        <?php endif; ?>
    </shift-filter>
    <p v-if="stale" class="rb-alert rb-error" role="alert">{{ t('STALE') }}</p>
    <p v-if="error" class="rb-alert rb-error" role="alert">{{ error }} <button type="button" class="rb-button" @click="load">{{ t('RELOAD') }}</button></p>
    <p v-if="notice" class="rb-alert rb-hostess-success rb-hostess-notice" role="status">
        <span>{{ notice }}</span><button type="button" class="rb-hostess-notice-close" :aria-label="t('CLOSE')" @click="notice = ''">×</button>
    </p>
    <p v-if="createdReservation" class="rb-alert rb-hostess-success rb-hostess-notice" role="status">
        <span>{{ t('CREATED') }} <a :href="detailUrl(createdReservation.id)">#{{ createdReservation.id }}</a></span>
        <button type="button" class="rb-hostess-notice-close" :aria-label="t('CLOSE')" @click="createdReservation = null">×</button>
    </p>

    <output v-if="dragHint" class="rb-drag-hint" :style="{left: dragHint.x + 'px', top: dragHint.y + 'px'}">{{ dragHint.text }}</output>
    <div class="rb-hostess-layout">
        <div v-if="waitlistForm || closureForm || createForm" class="rb-hostess-backdrop" @click="closeDialog"></div>
        <waitlist-form v-if="waitlistForm" ref="dialog" :initial="waitlistForm" @close="closeDialog" @saved="onSaved"></waitlist-form>
        <closure-form v-else-if="closureForm" ref="dialog" :initial="closureForm" @close="closeDialog" @saved="onSaved"></closure-form>
        <manual-reservation v-else-if="createForm" ref="dialog" :initial="createForm" :source-halls="sourceHalls"
            :hall-id="hallId" @close="closeDialog" @created="onCreated"></manual-reservation>
        <section class="rb-panel rb-hostess-panel rb-hostess-map-panel" :aria-busy="loading">
            <div class="rb-hostess-map-heading">
                <h2>{{ t(mapView === 'timeline' ? 'TIMELINE_VIEW' : 'MAP') }}</h2>
                <div class="rb-hostess-view-tabs" role="group" :aria-label="t('TABLE_VIEWS')">
                    <button type="button" :aria-pressed="mapView === 'map'" @click="setMapView('map')">{{ t('MAP_VIEW') }}</button>
                    <button type="button" :aria-pressed="mapView === 'list'" @click="setMapView('list')">{{ t('LIST_VIEW') }}</button>
                    <button type="button" :aria-pressed="mapView === 'timeline'" @click="setMapView('timeline')">{{ t('TIMELINE_VIEW') }}</button>
                </div>
            </div>
                <p v-if="tables.some(table => table.pos === 'stale')" role="status">{{ t('POS_STALE') }}</p>
                <div v-if="mapView === 'map'">
                    <template v-for="table in tables">
                        <button v-if="table.pos && table.pos !== 'stale'" :key="table.id" type="button" class="rb-button"
                            @click="openTableFromList(table)">{{ table.name }} · {{ t('POS_OPEN') }} {{ table.pos }}</button>
                    </template>
                </div>
                <rb-hall-map ref="map" v-if="hasMap" v-show="mapView === 'map'" fixed
                    :hall="mapHall" :tables="mapTables" :messages="mapMessages"
                    :focus="selectedMapTable ? mapKey(selectedMapTable) : null"
                    @table-click="selectMapTable" @close="closeTable" @map-error="clearMap">
                    <template #loading>
                        <div v-if="loading && mapView === 'map'" class="rb-hostess-map-loading" role="status">
                            <span class="rb-hostess-spinner" aria-hidden="true"></span>{{ t('LOADING') }}
                        </div>
                    </template>
                    <template #default="{table: selectedMapTable}">
                        <p v-if="selectedMapTable.pos && selectedMapTable.pos !== 'stale'">{{ t('POS_OPEN') }} {{ selectedMapTable.pos }}</p>
                        <p>{{ t('SEATS') }}: {{ selectedMapTable.capacity }} · {{ t(selectedMapTable.state.toUpperCase()) }}</p>
                        <div class="rb-hostess-actions">
                            <button v-if="selectedMapTable.state === 'free'" type="button" class="rb-button" @click="openCreate('phone', selectedMapTable)">{{ t('NEW_BOOKING') }}</button>
                            <button v-if="selectedMapTable.state === 'free'" type="button" class="rb-button rb-primary" @click="openCreate('walk_in', selectedMapTable)">{{ t('WALK_IN') }}</button>
                            <button type="button" class="rb-button" @click="openClosure(selectedMapTable)">{{ t('CLOSE_TABLE') }}</button>
                        </div>
                        <div v-if="matchingWaitlist.length" class="rb-hostess-waitlist-matches">
                            <strong>{{ t('WAITLIST_MATCHES') }}</strong>
                            <article v-for="(request, index) in matchingWaitlist" :key="request.id" class="rb-hostess-waitlist-match">
                                <div>#{{ index + 1 }} · {{ request.start }} · {{ t('GUESTS') }}: {{ request.guests }}</div>
                                <div>{{ request.name || t('NO_CONTACT') }}<span v-if="request.phone"> · {{ request.phone }}</span></div>
                                <div class="rb-hostess-actions">
                                    <button type="button" class="rb-button rb-primary" :disabled="saving || loading" @click="bookWaitlist(request, selectedMapTable)">{{ t('WAITLIST_BOOK') }}</button>
                                    <button type="button" class="rb-button" :disabled="saving || loading" @click="closeWaitlist(request)">{{ t('WAITLIST_CLOSE') }}</button>
                                </div>
                            </article>
                        </div>
                        <strong>{{ t('TABLE_VISITS') }}</strong>
                        <p v-if="!tableVisits.length">{{ t('NO_VISITS') }}</p>
                        <ul v-else class="rb-table-visits">
                            <li v-for="visit in tableVisits" :key="visit.id">
                                <div>
                                    <a :href="detailUrl(visit.id)">#{{ visit.id }} · {{ guestName(visit) }}</a>
                                    <div>{{ visit.start }} – {{ visit.end }}</div>
                                    <div>{{ statuses[visit.status] }}</div>
                                </div>
                                <span v-if="visit.canAssign" class="rb-drag-handle" :title="t('MOVE_VISIT')"
                                    @pointerdown.stop="startMove($event, visit.id, selectedMapTable.id)">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true">
                                        <path d="M12 2v20 M2 12h20 M8 6l4-4 4 4 M8 18l4 4 4-4 M6 8l-4 4 4 4 M18 8l4 4-4 4"/>
                                    </svg>
                                </span>
                            </li>
                        </ul>
                    </template>
                </rb-hall-map>
            <div v-if="mapView === 'map' && !hasMap && loading" class="rb-hostess-map-skeleton" role="status">
                <span class="rb-hostess-spinner" aria-hidden="true"></span>{{ t('LOADING') }}
            </div>
            <p v-if="mapView === 'map' && !hasMap && !loading" class="rb-empty">{{ t('NO_MAP') }}</p>
            <table-list v-if="mapView === 'list' && tables.length" :tables="tables" :loading="loading"
                :selected="createForm ? createForm.tableIds : []" @select="openTableFromList"></table-list>
            <p v-if="mapView === 'list' && !tables.length && !loading" class="rb-empty">{{ t('NO_HALL_TABLES') }}</p>
            <table-schedule v-show="mapView === 'timeline'" :active="mapView === 'timeline'" :timeline="timeline"
                :tables="tables" :hall-id="hallId" :date="date" :time="time" :statuses="statuses"
                :loading="loading" @drag-visit="startMove" @create="openCreate"></table-schedule>
        </section>

        <visit-groups :items="items" :statuses="statuses" :actions="actions" :loading="loading" :saving="saving"
            :source-halls="sourceHalls" :hall-id="hallId" :selected-id="selectedId"
            @edit="selectedId = $event" @status="changeStatus" @move="save('move', $event)">
            <waitlist-queue :waitlist="waitlist" :waitlist-history="waitlistHistory" :tables="tables"
                :suggestions="suggestions" :loading="loading" :saving="saving" @add="openWaitlist"
                @close="closeWaitlist" @book="bookWaitlist" @reschedule="rescheduleWaitlist"></waitlist-queue>
        </visit-groups>
    </div>
    </template>
</div>
<script src="/local/js/restaurant.booking/admin/hostess.js?v=<?= filemtime(__DIR__ . '/../include/js/admin/hostess.js') ?>"></script>
<?php require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
