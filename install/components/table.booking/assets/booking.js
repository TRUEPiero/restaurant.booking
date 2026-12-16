function initializeRestaurantBooking() {
    document.querySelectorAll('.restaurant-booking[data-config]').forEach(mountRestaurantBooking);
}

function mountRestaurantBooking(root) {

    if (!root || root.__vue__ || !window.Vue) {
        return;
    }

    const config = JSON.parse(root.getAttribute('data-config'));
    const serverToday = new Date(Date.now() + config.serverUtcOffsetMinutes * 60000)
        .toISOString().slice(0, 10);

    new Vue({
        el: root,
        components: {...window.RestaurantBookingFields, 'rb-hall-map': window.RestaurantHallMap},

        data: {
            // Конфигурация
            halls: config.halls || [],
            filters: [],
            filterReset: false,
            endpoint: config.endpoint,
            restaurantId: config.restaurantId,
            restaurantContext: config.restaurantContext,
            sessid: config.sessid,
            bookingSettings: config.bookingSettings,
            t: config.messages,
            locale: config.locale === 'en' ? 'en-US' : 'ru-RU',
            language: config.locale,
            serverUtcOffsetMinutes: config.serverUtcOffsetMinutes,

            // Параметры бронирования
            hallId: Number(config.defaultHallId || 0),
            mapModal: Boolean(config.mapModal),
            bookingDialogOpen: false,
            bookingAction: 'booking',
            placeView: 'map',
            mobilePanel: 'form',

            bookingDate: config.mapModal ? serverToday : '',
            bookingTime: '',
            userName: config.userName || '',
            userPhone: config.userPhone || '',
            comment: '',
            guestsCount: 0,
            durationMinutes: 120,
            fieldErrors: {},
            notice: {type: '', text: ''},

            // Состояние столиков
            busy: [],
            busyIntervals: {},
            closed: [],
            closedIntervals: {},
            selected: [],
            focused: null,

            // Состояние карты
            mapError: '',

            // Состояние интерфейса
            submitting: false,
            loadingAvailability: false,
            availabilityLoaded: false,
            availabilityRequest: 0,

            success: false
        },

        computed: {
            formattedDate() {
                if (!this.bookingDate) return '';
                return this.dateFromKey(this.bookingDate).toLocaleDateString(this.locale, {
                    day: 'numeric', month: 'long', year: 'numeric'
                });
            },

            features() {
                return Object.assign({}, ...this.activeTables.map(table => table.FEATURES || {}));
            },

            matchingTables() {
                return this.activeTables.filter(this.matchesFeatures);
            },

            mapTables() {
                return this.activeTables.map(table => {
                    const busy = this.isBusy(table) && !this.isClosed(table);
                    return {
                        key: this.mapKey(table), id: Number(table.ID), code: table.CODE, name: table.NAME,
                        filtered: !this.matchesFeatures(table),
                        source: table, enabled: this.matchesFeatures(table) && this.canChoose(table), colors: this.getTableColors(table),
                        selected: !this.mapModal && this.isSelected(table),
                        state: busy ? 'busy' : '',
                        until: busy && this.availabilityLoaded && !this.loadingAvailability ? this.busyUntil(table) : ''
                    };
                });
            },
            capacityWarning() {
                return this.bookingSettings.CAPACITY_MODE !== 'off' && this.selectedTables.length > 0
                    && this.selectedTables.reduce((sum, table) => sum + Number(table.CAPACITY), 0) < this.guestsCount;
            },
            selectedTables() {
                return this.activeTables.filter(table => this.selected.includes(Number(table.ID)));
            },

            startAt() {
                return this.bookingDate && this.bookingTime
                    ? `${this.bookingDate}T${this.bookingTime}`
                    : '';
            },

            timeStep() {
                return Number(this.bookingSettings.TIME_STEP);
            },

            calendarExceptions() {
                return Object.fromEntries((this.bookingSettings.DATE_EXCEPTIONS || [])
                    .map(exception => [exception.DATE, exception]));
            },

            durationOptions() {
                const options = Array.from({length: 10}, (_, index) => (index + 1) * 30);
                if (!this.startAt || !this.selected.length || !this.availabilityLoaded) {
                    return options;
                }
                return options.filter(minutes => this.isIntervalAllowed(this.bookingDate, this.bookingTime, minutes)
                    && this.areSelectedTablesAvailable(this.bookingDate, this.bookingTime, minutes));
            },

            timeOptions() {
                if (!this.bookingDate) {
                    return [];
                }
                return Array.from({length: 1440 / this.timeStep}, (_, index) => {
                    const minutes = index * this.timeStep;
                    const value = `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`;
                    return value;
                }).filter(value => this.isIntervalAllowed(
                    this.bookingDate, value, this.selected.length && !this.mapModal ? this.durationMinutes : 30
                ) && (this.mapModal || this.areSelectedTablesAvailable(this.bookingDate, value)));
            },

            workingHoursText() {
                if (this.bookingSettings.ALL_DAY === 'Y') {
                    return this.t.ALL_DAY;
                }
                const start = this.bookingSettings.OPEN_TIME;
                const end = this.bookingSettings.CLOSE_TIME;
                const nextDay = end < start ? this.t.NEXT_DAY : '';
                return this.t.SCHEDULE.replace('%s', start).replace('%s', end).replace('%s', nextDay);
            },

            /**
             * Текущий зал.
             */
            hall() {
                return this.halls.find(
                    hall => Number(hall.ID) === Number(this.hallId)
                );
            },

            /**
             * Активные столики текущего зала.
             */
            activeTables() {
                if (!this.hall) {
                    return [];
                }

                return (this.hall.TABLES || []).filter(
                    table => table.ACTIVE === 'Y'
                );
            },

            tableRows() {
                return this.matchingTables.map(this.tableRow);
            },

            focusedRow() {
                return this.focused && this.tableRows.find(row => row.table.ID === this.focused.ID);
            },

            bookingHallId() {
                const table = this.activeTables.find(item => this.selected.includes(Number(item.ID)));
                return table ? Number(table.HALL_ID) : this.hallId;
            },

            submitHint() {
                if (!this.userName.trim()) {
                    return this.t.NAME_ERROR;
                }
                if (!this.userPhone.trim()) {
                    return this.t.PHONE_ERROR;
                }
                if (!Number(this.guestsCount)) {
                    return this.t.GUESTS_ERROR;
                }
                if (!this.bookingDate) {
                    return this.t.DATE_ERROR;
                }
                if (!this.bookingTime || !this.isIntervalAllowed(this.bookingDate, this.bookingTime)
                    || !this.areSelectedTablesAvailable(this.bookingDate, this.bookingTime)) {
                    return this.t.TIME_ERROR;
                }
                if (this.selected.length && (!this.availabilityLoaded || this.loadingAvailability)) {
                    return this.t.AVAILABILITY_ERROR;
                }
                if (this.mapModal && !this.selected.length) {
                    return this.t.TABLE_REQUIRED;
                }
                return '';
            }
        },


        watch: {
            hallId() {
                this.filters = [];
                this.filterReset = false;
            }
        },

        mounted() {
            this.onKeyDown = event => {
                if (event.key !== 'Escape') {
                    return;
                }
                if (this.mapModal && this.bookingDialogOpen) {
                    this.closeTableForm();
                    return;
                }
                this.closeTableDialog();
            };
            document.addEventListener('keydown', this.onKeyDown);

            if (this.mapModal) {
                this.bookingTime = this.timeOptions[0] || '';
                this.loadAvailability();
            }

        },

        beforeDestroy() {
            this.availabilityRequest++;

            document.removeEventListener('keydown', this.onKeyDown);

        },

        methods: {
            matchesFeatures(table) {
                return this.filters.every(id => Object.prototype.hasOwnProperty.call(table.FEATURES || {}, id));
            },

            setFilters(ids) {
                this.filters = ids;
                const keep = this.selected.filter(id => this.matchingTables.some(table => Number(table.ID) === id));
                this.filterReset = keep.length !== this.selected.length;
                if (this.focused && !this.matchesFeatures(this.focused)) this.focused = null;
                if (this.filterReset) {
                    this.selected = keep;
                    this.fitDuration();
                }
            },
            ...window.RestaurantBookingAvailability,
            ...window.RestaurantBookingRequests,
            ...window.RestaurantBookingDialog,
            ...window.RestaurantBookingSubmission,
            showMobilePanel(panel) {
                this.mobilePanel = panel;
            },

            selectDate(key) {
                this.bookingDate = key;
                this.bookingTime = '';
                this.clearFieldError('date');
                this.loadAvailability();
                this.$nextTick(() => {
                    if (this.$refs.visitFields) this.$refs.visitFields.showTime();
                });
            },

            selectTime(time) {
                if (!this.timeOptions.includes(time)) {
                    return;
                }
                this.bookingTime = time;
                this.clearFieldError('time');
                this.loadAvailability();
            },

            seatLabel(capacity) {
                const count = Number(capacity);
                if (this.locale !== 'ru-RU') {
                    return count === 1 ? this.t.SEAT_ONE : this.t.SEAT_MANY;
                }
                if (count % 10 === 1 && count % 100 !== 11) {
                    return this.t.SEAT_ONE;
                }
                if ([2, 3, 4].includes(count % 10) && ![12, 13, 14].includes(count % 100)) {
                    return this.t.SEAT_FEW;
                }
                return this.t.SEAT_MANY;
            },

            busyUntil(table) {
                const intervals = this.tableBusyIntervals(table);
                const interval = intervals.find(item =>
                    item.start_at <= this.startAt && item.end_at > this.startAt
                ) || intervals[0];
                if (!interval) {
                    return '';
                }
                const end = interval.end_at;
                const time = end.slice(11, 16);
                return end.slice(0, 10) === this.bookingDate
                    ? time : `${end.slice(8, 10)}.${end.slice(5, 7)} ${time}`;
            },

            /**
             * Цвет столика в зависимости от состояния.
             */
            getTableColors(table) {
                if (this.isClosed(table)) {
                    return {fill: '#e5e7eb', stroke: '#64748b'};
                }
                // Занят.
                if (this.isBusy(table)) {
                    return {
                        fill: null,
                        stroke: '#dc2626'
                    };
                }

                // Выбран.
                if (this.isSelected(table) && !this.mapModal) {
                    return {
                        fill: '#bfdbfe',
                        stroke: '#2563eb'
                    };
                }

                // Доступность ещё не проверена.
                if (
                    !this.availabilityLoaded ||
                    this.loadingAvailability
                ) {
                    return {
                        fill: '#e5e7eb',
                        stroke: '#9ca3af'
                    };
                }

                // Свободен.
                return {
                    fill: '#dcfce7',
                    stroke: '#16a34a'
                };
            },

            /**
             * Текстовый статус столика.
             */
            tableStatus(table) {
                if (this.loadingAvailability) {
                    return this.t.TABLE_CHECKING;
                }

                if (!this.startAt) {
                    return this.t.CHOOSE_DATETIME;
                }

                if (!this.availabilityLoaded) {
                    return this.t.TABLE_UNKNOWN;
                }

                if (this.isClosed(table)) {
                    return this.t.TABLE_CLOSED;
                }

                if (this.isBusy(table)) {
                    return this.t.TABLE_BUSY;
                }

                if (this.isSelected(table)) {
                    return this.t.TABLE_SELECTED;
                }

                return this.t.TABLE_FREE;
            },

            changeDuration(minutes) {
                this.durationMinutes = minutes;
                if (this.bookingTime && (!this.isIntervalAllowed(this.bookingDate, this.bookingTime,
                    this.selected.length ? minutes : 120)
                    || (!this.mapModal && !this.areSelectedTablesAvailable(this.bookingDate, this.bookingTime)))) {
                    this.bookingTime = '';
                    this.$set(this.fieldErrors, 'time', this.t.TIME_ERROR);
                }
                return this.loadAvailability();
            },

            durationLabel(minutes) {
                const hours = Math.floor(minutes / 60);
                const halfHour = minutes % 60;
                return hours ? `${hours} ${this.t.HOUR}${halfHour ? ` 30 ${this.t.MINUTE}` : ''}` : `30 ${this.t.MINUTE}`;
            },

            formatBusyInterval(interval) {
                const startDate = interval.start_at.slice(0, 10);
                const endDate = interval.end_at.slice(0, 10);
                const startTime = interval.start_at.slice(11, 16);
                const endTime = interval.end_at.slice(11, 16);
                if (startDate === endDate) {
                    return `${startTime}–${endTime}`;
                }

                const dateFormat = new Intl.DateTimeFormat(this.locale, {day: '2-digit', month: '2-digit'});
                const startLabel = dateFormat.format(this.dateFromKey(startDate));
                const endLabel = dateFormat.format(this.dateFromKey(endDate));
                return `${startLabel} ${startTime} – ${endLabel} ${endTime}`;
            },

            /**
             * Проверка выбора столика.
             */
            isSelected(table) {
                return this.selected.includes(Number(table.ID));
            },

            /**
             * Можно ли выбрать столик.
             */
            canChoose(table) {
                return Boolean(
                    table &&
                    table.ACTIVE === 'Y' &&
                    !this.submitting &&
                    (!this.availabilityLoaded || (!this.isBusy(table) && !this.isClosed(table)))
                );
            },

            /**
             * CSS-класс для HTML-списка столиков.
             */
            tableRow(table) {
                return {
                    table,
                    classes: this.tableClass(table),
                    selected: this.isSelected(table),
                    seats: this.seatLabel(table.CAPACITY),
                    status: this.tableStatus(table),
                    closed: this.isClosed(table),
                    busy: this.isBusy(table),
                    waitlist: this.isWaitlistEligible(table),
                    closedPeriods: this.tableClosedIntervals(table).map(this.formatBusyInterval),
                    busyPeriods: this.tableBusyIntervals(table).map(this.formatBusyInterval)
                };
            },

            tableClass(table) {
                if (this.isClosed(table)) {
                    return 'is-closed';
                }
                if (this.isBusy(table)) {
                    return 'is-busy';
                }

                if (this.isSelected(table)) {
                    return 'is-selected';
                }

                if (
                    !this.availabilityLoaded ||
                    this.loadingAvailability
                ) {
                    return 'is-unknown';
                }

                return 'is-free';
            },

        }
    });
}

if (document.readyState === 'complete') {
    initializeRestaurantBooking();
} else {
    window.addEventListener('load', initializeRestaurantBooking, {once: true});
}
