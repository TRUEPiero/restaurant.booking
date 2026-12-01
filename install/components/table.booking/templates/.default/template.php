<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

\CJSCore::RegisterExt('restaurant_booking_vue', [
    'js' => '/local/js/restaurant.booking/vue.min.js',
]);

\CJSCore::RegisterExt('restaurant_booking_konva', [
    'js' => '/local/js/restaurant.booking/konva.min.js',
]);

\CJSCore::Init([
    'restaurant_booking_vue',
    'restaurant_booking_konva',
]);

$data = [
    'halls' => $arResult['HALLS'],
    'userName' => $arResult['USER_NAME'],
    'userPhone' => $arResult['USER_PHONE'],
    'bookingSettings' => $arResult['BOOKING_SETTINGS'],
    'endpoint' => $this->getComponent()->getPath() . '/ajax.php',
    'sessid' => bitrix_sessid(),
];

$config = htmlspecialcharsbx(json_encode(
    $data,
    JSON_UNESCAPED_UNICODE
    | JSON_HEX_TAG
    | JSON_HEX_AMP
    | JSON_HEX_APOS
    | JSON_HEX_QUOT
));

?>

<div id="restaurant-booking" class="restaurant-booking" data-config="<?= $config ?>">
    <template v-if="success && !error">
        {{ successMessage }}
    </template>

    <template v-else>

        <div>

            <!-- Персональные данные -->

            <label>
                Ваше имя
                <input type="text" v-model="userName" :disabled="submitting" required>
            </label>

            <label>
                Телефон для связи
                <input type="tel" v-model="userPhone" :disabled="submitting" required>
            </label>

            <label>
                Количество гостей
                <input type="number" v-model.number="guestsCount" :disabled="submitting" min="1" required>
            </label>

            <!-- Дата и время -->

            <div class="booking-date-time">
                <label>
                    Дата
                    <input type="date" v-model="bookingDate" :disabled="submitting" @change="loadAvailability" required>
                </label>
                <label>
                    Время
                    <input v-if="timeStep === 1" type="time" v-model="bookingTime" :disabled="submitting" @change="loadAvailability" required>
                    <select v-else v-model="bookingTime" :disabled="submitting" @change="loadAvailability" required>
                        <option value="">Выберите время</option>
                        <option v-for="time in timeOptions" :key="time" :value="time">{{ time }}</option>
                    </select>
                </label>
            </div>

            <p>{{ workingHoursText }} Шаг выбора времени — {{ timeStep }} мин.</p>

            <p v-if="!selected.length">Без выбранного стола продолжительность заявки — 2 часа.</p>

            <p v-if="loadingAvailability">
                Проверяем доступность столиков...
            </p>

            <!-- Выбор зала -->

            <details v-if="halls.length" @toggle="onMapToggle">

                <summary class="piero">
                    Выбрать место
                </summary>

                <label>
                    Зал

                    <select v-model.number="hallId" :disabled="submitting" @change="changeHall">
                        <option :value="0">Не выбирать зал</option>
                        <option v-for="hall in halls" :key="hall.ID" :value="Number(hall.ID)">
                            {{ hall.NAME }}
                        </option>
                    </select>
                </label>

                <div v-if="hallId" class="booking-duration">
                    <p>Длительность при выборе стола:</p>
                    <button v-for="minutes in durationOptions" :key="minutes" type="button"
                        :aria-pressed="durationMinutes === minutes" :disabled="submitting"
                        @click="changeDuration(minutes)">{{ durationLabel(minutes) }}</button>
                </div>

                <!-- Карта зала Konva -->

                <div v-if="hallId" class="booking-map-wrapper">

                    <div class="booking-map-controls">
                        <button type="button" @click="zoomBy(1.2)" aria-label="Приблизить карту">+</button>
                        <button type="button" @click="zoomBy(1 / 1.2)" aria-label="Отдалить карту">−</button>
                        <button type="button" @click="centerMap" aria-label="Отцентровать карту" title="Отцентровать карту">
                            <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">
                                <circle cx="12" cy="12" r="5" fill="none" stroke="currentColor" stroke-width="2"/>
                                <path d="M12 1v5m0 12v5M1 12h5m12 0h5" fill="none" stroke="currentColor" stroke-width="2"/>
                            </svg>
                        </button>
                    </div>

                    <div ref="mapContainer" class="booking-map"></div>

                    <!-- Подсказка при наведении -->

                    <div v-if="hoveredTable" class="booking-map-tooltip" :style="{
                            left: tooltipX + 'px',
                            top: tooltipY + 'px'
                        }">
                        <strong>
                            {{ hoveredTable.NAME }}
                        </strong>

                        <div>
                            Вместимость:
                            {{ hoveredTable.CAPACITY }} мест
                        </div>

                        <div>
                            {{ tableStatus(hoveredTable) }}
                        </div>
                    </div>

                </div>

                <p v-if="mapError" class="booking-map-error">
                    {{ mapError }}
                </p>

                <!-- Легенда -->

                <!-- <div class="booking-map-legend">
                    <span class="legend-free">
                        Свободен
                    </span>

                    <span class="legend-busy">
                        Занят
                    </span>

                    <span class="legend-selected">
                        Выбран
                    </span>

                    <span class="legend-unknown">
                        Не проверен
                    </span>
                </div> -->

                <!-- Информация о выбранном столике -->

                <div v-if="focused" class="booking-table-info">

                    <strong>{{ focused.NAME }}</strong>

                    · {{ focused.CAPACITY }} мест ·

                    {{ tableStatus(focused) }}

                </div>

                <!-- Доступный с клавиатуры список столиков -->

                <!-- <div class="booking-table-list">

                    <button v-for="table in activeTables" :key="table.ID" type="button" :class="tableClass(table)"
                        :aria-pressed="isSelected(table)" :aria-disabled="
                            !availabilityLoaded
                            || loadingAvailability
                            || submitting
                            || isBusy(table)
                        " @click="choose(table)">
                        {{ table.NAME }}
                        · {{ table.CAPACITY }} мест
                        · {{ tableStatus(table) }}
                    </button>

                </div> -->

                <p>
                    Выбрано столиков: {{ selected.length }}
                </p>

            </details>

            <!-- Комментарий -->

            <label>
                Комментарий

                <textarea v-model="comment" :disabled="submitting" maxlength="2000"></textarea>
            </label>

            <p v-if="message" role="status">
                {{ message }}
            </p>

            <!-- Бронирование -->

            <button type="button" :disabled="!canSubmit" @click="submit">
                {{ submitting
                ? 'Бронирование...'
                : 'Забронировать'
                }}
            </button>

        </div>

    </template>
</div>
