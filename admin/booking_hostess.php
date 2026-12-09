<?php

use Bitrix\Main\Loader;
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
    'CHOOSE', 'EDIT', 'SAVE', 'VISIT_START', 'VISIT_DATE', 'VISIT_TIME', 'VISIT_END', 'WITHOUT_HALL', 'INVALID_INTERVAL', 'INVALID_VISIT_TIME', 'CANCEL', 'SAVED', 'ARRIVE', 'NO_SHOW', 'COMPLETE',
    'NEW_BOOKING', 'WALK_IN', 'CREATE', 'NAME', 'PHONE', 'COMMENT', 'DURATION', 'MINUTES', 'AVAILABLE_TABLES', 'SELECT_TABLE', 'SELECT_AVAILABLE_TABLE', 'NO_CONTACT', 'CREATED',
    'SOURCE_PUBLIC', 'SOURCE_PHONE', 'SOURCE_WALK_IN', 'MAP_VIEW', 'LIST_VIEW', 'NO_HALL_TABLES', 'WALK_IN_NOW', 'SELECTED_TABLE_UNAVAILABLE'] as $key) {
    $messages[$key] = GetMessage('RB_HOSTESS_' . $key);
}

$config = [
    'api' => 'booking_workspace_api.php?lang=' . LANGUAGE_ID,
    'sessid' => bitrix_sessid(),
    'now' => (new \DateTimeImmutable())->format('Y-m-d\TH:i'),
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
foreach (['vue.min.js', 'konva.min.js', 'admin/map-themes.js', 'admin/map-background.js'] as $script) {
    $scriptPath = __DIR__ . '/../include/js/' . $script;
    $APPLICATION->AddHeadScript('/local/js/restaurant.booking/' . $script . '?v=' . filemtime($scriptPath));
}
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';
?>
<script type="application/json" id="booking-hostess-config"><?= Json::encode($config, JSON_HEX_TAG) ?></script>
<div id="booking-hostess" class="rb-workspace" v-cloak>
    <header class="rb-heading">
        <h1>{{ t('TITLE') }}</h1>
        <a class="rb-button" href="booking_reservation_board.php?view=statistics&amp;lang=<?= htmlspecialcharsbx(LANGUAGE_ID) ?>">{{ t('OVERVIEW') }}</a>
    </header>
    <div class="rb-toolbar">
        <label class="rb-hostess-filter-date">{{ t('DATE') }}<input type="date" v-model="date" @change="load"></label>
        <label class="rb-hostess-filter-time">{{ t('TIME') }}<input type="time" v-model="time" @change="load"></label>
        <label class="rb-hostess-filter-hall">{{ t('HALL') }}
            <select v-model.number="hallId" @change="load">
                <option v-if="!halls.length" :value="0">—</option>
                <option v-for="hall in halls" :key="hall.id" :value="hall.id">{{ hall.name }}</option>
            </select>
        </label>
        <button type="button" class="rb-button rb-primary" @click="openCreate('phone')">{{ t('NEW_BOOKING') }}</button>
    </div>
    <p v-if="error" class="rb-alert rb-error" role="alert">{{ error }}</p>
    <p v-if="notice" class="rb-alert rb-hostess-success" role="status">{{ notice }}</p>
    <p v-if="createdReservation" class="rb-alert rb-hostess-success" role="status">
        {{ t('CREATED') }} <a :href="detailUrl(createdReservation.id)">#{{ createdReservation.id }}</a>
    </p>

    <div class="rb-hostess-layout">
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
                    <label v-if="createForm.source === 'phone'">{{ t('VISIT_DATE') }}
                        <input type="date" v-model="createDate" required @change="changeCreateStart">
                    </label>
                    <label v-if="createForm.source === 'phone'">{{ t('VISIT_TIME') }}
                        <input type="text" list="rb-hostess-time-options" v-model.trim="createTime" pattern="(?:[01][0-9]|2[0-3]):[0-5][0-9]"
                            placeholder="ЧЧ:ММ" maxlength="5" autocomplete="off" required @change="changeCreateStart">
                    </label>
                    <datalist id="rb-hostess-time-options">
                        <option v-for="timeOption in timeOptions" :key="timeOption" :value="timeOption"></option>
                    </datalist>
                    <label>{{ t('GUESTS') }}<input type="number" v-model.number="createForm.guests" min="1" max="1000" required></label>
                    <label>{{ t('DURATION') }}
                        <select v-model.number="createForm.duration" :disabled="!createForm.tableIds.length && createForm.source === 'phone'" @change="loadCreateTables">
                            <option v-for="minutes in [30, 60, 90, 120, 150, 180, 210, 240, 270, 300]" :key="minutes" :value="minutes">{{ minutes }} {{ t('MINUTES') }}</option>
                        </select>
                    </label>
                    <label>{{ t('NAME') }}<input type="text" v-model.trim="createForm.name" maxlength="255"></label>
                    <label>{{ t('PHONE') }}<input type="tel" v-model.trim="createForm.phone" maxlength="50"></label>
                    <label class="rb-hostess-create-hall">{{ t('HALL') }}
                        <select v-model.number="createForm.hallId" @change="loadCreateTables">
                            <option v-if="createForm.source === 'phone'" :value="0">{{ t('WITHOUT_HALL') }}</option>
                            <option v-for="hall in halls" :key="hall.id" :value="hall.id">{{ hall.name }}</option>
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
                <h2>{{ t('MAP') }}</h2>
                <div class="rb-hostess-view-tabs" role="group" :aria-label="t('MAP')">
                    <button type="button" :aria-pressed="mapView === 'map'" @click="setMapView('map')">{{ t('MAP_VIEW') }}</button>
                    <button type="button" :aria-pressed="mapView === 'list'" @click="setMapView('list')">{{ t('LIST_VIEW') }}</button>
                </div>
            </div>
            <div v-show="hasMap && mapView === 'map'" class="rb-hostess-map-frame">
                <div ref="map" class="rb-hostess-map" @wheel.prevent="zoomWheel" @pointerdown="startPan"
                    @pointermove="pan" @pointerup="stopPan" @pointercancel="stopPan" @lostpointercapture="stopPan"></div>
                <span v-for="badge in busyLabels" :key="badge.id" class="rb-hostess-busy-label"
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
                        <button type="button" class="rb-button" @click="closeTable">{{ t('CANCEL') }}</button>
                    </div>
                    <p>{{ t('SEATS') }}: {{ selectedMapTable.capacity }} · {{ t(selectedMapTable.state.toUpperCase()) }}</p>
                    <div class="rb-hostess-actions">
                        <button v-if="selectedMapTable.state === 'free'" type="button" class="rb-button" @click="openCreate('phone', selectedMapTable)">{{ t('NEW_BOOKING') }}</button>
                        <button v-if="selectedMapTable.state === 'free'" type="button" class="rb-button rb-primary" @click="openCreate('walk_in', selectedMapTable)">{{ t('WALK_IN') }}</button>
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
                        <span>{{ t('SEATS') }}: {{ table.capacity }}</span>
                        <span class="rb-hostess-table-state">{{ t(table.state.toUpperCase()) }}</span>
                    </button>
                </li>
            </ul>
            <p v-if="mapView === 'list' && !tables.length && !loading" class="rb-empty">{{ t('NO_HALL_TABLES') }}</p>
        </section>

        <section class="rb-panel rb-hostess-panel rb-hostess-visits-panel" :aria-busy="loading">
            <template v-for="group in groups">
                <h2 :key="group.key">{{ t(group.key) }}</h2>
                <p v-if="!group.items.length && !loading" :key="group.key + '-empty'" class="rb-empty">{{ t('NO_VISITS') }}</p>
                <article v-for="item in group.items" :key="item.id" class="rb-hostess-visit">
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
                            <label>{{ t('VISIT_START') }}
                                <input type="datetime-local" v-model="visitStart" required @change="loadPlaces">
                            </label>
                            <label>{{ t('VISIT_END') }}
                                <input type="datetime-local" v-model="visitEnd" required @change="loadPlaces">
                            </label>
                            <p v-if="visitStart && visitEnd && visitStart >= visitEnd">{{ t('INVALID_INTERVAL') }}</p>
                            <label>{{ t('HALL') }}
                                <select v-model.number="assignmentHallId" @change="loadPlaces(item)">
                                    <option v-for="hall in halls" :key="hall.id" :value="hall.id">{{ hall.name }}</option>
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
        </section>
    </div>
</div>
<script src="/local/js/restaurant.booking/admin/hostess.js?v=<?= filemtime(__DIR__ . '/../include/js/admin/hostess.js') ?>"></script>
<?php require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
