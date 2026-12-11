<?php

use Bitrix\Main\Loader;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Reservation;

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
IncludeModuleLangFile(__FILE__);
if (!$USER->IsAdmin() || $APPLICATION->GetGroupRight('restaurant.booking') <= 'D'
    || !Loader::includeModule('restaurant.booking')) {
    $APPLICATION->AuthForm(GetMessage('RB_HOSTESS_DENIED'));
    return;
}

$messages = [];
foreach (['TITLE', 'OVERVIEW', 'DATE', 'TIME', 'HALL', 'MAP', 'VISITS', 'UNASSIGNED', 'GUESTS',
    'FREE', 'BUSY', 'BUSY_UNTIL', 'CLOSED', 'ZOOM_IN', 'ZOOM_OUT', 'RESET_VIEW', 'TABLE_VISITS', 'SEATS', 'NO_MAP', 'NO_VISITS', 'NO_TABLES', 'LOADING', 'ERROR',
    'CHOOSE', 'EDIT', 'SAVE', 'VISIT_START', 'VISIT_DATE', 'VISIT_TIME', 'VISIT_END', 'WITHOUT_HALL', 'INVALID_INTERVAL', 'INVALID_VISIT_TIME', 'CANCEL', 'CLOSE', 'SAVED', 'ARRIVE', 'NO_SHOW', 'COMPLETE',
    'NEW_BOOKING', 'WALK_IN', 'CREATE', 'NAME', 'PHONE', 'COMMENT', 'DURATION', 'MINUTES', 'AVAILABLE_TABLES', 'SELECT_TABLE', 'SELECT_AVAILABLE_TABLE', 'NO_CONTACT', 'CREATED',
    'SOURCE_PUBLIC', 'SOURCE_PHONE', 'SOURCE_WALK_IN', 'SOURCE_WAITLIST', 'MAP_VIEW', 'LIST_VIEW', 'TABLE_VIEWS', 'TIMELINE_VIEW',
    'TIMELINE_START', 'TIMELINE_MATCH', 'TIMELINE_BOOK', 'NO_HALL_TABLES', 'WALK_IN_NOW', 'SELECTED_TABLE_UNAVAILABLE',
    'WAITLIST', 'WAITLIST_ADD', 'WAITLIST_EMPTY', 'WAITLIST_CREATED', 'WAITLIST_CLOSED', 'WAITLIST_CLOSE', 'WAITLIST_CLOSE_CONFIRM',
    'WAITLIST_MATCHES', 'WAITLIST_BOOK', 'WAITLIST_DURATION', 'WAITLIST_HISTORY', 'WAITLIST_BOOKED_STATUS', 'WAITLIST_CLOSED_STATUS',
    'WAITLIST_PREFERRED', 'WAITLIST_NO_TABLE', 'WAITLIST_CHOOSE_TABLE', 'WAITLIST_CHANGE_TIME', 'WAITLIST_TIME_SAVED',
    'CLOSE_TABLE', 'CLOSURE_START', 'CLOSURE_END', 'CLOSURE_REASON', 'CLOSURE_WARNING', 'CLOSURE_CONFIRM', 'CLOSURE_SAVED', 'RELOAD',
    'MAP_LABEL_EXIT', 'MAP_LABEL_BAR', 'MAP_LABEL_HOST'] as $key) {
    $messages[$key] = GetMessage('RB_HOSTESS_' . $key);
}

$siteTimeZone = Option::get('main', 'default_time_zone', '');
$now = new \DateTimeImmutable('now', $siteTimeZone !== ''
    ? new \DateTimeZone($siteTimeZone) : null);

$config = [
    'api' => 'booking_workspace_api.php?lang=' . LANGUAGE_ID,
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
foreach (['vue.min.js', 'konva.min.js', 'admin/map-themes.js', 'admin/map-background.js', 'map-labels.js'] as $script) {
    $scriptPath = __DIR__ . '/../include/js/' . $script;
    $APPLICATION->AddHeadScript('/local/js/restaurant.booking/' . $script . '?v=' . filemtime($scriptPath));
}
$pickerScript = __DIR__ . '/../include/js/date-time-picker.js';
$APPLICATION->AddHeadScript('/local/js/restaurant.booking/lang/' . (LANGUAGE_ID === 'en' ? 'en' : 'ru') . '/date-time-picker.js');
$APPLICATION->AddHeadScript('/local/js/restaurant.booking/date-time-picker.js?v=' . filemtime($pickerScript));
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';
?>
<script type="application/json" id="booking-hostess-config"><?= Json::encode($config, JSON_HEX_TAG) ?></script>
<div id="booking-hostess" class="rb-workspace" v-cloak>
    <header class="rb-heading">
        <h1>{{ t('TITLE') }}</h1>
        <a class="rb-button" href="booking_reservation_board.php?view=statistics&amp;lang=<?= htmlspecialcharsbx(LANGUAGE_ID) ?>">{{ t('OVERVIEW') }}</a>
    </header>
    <div class="rb-toolbar">
        <div class="rb-picker-field rb-hostess-filter-date"><span class="rb-picker-label">{{ t('DATE') }}</span><rb-date-picker v-model="date" @change="load"></rb-date-picker></div>
        <div class="rb-picker-field rb-hostess-filter-time"><span class="rb-picker-label">{{ t(mapView === 'timeline' ? 'TIMELINE_START' : 'TIME') }}</span><rb-time-picker v-model="time" @change="changeFilterTime"></rb-time-picker></div>
        <label class="rb-hostess-filter-hall">{{ t('HALL') }}
            <select v-model.number="hallId" @change="load">
                <option v-if="!halls.length" :value="0">—</option>
                <option v-for="hall in halls" :key="hall.id" :value="hall.id">{{ hall.name }}</option>
            </select>
        </label>
        <button type="button" class="rb-button rb-primary" @click="openCreate('phone')">{{ t('NEW_BOOKING') }}</button>
        <button type="button" class="rb-button" @click="openWaitlist">{{ t('WAITLIST_ADD') }}</button>
    </div>
    <p v-if="error" class="rb-alert rb-error" role="alert">{{ error }} <button type="button" class="rb-button" @click="load">{{ t('RELOAD') }}</button></p>
    <p v-if="notice" class="rb-alert rb-hostess-success rb-hostess-notice" role="status">
        <span>{{ notice }}</span><button type="button" class="rb-hostess-notice-close" :aria-label="t('CLOSE')" @click="notice = ''">×</button>
    </p>
    <p v-if="createdReservation" class="rb-alert rb-hostess-success rb-hostess-notice" role="status">
        <span>{{ t('CREATED') }} <a :href="detailUrl(createdReservation.id)">#{{ createdReservation.id }}</a></span>
        <button type="button" class="rb-hostess-notice-close" :aria-label="t('CLOSE')" @click="createdReservation = null">×</button>
    </p>

    <div class="rb-hostess-layout">
        <div v-if="waitlistForm" class="rb-hostess-backdrop" @click="closeWaitlistForm"></div>
        <section v-if="waitlistForm" class="rb-panel rb-hostess-create" role="dialog" aria-modal="true" aria-labelledby="rb-hostess-waitlist-title">
            <div class="rb-hostess-visit-heading">
                <h2 id="rb-hostess-waitlist-title">{{ t('WAITLIST_ADD') }}</h2>
                <button type="button" class="rb-button" @click="closeWaitlistForm">{{ t('CANCEL') }}</button>
            </div>
            <p v-if="waitlistError" class="rb-alert rb-error" role="alert">{{ waitlistError }}</p>
            <form @submit.prevent="submitWaitlist">
                <fieldset :disabled="saving">
                    <div class="rb-hostess-create-fields">
                        <div class="rb-picker-field"><span class="rb-picker-label">{{ t('VISIT_START') }}</span><rb-date-time-picker v-model="waitlistForm.start" required></rb-date-time-picker></div>
                        <label>{{ t('GUESTS') }}<input type="number" v-model.number="waitlistForm.guests" min="1" max="1000" required></label>
                        <label>{{ t('NAME') }}<input type="text" v-model.trim="waitlistForm.name" maxlength="255"></label>
                        <label>{{ t('PHONE') }}<input type="tel" v-model.trim="waitlistForm.phone" maxlength="50"></label>
                    </div>
                    <p class="rb-hostess-form-note">{{ t('WAITLIST_DURATION') }}</p>
                    <label>{{ t('COMMENT') }}<textarea v-model.trim="waitlistForm.comment" maxlength="8000" rows="3"></textarea></label>
                    <div class="rb-hostess-actions">
                        <button type="submit" class="rb-button rb-primary" :disabled="saving">{{ t('CREATE') }}</button>
                        <button type="button" class="rb-button" @click="closeWaitlistForm">{{ t('CANCEL') }}</button>
                    </div>
                </fieldset>
            </form>
        </section>

        <div v-if="closureForm" class="rb-hostess-backdrop" @click="closeClosure"></div>
        <section v-if="closureForm" class="rb-panel rb-hostess-create rb-hostess-closure" role="dialog" aria-modal="true" aria-labelledby="rb-hostess-closure-title">
            <div class="rb-hostess-visit-heading">
                <h2 id="rb-hostess-closure-title">{{ t('CLOSE_TABLE') }} · {{ closureForm.tableName }}</h2>
                <button type="button" class="rb-button" @click="closeClosure">{{ t('CANCEL') }}</button>
            </div>
            <p v-if="closureError" class="rb-alert rb-error" role="alert">{{ closureError }}</p>
            <form @submit.prevent="submitClosure">
                <fieldset :disabled="saving">
                    <div class="rb-hostess-create-fields">
                        <div class="rb-picker-field"><span class="rb-picker-label">{{ t('CLOSURE_START') }}</span><rb-date-time-picker v-model="closureForm.start" required @input="closureWarningIds = []"></rb-date-time-picker></div>
                        <div class="rb-picker-field"><span class="rb-picker-label">{{ t('CLOSURE_END') }}</span><rb-date-time-picker v-model="closureForm.end" required @input="closureWarningIds = []"></rb-date-time-picker></div>
                    </div>
                    <label>{{ t('CLOSURE_REASON') }}<input type="text" v-model.trim="closureForm.reason" maxlength="1000"></label>
                    <div v-if="closureWarningIds.length" class="rb-alert rb-hostess-closure-warning" role="alert">
                        <p>{{ t('CLOSURE_WARNING').replace('#COUNT#', closureWarningIds.length) }}</p>
                        <a v-for="id in closureWarningIds" :key="id" :href="detailUrl(id)">#{{ id }}</a>
                    </div>
                    <div class="rb-hostess-actions">
                        <button type="submit" class="rb-button rb-primary" :disabled="saving">{{ t(closureWarningIds.length ? 'CLOSURE_CONFIRM' : 'CLOSE_TABLE') }}</button>
                        <button type="button" class="rb-button" @click="closeClosure">{{ t('CANCEL') }}</button>
                    </div>
                </fieldset>
            </form>
        </section>
        <div v-if="createForm" class="rb-hostess-backdrop" @click="closeCreate"></div>
        <section v-if="createForm" class="rb-panel rb-hostess-create" aria-labelledby="rb-hostess-create-title" role="dialog" aria-modal="true">
        <div class="rb-hostess-visit-heading">
            <h2 id="rb-hostess-create-title">{{ t(createForm.source === 'walk_in' ? 'WALK_IN' : 'NEW_BOOKING') }}</h2>
            <button type="button" class="rb-button" @click="closeCreate">{{ t('CANCEL') }}</button>
        </div>
        <p v-if="createError" class="rb-alert rb-error" role="alert">{{ createError }}</p>
        <p v-if="createForm.source === 'walk_in'" class="rb-hostess-form-note">{{ t('WALK_IN_NOW') }}</p>
        <form @submit.prevent="submitCreate">
            <fieldset :disabled="saving">
                <div class="rb-hostess-create-fields">
                    <div v-if="createForm.source === 'phone'" class="rb-picker-field"><span class="rb-picker-label">{{ t('VISIT_DATE') }}</span>
                        <rb-date-picker v-model="createDate" @change="changeCreateStart"></rb-date-picker>
                    </div>
                    <div v-if="createForm.source === 'phone'" class="rb-picker-field"><span class="rb-picker-label">{{ t('VISIT_TIME') }}</span>
                        <rb-time-picker v-model="createTime" required @change="changeCreateStart"></rb-time-picker>
                    </div>
                    <label>{{ t('GUESTS') }}<input type="number" v-model.number="createForm.guests" min="1" max="1000" required></label>
                    <label>{{ t('DURATION') }}
                        <select v-model.number="createForm.duration" @change="loadCreateTables">
                            <option v-for="minutes in [30, 60, 90, 120, 150, 180, 210, 240, 270, 300]" :key="minutes" :value="minutes">{{ minutes }} {{ t('MINUTES') }}</option>
                        </select>
                    </label>
                    <label>{{ t('NAME') }}<input type="text" v-model.trim="createForm.name" maxlength="255"></label>
                    <label>{{ t('PHONE') }}<input type="tel" v-model.trim="createForm.phone" maxlength="50"></label>
                    <label class="rb-hostess-create-hall">{{ t('HALL') }}
                        <select v-model.number="createForm.hallId" @change="loadCreateTables">
                            <option v-if="createForm.source === 'phone'" :value="0">{{ t('WITHOUT_HALL') }}</option>
                            <option v-for="hall in sourceHalls" :key="hall.id" :value="hall.id">{{ hall.name }}</option>
                        </select>
                    </label>
                </div>
                <div v-if="createForm.hallId" class="rb-hostess-create-tables">
                    <strong>{{ t('AVAILABLE_TABLES') }}</strong>
                    <p v-if="createLoading">{{ t('LOADING') }}</p>
                    <p v-else-if="requestedTableUnavailable" class="rb-hostess-form-note">{{ t('SELECTED_TABLE_UNAVAILABLE') }}</p>
                    <p v-else-if="createReady && !createChoices.length">{{ t('NO_TABLES') }}</p>
                    <label v-for="table in createChoices" :key="table.id" class="rb-table-option rb-hostess-table-option" :class="{'rb-hostess-table-option-selected': createForm.tableIds.includes(table.id)}">
                        <input type="checkbox" v-model="createForm.tableIds" :value="table.id" @change="changeCreateTables">
                        <span>{{ table.name }} · {{ t('SEATS') }}: {{ table.capacity }}</span>
                    </label>
                </div>
                <label>{{ t('COMMENT') }}<textarea v-model.trim="createForm.comment" maxlength="8000" rows="3"></textarea></label>
                <div class="rb-hostess-actions">
                    <button class="rb-button rb-primary" type="submit" :disabled="saving || createLoading || !createReady || !isCreateTimeValid || ((createForm.source === 'walk_in' || createRequiresTable) && !createForm.tableIds.length)">{{ t('CREATE') }}</button>
                    <button class="rb-button" type="button" @click="closeCreate">{{ t('CANCEL') }}</button>
                </div>
            </fieldset>
        </form>
        </section>

        <section class="rb-panel rb-hostess-panel rb-hostess-map-panel" :aria-busy="loading">
            <div class="rb-hostess-map-heading">
                <h2>{{ t(mapView === 'timeline' ? 'TIMELINE_VIEW' : 'MAP') }}</h2>
                <div class="rb-hostess-view-tabs" role="group" :aria-label="t('TABLE_VIEWS')">
                    <button type="button" :aria-pressed="mapView === 'map'" @click="setMapView('map')">{{ t('MAP_VIEW') }}</button>
                    <button type="button" :aria-pressed="mapView === 'list'" @click="setMapView('list')">{{ t('LIST_VIEW') }}</button>
                    <button type="button" :aria-pressed="mapView === 'timeline'" @click="setMapView('timeline')">{{ t('TIMELINE_VIEW') }}</button>
                </div>
            </div>
            <div v-show="hasMap && mapView === 'map'" class="rb-hostess-map-frame">
                <div ref="map" class="rb-hostess-map" @wheel.prevent="zoomWheel" @pointerdown="startPan"
                    @pointermove="pan" @pointerup="stopPan" @pointercancel="stopPan" @lostpointercapture="stopPan"></div>
                <span v-for="badge in busyLabels" :key="badge.id" class="rb-hostess-busy-label"
                    :class="{'rb-hostess-busy-label-muted': selectedMapTable && selectedMapTable.id !== badge.id}"
                    :style="{left: badge.left, top: badge.top}">{{ badge.text }}</span>
                <div v-if="loading && mapView === 'map'" class="rb-hostess-map-loading" role="status">
                    <span class="rb-hostess-spinner" aria-hidden="true"></span>{{ t('LOADING') }}
                </div>
                <div class="rb-hostess-map-controls">
                    <button type="button" class="rb-button" :title="t('ZOOM_IN')" :aria-label="t('ZOOM_IN')" @click="zoomMap(1.25)">+</button>
                    <button type="button" class="rb-button" :title="t('ZOOM_OUT')" :aria-label="t('ZOOM_OUT')" @click="zoomMap(0.8)">−</button>
                    <button type="button" class="rb-button" :title="t('RESET_VIEW')" :aria-label="t('RESET_VIEW')" @click="fitMap">⌖</button>
                </div>
                <div v-if="selectedMapTable" ref="tableDetail" class="rb-hostess-table-detail" :style="tablePopupStyle" aria-live="polite">
                    <div class="rb-hostess-visit-heading">
                        <strong>{{ selectedMapTable.name }}</strong>
                        <button type="button" class="rb-hostess-table-close" :aria-label="t('CLOSE')" :title="t('CLOSE')" @click="closeTable">×</button>
                    </div>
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
                    <ul v-else>
                        <li v-for="visit in tableVisits" :key="visit.id">
                            <a :href="detailUrl(visit.id)">#{{ visit.id }} · {{ guestName(visit) }}</a>
                            · {{ visit.start }} – {{ visit.end }} · {{ statuses[visit.status] }}
                        </li>
                    </ul>
                </div>
            </div>
            <div v-if="mapView === 'map' && !hasMap && loading" class="rb-hostess-map-skeleton" role="status">
                <span class="rb-hostess-spinner" aria-hidden="true"></span>{{ t('LOADING') }}
            </div>
            <p v-if="mapView === 'map' && !hasMap && !loading" class="rb-empty">{{ t('NO_MAP') }}</p>
            <ul v-if="mapView === 'list' && tables.length" class="rb-hostess-tables">
                <li v-for="table in tables" :key="table.id" :data-state="table.state"
                    :data-selected="createForm && createForm.tableIds.includes(table.id) ? 'Y' : null">
                    <button type="button" class="rb-hostess-table-button" :disabled="loading" @click="openTableFromList(table)">
                        <strong>{{ table.name }}</strong>
                        <span v-if="table.hallName">{{ table.hallName }}</span>
                        <span>{{ t('SEATS') }}: {{ table.capacity }}</span>
                        <span class="rb-hostess-table-state">{{ t(table.state.toUpperCase()) }}</span>
                    </button>
                </li>
            </ul>
            <p v-if="mapView === 'list' && !tables.length && !loading" class="rb-empty">{{ t('NO_HALL_TABLES') }}</p>
            <div v-if="mapView === 'timeline'" class="rb-hostess-timeline">
                <div class="rb-hostess-timeline-search">
                    <label>{{ t('GUESTS') }}<input type="number" v-model.number="timelineSearch.guests" min="1" max="1000" @input="loadTimelineAvailability"></label>
                    <label>{{ t('DURATION') }}
                        <select v-model.number="timelineSearch.duration" @change="loadTimelineAvailability">
                            <option v-for="minutes in [30, 60, 90, 120, 150, 180, 210, 240, 270, 300]" :key="minutes" :value="minutes">{{ minutes }} {{ t('MINUTES') }}</option>
                        </select>
                    </label>
                    <span v-if="timelineChecking" class="rb-hostess-timeline-hint">{{ t('LOADING') }}</span>
                    <span v-else-if="timelineError" class="rb-hostess-timeline-hint">{{ timelineError }}</span>
                    <span v-else class="rb-hostess-timeline-hint">{{ t('TIMELINE_MATCH') }}: {{ timelineRows.filter(row => timelineFits(row.table)).length }}</span>
                </div>
                <div class="rb-hostess-timeline-legend">
                    <span class="rb-hostess-timeline-key rb-hostess-timeline-key-free">{{ t('FREE') }}</span>
                    <span class="rb-hostess-timeline-key rb-hostess-timeline-key-busy">{{ t('BUSY') }}</span>
                    <span class="rb-hostess-timeline-key rb-hostess-timeline-key-closed">{{ t('CLOSED') }}</span>
                </div>
                <div v-if="timelineRows.length" ref="timelineScroll" class="rb-hostess-timeline-scroll">
                    <div class="rb-hostess-timeline-grid">
                        <div class="rb-hostess-timeline-label rb-hostess-timeline-corner">{{ t('SEATS') }}</div>
                        <div class="rb-hostess-timeline-axis">
                            <span v-for="(hour, index) in timelineHours" :key="hour"
                                :class="{'rb-hostess-timeline-last-hour': index === 24}"
                                :style="{left: (index / 24 * 100) + '%'}">{{ hour }}</span>
                        </div>
                        <template v-for="row in timelineRows">
                            <div :key="'label-' + row.table.id" class="rb-hostess-timeline-label">
                                <strong>{{ row.table.name }}</strong><small v-if="row.table.hallName">{{ row.table.hallName }}</small><small>{{ row.table.capacity }} {{ t('SEATS') }}</small>
                            </div>
                            <div :key="'track-' + row.table.id" class="rb-hostess-timeline-track">
                                <span v-for="(segment, index) in timelineOpenSegments" :key="'open-' + index"
                                    class="rb-hostess-timeline-open" :style="timelineSlotStyle(segment)"></span>
                                <span v-for="(closure, index) in row.closures" :key="'closure-' + index"
                                    class="rb-hostess-timeline-closure" :style="timelineBlockStyle(closure.start, closure.end)"
                                    :title="t('CLOSED') + ': ' + closure.start.replace('T', ' ') + ' – ' + closure.end.replace('T', ' ')"></span>
                                <a v-for="visit in row.visits" :key="'visit-' + visit.id" :href="detailUrl(visit.id)"
                                    class="rb-hostess-timeline-visit" :class="'rb-hostess-timeline-' + visit.state"
                                    :style="timelineBlockStyle(visit.start, visit.end)" :title="timelineVisitTitle(visit)">
                                    #{{ visit.id }} · {{ visit.start.slice(11, 16) }}–{{ visit.end.slice(11, 16) }}
                                </a>
                                <button v-if="timelineFits(row.table)" type="button" class="rb-hostess-timeline-choice"
                                    :style="timelineBlockStyle(timelineSearchStart(), timelineSearchEnd())"
                                    :aria-label="t('TIMELINE_BOOK') + ': ' + row.table.name"
                                    :title="t('TIMELINE_BOOK') + ': ' + row.table.name" @click="openTimelineBooking(row.table)">{{ t('TIMELINE_BOOK') }}</button>
                            </div>
                        </template>
                    </div>
                </div>
                <p v-else-if="!loading" class="rb-empty">{{ t('NO_HALL_TABLES') }}</p>
            </div>
        </section>

        <section class="rb-panel rb-hostess-panel rb-hostess-visits-panel" :aria-busy="loading">
            <template v-for="group in groups">
                <div :key="group.key + '-heading'" class="rb-hostess-group-heading">
                    <button type="button" class="rb-hostess-group-toggle" :aria-expanded="!collapsedGroups[group.key]"
                        @click="$set(collapsedGroups, group.key, !collapsedGroups[group.key])">
                        <span class="rb-hostess-chevron" aria-hidden="true"></span>
                        <span>{{ t(group.key) }}</span>
                        <span class="rb-hostess-count">{{ group.items.length }}</span>
                    </button>
                </div>
                <p v-if="!collapsedGroups[group.key] && !group.items.length && !loading" :key="group.key + '-empty'" class="rb-empty">{{ t('NO_VISITS') }}</p>
                <article v-for="item in group.items" v-show="!collapsedGroups[group.key]" :key="item.id" class="rb-hostess-visit">
                    <div class="rb-hostess-visit-heading">
                        <a :href="detailUrl(item.id)"><strong>#{{ item.id }} · {{ guestName(item) }}</strong></a>
                        <span class="rb-status" :class="'rb-status-' + item.status">{{ statuses[item.status] }}</span>
                    </div>
                    <div>{{ item.start }} – {{ item.end }} · {{ t('GUESTS') }}: {{ item.guests }}</div>
                    <div class="rb-hostess-source">{{ sourceName(item) }}</div>
                    <div v-if="item.tables.length">{{ item.hallName }} · {{ tableNames(item) }}</div>
                    <div class="rb-hostess-actions">
                        <button v-if="item.canAssign" type="button" class="rb-button"
                            :disabled="loading || saving" @click="choose(item)">{{ t('EDIT') }}</button>
                        <button v-for="status in visitActions(item)" :key="status" type="button" class="rb-button"
                            :disabled="loading || saving" @click="changeStatus(item, status)">{{ t(actions[status]) }}</button>
                    </div>
                    <form v-if="selectedId === item.id" class="rb-hostess-assignment" @submit.prevent="assign(item)">
                        <fieldset :disabled="saving || loading">
                            <legend>{{ t('EDIT') }}</legend>
                            <div class="rb-picker-field"><span class="rb-picker-label">{{ t('VISIT_START') }}</span>
                                <rb-date-time-picker v-model="visitStart" required @change="loadPlaces"></rb-date-time-picker>
                            </div>
                            <div class="rb-picker-field"><span class="rb-picker-label">{{ t('VISIT_END') }}</span>
                                <rb-date-time-picker v-model="visitEnd" required @change="loadPlaces"></rb-date-time-picker>
                            </div>
                            <p v-if="visitStart && visitEnd && visitStart >= visitEnd">{{ t('INVALID_INTERVAL') }}</p>
                            <label>{{ t('HALL') }}
                                <select v-model.number="assignmentHallId" @change="loadPlaces(item)">
                                    <option v-for="hall in sourceHalls" :key="hall.id" :value="hall.id">{{ hall.name }}</option>
                                </select>
                            </label>
                            <p v-if="loadingPlaces" role="status">{{ t('LOADING') }}</p>
                            <label v-for="table in choices" :key="table.id">
                                <input type="checkbox" v-model="selectedTables" :value="table.id">
                                {{ table.name }} · {{ t('GUESTS') }}: {{ table.capacity }}
                            </label>
                            <p v-if="placesReady && assignmentHallId && !choices.length">{{ t('NO_TABLES') }}</p>
                            <button type="submit" class="rb-button rb-primary"
                                :disabled="!placesReady || loadingPlaces || (item.tables.length > 0 && !selectedTables.length)">
                                {{ t('SAVE') }}
                            </button>
                            <button type="button" class="rb-button" @click="clearSelection">{{ t('CANCEL') }}</button>
                        </fieldset>
                    </form>
                </article>
            </template>
            <div class="rb-hostess-visit-heading rb-hostess-waitlist-heading">
                <button type="button" class="rb-hostess-group-toggle" :aria-expanded="!collapsedGroups.WAITLIST"
                    @click="$set(collapsedGroups, 'WAITLIST', !collapsedGroups.WAITLIST)">
                    <span class="rb-hostess-chevron" aria-hidden="true"></span>
                    <span>{{ t('WAITLIST') }}</span>
                    <span class="rb-hostess-count">{{ waitlist.length }}</span>
                </button>
                <button type="button" class="rb-button" @click="openWaitlist">{{ t('WAITLIST_ADD') }}</button>
            </div>
            <p v-if="!collapsedGroups.WAITLIST && !waitlist.length && !loading" class="rb-empty">{{ t('WAITLIST_EMPTY') }}</p>
            <article v-for="(request, index) in waitlist" v-show="!collapsedGroups.WAITLIST" :key="'waitlist-' + request.id" class="rb-hostess-visit">
                <div class="rb-hostess-visit-heading">
                    <strong>#{{ index + 1 }} · {{ request.start }}</strong>
                    <span>{{ t('GUESTS') }}: {{ request.guests }}</span>
                </div>
                <div>{{ request.name || t('NO_CONTACT') }}<span v-if="request.phone"> · {{ request.phone }}</span></div>
                <div v-if="request.tableName" class="rb-hostess-source">{{ t('WAITLIST_PREFERRED') }}: {{ request.tableName }}</div>
                <div v-if="request.comment" class="rb-hostess-source">{{ request.comment }}</div>
                <div class="rb-hostess-waitlist-assignment">
                    <div class="rb-picker-field"><span class="rb-picker-label">{{ t('VISIT_START') }}</span>
                        <rb-date-time-picker :value="waitlistTimes[request.id]" @input="$set(waitlistTimes, request.id, $event)"></rb-date-time-picker>
                    </div>
                    <button type="button" class="rb-button" :disabled="saving || loading || !waitlistTimes[request.id] || waitlistTimes[request.id] === request.start.replace(' ', 'T')"
                        @click="rescheduleWaitlist(request)">{{ t('WAITLIST_CHANGE_TIME') }}</button>
                </div>
                <div v-if="matchingTables(request).length" class="rb-hostess-waitlist-assignment">
                    <label>{{ t('WAITLIST_CHOOSE_TABLE') }}
                        <select :value="selectedWaitlistTable(request).id" @change="$set(waitlistChoice, request.id, Number($event.target.value))">
                            <option v-for="table in matchingTables(request)" :key="table.id" :value="table.id">
                                {{ table.name }} · {{ t('SEATS') }}: {{ table.capacity }}{{ table.id === request.tableId ? ' · ' + t('WAITLIST_PREFERRED') : '' }}
                            </option>
                        </select>
                    </label>
                </div>
                <p v-else class="rb-hostess-source">{{ t('WAITLIST_NO_TABLE') }}</p>
                <div class="rb-hostess-actions">
                    <button v-if="matchingTables(request).length" type="button" class="rb-button rb-primary" :disabled="saving || loading"
                        @click="bookWaitlist(request, selectedWaitlistTable(request))">{{ t('WAITLIST_BOOK') }}</button>
                    <button type="button" class="rb-button" :disabled="saving || loading" @click="closeWaitlist(request)">{{ t('WAITLIST_CLOSE') }}</button>
                </div>
            </article>
            <details v-if="!collapsedGroups.WAITLIST && waitlistHistory.length" class="rb-hostess-waitlist-history">
                <summary>{{ t('WAITLIST_HISTORY') }} ({{ waitlistHistory.length }})</summary>
                <article v-for="request in waitlistHistory" :key="'history-' + request.id" class="rb-hostess-visit">
                    <strong>{{ request.start }} · {{ t('GUESTS') }}: {{ request.guests }}</strong>
                    <div>{{ request.name || t('NO_CONTACT') }} · {{ t(request.status === 'booked' ? 'WAITLIST_BOOKED_STATUS' : 'WAITLIST_CLOSED_STATUS') }}</div>
                    <a v-if="request.reservationId" :href="detailUrl(request.reservationId)">#{{ request.reservationId }}</a>
                </article>
            </details>

        </section>
    </div>
</div>
<script src="/local/js/restaurant.booking/admin/hostess.js?v=<?= filemtime(__DIR__ . '/../include/js/admin/hostess.js') ?>"></script>
<?php require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
