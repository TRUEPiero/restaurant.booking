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
    'FREE', 'BUSY', 'CLOSED', 'ZOOM_IN', 'ZOOM_OUT', 'RESET_VIEW', 'TABLE_VISITS', 'SEATS', 'NO_MAP', 'NO_VISITS', 'NO_TABLES', 'LOADING', 'ERROR',
    'CHOOSE', 'EDIT', 'SAVE', 'VISIT_START', 'VISIT_END', 'WITHOUT_HALL', 'INVALID_INTERVAL', 'CANCEL', 'SAVED', 'ARRIVE', 'NO_SHOW', 'COMPLETE'] as $key) {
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
    $APPLICATION->SetAdditionalCSS('/local/css/restaurant.booking/admin/' . $style . '.css');
}
foreach (['vue.min.js', 'konva.min.js', 'admin/map-background.js', 'admin/hostess.js'] as $script) {
    $url = '/local/js/restaurant.booking/' . $script;
    if ($script === 'admin/hostess.js') {
        $url .= '?v=' . filemtime(__DIR__ . '/../include/js/' . $script);
    }
    $APPLICATION->AddHeadScript($url);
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
        <label>{{ t('DATE') }}<input type="date" v-model="date" @change="load"></label>
        <label>{{ t('TIME') }}<input type="time" v-model="time" @change="load"></label>
        <label>{{ t('HALL') }}
            <select v-model.number="hallId" @change="load">
                <option v-if="!halls.length" :value="0">—</option>
                <option v-for="hall in halls" :key="hall.id" :value="hall.id">{{ hall.name }}</option>
            </select>
        </label>
    </div>
    <p v-if="error" class="rb-alert rb-error" role="alert">{{ error }}</p>
    <p v-if="notice" class="rb-alert rb-hostess-success" role="status">{{ notice }}</p>
    <p v-if="loading" role="status">{{ t('LOADING') }}</p>

    <div class="rb-hostess-layout">
        <section class="rb-panel rb-hostess-panel" :aria-busy="loading">
            <h2>{{ t('MAP') }}</h2>
            <div v-show="hasMap" class="rb-hostess-map-frame">
                <div ref="map" class="rb-hostess-map" @wheel.prevent="zoomWheel" @pointerdown="startPan"
                    @pointermove="pan" @pointerup="stopPan" @pointercancel="stopPan" @lostpointercapture="stopPan"></div>
                <div class="rb-hostess-map-controls">
                    <button type="button" class="rb-button" :title="t('ZOOM_IN')" :aria-label="t('ZOOM_IN')" @click="zoomMap(1.25)">+</button>
                    <button type="button" class="rb-button" :title="t('ZOOM_OUT')" :aria-label="t('ZOOM_OUT')" @click="zoomMap(0.8)">−</button>
                    <button type="button" class="rb-button" :title="t('RESET_VIEW')" :aria-label="t('RESET_VIEW')" @click="fitMap">⌖</button>
                </div>
            </div>
            <p v-if="!hasMap && !loading" class="rb-empty">{{ t('NO_MAP') }}</p>
            <ul class="rb-hostess-tables" v-if="tables.length">
                <li v-for="table in tables" :key="table.id" :data-state="table.state">
                    <button type="button" class="rb-hostess-table-button" @click="selectedMapTable = table">
                        {{ table.name }} · {{ t(table.state.toUpperCase()) }}
                    </button>
                </li>
            </ul>
            <div v-if="selectedMapTable" class="rb-hostess-table-detail" aria-live="polite">
                <div class="rb-hostess-visit-heading">
                    <strong>{{ selectedMapTable.name }}</strong>
                    <button type="button" class="rb-button" @click="selectedMapTable = null">{{ t('CANCEL') }}</button>
                </div>
                <p>{{ t('SEATS') }}: {{ selectedMapTable.capacity }} · {{ t(selectedMapTable.state.toUpperCase()) }}</p>
                <strong>{{ t('TABLE_VISITS') }}</strong>
                <p v-if="!tableVisits.length">{{ t('NO_VISITS') }}</p>
                <ul v-else>
                    <li v-for="visit in tableVisits" :key="visit.id">
                        <a :href="detailUrl(visit.id)">#{{ visit.id }} · {{ visit.name || visit.userName }}</a>
                        · {{ visit.start }} – {{ visit.end }} · {{ statuses[visit.status] }}
                    </li>
                </ul>
            </div>
        </section>

        <section class="rb-panel rb-hostess-panel" :aria-busy="loading">
            <template v-for="group in groups">
                <h2 :key="group.key">{{ t(group.key) }}</h2>
                <p v-if="!group.items.length && !loading" :key="group.key + '-empty'" class="rb-empty">{{ t('NO_VISITS') }}</p>
                <article v-for="item in group.items" :key="item.id" class="rb-hostess-visit">
                    <div class="rb-hostess-visit-heading">
                        <a :href="detailUrl(item.id)"><strong>#{{ item.id }} · {{ item.name || item.userName }}</strong></a>
                        <span class="rb-status" :class="'rb-status-' + item.status">{{ statuses[item.status] }}</span>
                    </div>
                    <div>{{ item.start }} – {{ item.end }} · {{ t('GUESTS') }}: {{ item.guests }}</div>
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
<?php require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
