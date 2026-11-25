<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) die();

\CJSCore::RegisterExt('restaurant_booking_vue', array('js' => '/bitrix/js/restaurant.booking/vue.min.js'));
\CJSCore::Init(array('restaurant_booking_vue'));
$data = array(
    'halls' => $arResult['HALLS'],
    'authorized' => $arResult['AUTHORIZED'],
    'loginUrl' => $arResult['LOGIN_URL'],
    'endpoint' => $this->getComponent()->getPath() . '/ajax.php',
    'sessid' => bitrix_sessid(),
);
?>
<div id="restaurant-booking" class="restaurant-booking" data-config="<?=htmlspecialcharsbx(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT))?>">
    <div v-if="!halls.length">Нет доступных залов.</div>
    <div v-else>
        <label>Зал
            <select v-model.number="hallId" @change="changeHall">
                <option v-for="hall in halls" :key="hall.ID" :value="Number(hall.ID)">{{ hall.NAME }}</option>
            </select>
        </label>
        <label>Дата и время начала
            <input type="datetime-local" v-model="startAt" @change="loadAvailability">
        </label>
        <p>Продолжительность брони: 2 часа.</p>
        <svg class="restaurant-booking-map" viewBox="0 0 100 100" role="img" aria-label="Схема зала">
            <rect x="0" y="0" width="100" height="100" fill="#f8f5ef"></rect>
            <g v-for="table in activeTables" :key="table.ID" @click="choose(table)" tabindex="0" @keydown.enter="choose(table)" :aria-label="'Столик ' + table.NAME" role="button">
                <circle :cx="Number(table.POS_X)" :cy="Number(table.POS_Y)" r="7" :class="tableClass(table)"></circle>
                <text :x="Number(table.POS_X)" :y="Number(table.POS_Y) + 1" text-anchor="middle" dominant-baseline="middle">{{ table.NAME }}</text>
            </g>
        </svg>
        <div v-if="focused">
            <strong>{{ focused.NAME }}</strong> · {{ focused.CAPACITY }} мест · {{ isBusy(focused) ? 'занят' : 'свободен' }}
        </div>
        <p>Выбрано столиков: {{ selected.length }}</p>
        <label>Комментарий
            <textarea v-model="comment" maxlength="2000"></textarea>
        </label>
        <p v-if="message" role="status">{{ message }}</p>
        <a v-if="!authorized" :href="loginUrl">Войти для бронирования</a>
        <button v-else type="button" :disabled="submitting || loadingAvailability || !selected.length || !startAt" @click="submit">Забронировать</button>
    </div>
</div>

