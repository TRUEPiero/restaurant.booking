<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}
\CJSCore::RegisterExt('restaurant_booking_vue', ['js' => '/local/js/restaurant.booking/vue.min.js']);
\CJSCore::RegisterExt('restaurant_booking_konva', ['js' => '/local/js/restaurant.booking/konva.min.js']);
\CJSCore::RegisterExt('restaurant_booking_map_background', [
    'js' => [
        '/local/js/restaurant.booking/admin/map-themes.js?v=' . filemtime($_SERVER['DOCUMENT_ROOT'] . '/local/js/restaurant.booking/admin/map-themes.js'),
        '/local/js/restaurant.booking/admin/map-background.js?v=' . filemtime($_SERVER['DOCUMENT_ROOT'] . '/local/js/restaurant.booking/admin/map-background.js'),
    ],
    'rel' => ['restaurant_booking_konva'],
]);
\CJSCore::RegisterExt('restaurant_booking_form', [
    'js' => $this->getComponent()->getPath() . '/templates/.default/script.js?v='
        . filemtime($_SERVER['DOCUMENT_ROOT'] . $this->getComponent()->getPath() . '/templates/.default/script.js'),
    'rel' => ['restaurant_booking_vue', 'restaurant_booking_map_background'],
]);
\CJSCore::Init(['restaurant_booking_form']);
$APPLICATION->SetAdditionalCSS($this->getComponent()->getPath() . '/templates/.default/style.css');

$messageKeys = [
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
    'WAITLIST_ACTION', 'WAITLIST_HINT', 'WAITLIST_SUCCESS', 'WAITLIST_CAPACITY',
    'GO_TO_PLACE', 'GO_TO_FORM', 'NO_PLACE_SELECTED', 'SELECTED_TABLES', 'LOADING',
];
$messages = [];
foreach ($messageKeys as $key) {
    $messages[$key] = (string)GetMessage('RB_' . $key);
}
$data = [
    'halls' => $arResult['HALLS'],
    'defaultHallId' => !empty($arResult['HALLS']) ? (int)$arResult['HALLS'][0]['ID'] : 0,
    'userName' => $arResult['USER_NAME'],
    'userPhone' => $arResult['USER_PHONE'],
    'bookingSettings' => $arResult['BOOKING_SETTINGS'],
    'endpoint' => $this->getComponent()->getPath() . '/ajax.php',
    'sessid' => bitrix_sessid(),
    'messages' => $messages,
    'locale' => LANGUAGE_ID,
    'serverUtcOffsetMinutes' => (int)(date('Z') / 60),
];
$config = htmlspecialcharsbx(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
?>
<section id="restaurant-booking" class="restaurant-booking restaurant-booking--one-screen" data-config="<?= $config ?>">
    <header class="booking-header"><h2><?= htmlspecialcharsbx(GetMessage('RB_TITLE')) ?></h2><p><?= htmlspecialcharsbx(GetMessage('RB_INTRO')) ?></p></header>
    <div v-if="notice.text" class="booking-notice" :class="'booking-notice--' + notice.type" :role="notice.type === 'error' ? 'alert' : 'status'">
        <span class="booking-notice__icon" aria-hidden="true">{{ notice.type === 'error' ? '!' : '✓' }}</span>
        <span>{{ notice.text }}</span>
        <button type="button" class="booking-notice__close" :aria-label="t.CLOSE" @click="notice.text = ''">×</button>
    </div>
    <form v-if="!success" class="booking-form booking-form--one-screen" novalidate @submit.prevent="submit">
        <div v-if="halls.length" class="booking-mobile-nav" role="group" :aria-label="t.PLACE">
            <button type="button" :aria-pressed="mobilePanel === 'form'" @click="showMobilePanel('form')">{{ t.BOOKING_SUMMARY }}</button>
            <button type="button" :aria-pressed="mobilePanel === 'place'" @click="showMobilePanel('place')">{{ t.PLACE }}</button>
        </div>
        <div class="booking-layout">
            <div class="booking-panel booking-panel--form" :class="{'is-mobile-hidden': mobilePanel !== 'form'}">
        <section class="booking-section"><h3>{{ t.BOOKING_SUMMARY }}</h3>
            <div class="booking-grid booking-grid--two">
                <div class="booking-field" :class="{'is-invalid': fieldErrors.date}">
                    <label id="booking-date-label">{{ t.DATE }}</label>
                    <button type="button" class="booking-picker-trigger" :aria-expanded="calendarOpen.toString()"
                        :aria-label="t.DATE + ': ' + (formattedDate || t.SELECT_DATE)" :aria-invalid="Boolean(fieldErrors.date)"
                        aria-describedby="booking-date-error" :disabled="submitting" @click="calendarOpen = !calendarOpen; timeOpen = false">
                        <span>{{ formattedDate || t.SELECT_DATE }}</span><span aria-hidden="true">▾</span>
                    </button>
                    <small v-if="fieldErrors.date" id="booking-date-error" class="booking-field__error">{{ fieldErrors.date }}</small>
                    <div v-if="calendarOpen" class="booking-calendar">
                        <div class="booking-calendar__head">
                            <button type="button" :aria-label="t.PREVIOUS_MONTH" :disabled="!canGoPreviousMonth" @click="moveMonth(-1)">‹</button>
                            <strong>{{ calendarMonthLabel }}</strong>
                            <button type="button" :aria-label="t.NEXT_MONTH" @click="moveMonth(1)">›</button>
                        </div>
                        <div class="booking-calendar__grid">
                            <span v-for="day in weekDayLabels" :key="day" class="booking-calendar__weekday">{{ day }}</span>
                            <span v-for="blank in calendarOffset" :key="'blank-' + blank"></span>
                            <button v-for="day in calendarDays" :key="day.key" type="button"
                                :class="{'is-selected': bookingDate === day.key, 'is-today': day.today}"
                                :disabled="!day.available" :aria-label="day.label" @click="selectDate(day.key)">{{ day.number }}</button>
                        </div>
                    </div>
                </div>
                <div class="booking-field" :class="{'is-invalid': fieldErrors.time}">
                    <label id="booking-time-label">{{ t.TIME }}</label>
                    <button type="button" class="booking-picker-trigger" :aria-expanded="timeOpen.toString()"
                        :aria-label="t.TIME + ': ' + (bookingTime || t.SELECT_TIME)" :aria-invalid="Boolean(fieldErrors.time)"
                        aria-describedby="booking-time-error" :disabled="submitting || !bookingDate" @click="timeOpen = !timeOpen; calendarOpen = false">
                        <span>{{ bookingTime || t.SELECT_TIME }}</span><span aria-hidden="true">▾</span>
                    </button>
                    <small v-if="fieldErrors.time" id="booking-time-error" class="booking-field__error">{{ fieldErrors.time }}</small>
                    <div v-if="timeOpen" class="booking-time-list" role="group" :aria-label="t.TIME">
                        <button v-for="time in timeOptions" :key="time" type="button"
                            :class="{'is-selected': bookingTime === time}" @click="selectTime(time)">{{ time }}</button>
                        <p v-if="selected.length && loadingAvailability">{{ t.LOADING }}</p>
                        <p v-else-if="!timeOptions.length">{{ t.NO_SLOTS }}</p>
                    </div>
                </div>
            </div>
            <p class="booking-help">{{ workingHoursText }} {{ t.TIME_STEP.replace('%s', timeStep) }}</p>
        </section>
        <section id="booking-contacts" class="booking-section"><h3>{{ t.CONTACTS }}</h3>
            <div class="booking-grid booking-grid--three">
                <div class="booking-field" :class="{'is-invalid': fieldErrors.name}">
                    <label for="booking-name">{{ t.NAME }}</label>
                    <input id="booking-name" v-model.trim="userName" type="text" autocomplete="name" maxlength="255"
                        :disabled="submitting" :aria-invalid="Boolean(fieldErrors.name)" aria-describedby="booking-name-error"
                        @blur="validateField('name')" @input="clearFieldError('name')">
                    <small v-if="fieldErrors.name" id="booking-name-error" class="booking-field__error">{{ fieldErrors.name }}</small>
                </div>
                <div class="booking-field" :class="{'is-invalid': fieldErrors.phone}">
                    <label for="booking-phone">{{ t.PHONE }}</label>
                    <input id="booking-phone" v-model.trim="userPhone" type="tel" autocomplete="tel" inputmode="tel"
                        :disabled="submitting" :aria-invalid="Boolean(fieldErrors.phone)" aria-describedby="booking-phone-error"
                        @blur="validateField('phone')" @input="clearFieldError('phone')">
                    <small v-if="fieldErrors.phone" id="booking-phone-error" class="booking-field__error">{{ fieldErrors.phone }}</small>
                </div>
                <div class="booking-field" :class="{'is-invalid': fieldErrors.guests}">
                    <label for="booking-guests">{{ t.GUESTS }}</label>
                    <input id="booking-guests" v-model.number="guestsCount" type="number" min="1" max="1000"
                        :disabled="submitting" :aria-invalid="Boolean(fieldErrors.guests)" aria-describedby="booking-guests-error"
                        @blur="validateField('guests')" @input="clearFieldError('guests')">
                    <small v-if="fieldErrors.guests" id="booking-guests-error" class="booking-field__error">{{ fieldErrors.guests }}</small>
                </div>
            </div>
        </section>
        <section class="booking-section">
            <div class="booking-field">
                <label for="booking-comment">{{ t.COMMENT }}</label>
                <textarea id="booking-comment" v-model="comment" :disabled="submitting" maxlength="2000" rows="3"
                    :placeholder="t.COMMENT_HINT"></textarea>
            </div>
        </section>
        <div class="booking-selection" role="status">
            <strong>{{ t.SELECTED_TABLES }}</strong>
            <span v-if="selectedTables.length">{{ selectedTables.map(table => table.NAME).join(', ') }}</span>
            <span v-else>{{ t.NO_PLACE_SELECTED }}</span>
            <small v-if="bookingDate && bookingTime">{{ formattedDate }} · {{ bookingTime }} · {{ durationLabel(selected.length ? durationMinutes : 120) }}</small>
        </div>
        <button v-if="halls.length" type="button" class="booking-jump" @click="showMobilePanel('place')">{{ t.GO_TO_PLACE }}</button>
            </div>
            <div class="booking-panel booking-panel--place" :class="{'is-mobile-hidden': mobilePanel !== 'place'}">
        <section v-if="halls.length" id="booking-place" class="booking-place">
            <div class="booking-place__heading"><h3>{{ t.PLACE }}</h3><span class="booking-place__count">{{ selected.length ? t.SELECTED_COUNT.replace('%s', selected.length) : (hall ? hall.NAME : t.NO_HALL) }}</span></div>
            <div class="booking-place__body">
                <div class="booking-field">
                    <label for="booking-hall">{{ t.HALL }}</label>
                    <select id="booking-hall" v-model.number="hallId" :disabled="submitting" @change="changeHall">
                        <option :value="0">{{ t.NO_HALL }}</option>
                        <option v-for="hall in halls" :key="hall.ID" :value="Number(hall.ID)">{{ hall.NAME }}</option>
                    </select>
                </div>
                <div v-if="hallId" class="booking-duration">
                    <span class="booking-duration__label">{{ t.DURATION }}</span>
                    <div class="booking-duration__options" role="group" :aria-label="t.DURATION">
                        <button v-for="minutes in durationOptions" :key="minutes" type="button"
                            :aria-pressed="durationMinutes === minutes" :disabled="submitting"
                            @click="changeDuration(minutes)">{{ durationLabel(minutes) }}</button>
                    </div>
                </div>
                <p v-if="!selected.length" class="booking-help">{{ t.NO_TABLE_DURATION }}</p>
                <p v-if="loadingAvailability" class="booking-help" role="status">{{ t.CHECKING }}</p>
                <div v-if="hallId" class="booking-view-switch" role="group" :aria-label="t.PLACE">
                    <button type="button" :aria-pressed="placeView === 'map'" @click="selectPlaceView('map')">{{ t.VIEW_MAP }}</button>
                    <button type="button" :aria-pressed="placeView === 'list'" @click="selectPlaceView('list')">{{ t.VIEW_LIST }}</button>
                </div>
                <div v-if="hallId" v-show="placeView === 'map'" class="booking-map-wrapper">
                    <div ref="mapContainer" class="booking-map"></div>
                    <span v-for="badge in busyLabels" :key="badge.id" class="booking-map-busy-label"
                        :style="{left: badge.left, top: badge.top}">{{ badge.text }}</span>
                    <div class="booking-map-controls">
                        <button type="button" :aria-label="t.ZOOM_IN" @click="zoomBy(1.2)">+</button>
                        <button type="button" :aria-label="t.ZOOM_OUT" @click="zoomBy(1 / 1.2)">−</button>
                        <button type="button" :aria-label="t.CENTER" @click="centerMap">⌖</button>
                    </div>
                    <div v-if="focused" ref="tableDialog" class="booking-table-dialog" :style="tableDialogStyle"
                        role="dialog" :aria-label="focused.NAME" @keydown.esc="closeTableDialog">
                        <button type="button" class="booking-table-dialog__close" :aria-label="t.CLOSE" @click="closeTableDialog">×</button>
                        <strong>{{ focused.NAME }}</strong>
                        <span>{{ t.CAPACITY }}: {{ focused.CAPACITY }} {{ seatLabel(focused.CAPACITY) }}</span>
                        <span class="booking-table-dialog__status" :class="tableClass(focused)">{{ tableStatus(focused) }}</span>
                        <div v-if="isClosed(focused)" class="booking-table-dialog__period">
                            <small>{{ t.CLOSED_PERIOD }}</small>
                            <span v-for="(interval, index) in tableClosedIntervals(focused)" :key="index">{{ formatBusyInterval(interval) }}</span>
                        </div>
                        <div v-if="isBusy(focused)" class="booking-table-dialog__period">
                            <small>{{ t.BUSY_PERIOD }}</small>
                            <span v-for="(interval, index) in tableBusyIntervals(focused)" :key="index">{{ formatBusyInterval(interval) }}</span>
                        </div>
                        <div v-if="isBusy(focused) && !isClosed(focused)" class="booking-table-dialog__waitlist">
                            <button type="button" class="booking-waitlist-button" :disabled="submitting" @click="submitWaitlist(focused)">{{ t.WAITLIST_ACTION }}</button>
                            <small>{{ t.WAITLIST_HINT }}</small>
                        </div>
                    </div>
                </div>
                <p v-if="mapError && placeView === 'map'" class="booking-map-error" role="alert">{{ mapError }}</p>
                <div v-if="hallId && placeView === 'list'" class="booking-table-list-wrapper">
                    <div class="booking-table-list" role="group" :aria-label="t.TABLES_LIST">
                        <button v-for="table in activeTables" :key="table.ID" type="button" :class="tableClass(table)"
                            :aria-pressed="isSelected(table)" :disabled="submitting" @click="choose(table)">
                            {{ table.NAME }} · {{ table.CAPACITY }} {{ seatLabel(table.CAPACITY) }} · {{ tableStatus(table) }}
                            <span v-if="isClosed(table)" class="booking-table-list__period">
                                <span v-for="(interval, index) in tableClosedIntervals(table)" :key="index">{{ formatBusyInterval(interval) }}</span>
                            </span>
                            <span v-if="isBusy(table)" class="booking-table-list__period">
                                <span v-for="(interval, index) in tableBusyIntervals(table)" :key="index">{{ formatBusyInterval(interval) }}</span>
                            </span>
                        </button>
                    </div>
                    <div v-if="focused" class="booking-list-info" role="status">
                        <button type="button" class="booking-table-dialog__close" :aria-label="t.CLOSE" @click="closeTableDialog">×</button>
                        <strong>{{ focused.NAME }}</strong>
                        <span>{{ t.CAPACITY }}: {{ focused.CAPACITY }} {{ seatLabel(focused.CAPACITY) }}</span>
                        <span>{{ tableStatus(focused) }}</span>
                        <div v-if="isClosed(focused)" class="booking-table-dialog__period">
                            <small>{{ t.CLOSED_PERIOD }}</small>
                            <span v-for="(interval, index) in tableClosedIntervals(focused)" :key="index">{{ formatBusyInterval(interval) }}</span>
                        </div>
                        <div v-if="isBusy(focused)" class="booking-table-dialog__period">
                            <small>{{ t.BUSY_PERIOD }}</small>
                            <span v-for="(interval, index) in tableBusyIntervals(focused)" :key="index">{{ formatBusyInterval(interval) }}</span>
                        </div>
                        <div v-if="isBusy(focused) && !isClosed(focused)" class="booking-table-dialog__waitlist">
                            <button type="button" class="booking-waitlist-button" :disabled="submitting" @click="submitWaitlist(focused)">{{ t.WAITLIST_ACTION }}</button>
                            <small>{{ t.WAITLIST_HINT }}</small>
                        </div>
                    </div>
                </div>
            </div>
        </section>
                <button type="button" class="booking-jump booking-jump--back" @click="showMobilePanel('form')">{{ t.GO_TO_FORM }}</button>
            </div>
        </div>
        <div class="booking-actions">
            <button type="submit" class="booking-submit" :disabled="submitting">{{ submitting ? t.SUBMITTING : t.SUBMIT }}</button>
            <span v-if="notice.type === 'error'" class="booking-help booking-help--error" role="alert">{{ notice.text }}</span>
            <span v-else-if="submitHint" class="booking-help">{{ submitHint }}</span>
        </div>
    </form>
</section>
