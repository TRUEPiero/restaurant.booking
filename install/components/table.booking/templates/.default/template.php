<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

$templateOptions = [];
$templateKeys = [];
require __DIR__ . '/../../view.php';
?>
<section id="restaurant-booking<?= $arResult['INSTANCE'] > 1 ? '-' . (int)$arResult['INSTANCE'] : '' ?>" class="restaurant-booking" data-config="<?= $config ?>">
    <?php require dirname(__DIR__, 2) . '/address.php'; ?>
    <header class="booking-header"><h2><?= htmlspecialcharsbx(GetMessage('RB_TITLE')) ?></h2><p><?= htmlspecialcharsbx(GetMessage('RB_INTRO')) ?></p></header>
    <rb-notification v-if="notice.text" :messages="t" :notice="notice" @close="notice.text = ''"></rb-notification>
    <form v-if="!success" class="booking-form" novalidate @submit.prevent="submit">
        <section class="booking-section"><h3>{{ t.CONTACTS }}</h3>
            <rb-contact-fields class="booking-grid booking-grid--three" :messages="t"
                :name="userName" :phone="userPhone" :guests="guestsCount" :field-errors="fieldErrors" :submitting="submitting"
                @update-name="userName = $event" @update-phone="userPhone = $event" @update-guests="guestsCount = $event"
                @validate="validateField" @clear="clearFieldError"></rb-contact-fields>
        </section>
        <section class="booking-section"><h3>{{ t.BOOKING_SUMMARY }}</h3>
            <rb-visit-fields ref="visitFields" class="booking-grid booking-grid--two" :messages="t"
                :date="bookingDate" :time="bookingTime" :min-date="serverToday()" :submitting="submitting"
                :has-available-time="hasAvailableTime" :time-options="timeOptions" :field-errors="fieldErrors"
                @update-date="bookingDate = $event" @update-time="bookingTime = $event"
                @select-date="selectDate" @select-time="selectTime"></rb-visit-fields>
            <p class="booking-help">{{ workingHoursText }} {{ t.TIME_STEP.replace('%s', timeStep) }}</p>
        </section>
            <details v-if="halls.length" class="booking-place">
            <summary><span>{{ t.PLACE }}</span><span class="booking-place__count">{{ selected.length ? t.SELECTED_COUNT.replace('%s', selected.length) : (hall ? hall.NAME : t.NO_HALL) }}</span></summary>
            <div class="booking-place__body">
                <rb-hall-selector allow-empty v-model="hallId" :halls="halls"
                    :messages="t" :submitting="submitting" @change="changeHall"></rb-hall-selector>
                <rb-duration-picker v-if="hallId" :messages="t" :duration-minutes="durationMinutes"
                    :duration-options="durationOptions" :duration-label="durationLabel" :submitting="submitting"
                    @select="changeDuration"></rb-duration-picker>
                <p v-if="!selected.length" class="booking-help">{{ t.NO_TABLE_DURATION }}</p>
                <p v-if="loadingAvailability" class="booking-help" role="status">{{ t.CHECKING }}</p>
                <div v-if="hallId" class="booking-view-switch" role="group" :aria-label="t.PLACE">
                    <button type="button" :aria-pressed="placeView === 'map'" @click="selectPlaceView('map')">{{ t.VIEW_MAP }}</button>
                    <button type="button" :aria-pressed="placeView === 'list'" @click="selectPlaceView('list')">{{ t.VIEW_LIST }}</button>
                </div>
                <rb-feature-filter :messages="t" :options="features" :selected="filters" :disabled="submitting"
                    :empty="!matchingTables.length" :reset="filterReset" @filter="setFilters"></rb-feature-filter>
                <rb-hall-map v-if="hallId" v-show="placeView === 'map'"
                    :hall="hall" :tables="mapTables" :messages="t" :modal="mapModal"
                    :focus="focused && !bookingDialogOpen && !success ? mapKey(focused) : null"
                    @table-click="choose" @close="closeTableDialog" @ready="mapError = ''" @map-error="mapError = $event">
                    <template #default="{table: focused}">
                        <rb-table-profile :table="focused"></rb-table-profile>
                        <span>{{ t.CAPACITY }}: {{ focused.CAPACITY }} {{ seatLabel(focused.CAPACITY) }}</span>
                        <span class="booking-table-dialog__status" :class="tableClass(focused)">{{ tableStatus(focused) }}</span>
                        <div v-if="isClosed(focused)" class="booking-table-dialog__period">
                            <small>{{ t.CLOSED_PERIOD }}</small>
                            <span v-for="(interval, index) in tableClosedIntervals(focused)" :key="index">{{ formatBusyInterval(interval) }}</span>
                        </div>
                    <div v-if="isBusy(focused) || isWaitlistEligible(focused)" class="booking-table-dialog__period">
                            <small>{{ t.BUSY_PERIOD }}</small>
                            <span v-for="(interval, index) in tableBusyIntervals(focused)" :key="index">{{ formatBusyInterval(interval) }}</span>
                        </div>
                    <div v-if="isWaitlistEligible(focused)" class="booking-table-dialog__waitlist">
                            <button type="button" class="booking-waitlist-button" :disabled="submitting" @click="submitWaitlist(focused)">{{ t.WAITLIST_ACTION }}</button>
                            <small>{{ t.WAITLIST_HINT }}</small>
                        </div>
                    </template>
                </rb-hall-map>
                <p v-if="mapError && placeView === 'map'" class="booking-map-error" role="alert">{{ mapError }}</p>
                <rb-table-list v-if="hallId && placeView === 'list'" :messages="t" :submitting="submitting"
                    :rows="tableRows" :focused="focusedRow" @choose="choose" @close="closeTableDialog"
                    @waitlist="submitWaitlist"></rb-table-list>
            </div>
        </details>
        <section class="booking-section">
            <rb-comment-field v-model="comment" :messages="t" :rows="3" :submitting="submitting"></rb-comment-field>
        </section>
        <div class="booking-actions">
            <small v-if="capacityWarning" role="alert">{{ t.WAITLIST_CAPACITY }}</small>
            <button type="submit" class="booking-submit" :disabled="submitting">{{ submitting ? t.SUBMITTING : t.SUBMIT }}</button>
            <span v-if="submitHint" class="booking-help">{{ submitHint }}</span>
        </div>
    </form>
</section>
