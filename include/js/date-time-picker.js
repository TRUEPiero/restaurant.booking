(function () {
    'use strict';

    if (typeof Vue === 'undefined') return;

    const locale = document.documentElement.lang === 'en' ? 'en-US' : 'ru-RU';
    const weekdays = locale === 'en-US' ? ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su']
        : ['пн', 'вт', 'ср', 'чт', 'пт', 'сб', 'вс'];
    const labels = locale === 'en-US'
        ? {previous: 'Previous month', next: 'Next month', time: 'Choose time'}
        : {previous: 'Предыдущий месяц', next: 'Следующий месяц', time: 'Выбрать время'};
    const timeOptions = Array.from({length: 144}, (_, index) =>
        String(Math.floor(index / 6)).padStart(2, '0') + ':' + String(index % 6 * 10).padStart(2, '0'));

    Vue.component('rb-date-picker', {
        props: {
            value: {type: String, default: ''},
            disabled: Boolean,
            minDate: {type: String, default: ''},
            isDateAvailable: {type: Function, default: null},
            placeholder: {type: String, default: '—'}
        },
        data() {
            const date = /^\d{4}-\d{2}-\d{2}$/.test(this.value) ? new Date(this.value + 'T12:00:00') : new Date();
            return {open: false, year: date.getFullYear(), month: date.getMonth(), weekdays};
        },
        computed: {
            label() {
                if (!this.value || !/^\d{4}-\d{2}-\d{2}$/.test(this.value)) return this.placeholder;
                return new Intl.DateTimeFormat(locale, {day: 'numeric', month: 'long', year: 'numeric'})
                    .format(new Date(this.value + 'T12:00:00'));
            },
            monthLabel() {
                return new Intl.DateTimeFormat(locale, {month: 'long', year: 'numeric'})
                    .format(new Date(this.year, this.month, 1));
            },
            blanks() {
                return (new Date(this.year, this.month, 1).getDay() + 6) % 7;
            },
            days() {
                return new Date(this.year, this.month + 1, 0).getDate();
            },
            canGoPreviousMonth() {
                return !this.minDate || new Date(this.year, this.month, 1) > new Date(this.minDate.slice(0, 7) + '-01T12:00:00');
            },
            today() {
                const now = new Date();
                return [now.getFullYear(), String(now.getMonth() + 1).padStart(2, '0'),
                    String(now.getDate()).padStart(2, '0')].join('-');
            }
        },
        mounted() { document.addEventListener('mousedown', this.onOutsideClick); },
        beforeDestroy() { document.removeEventListener('mousedown', this.onOutsideClick); },
        methods: {
            onOutsideClick(event) { if (!this.$el.contains(event.target)) this.open = false; },
            dateKey(day) {
                return [this.year, String(this.month + 1).padStart(2, '0'), String(day).padStart(2, '0')].join('-');
            },
            isAvailable(day) {
                const key = this.dateKey(day);
                return (!this.minDate || key >= this.minDate) && (!this.isDateAvailable || this.isDateAvailable(key));
            },
            moveMonth(offset) {
                if (offset < 0 && !this.canGoPreviousMonth) return;
                const date = new Date(this.year, this.month + offset, 1);
                this.year = date.getFullYear();
                this.month = date.getMonth();
            },
            choose(day) {
                if (!this.isAvailable(day)) return;
                const value = this.dateKey(day);
                this.$emit('input', value);
                this.$nextTick(() => this.$emit('change', value));
                this.open = false;
            },
            toggle() {
                if (this.disabled) return;
                if (!this.open && this.value) {
                    const date = new Date(this.value + 'T12:00:00');
                    if (!Number.isNaN(date.getTime())) {
                        this.year = date.getFullYear();
                        this.month = date.getMonth();
                    }
                }
                this.open = !this.open;
            }
        },
        template: `<span class="rb-picker rb-date-picker">
            <button type="button" class="rb-picker-trigger" :disabled="disabled" :aria-expanded="String(open)"
                @click.prevent.stop="toggle">
                <span>{{ label }}</span><span class="rb-picker-chevron" aria-hidden="true"></span>
            </button>
            <span v-if="open" class="rb-picker-popover rb-picker-calendar" @keydown.esc.stop="open = false">
                <span class="rb-picker-calendar-head">
                    <button type="button" aria-label="${labels.previous}" :disabled="!canGoPreviousMonth" @click="moveMonth(-1)">‹</button>
                    <strong>{{ monthLabel }}</strong>
                    <button type="button" aria-label="${labels.next}" @click="moveMonth(1)">›</button>
                </span>
                <span class="rb-picker-calendar-grid">
                    <small v-for="(weekday, index) in weekdays" :key="index">{{ weekday }}</small>
                    <i v-for="blank in blanks" :key="'blank-' + blank"></i>
                    <button v-for="day in days" :key="day" type="button" :disabled="!isAvailable(day)"
                        :class="{'is-selected': value === dateKey(day), 'is-today': today === dateKey(day)}"
                        @click="choose(day)">{{ day }}</button>
                </span>
            </span>
        </span>`
    });

    Vue.component('rb-time-picker', {
        props: {
            value: {type: String, default: ''}, disabled: Boolean, required: Boolean,
            options: {type: Array, default: () => timeOptions},
            readOnly: Boolean, placeholder: {type: String, default: 'HH:MM'},
            emptyText: {type: String, default: ''}
        },
        data() { return {open: false, text: this.value}; },
        watch: {value(value) { if (value !== this.text) this.text = value; }},
        mounted() { document.addEventListener('mousedown', this.onOutsideClick); },
        beforeDestroy() { document.removeEventListener('mousedown', this.onOutsideClick); },
        methods: {
            onOutsideClick(event) { if (!this.$el.contains(event.target)) this.close(); },
            show() {
                if (this.disabled) return;
                this.open = true;
                this.$nextTick(() => {
                    const list = this.$refs.options;
                    if (!list) return;
                    const index = Math.max(0, this.options.indexOf(this.text));
                    const option = list.children[index];
                    if (option) list.scrollTop = Math.max(0, option.offsetTop - 75);
                });
            },
            close() { this.open = false; },
            change(event) {
                this.text = event.target.value;
                this.$emit('input', this.text);
            },
            commit() { this.$emit('change', this.text); },
            choose(time) {
                this.text = time;
                this.$emit('input', time);
                this.$nextTick(() => this.$emit('change', time));
                this.close();
            }
        },
        template: `<span class="rb-picker rb-time-picker">
            <span class="rb-picker-input-wrap">
                <input type="text" :value="text" :disabled="disabled" :required="required" :readonly="readOnly"
                    pattern="(?:[01][0-9]|2[0-3]):[0-5][0-9]" maxlength="5" inputmode="numeric"
                    :placeholder="placeholder" autocomplete="off" @focus="show" @click="show" @input="change" @change="commit" @keydown.esc.stop="close">
                <button type="button" class="rb-picker-arrow" :disabled="disabled" :aria-expanded="String(open)"
                    aria-label="${labels.time}" @mousedown.prevent="open ? close() : show()"><span class="rb-picker-chevron"></span></button>
            </span>
            <span v-if="open" ref="options" class="rb-picker-popover rb-picker-times" role="group">
                <button v-for="time in options" :key="time" type="button" :class="{'is-selected': time === text}"
                    @mousedown.prevent="choose(time)">{{ time }}</button>
                <span v-if="!options.length">{{ emptyText }}</span>
            </span>
        </span>`
    });

    Vue.component('rb-date-time-picker', {
        props: {value: {type: String, default: ''}, name: {type: String, default: ''}, disabled: Boolean, required: Boolean},
        data() { return {date: this.value.slice(0, 10), time: this.value.slice(11, 16)}; },
        watch: {
            value(value) {
                if (value === this.date + 'T' + this.time || (value === '' && (!this.date || !this.time))) return;
                this.date = value.slice(0, 10);
                this.time = value.slice(11, 16);
            }
        },
        methods: {
            updateDate(value) { this.date = value; this.emitValue(); },
            updateTime(value) { this.time = value; this.emitValue(); },
            emitValue() { this.$emit('input', this.date && this.time ? this.date + 'T' + this.time : ''); },
            commit() {
                if (this.date && /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(this.time)) {
                    this.$nextTick(() => this.$emit('change', this.date + 'T' + this.time));
                }
            }
        },
        template: `<span class="rb-picker-datetime">
            <rb-date-picker :value="date" :disabled="disabled" @input="updateDate" @change="commit"></rb-date-picker>
            <rb-time-picker :value="time" :disabled="disabled" :required="required" @input="updateTime" @change="commit"></rb-time-picker>
            <input v-if="name" type="hidden" :name="name" :value="value">
        </span>`
    });

})();
