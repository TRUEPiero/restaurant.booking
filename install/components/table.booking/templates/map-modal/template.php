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
    'TITLE', 'INTRO', 'NAME', 'PHONE', 'GUESTS', 'DATE', 'TIME', 'SELECT_DATE',
    'SELECT_TIME', 'PREVIOUS_MONTH', 'NEXT_MONTH', 'SCHEDULE', 'ALL_DAY', 'NEXT_DAY',
    'TIME_STEP', 'CHECKING', 'HALL', 'NO_HALL', 'DURATION', 'ZOOM_IN', 'ZOOM_OUT',
    'CENTER', 'CAPACITY', 'COMMENT', 'COMMENT_HINT', 'SUBMIT', 'SUBMITTING',
    'CLOSE', 'TABLE_FREE', 'TABLE_BUSY', 'TABLE_CLOSED', 'TABLE_SELECTED',
    'TABLE_UNKNOWN', 'TABLE_CHECKING', 'CHOOSE_DATETIME', 'MAP_MISSING',
    'MAP_ERROR', 'REQUEST_ERROR', 'NAME_ERROR', 'PHONE_ERROR', 'GUESTS_ERROR',
    'DATE_ERROR', 'TIME_ERROR', 'AVAILABILITY_ERROR', 'SUCCESS_TABLE', 'HOUR',
    'MINUTE', 'NO_SLOTS', 'SEAT_ONE', 'SEAT_FEW', 'SEAT_MANY', 'BUSY_PERIOD',
    'BUSY_UNTIL', 'CLOSED_PERIOD', 'WAITLIST_ACTION', 'WAITLIST_HINT',
    'WAITLIST_SUCCESS', 'WAITLIST_CAPACITY', 'LOADING', 'TABLE_REQUIRED',
    'MODAL_BOOKING', 'CHOOSE_TABLE',
    'BOOK_TABLE', 'NO_BOOKINGS',
];
$messages = [];
foreach ($messageKeys as $key) {
    $messages[$key] = (string)GetMessage('RB_' . $key);
}

$data = [
    'halls' => $arResult['HALLS'],
    'defaultHallId' => !empty($arResult['HALLS']) ? (int)$arResult['HALLS'][0]['ID'] : 0,
    'mapModal' => true,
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
<section id="restaurant-booking" class="restaurant-booking restaurant-booking--map-modal" data-config="<?= $config ?>">
    <header class="booking-header">
        <h2><?= htmlspecialcharsbx(GetMessage('RB_TITLE')) ?></h2>
        <p>{{ t.CHOOSE_TABLE }}</p>
    </header>

    <div v-if="notice.text && notice.type === 'success'" class="booking-notice" role="status">
        <span class="booking-notice__icon" aria-hidden="true">✓</span>
        <span>{{ notice.text }}</span>
        <button type="button" class="booking-notice__close" :aria-label="t.CLOSE" @click="notice.text = ''">×</button>
    </div>

    <div class="booking-map-toolbar">
        <div v-if="halls.length > 1" class="booking-field booking-map-hall">
            <label for="booking-hall">{{ t.HALL }}</label>
            <select id="booking-hall" v-model.number="hallId" @change="changeHall">
                <option v-for="item in halls" :key="item.ID" :value="Number(item.ID)">{{ item.NAME }}</option>
            </select>
        </div>
        <div class="booking-map-toolbar__pickers">
            <div class="booking-field" :class="{'is-invalid': fieldErrors.date}">
                <label>{{ t.DATE }}</label>
                <button type="button" class="booking-picker-trigger" :aria-expanded="calendarOpen.toString()"
                    :aria-invalid="Boolean(fieldErrors.date)" @click="calendarOpen = !calendarOpen; timeOpen = false">
                    <span>{{ formattedDate || t.SELECT_DATE }}</span><span aria-hidden="true">▾</span>
                </button>
                <small v-if="fieldErrors.date" class="booking-field__error">{{ fieldErrors.date }}</small>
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
                <label>{{ t.TIME }}</label>
                <button type="button" class="booking-picker-trigger" :aria-expanded="timeOpen.toString()"
                    :aria-invalid="Boolean(fieldErrors.time)" :disabled="!bookingDate" @click="timeOpen = !timeOpen; calendarOpen = false">
                    <span>{{ bookingTime || t.SELECT_TIME }}</span><span aria-hidden="true">▾</span>
                </button>
                <small v-if="fieldErrors.time" class="booking-field__error">{{ fieldErrors.time }}</small>
                <div v-if="timeOpen" class="booking-time-list" role="group" :aria-label="t.TIME">
                    <button v-for="time in timeOptions" :key="time" type="button"
                        :class="{'is-selected': bookingTime === time}" @click="selectTime(time)">{{ time }}</button>
                    <p v-if="loadingAvailability">{{ t.LOADING }}</p>
                    <p v-else-if="!timeOptions.length">{{ t.NO_SLOTS }}</p>
                </div>
            </div>
        </div>
        <p class="booking-help">{{ workingHoursText }} {{ t.TIME_STEP.replace('%s', timeStep) }}</p>
    </div>
    <p v-if="!halls.length" class="booking-help">{{ t.NO_HALL }}</p>

    <div v-if="hallId" class="booking-map-wrapper" :class="{'booking-map-wrapper--focused': focused && !bookingDialogOpen}">
        <div ref="mapContainer" class="booking-map"></div>
        <span v-for="badge in busyLabels" :key="badge.id" class="booking-map-busy-label"
            :class="{'booking-map-busy-label--focused': focused && !bookingDialogOpen && Number(badge.id) === Number(focused.ID)}"
            :style="{left: badge.left, top: badge.top}">{{ badge.text }}</span>
        <div class="booking-map-controls">
            <button type="button" :aria-label="t.ZOOM_IN" @click="zoomBy(1.2)">+</button>
            <button type="button" :aria-label="t.ZOOM_OUT" @click="zoomBy(1 / 1.2)">−</button>
            <button type="button" :aria-label="t.CENTER" @click="centerMap">⌖</button>
        </div>
        <div v-if="focused && !bookingDialogOpen && !success" ref="tableDialog" class="booking-table-dialog booking-map-card"
            :style="tableDialogStyle" role="dialog" :aria-label="focused.NAME">
            <div class="booking-map-card__head">
                <strong>{{ focused.NAME }}</strong>
                <button type="button" :aria-label="t.CLOSE" @click="closeTableDialog">{{ t.CLOSE }}</button>
            </div>
            <p>{{ t.CAPACITY }}: {{ focused.CAPACITY }} · {{ tableStatus(focused) }}</p>
            <div class="booking-map-card__actions">
                <button v-if="!isBusy(focused) && !isClosed(focused)" type="button" class="booking-submit"
                    :disabled="loadingAvailability || !isSelected(focused)" @click="openTableForm('booking')">{{ t.BOOK_TABLE }}</button>
                <button v-if="isBusy(focused) && isWaitlistEligible(focused)" type="button" class="booking-waitlist-button"
                    @click="openTableForm('waitlist')">{{ t.WAITLIST_ACTION }}</button>
            </div>
            <div class="booking-map-card__schedule">
                <strong>{{ t.BUSY_PERIOD }}</strong>
                <span v-for="(interval, index) in tableBusyIntervals(focused)" :key="index">{{ formatBusyInterval(interval) }}</span>
                <span v-if="!tableBusyIntervals(focused).length">{{ t.NO_BOOKINGS }}</span>
                <span v-for="(interval, index) in tableClosedIntervals(focused)" :key="'closed-' + index">
                    {{ t.CLOSED_PERIOD }}: {{ formatBusyInterval(interval) }}
                </span>
            </div>
        </div>
    </div>
    <p v-if="mapError" class="booking-map-error" role="alert">{{ mapError }}</p>

    <div v-if="focused && bookingDialogOpen && !success" class="booking-map-modal-backdrop" @click.self="closeTableForm">
        <div class="booking-map-modal" role="dialog" aria-modal="true" :aria-label="t.MODAL_BOOKING.replace('%s', focused.NAME)" @keydown.esc.stop="closeTableForm">
            <div class="booking-map-modal__head">
                <div>
                    <h3>{{ focused.NAME }}</h3>
                    <span>{{ t.CAPACITY }}: {{ focused.CAPACITY }} {{ seatLabel(focused.CAPACITY) }}</span>
                </div>
                <button type="button" class="booking-map-modal__close" :aria-label="t.CLOSE" @click="closeTableForm">×</button>
            </div>
            <p class="booking-map-modal__status" :class="tableClass(focused)">{{ tableStatus(focused) }}</p>
            <p v-if="isClosed(focused)" class="booking-help">{{ t.CLOSED_PERIOD }}:
                <span v-for="(interval, index) in tableClosedIntervals(focused)" :key="index">{{ formatBusyInterval(interval) }}</span>
            </p>
            <p v-if="isBusy(focused)" class="booking-help">{{ t.BUSY_PERIOD }}:
                <span v-for="(interval, index) in tableBusyIntervals(focused)" :key="index">{{ formatBusyInterval(interval) }}</span>
            </p>

            <form class="booking-map-modal__form" novalidate @submit.prevent="bookingAction === 'waitlist' ? submitWaitlist(focused) : submit()">
                <div v-if="bookingAction === 'booking'" class="booking-duration">
                    <span class="booking-duration__label">{{ t.DURATION }}</span>
                    <div class="booking-duration__options" role="group" :aria-label="t.DURATION">
                        <button v-for="minutes in durationOptions" :key="minutes" type="button"
                            :aria-pressed="durationMinutes === minutes" @click="changeDuration(minutes)">{{ durationLabel(minutes) }}</button>
                    </div>
                </div>

                <div class="booking-map-modal__grid">
                    <div class="booking-field" :class="{'is-invalid': fieldErrors.name}">
                        <label for="booking-name">{{ t.NAME }}</label>
                        <input id="booking-name" v-model.trim="userName" type="text" autocomplete="name" maxlength="255"
                            :aria-invalid="Boolean(fieldErrors.name)" @blur="validateField('name')" @input="clearFieldError('name')">
                        <small v-if="fieldErrors.name" class="booking-field__error">{{ fieldErrors.name }}</small>
                    </div>
                    <div class="booking-field" :class="{'is-invalid': fieldErrors.phone}">
                        <label for="booking-phone">{{ t.PHONE }}</label>
                        <input id="booking-phone" v-model.trim="userPhone" type="tel" autocomplete="tel" inputmode="tel"
                            :aria-invalid="Boolean(fieldErrors.phone)" @blur="validateField('phone')" @input="clearFieldError('phone')">
                        <small v-if="fieldErrors.phone" class="booking-field__error">{{ fieldErrors.phone }}</small>
                    </div>
                    <div class="booking-field" :class="{'is-invalid': fieldErrors.guests}">
                        <label for="booking-guests">{{ t.GUESTS }}</label>
                        <input id="booking-guests" v-model.number="guestsCount" type="number" min="1" max="1000"
                            :aria-invalid="Boolean(fieldErrors.guests)" @blur="validateField('guests')" @input="clearFieldError('guests')">
                        <small v-if="fieldErrors.guests" class="booking-field__error">{{ fieldErrors.guests }}</small>
                    </div>
                </div>
                <div class="booking-field">
                    <label for="booking-comment">{{ t.COMMENT }}</label>
                    <textarea id="booking-comment" v-model="comment" maxlength="2000" rows="2" :placeholder="t.COMMENT_HINT"></textarea>
                </div>
                <div class="booking-map-modal__actions">
                    <button v-if="bookingAction === 'booking'" type="submit" class="booking-submit" :disabled="submitting || loadingAvailability || !isSelected(focused)">
                        {{ submitting ? t.SUBMITTING : t.SUBMIT }}
                    </button>
                    <button v-if="bookingAction === 'waitlist'" type="submit" class="booking-waitlist-button"
                        :disabled="submitting || !isWaitlistEligible(focused)">{{ t.WAITLIST_ACTION }}</button>
                    <span v-if="notice.type === 'error'" class="booking-field__error" role="alert">{{ notice.text }}</span>
                    <span v-else-if="bookingAction === 'booking' && submitHint" class="booking-help">{{ submitHint }}</span>
                </div>
            </form>
        </div>
    </div>
</section>
