<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

\CJSCore::RegisterExt('restaurant_booking_vue', [
    'js' => '/bitrix/js/restaurant.booking/vue.min.js',
]);
\CJSCore::Init(['restaurant_booking_vue']);

$data = [
    'halls' => $arResult['HALLS'],
    'authorized' => $arResult['AUTHORIZED'],
    'loginUrl' => $arResult['LOGIN_URL'],
    'endpoint' => $this->getComponent()->getPath() . '/ajax.php',
    'sessid' => bitrix_sessid(),
];

$config = htmlspecialcharsbx(json_encode(
    $data,
    JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
));

?>

<div id="restaurant-booking" class="restaurant-booking" data-config="<?= $config ?>">
    <template v-if="success && !error">
        Бронь успешно создана
    </template>
    <template v-else>
        <div v-if="!halls.length">Нет доступных залов.</div>

        <div v-else>
            <!-- Персональный данные -->
            <label>
                Ваше имя
                <input type="text" v-model="userName" :disabled="submitting" required>
            </label>

            <label>
                Телефон для связи
                <input type="phone" v-model="userPhone" :disabled="submitting" required>
            </label>

            <label>
                Количество гостей
                <input type="number" v-model="guestsCount" :disabled="submitting" required>
            </label>

            <!-- Дата и время -->
            <label>
                Дата и время
                <input type="datetime-local" v-model="startAt" :disabled="submitting" @change="loadAvailability" required>
            </label>

            <p>Продолжительность брони: 2 часа.</p>
            <p v-if="loadingAvailability">Проверяем доступность столиков...</p>

            <!-- Выбор зала -->
            <details class="">
                <label>
                    Зал
                    <select v-model.number="hallId" :disabled="submitting" @change="changeHall">
                        <option v-for="hall in halls" :key="hall.ID" :value="Number(hall.ID)">
                            {{ hall.NAME }}
                        </option>
                    </select>
                </label>

                <!-- Схема зала -->
                <summary class=" piero">Выбрать место</summary>
                <svg class="restaurant-booking-map" viewBox="0 0 100 100" role="group" aria-label="Схема зала">
                    <rect x="0" y="0" width="100" height="100" fill="#f8f5ef" />

                    <g v-for="table in activeTables" :key="table.ID" :aria-label="'Столик ' + table.NAME"
                        :aria-pressed="isSelected(table)"
                        :aria-disabled="!availabilityLoaded || loadingAvailability || submitting || isBusy(table)"
                        role="button" tabindex="0" @click="choose(table)" @keydown.enter.prevent="choose(table)"
                        @keydown.space.prevent="choose(table)">

                        <circle :cx="Number(table.POS_X)" :cy="Number(table.POS_Y)" r="7" :class="tableClass(table)" />

                        <text :x="Number(table.POS_X)" :y="Number(table.POS_Y) + 1" text-anchor="middle"
                            dominant-baseline="middle">
                            {{ table.NAME }}
                        </text>
                    </g>
                </svg>

                <!-- Информация о столике -->
                <div v-if="focused">
                    <strong>{{ focused.NAME }}</strong> · {{ focused.CAPACITY }} мест ·
                    <span v-if="!availabilityLoaded">Доступность не проверена</span>
                    <span v-else-if="isBusy(focused)">Занят</span>
                    <span v-else-if="isSelected(focused)">Выбран</span>
                    <span v-else>Свободен</span>
                </div>

                <p>Выбрано столиков: {{ selected.length }}</p>
            </details>

            <!-- Комментарий -->
            <label>
                Комментарий
                <textarea v-model="comment" :disabled="submitting" maxlength="2000"></textarea>
            </label>

            <p v-if="message" role="status">{{ message }}</p>

            <!-- Бронирование -->
            <a v-if="!authorized" :href="loginUrl">Войти для бронирования</a>

            <button v-else type="button"
                :disabled="submitting || loadingAvailability || !availabilityLoaded || !hallId || !startAt || !selected.length"
                @click="submit">
                {{ submitting ? 'Бронирование...' : 'Забронировать' }}
            </button>
        </div>
    </template>

</div>