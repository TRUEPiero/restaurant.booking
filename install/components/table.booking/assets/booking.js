function initializeRestaurantBooking() {
    const root = document.getElementById('restaurant-booking');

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
            endpoint: config.endpoint,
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
            durationOptions: Array.from({length: 10}, (_, index) => (index + 1) * 30),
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

            mapTables() {
                return this.activeTables.map(table => {
                    const busy = this.isBusy(table) && !this.isClosed(table);
                    return {
                        key: this.mapKey(table), id: Number(table.ID), code: table.CODE, name: table.NAME,
                        source: table, enabled: this.canChoose(table), colors: this.getTableColors(table),
                        selected: !this.mapModal && this.isSelected(table),
                        state: busy ? 'busy' : '',
                        until: busy && this.availabilityLoaded && !this.loadingAvailability ? this.busyUntil(table) : ''
                    };
                });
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

            timeOptions() {
                if (!this.bookingDate) {
                    return [];
                }
                return Array.from({length: 1440 / this.timeStep}, (_, index) => {
                    const minutes = index * this.timeStep;
                    const value = `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`;
                    return value;
                }).filter(value => this.isIntervalAllowed(
                    this.bookingDate, value, this.selected.length ? this.durationMinutes : 120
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
                return this.activeTables.map(this.tableRow);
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
            showMobilePanel(panel) {
                this.mobilePanel = panel;
            },

            serverToday() {
                return new Date(Date.now() + this.serverUtcOffsetMinutes * 60000).toISOString().slice(0, 10);
            },

            dateKey(date) {
                return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
            },

            dateFromKey(key) {
                const [year, month, day] = key.split('-').map(Number);
                return new Date(year, month - 1, day);
            },

            isIntervalAllowed(dateKey, time, durationMinutes = null) {
                if (!dateKey || !time) {
                    return false;
                }
                const [hour, minute] = time.split(':').map(Number);
                const serverNow = new Date(Date.now() + this.serverUtcOffsetMinutes * 60000)
                    .toISOString().slice(0, 16);
                if (`${dateKey}T${time}` <= serverNow || minute % this.timeStep !== 0) {
                    return false;
                }
                const duration = durationMinutes === null
                    ? (this.selected.length ? this.durationMinutes : 120)
                    : durationMinutes;
                const startMinute = hour * 60 + minute;
                const exceptions = Object.fromEntries((this.bookingSettings.DATE_EXCEPTIONS || [])
                    .map(exception => [exception.DATE, exception]));
                const closedWeekdays = this.bookingSettings.CLOSED_WEEKDAYS || [];
                const intervals = [];
                for (let offset = -1; offset <= Math.ceil((startMinute + duration) / 1440); offset++) {
                    const day = this.dateFromKey(dateKey);
                    day.setDate(day.getDate() + offset);
                    const key = this.dateKey(day);
                    const exception = exceptions[key];
                    const weekday = (day.getDay() + 6) % 7 + 1;
                    const mode = exception?.MODE || (closedWeekdays.includes(weekday) ? 'closed' : 'regular');
                    if (mode === 'closed') {
                        continue;
                    }
                    if (mode === 'all_day' || (mode === 'regular' && this.bookingSettings.ALL_DAY === 'Y')) {
                        intervals.push([offset * 1440, (offset + 1) * 1440]);
                        continue;
                    }
                    const open = (mode === 'hours' ? exception.OPEN_TIME : this.bookingSettings.OPEN_TIME)
                        .split(':').map(Number);
                    const close = (mode === 'hours' ? exception.CLOSE_TIME : this.bookingSettings.CLOSE_TIME)
                        .split(':').map(Number);
                    const from = offset * 1440 + open[0] * 60 + open[1];
                    let to = offset * 1440 + close[0] * 60 + close[1];
                    if (to <= from) {
                        to += 1440;
                    }
                    const nextDay = new Date(day);
                    nextDay.setDate(nextDay.getDate() + 1);
                    const nextException = exceptions[this.dateKey(nextDay)];
                    const nextWeekday = (nextDay.getDay() + 6) % 7 + 1;
                    if (nextException?.MODE === 'closed' || (!nextException && closedWeekdays.includes(nextWeekday))) {
                        to = Math.min(to, (offset + 1) * 1440);
                    }
                    intervals.push([from, to]);
                }
                intervals.sort((a, b) => a[0] - b[0]);
                let coveredUntil = startMinute;
                let started = false;
                for (const [from, to] of intervals) {
                    if (from <= coveredUntil && to > coveredUntil) {
                        coveredUntil = to;
                        started = true;
                        if (coveredUntil >= startMinute + duration) {
                            return true;
                        }
                    } else if (started && from > coveredUntil) {
                        break;
                    }
                }
                return false;
            },

            areSelectedTablesAvailable(dateKey, time) {
                if (!this.selected.length) {
                    return true;
                }
                if (!this.availabilityLoaded || this.loadingAvailability) {
                    return false;
                }
                const start = `${dateKey}T${time}`;
                const end = new Date(Date.parse(`${start}Z`) + this.durationMinutes * 60000)
                    .toISOString().slice(0, 16);
                return this.selected.every(tableId => {
                    const intervals = [
                        ...(this.busyIntervals[tableId] || []),
                        ...(this.closedIntervals[tableId] || []),
                    ];
                    return intervals.every(interval => interval.start_at >= end || interval.end_at <= start);
                });
            },

            hasAvailableTime(dateKey) {
                for (let minute = 0; minute < 1440; minute += this.timeStep) {
                    const time = `${String(Math.floor(minute / 60)).padStart(2, '0')}:${String(minute % 60).padStart(2, '0')}`;
                    if (this.isIntervalAllowed(dateKey, time, this.selected.length ? this.durationMinutes : 120)) {
                        return true;
                    }
                }
                return false;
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

            clearFieldError(field) {
                this.$delete(this.fieldErrors, field);
            },

            validateField(field) {
                let error = '';
                if (field === 'name' && (!this.userName.trim() || this.userName.length > 255)) {
                    error = this.t.NAME_ERROR;
                }
                if (field === 'phone') {
                    const phone = this.userPhone.trim();
                    const digits = phone.replace(/\D/g, '');
                    if (phone.length > 50 || !/^\+?[0-9()\s-]+$/.test(phone)
                        || digits.length < 10 || digits.length > 15) {
                        error = this.t.PHONE_ERROR;
                    }
                }
                if (field === 'guests' && (!Number.isInteger(Number(this.guestsCount))
                    || this.guestsCount < 1 || this.guestsCount > 1000)) {
                    error = this.t.GUESTS_ERROR;
                }
                if (field === 'date' && (!this.bookingDate || !this.hasAvailableTime(this.bookingDate))) {
                    error = this.t.DATE_ERROR;
                }
                if (field === 'time' && (!this.bookingTime || !this.isIntervalAllowed(this.bookingDate, this.bookingTime)
                    || !this.areSelectedTablesAvailable(this.bookingDate, this.bookingTime))) {
                    error = this.t.TIME_ERROR;
                }
                if (error) {
                    this.$set(this.fieldErrors, field, error);
                } else {
                    this.clearFieldError(field);
                }
                return !error;
            },

            validateForm() {
                return ['name', 'phone', 'guests', 'date', 'time'].map(field => this.validateField(field)).every(Boolean);
            },

            mapKey(table) {
                return (table.HALL_ID || this.hallId) + ':' + table.ID;
            },

            closeTableDialog() {
                this.focused = null;
                if (this.mapModal) {
                    this.bookingDialogOpen = false;
                    this.selected = [];
                    if (this.notice.type === 'error') {
                        this.notice.text = '';
                    }
                }
            },

            openTableForm(action) {
                if (!this.mapModal || !this.focused || this.submitting) {
                    return;
                }
                if (action === 'booking' && (!this.isSelected(this.focused) || this.loadingAvailability)) {
                    return;
                }
                if (action === 'waitlist' && !this.isWaitlistEligible(this.focused)) {
                    return;
                }

                this.bookingAction = action;
                this.bookingDialogOpen = true;
                this.notice.text = '';
            },

            closeTableForm() {
                this.bookingDialogOpen = false;
                if (this.notice.type === 'error') {
                    this.notice.text = '';
                }
            },

            dismissSuccessNotice() {
                this.notice.text = '';
                this.success = false;
                this.$nextTick(this.loadAvailability);
            },

            resetCompletedForm() {
                this.selected = [];
                this.focused = null;
                this.bookingDialogOpen = false;
                this.bookingAction = 'booking';
                this.userName = '';
                this.userPhone = '';
                this.comment = '';
                this.guestsCount = 0;
                this.durationMinutes = 120;
                this.fieldErrors = {};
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

            // =============================================
            //                    API
            // =============================================

            /**
             * Отправка запроса к API.
             */
            async post(fields) {
                const form = new URLSearchParams();

                form.append('sessid', this.sessid);
                form.append('language', this.language);

                Object.entries(fields).forEach(([key, value]) => {
                    if (Array.isArray(value)) {
                        value.forEach(item => {
                            form.append(`${key}[]`, item);
                        });
                    } else {
                        form.append(key, value);
                    }
                });

                let response;
                try {
                    response = await fetch(this.endpoint, {
                        method: 'POST',
                        credentials: 'same-origin',
                        body: form
                    });
                } catch (error) {
                    throw new Error(this.t.REQUEST_ERROR);
                }

                let body;
                try {
                    body = await response.json();
                } catch (error) {
                    throw new Error(this.t.REQUEST_ERROR);
                }

                if (!body.success || !response.ok) {
                    throw new Error(
                        body.error || this.t.REQUEST_ERROR
                    );
                }

                return body.data;
            },

            // =============================================
            //                 БРОНИРОВАНИЕ
            // =============================================

            /**
             * Смена зала.
             */
            changeHall() {
                this.selected = [];
                this.focused = null;
                this.bookingDialogOpen = false;
                this.placeView = 'map';

                return this.loadAvailability();
            },

            selectPlaceView(view) {
                this.placeView = view;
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

            /**
             * Загрузка списка занятых столиков.
             */
            async loadAvailability() {
                const requestId = ++this.availabilityRequest;

                this.busy = [];
                this.busyIntervals = {};
                this.closed = [];
                this.closedIntervals = {};
                this.availabilityLoaded = false;
                this.loadingAvailability = false;

                if (!this.bookingDate || !this.hallId) {
                    return;
                }

                this.loadingAvailability = true;
                this.notice.text = '';

                try {
                    const hallIds = this.hall.HALL_IDS || [this.hallId];
                    const responses = await Promise.all(hallIds.map(hallId => this.post({
                        action: 'availability', hall_id: hallId,
                        date: this.bookingDate, start_at: this.startAt,
                        duration_minutes: this.durationMinutes
                    })));

                    // Игнорируем устаревший ответ.
                    if (requestId !== this.availabilityRequest) {
                        return;
                    }

                    this.busy = responses.flatMap(data => data.busy_table_ids.map(Number));
                    this.busyIntervals = Object.assign({}, ...responses.map(data => data.busy_table_intervals || {}));
                    this.closed = responses.flatMap(data => data.closed_table_ids.map(Number));
                    this.closedIntervals = Object.assign({}, ...responses.map(data => data.closed_table_intervals || {}));
                    if (this.mapModal && this.focused) {
                        const tableId = Number(this.focused.ID);
                        this.selected = !this.busy.includes(tableId) && !this.closed.includes(tableId)
                            ? [tableId]
                            : [];
                    } else {
                        this.selected = this.selected.filter(id => !this.busy.includes(id) && !this.closed.includes(id));
                    }
                    this.availabilityLoaded = true;

                } catch (error) {
                    if (requestId === this.availabilityRequest) {
                        this.notice = {type: 'error', text: error.message};
                    }

                } finally {
                    if (requestId === this.availabilityRequest) {
                        this.loadingAvailability = false;
                    }
                }
            },

            /**
             * Проверка занятости столика.
             */
            isBusy(table) {
                return this.busy.includes(Number(table.ID));
            },

            isWaitlistEligible(table) {
                if (!table || !this.isBusy(table)) {
                    return false;
                }
                if (!this.mapModal) {
                    return !this.isClosed(table);
                }
                if (!this.bookingDate || !this.bookingTime
                    || !this.isIntervalAllowed(this.bookingDate, this.bookingTime, 120)) {
                    return false;
                }

                const tableId = Number(table.ID);
                const start = this.startAt;
                const end = new Date(Date.parse(`${start}Z`) + 120 * 60000).toISOString().slice(0, 16);
                const overlaps = interval => interval.start_at < end && interval.end_at > start;

                return (this.busyIntervals[tableId] || []).some(overlaps)
                    && !(this.closedIntervals[tableId] || []).some(overlaps);
            },

            isClosed(table) {
                return this.closed.includes(Number(table.ID));
            },

            tableClosedIntervals(table) {
                return this.closedIntervals[Number(table.ID)] || [];
            },

            tableBusyIntervals(table) {
                return this.busyIntervals[Number(table.ID)] || [];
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

            /**
             * Выбор или отмена выбора столика.
             */
            choose(table) {
                if (!table) {
                    return;
                }

                if (this.selected.length && Number(table.HALL_ID || this.hallId) !== this.bookingHallId) {
                    this.selected = [];
                    this.notice = {type: 'info', text: this.t.HALL_SELECTION_CHANGED};
                }

                if (this.mapModal) {
                    if (!this.bookingDate || !this.bookingTime) {
                        this.$set(this.fieldErrors, this.bookingDate ? 'time' : 'date',
                            this.bookingDate ? this.t.TIME_ERROR : this.t.DATE_ERROR);
                        return;
                    }
                    this.success = false;
                    this.notice.text = '';
                    this.bookingDialogOpen = false;
                    this.focused = table;
                    this.selected = this.canChoose(table) ? [Number(table.ID)] : [];
                    return;
                }

                const id = Number(table.ID);
                const index = this.selected.indexOf(id);

                if (index !== -1 && !this.submitting) {
                    this.selected.splice(index, 1);
                    this.closeTableDialog();
                } else {
                    this.focused = table;

                    if (!this.canChoose(table)) {
                        return;
                    }

                    this.selected.push(id);
                }
                if (this.bookingTime && (!this.isIntervalAllowed(this.bookingDate, this.bookingTime)
                    || !this.areSelectedTablesAvailable(this.bookingDate, this.bookingTime))) {
                    this.bookingTime = '';
                    this.$set(this.fieldErrors, 'time', this.t.TIME_ERROR);
                    this.loadAvailability();
                }
            },

            /**
             * Создание бронирования.
             */
            async submitWaitlist(table) {
                if (this.submitting) return;
                if (!this.isWaitlistEligible(table)) return;
                if (!this.validateForm()) {
                    this.notice = {type: 'error', text: this.submitHint || this.t.REQUEST_ERROR};
                    return;
                }
                if (Number(this.guestsCount) > Number(table.CAPACITY)) {
                    this.notice = {type: 'error', text: this.t.WAITLIST_CAPACITY};
                    return;
                }

                this.submitting = true;
                this.notice.text = '';
                try {
                    await this.post({
                        action: 'waitlist_create',
                        hall_id: Number(table.HALL_ID || this.hallId),
                        table_id: table.ID,
                        start_at: this.startAt,
                        guest_count: this.guestsCount,
                        name: this.userName.trim(),
                        phone: this.userPhone.trim(),
                        comment: this.comment
                    });
                    this.notice = {type: 'success', text: this.t.WAITLIST_SUCCESS};
                    this.resetCompletedForm();
                    this.success = true;
                } catch (error) {
                    this.notice = {type: 'error', text: error.message || this.t.REQUEST_ERROR};
                } finally {
                    this.submitting = false;
                }
            },
            async submit() {
                if (this.submitting) {
                    return;
                }

                if (this.mapModal && !this.selected.length) {
                    this.notice = {type: 'error', text: this.t.TABLE_REQUIRED};
                    return;
                }

                if (!this.validateForm()) {
                    this.notice = {type: 'error', text: this.submitHint || this.t.REQUEST_ERROR};
                    return;
                }
                if (this.selected.length && (!this.availabilityLoaded || this.loadingAvailability)) {
                    this.notice = {type: 'error', text: this.t.AVAILABILITY_ERROR};
                    return;
                }

                this.success = false;
                this.submitting = true;
                this.notice.text = '';

                try {
                    const hasTables = this.selected.length > 0;
                    const data = await this.post({
                        action: 'create',
                        hall_id: this.bookingHallId,
                        start_at: this.startAt,
                        table_ids: [...this.selected],
                        duration_minutes: hasTables ? this.durationMinutes : 120,
                        name: this.userName.trim(),
                        phone: this.userPhone.trim(),
                        guest_count: this.guestsCount,
                        comment: this.comment
                    });

                    const successMessage = hasTables
                        ? this.t.SUCCESS_TABLE.replace('%s', data.reservation_id)
                        : this.t.SUCCESS_REQUEST.replace('%s', data.reservation_id);
                    this.notice = {type: 'success', text: successMessage};

                    this.resetCompletedForm();
                    this.success = true;

                } catch (error) {
                    await this.loadAvailability();
                    this.notice = {type: 'error', text: error.message || this.t.REQUEST_ERROR};
                } finally {
                    this.submitting = false;
                }
            }
        }
    });
}

if (document.readyState === 'complete') {
    initializeRestaurantBooking();
} else {
    window.addEventListener('load', initializeRestaurantBooking, {once: true});
}
