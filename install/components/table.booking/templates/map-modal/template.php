<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

$templateOptions = [
    'defaultHallId' => (int)($arResult['HALLS'][0]['ID'] ?? 0),
    'mapModal' => true,
];
$templateKeys = ['LOADING', 'TABLE_REQUIRED', 'MODAL_BOOKING', 'CHOOSE_TABLE', 'BOOK_TABLE', 'NO_BOOKINGS'];
require __DIR__ . '/../../view.php';
?>
<section id="restaurant-booking<?= $arResult['INSTANCE'] > 1 ? '-' . (int)$arResult['INSTANCE'] : '' ?>" class="restaurant-booking restaurant-booking--map-modal" data-config="<?= $config ?>">
    <?php require dirname(__DIR__, 2) . '/address.php'; ?>
    <header class="booking-header">
        <h2><?= htmlspecialcharsbx(GetMessage('RB_TITLE')) ?></h2>
        <p>{{ t.CHOOSE_TABLE }}</p>
    </header>

    <div class="booking-map-toolbar">
        <rb-hall-selector v-if="halls.length > 1" class="booking-map-hall" v-model="hallId" :halls="halls"
            :messages="t" :submitting="submitting" @change="changeHall"></rb-hall-selector>
        <rb-visit-fields ref="visitFields" class="booking-map-toolbar__pickers" :messages="t"
            :date="bookingDate" :time="bookingTime" :min-date="serverToday()" :submitting="submitting"
            :has-available-time="hasAvailableTime" :time-options="timeOptions" :field-errors="fieldErrors"
            @update-date="bookingDate = $event" @update-time="bookingTime = $event"
            @select-date="selectDate" @select-time="selectTime"></rb-visit-fields>
        <p class="booking-help">{{ workingHoursText }} {{ t.TIME_STEP.replace('%s', timeStep) }}</p>
    </div>
    <rb-notification v-if="notice.text && notice.type === 'success'" :messages="t" :notice="notice" @close="dismissSuccessNotice"></rb-notification>
    <p v-if="!halls.length" class="booking-help">{{ t.NO_HALL }}</p>

                <rb-feature-filter :messages="t" :options="features" :selected="filters" :disabled="submitting"
                    :empty="!matchingTables.length" :reset="filterReset" @filter="setFilters"></rb-feature-filter>
                <rb-hall-map v-if="hallId" :class="{'booking-map-wrapper--focused': focused && !bookingDialogOpen}"
                    :hall="hall" :tables="mapTables" :messages="t" :modal="mapModal"
                    :focus="focused && !bookingDialogOpen && !success ? mapKey(focused) : null"
                    @table-click="choose" @close="closeTableDialog" @ready="mapError = ''" @map-error="mapError = $event">
                    <template #default="{table: focused}">
                        <rb-table-profile :table="focused"></rb-table-profile>
                        <p>{{ t.CAPACITY }}: {{ focused.CAPACITY }} · {{ tableStatus(focused) }}</p>
                        <div class="booking-map-card__actions">
                            <button v-if="!isBusy(focused) && !isClosed(focused)" type="button" class="booking-submit"
                                :disabled="loadingAvailability || !isSelected(focused)" @click="openTableForm('booking')">{{ t.BOOK_TABLE }}</button>
                            <button v-if="isWaitlistEligible(focused)" type="button" class="booking-waitlist-button"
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
                    </template>
                </rb-hall-map>
    <p v-if="mapError" class="booking-map-error" role="alert">{{ mapError }}</p>

    <template v-if="focused && bookingDialogOpen && !success">
        <div class="booking-map-modal-backdrop" @click.self="closeTableForm">
            <div class="booking-map-modal" role="dialog" aria-modal="true" :aria-label="t.MODAL_BOOKING.replace('%s', focused.NAME)" @keydown.esc.stop="closeTableForm">
                <div class="booking-map-modal__head">
                    <div>
                        <h3>{{ focused.NAME }}</h3>
                        <span>{{ t.CAPACITY }}: {{ focused.CAPACITY }} {{ seatLabel(focused.CAPACITY) }}</span>
                    </div>
                    <button type="button" class="booking-map-modal__close" :aria-label="t.CLOSE" @click="closeTableForm">&times;</button>
                </div>
                <p class="booking-map-modal__status" :class="tableClass(focused)">{{ tableStatus(focused) }}</p>
                <p v-if="isClosed(focused)" class="booking-help">{{ t.CLOSED_PERIOD }}:
                    <span v-for="(interval, index) in tableClosedIntervals(focused)" :key="index">{{ formatBusyInterval(interval) }}</span>
                </p>
                <p v-if="isBusy(focused)" class="booking-help">{{ t.BUSY_PERIOD }}:
                    <span v-for="(interval, index) in tableBusyIntervals(focused)" :key="index">{{ formatBusyInterval(interval) }}</span>
                </p>

                <form class="booking-map-modal__form" novalidate @submit.prevent="bookingAction === 'waitlist' ? submitWaitlist(focused) : submit()">
                    <rb-duration-picker v-if="bookingAction === 'booking'" :messages="t" :duration-minutes="durationMinutes"
                        :duration-options="durationOptions" :duration-label="durationLabel" :submitting="submitting"
                        @select="changeDuration"></rb-duration-picker>

                    <rb-contact-fields class="booking-map-modal__grid" :messages="t"
                        :name="userName" :phone="userPhone" :guests="guestsCount" :field-errors="fieldErrors" :submitting="submitting"
                        @update-name="userName = $event" @update-phone="userPhone = $event" @update-guests="guestsCount = $event"
                        @validate="validateField" @clear="clearFieldError"></rb-contact-fields>
                    <rb-comment-field v-model="comment" :messages="t" :rows="2" :submitting="submitting"></rb-comment-field>
                    <div class="booking-map-modal__actions">
                        <small v-if="capacityWarning && bookingAction === 'booking'" role="alert">{{ t.WAITLIST_CAPACITY }}</small>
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
    </template>
</section>
