(function () {
    const profile = {
        props: {table: Object},
        template: `
            <div class="booking-profile">
                <span v-for="(label, id) in table.FEATURES" :key="id">{{ label }}</span>
                <div v-if="table.PHOTOS && table.PHOTOS.length">
                    <a v-for="url in table.PHOTOS" :key="url" :href="url" target="_blank" rel="noopener">
                        <img loading="lazy" :src="url" :alt="table.NAME">
                    </a>
                </div>
                <strong v-if="table.ZONE">{{ table.ZONE }}</strong>
                <div v-if="table.ZONE_PHOTOS && table.ZONE_PHOTOS.length">
                    <a v-for="url in table.ZONE_PHOTOS" :key="url" :href="url" target="_blank" rel="noopener">
                        <img loading="lazy" :src="url" :alt="table.ZONE">
                    </a>
                </div>
            </div>`
    };

    const localized = {
        props: {messages: Object},
        methods: {
            t(key) {
                return this.messages[key];
            }
        }
    };

    function model(prop, event) {
        return {
            get() {
                return this[prop];
            },
            set(value) {
                this.$emit(event, value);
            }
        };
    }

    window.RestaurantBookingFields = {
        'rb-contact-fields': {
            mixins: [localized],
            props: {name: String, phone: String, guests: [Number, String], fieldErrors: Object, submitting: Boolean},
            computed: {
                userName: model('name', 'update-name'),
                userPhone: model('phone', 'update-phone'),
                guestsCount: model('guests', 'update-guests')
            },
            template: `
                <div>
                    <div class="booking-field" :class="{'is-invalid': fieldErrors.name}">
                        <label for="booking-name">{{ t('NAME') }}</label>
                        <input id="booking-name" v-model.trim="userName" type="text" autocomplete="name" maxlength="255"
                            :disabled="submitting" :aria-invalid="Boolean(fieldErrors.name)" aria-describedby="booking-name-error"
                            @blur="$emit('validate', 'name')" @input="$emit('clear', 'name')">
                        <small v-if="fieldErrors.name" id="booking-name-error" class="booking-field__error">{{ fieldErrors.name }}</small>
                    </div>
                    <div class="booking-field" :class="{'is-invalid': fieldErrors.phone}">
                        <label for="booking-phone">{{ t('PHONE') }}</label>
                        <input id="booking-phone" v-model.trim="userPhone" type="tel" autocomplete="tel" inputmode="tel"
                            :disabled="submitting" :aria-invalid="Boolean(fieldErrors.phone)" aria-describedby="booking-phone-error"
                            @blur="$emit('validate', 'phone')" @input="$emit('clear', 'phone')">
                        <small v-if="fieldErrors.phone" id="booking-phone-error" class="booking-field__error">{{ fieldErrors.phone }}</small>
                    </div>
                    <div class="booking-field" :class="{'is-invalid': fieldErrors.guests}">
                        <label for="booking-guests">{{ t('GUESTS') }}</label>
                        <input id="booking-guests" v-model.number="guestsCount" type="number" min="1" max="1000"
                            :disabled="submitting" :aria-invalid="Boolean(fieldErrors.guests)" aria-describedby="booking-guests-error"
                            @blur="$emit('validate', 'guests')" @input="$emit('clear', 'guests')">
                        <small v-if="fieldErrors.guests" id="booking-guests-error" class="booking-field__error">{{ fieldErrors.guests }}</small>
                    </div>
                </div>
            `
        },

        'rb-comment-field': {
            mixins: [localized],
            props: {value: String, rows: Number, submitting: Boolean},
            computed: {
                comment: model('value', 'input')
            },
            template: `
                <div class="booking-field">
                    <label for="booking-comment">{{ t('COMMENT') }}</label>
                    <textarea id="booking-comment" v-model="comment" :disabled="submitting" maxlength="2000" :rows="rows"
                        :placeholder="t('COMMENT_HINT')"></textarea>
                </div>
            `
        },

        'rb-visit-fields': {
            mixins: [localized],
            props: {
                date: String, time: String, minDate: String, hasAvailableTime: Function,
                timeOptions: Array, fieldErrors: Object, submitting: Boolean
            },
            computed: {
                bookingDate: model('date', 'update-date'),
                bookingTime: model('time', 'update-time')
            },
            methods: {
                showTime() {
                    this.$refs.bookingTimePicker.show();
                }
            },
            template: `
                <div>
                    <div class="booking-field" :class="{'is-invalid': fieldErrors.date}">
                        <label id="booking-date-label">{{ t('DATE') }}</label>
                        <rb-date-picker v-model="bookingDate" :disabled="submitting" :min-date="minDate"
                            :is-date-available="hasAvailableTime" :placeholder="t('SELECT_DATE')" @change="$emit('select-date', $event)"></rb-date-picker>
                        <small v-if="fieldErrors.date" id="booking-date-error" class="booking-field__error">{{ fieldErrors.date }}</small>
                    </div>
                    <div class="booking-field" :class="{'is-invalid': fieldErrors.time}">
                        <label id="booking-time-label">{{ t('TIME') }}</label>
                        <rb-time-picker ref="bookingTimePicker" v-model="bookingTime" :options="timeOptions"
                            :disabled="submitting || !bookingDate" :placeholder="t('SELECT_TIME')" :empty-text="t('NO_SLOTS')"
                            read-only @change="$emit('select-time', $event)"></rb-time-picker>
                        <small v-if="fieldErrors.time" id="booking-time-error" class="booking-field__error">{{ fieldErrors.time }}</small>
                    </div>
                </div>
            `
        },

        'rb-hall-selector': {
            mixins: [localized],
            props: {value: Number, halls: Array, allowEmpty: Boolean, submitting: Boolean},
            computed: {
                hallId: model('value', 'input')
            },
            template: `
                <div class="booking-field">
                    <label for="booking-hall">{{ t('HALL') }}</label>
                    <select id="booking-hall" v-model.number="hallId" :disabled="submitting" @change="$emit('change')">
                        <option v-if="allowEmpty" :value="0">{{ t('NO_HALL') }}</option>
                        <option v-for="hall in halls" :key="hall.ID" :value="Number(hall.ID)">{{ hall.NAME }}</option>
                    </select>
                </div>
            `
        },

        'rb-duration-picker': {
            mixins: [localized],
            props: {durationMinutes: Number, durationOptions: Array, durationLabel: Function, submitting: Boolean},
            template: `
                <div class="booking-duration">
                    <span class="booking-duration__label">{{ t('DURATION') }}</span>
                    <div class="booking-duration__options" role="group" :aria-label="t('DURATION')">
                        <button v-for="minutes in durationOptions" :key="minutes" type="button"
                            :aria-pressed="durationMinutes === minutes" :disabled="submitting"
                            @click="$emit('select', minutes)">{{ durationLabel(minutes) }}</button>
                    </div>
                </div>
            `
        },

        'rb-feature-filter': {
            mixins: [localized],
            props: {options: Object, selected: Array, empty: Boolean, reset: Boolean, disabled: Boolean},
            methods: {
                toggle(id) {
                    this.$emit('filter', this.selected.includes(id)
                        ? this.selected.filter(key => key !== id) : [...this.selected, id]);
                }
            },
            template: `
                <div class="booking-features" v-if="Object.keys(options).length" role="group" :aria-label="t('FEATURES')">
                    <button type="button" v-for="(label, id) in options" :key="id" :disabled="disabled"
                        :aria-pressed="selected.includes(id)" @click="toggle(id)">{{ label }}</button>
                    <button v-if="selected.length" type="button" :disabled="disabled" @click="$emit('filter', [])">{{ t('CLEAR_FILTER') }}</button>
                    <small v-if="reset" role="status">{{ t('FILTER_RESET') }}</small>
                    <small v-if="empty" role="status">{{ t('NO_MATCHES') }}</small>
                </div>`
        },
        'rb-table-profile': profile,
        'rb-table-list': {
            components: {'rb-table-profile': profile},
            mixins: [localized],
            props: {rows: Array, focused: Object, submitting: Boolean},
            template: `
                <div class="booking-table-list-wrapper">
                    <div class="booking-table-list" role="group" :aria-label="t('TABLES_LIST')">
                        <button v-for="row in rows" :key="row.table.ID" type="button" :class="row.classes"
                            :aria-pressed="row.selected" :disabled="submitting" @click="$emit('choose', row.table)">
                            {{ row.table.NAME }} · {{ row.table.CAPACITY }} {{ row.seats }} · {{ row.status }}
                            <span v-if="row.closed" class="booking-table-list__period">
                                <span v-for="(interval, index) in row.closedPeriods" :key="index">{{ interval }}</span>
                            </span>
                            <span v-if="row.busy" class="booking-table-list__period">
                                <span v-for="(interval, index) in row.busyPeriods" :key="index">{{ interval }}</span>
                            </span>
                        </button>
                    </div>
                    <div v-if="focused" class="booking-list-info" role="status">
                        <button type="button" class="booking-table-dialog__close" :aria-label="t('CLOSE')" @click="$emit('close')">\u00d7</button>
                        <strong>{{ focused.table.NAME }}</strong>
                        <rb-table-profile :table="focused.table"></rb-table-profile>
                        <span>{{ t('CAPACITY') }}: {{ focused.table.CAPACITY }} {{ focused.seats }}</span>
                        <span>{{ focused.status }}</span>
                        <div v-if="focused.closed" class="booking-table-dialog__period">
                            <small>{{ t('CLOSED_PERIOD') }}</small>
                            <span v-for="(interval, index) in focused.closedPeriods" :key="index">{{ interval }}</span>
                        </div>
                        <div v-if="focused.busy || focused.waitlist" class="booking-table-dialog__period">
                            <small>{{ t('BUSY_PERIOD') }}</small>
                            <span v-for="(interval, index) in focused.busyPeriods" :key="index">{{ interval }}</span>
                        </div>
                        <div v-if="focused.waitlist" class="booking-table-dialog__waitlist">
                            <button type="button" class="booking-waitlist-button" :disabled="submitting" @click="$emit('waitlist', focused.table)">{{ t('WAITLIST_ACTION') }}</button>
                            <small>{{ t('WAITLIST_HINT') }}</small>
                        </div>
                    </div>
                </div>
            `
        },

        'rb-notification': {
            mixins: [localized],
            props: {notice: Object},
            template: `
                <div class="booking-notice" :class="'booking-notice--' + notice.type" :role="notice.type === 'error' ? 'alert' : 'status'">
                    <span class="booking-notice__icon" aria-hidden="true">{{ notice.type === 'error' ? '!' : '\u2713' }}</span>
                    <span>{{ notice.text }}</span>
                    <button type="button" class="booking-notice__close" :aria-label="t('CLOSE')" @click="$emit('close')">\u00d7</button>
                </div>
            `
        }
    };
})();
