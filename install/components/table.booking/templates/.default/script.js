function initializeRestaurantBooking() {
    const root = document.getElementById('restaurant-booking');

    if (!root || !window.Vue) {
        return;
    }

    const config = JSON.parse(root.getAttribute('data-config'));
    const serverToday = new Date(Date.now() + config.serverUtcOffsetMinutes * 60000)
        .toISOString().slice(0, 10);
    const [initialYear, initialMonth] = serverToday.split('-').map(Number);

    new Vue({
        el: root,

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
            calendarMonth: new Date(initialYear, initialMonth - 1, 1),
            calendarOpen: false,
            timeOpen: false,
            fieldErrors: {},
            notice: {type: '', text: ''},
            tableDialogStyle: {},

            // Состояние столиков
            busy: [],
            busyIntervals: {},
            busyLabels: [],
            closed: [],
            closedIntervals: {},
            selected: [],
            focused: null,

            // Состояние карты
            hoveredTable: null,
            mapError: '',

            // Состояние интерфейса
            submitting: false,
            loadingAvailability: false,
            availabilityLoaded: false,
            availabilityRequest: 0,

            success: false
        },

        computed: {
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

            formattedDate() {
                if (!this.bookingDate) {
                    return '';
                }
                return new Intl.DateTimeFormat(this.locale, {day: 'numeric', month: 'long', year: 'numeric'})
                    .format(this.dateFromKey(this.bookingDate));
            },

            calendarMonthLabel() {
                return new Intl.DateTimeFormat(this.locale, {month: 'long', year: 'numeric'}).format(this.calendarMonth);
            },

            weekDayLabels() {
                return Array.from({length: 7}, (_, index) => new Intl.DateTimeFormat(this.locale, {weekday: 'short'})
                    .format(new Date(2024, 0, 1 + index)));
            },

            calendarOffset() {
                return (this.calendarMonth.getDay() + 6) % 7;
            },

            calendarDays() {
                const year = this.calendarMonth.getFullYear();
                const month = this.calendarMonth.getMonth();
                const count = new Date(year, month + 1, 0).getDate();
                return Array.from({length: count}, (_, index) => {
                    const date = new Date(year, month, index + 1);
                    const key = this.dateKey(date);
                    return {
                        key,
                        number: index + 1,
                        today: key === this.serverToday(),
                        available: this.hasAvailableTime(key),
                        label: new Intl.DateTimeFormat(this.locale, {day: 'numeric', month: 'long', year: 'numeric'}).format(date)
                    };
                });
            },

            canGoPreviousMonth() {
                const now = this.dateFromKey(this.serverToday());
                return this.calendarMonth > new Date(now.getFullYear(), now.getMonth(), 1);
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
                this.$nextTick(() => {
                    if (this.resizeObserver) {
                        this.resizeObserver.disconnect();
                    }
                    this.renderMap();
                    const container = this.$refs.mapContainer;
                    if (container) {
                        this.resizeObserver = this.resizeObserver || new ResizeObserver(() => this.resizeMap());
                        this.resizeObserver.observe(container);
                    }
                });
            },

            busy() {
                this.updateTableColors();
            },
            closed() {
                this.updateTableColors();
            },

            selected() {
                this.updateTableColors();
                this.$nextTick(() => this.updateTableDialogPosition());
            },

            availabilityLoaded() {
                this.updateTableColors();
            },

            loadingAvailability() {
                this.updateTableColors();
            },

            focused() {
                this.$nextTick(() => {
                    this.updateFocusLayer();
                    this.updateTableDialogPosition();
                });
            },

            bookingDialogOpen() {
                this.$nextTick(() => this.updateFocusLayer());
            },

            success(value) {
                if (value) {
                    this.resizeObserver?.disconnect();
                    this.destroyMap();
                }
            }
        },

        mounted() {
            // Объекты Konva не помещаем в реактивный data.
            this.stage = null;
            this.tableNodes = new Map();
            this.focusLayer = null;
            this.focusShade = null;
            this.focusedTableId = 0;
            this.resizeObserver = null;

            // Исходные размеры планировки.
            this.mapWidth = 0;
            this.mapHeight = 0;
            this.mapBounds = null;
            this.baseScale = 1;
            this.mapZoom = 1;
            this.mapViewportReady = false;
            this.panPointer = null;
            this.onKeyDown = event => {
                if (event.key !== 'Escape') {
                    return;
                }
                this.calendarOpen = false;
                this.timeOpen = false;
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

            this.$nextTick(() => {
                const container = this.$refs.mapContainer;

                if (!container) {
                    return;
                }

                this.renderMap();

                this.resizeObserver = new ResizeObserver(() => {
                    this.resizeMap();
                });

                this.resizeObserver.observe(container);
            });
        },

        beforeDestroy() {
            this.availabilityRequest++;

            this.resizeObserver?.disconnect();
            document.removeEventListener('keydown', this.onKeyDown);

            this.destroyMap();
        },

        methods: {
            showMobilePanel(panel) {
                this.mobilePanel = panel;
                if (panel === 'place') {
                    this.$nextTick(() => this.resizeMap());
                }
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

            moveMonth(offset) {
                this.calendarMonth = new Date(this.calendarMonth.getFullYear(), this.calendarMonth.getMonth() + offset, 1);
            },

            selectDate(key) {
                this.bookingDate = key;
                this.bookingTime = '';
                this.clearFieldError('date');
                this.calendarOpen = false;
                this.timeOpen = true;
                this.loadAvailability();
            },

            selectTime(time) {
                if (!this.timeOptions.includes(time)) {
                    return;
                }
                this.bookingTime = time;
                this.clearFieldError('time');
                this.timeOpen = false;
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

            // =============================================
            //              KONVA — КАРТА ЗАЛА
            // =============================================

            /**
             * Отображение карты текущего зала.
             */
            renderMap() {
                this.destroyMap();

                this.mapError = '';
                this.hoveredTable = null;

                const container = this.$refs.mapContainer;

                if (!container) {
                    return;
                }

                if (!window.Konva) {
                    this.mapError = this.t.MAP_ERROR;
                    return;
                }

                if (!this.hall || !this.hall.MAP) {
                    this.mapError = this.t.MAP_MISSING;
                    return;
                }

                try {
                    const json = typeof this.hall.MAP === 'string'
                        ? JSON.parse(this.hall.MAP)
                        : this.hall.MAP;

                    if (!json || json.className !== 'Stage') {
                        throw new Error(
                            'Некорректный формат планировки.'
                        );
                    }

                    // Восстанавливаем сохранённый Stage.
                    this.stage = Konva.Node.create(
                        json,
                        container
                    );

                    // Запоминаем исходные размеры.
                    this.mapWidth = this.stage.width();
                    this.mapHeight = this.stage.height();

                    if (
                        !Number.isFinite(this.mapWidth) ||
                        !Number.isFinite(this.mapHeight) ||
                        this.mapWidth <= 0 ||
                        this.mapHeight <= 0
                    ) {
                        throw new Error(
                            'Некорректные размеры планировки.'
                        );
                    }

                    // Сбрасываем смещение рабочей области.
                    this.stage.position({
                        x: 0,
                        y: 0
                    });

                    this.stage.scale({
                        x: 1,
                        y: 1
                    });

                    this.mapBounds = this.measureMapBounds();

                    this.renderBackground(json.attrs.background || {});

                    // Удаляем элементы управления редактора.
                    this.stage.find('Transformer').forEach(node => {
                        node.destroy();
                    });

                    // Блокируем перемещение.
                    this.disableDragging();

                    // Добавляем обработчики столиков.
                    this.tableBaseColors = new WeakMap();
                    this.bindTableEvents();
                    this.bindMapZoom();
                    if (this.mapModal) {
                        this.focusLayer = new Konva.Layer({listening: false});
                        this.stage.add(this.focusLayer);
                    }

                    // Устанавливаем цвета столиков.
                    this.updateTableColors();

                    // Подгоняем карту под контейнер.
                    this.resizeMap();

                    this.stage.batchDraw();

                } catch (error) {
                    this.destroyMap();

                    this.mapError = this.t.MAP_ERROR;
                }
            },

            renderBackground(background) {
                const layer = new Konva.Layer({listening: false});
                const viewportWidth = this.mapBounds.width;
                const viewportHeight = this.mapBounds.height;
                const x = this.mapBounds.x - viewportWidth;
                const y = this.mapBounds.y - viewportHeight;
                const width = viewportWidth * 3;
                const height = viewportHeight * 3;
                this.stage.add(layer);
                layer.moveToBottom();
                BookingMapBackground.render(layer, background, {x, y, width, height},
                    this.hall.BACKGROUND_URL, {width: this.mapWidth, height: this.mapHeight});
            },

            measureMapBounds() {
                const room = this.stage.find(node => node.getAttr('objectType') === 'room')[0];
                const roomRect = room ? room.getClientRect({relativeTo: this.stage}) : null;
                let left = roomRect ? roomRect.x : 0;
                let top = roomRect ? roomRect.y : 0;
                let right = roomRect ? roomRect.x + roomRect.width : this.mapWidth;
                let bottom = roomRect ? roomRect.y + roomRect.height : this.mapHeight;

                this.stage.find(node => node.getAttr('objectType') || node.getAttr('tableId') != null)
                    .forEach(node => {
                        const rect = node.getClientRect({relativeTo: this.stage});
                        if (!Number.isFinite(rect.x) || !Number.isFinite(rect.y)
                            || !Number.isFinite(rect.width) || !Number.isFinite(rect.height)) {
                            return;
                        }
                        left = Math.min(left, rect.x);
                        top = Math.min(top, rect.y);
                        right = Math.max(right, rect.x + rect.width);
                        bottom = Math.max(bottom, rect.y + rect.height);
                    });

                const padding = 20;
                return {
                    x: left - padding, y: top - padding,
                    width: right - left + padding * 2,
                    height: bottom - top + padding * 2
                };
            },

            fitMapPosition(scale, width, height) {
                return {
                    x: (width - this.mapBounds.width * scale) / 2 - this.mapBounds.x * scale,
                    y: (height - this.mapBounds.height * scale) / 2 - this.mapBounds.y * scale
                };
            },

            bindMapZoom() {
                this.stage.on('wheel.booking', event => {
                    event.evt.preventDefault();
                    const pointer = this.stage.getPointerPosition();
                    const direction = event.evt.deltaY > 0 ? 1 / 1.1 : 1.1;
                    this.zoomBy(direction, pointer);
                });
                this.stage.on('mousedown.booking touchstart.booking', event => {
                    if (event.target === this.stage) {
                        this.panPointer = this.stage.getPointerPosition();
                    }
                });
                this.stage.on('mousemove.booking touchmove.booking', () => {
                    if (!this.panPointer) {
                        return;
                    }
                    const pointer = this.stage.getPointerPosition();
                    if (!pointer) {
                        return;
                    }
                    this.stage.position({
                        x: this.stage.x() + pointer.x - this.panPointer.x,
                        y: this.stage.y() + pointer.y - this.panPointer.y
                    });
                    this.panPointer = pointer;
                    this.stage.batchDraw();
                    this.updateTableDialogPosition();
                    this.updateBusyLabels();
                });
                this.stage.on('mouseup.booking touchend.booking mouseleave.booking', () => {
                    this.panPointer = null;
                });
            },

            zoomBy(factor, pointer = null) {
                if (!this.stage) {
                    return;
                }
                const target = pointer || {x: this.stage.width() / 2, y: this.stage.height() / 2};
                const previous = this.stage.scaleX();
                const zoom = Math.max(1, Math.min(2, this.mapZoom * factor));
                if (zoom === this.mapZoom) {
                    return;
                }
                const scale = previous * zoom / this.mapZoom;
                const point = {
                    x: (target.x - this.stage.x()) / previous,
                    y: (target.y - this.stage.y()) / previous
                };
                this.mapZoom = zoom;
                this.stage.scale({x: scale, y: scale});
                this.stage.position({x: target.x - point.x * scale, y: target.y - point.y * scale});
                this.stage.batchDraw();
                this.updateTableDialogPosition();
                this.updateBusyLabels();
            },

            centerMap() {
                if (!this.stage) {
                    return;
                }
                this.panPointer = null;
                this.mapZoom = 1;
                this.stage.scale({x: this.baseScale, y: this.baseScale});
                this.stage.position(this.fitMapPosition(this.baseScale, this.stage.width(), this.stage.height()));
                this.stage.batchDraw();
                this.updateTableDialogPosition();
                this.updateBusyLabels();
            },

            /**
             * Запрет перемещения всех объектов карты.
             */
            disableDragging() {
                if (!this.stage) {
                    return;
                }

                this.stage.draggable(false);

                this.stage.find(node => {
                    return node.draggable();
                }).forEach(node => {
                    node.draggable(false);
                });
                this.stage.find(node => node.getAttr('objectType') === 'room').forEach(node => {
                    node.listening(false);
                });
            },

            /**
             * Поиск столиков на карте и назначение событий.
             */
            bindTableEvents() {
                if (!this.stage) {
                    return;
                }

                this.tableNodes.clear();

                const nodes = this.stage.find(node => {
                    return node.getAttr('objectType') === 'table'
                        || node.getAttr('tableId') != null;
                });

                nodes.forEach(node => {
                    const tableId = Number(
                        node.getAttr('tableId')
                    );

                    const uuid = node.getAttr('uuid');
                    const table = this.activeTables.find(item =>
                        (tableId > 0 && Number(item.ID) === tableId)
                        || (uuid && item.CODE === uuid)
                    );

                    // Столик отсутствует в БД или неактивен.
                    if (!table) {
                        node.opacity(0.4);
                        node.listening(false);

                        return;
                    }

                    const resolvedId = Number(table.ID);

                    node.draggable(false);
                    node.listening(true);

                    // Сохраняем ссылку на объект Konva.
                    if (!this.tableNodes.has(resolvedId)) {
                        this.tableNodes.set(resolvedId, []);
                    }

                    this.tableNodes.get(resolvedId).push(node);
                    const shape = this.getTableShape(node);
                    if (shape) {
                        this.tableBaseColors.set(shape, shape.fill());
                    }

                    // Удаляем ранее назначенные обработчики.
                    node.off('.booking');

                    // Наведение на столик.
                    node.on('mouseenter.booking', () => {
                        this.hoveredTable = table;

                        this.stage.container().style.cursor =
                            this.canChoose(table)
                                ? 'pointer'
                                : 'not-allowed';

                        this.updateTableColors();
                    });

                    // Уход курсора со столика.
                    node.on('mouseleave.booking', () => {
                        this.hoveredTable = null;

                        this.stage.container().style.cursor =
                            'default';

                        this.updateTableColors();
                    });

                    // Выбор столика.
                    node.on('click.booking tap.booking', event => {
                        event.cancelBubble = true;

                        this.choose(table);
                    });
                });

                // Клик по пустой области карты.
                this.stage.on('click.booking tap.booking', event => {
                    if (event.target === this.stage) {
                        this.focused = null;
                        this.hoveredTable = null;
                    }
                });

            },

            updateTableDialogPosition() {
                if (!this.focused || !this.stage || !this.$refs.mapContainer) {
                    return;
                }
                const nodes = this.tableNodes.get(Number(this.focused.ID));
                if (!nodes || !nodes.length) {
                    this.tableDialogStyle = {left: '12px', top: '12px'};
                    return;
                }
                const rect = nodes[0].getClientRect();
                const container = this.$refs.mapContainer;
                const dialog = this.$refs.tableDialog;
                const dialogWidth = dialog ? dialog.offsetWidth : 240;
                const dialogHeight = dialog ? dialog.offsetHeight : 110;
                const left = rect.x + rect.width + 12;
                const availableRight = container.clientWidth - dialogWidth - 8;
                const x = left <= availableRight ? left : rect.x - dialogWidth - 12;
                this.tableDialogStyle = {
                    left: `${Math.max(8, Math.min(availableRight, x))}px`,
                    top: `${Math.max(8, Math.min(container.clientHeight - dialogHeight - 8, rect.y))}px`
                };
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
                this.$nextTick(() => this.updateTableDialogPosition());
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

            /**
             * Получение фигуры поверхности столика.
             *
             * Поддерживает Circle, Rect, Ellipse
             * и составные объекты Konva.Group.
             */
            getTableShape(node) {
                if (node.getClassName() === 'Group') {
                    return node.findOne('.table-surface')
                        || node.findOne('Circle')
                        || node.findOne('Rect')
                        || node.findOne('Ellipse');
                }

                return node;
            },

            /**
             * Обновление цветов всех столиков.
             */
            updateTableColors() {
                if (!this.stage || !this.tableNodes) {
                    return;
                }

                this.tableNodes.forEach((nodes, tableId) => {
                    const table = this.activeTables.find(
                        item => Number(item.ID) === tableId
                    );

                    if (!table) {
                        return;
                    }

                    const colors = this.getTableColors(table);

                    const hovered = this.hoveredTable
                        && Number(this.hoveredTable.ID) === tableId
                        && !(this.mapModal && this.focused && Number(this.focused.ID) === tableId);

                    nodes.forEach(node => {
                        const shape = this.getTableShape(node);

                        if (
                            !shape ||
                            typeof shape.fill !== 'function'
                        ) {
                            return;
                        }

                        shape.fill(this.isBusy(table) && !this.isClosed(table)
                            ? this.tableBaseColors.get(shape) || '#ffffff'
                            : colors.fill);
                        shape.stroke(colors.stroke);

                        shape.strokeWidth(
                            this.isBusy(table) && !this.isClosed(table) ? 4 : ((this.isSelected(table) && !this.mapModal) || hovered ? 3 : 2)
                        );
                    });
                });

                this.stage.batchDraw();
                this.updateFocusLayer(true);
                this.updateBusyLabels();
            },

            updateFocusLayer(force = false) {
                if (!this.mapModal || !this.stage || !this.focusLayer) {
                    return;
                }

                const tableId = this.focused && !this.bookingDialogOpen
                    ? Number(this.focused.ID) : 0;
                if (force || tableId !== this.focusedTableId) {
                    this.focusLayer.destroyChildren();
                    this.focusShade = null;
                    this.focusedTableId = tableId;

                    const nodes = this.tableNodes.get(tableId) || [];
                    if (nodes.length) {
                        this.focusShade = new Konva.Rect({fill: 'rgba(13,30,38,0.48)'});
                        this.focusLayer.add(this.focusShade);
                        nodes.forEach(node => {
                            const clone = Konva.Node.create(node.toObject());
                            clone.listening(false);
                            clone.draggable(false);
                            this.focusLayer.add(clone);
                        });
                    }
                }

                if (this.focusShade) {
                    const scale = this.stage.scaleX();
                    this.focusShade.setAttrs({
                        x: -this.stage.x() / scale,
                        y: -this.stage.y() / scale,
                        width: this.stage.width() / scale,
                        height: this.stage.height() / scale
                    });
                }
                this.focusLayer.batchDraw();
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

            updateBusyLabels() {
                this.updateFocusLayer();
                if (!this.stage || !this.availabilityLoaded || this.loadingAvailability) {
                    this.busyLabels = [];
                    return;
                }
                const scale = this.stage.scaleX();
                this.busyLabels = this.activeTables.filter(table => this.isBusy(table) && !this.isClosed(table)).flatMap(table => {
                    const node = (this.tableNodes.get(Number(table.ID)) || [])[0];
                    const until = this.busyUntil(table);
                    if (!node || !until) {
                        return [];
                    }
                    const box = node.getClientRect({relativeTo: this.stage});
                    const center = this.stage.x() + (box.x + box.width / 2) * scale;
                    const middle = this.stage.y() + (box.y + box.height / 2) * scale;
                    return [{
                        id: table.ID,
                        text: this.t.BUSY_UNTIL.replace('#TIME#', until),
                        left: `${center}px`,
                        top: `${middle}px`
                    }];
                });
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

            /**
             * Масштабирование карты по ширине контейнера.
             */
            resizeMap() {
                const container = this.$refs.mapContainer;

                if (
                    !this.stage ||
                    !container ||
                    this.mapWidth <= 0
                ) {
                    return;
                }

                const width = container.clientWidth;

                // Например, если details закрыт.
                if (width <= 0) {
                    return;
                }

                const height = width * this.mapBounds.height / this.mapBounds.width;
                const previousWidth = this.stage.width();
                const previousHeight = this.stage.height();
                const previousScale = this.stage.scaleX();
                const previousPosition = this.stage.position();
                const center = this.mapViewportReady ? {
                    x: (previousWidth / 2 - previousPosition.x) / previousScale,
                    y: (previousHeight / 2 - previousPosition.y) / previousScale
                } : null;

                // Подгоняем видимую планировку под ширину публичного блока.
                this.baseScale = Math.min(width / this.mapBounds.width, height / this.mapBounds.height);
                const scale = this.baseScale * this.mapZoom;

                this.stage.size({
                    width: width,
                    height: height
                });

                this.stage.scale({
                    x: scale,
                    y: scale
                });

                if (center) {
                    this.stage.position({
                        x: width / 2 - center.x * scale,
                        y: height / 2 - center.y * scale
                    });
                } else {
                    this.stage.position(this.fitMapPosition(scale, width, height));
                }

                this.mapViewportReady = true;
                this.stage.batchDraw();
                this.updateBusyLabels();
                this.$nextTick(() => this.updateTableDialogPosition());
            },

            /**
             * Открытие или закрытие блока выбора столика.
             */
            onMapToggle(event) {
                if (!event.target.open) {
                    this.hoveredTable = null;

                    return;
                }

                this.$nextTick(() => {
                    if (!this.stage) {
                        this.renderMap();
                    }

                    this.resizeMap();
                });
            },

            /**
             * Уничтожение экземпляра карты.
             */
            destroyMap() {
                if (this.stage) {
                    this.stage.destroy();
                    this.stage = null;
                }

                if (this.tableNodes) {
                    this.tableNodes.clear();
                }

                this.mapWidth = 0;
                this.mapHeight = 0;
                this.mapBounds = null;
                this.baseScale = 1;
                this.mapZoom = 1;
                this.mapViewportReady = false;
                this.panPointer = null;
                this.busyLabels = [];
                this.tableBaseColors = null;
                this.focusLayer = null;
                this.focusShade = null;
                this.focusedTableId = 0;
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
                this.hoveredTable = null;
                this.placeView = 'map';

                return this.loadAvailability();
            },

            selectPlaceView(view) {
                this.placeView = view;
                if (view === 'map') {
                    this.$nextTick(() => this.resizeMap());
                }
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
                    const data = await this.post({
                        action: 'availability',
                        hall_id: this.hallId,
                        date: this.bookingDate,
                        start_at: this.startAt,
                        duration_minutes: this.durationMinutes
                    });

                    // Игнорируем устаревший ответ.
                    if (requestId !== this.availabilityRequest) {
                        return;
                    }

                    this.busy = data.busy_table_ids.map(Number);
                    this.busyIntervals = data.busy_table_intervals || {};
                    this.closed = data.closed_table_ids.map(Number);
                    this.closedIntervals = data.closed_table_intervals || {};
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
                        hall_id: this.hallId,
                        table_id: table.ID,
                        start_at: this.startAt,
                        guest_count: this.guestsCount,
                        name: this.userName.trim(),
                        phone: this.userPhone.trim(),
                        comment: this.comment
                    });
                    this.notice = {type: 'success', text: this.t.WAITLIST_SUCCESS};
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
                        hall_id: this.hallId,
                        start_at: this.startAt,
                        table_ids: [...this.selected],
                        duration_minutes: hasTables ? this.durationMinutes : 120,
                        name: this.userName.trim(),
                        phone: this.userPhone.trim(),
                        guest_count: this.guestsCount,
                        comment: this.comment
                    });

                    this.selected = [];
                    this.comment = '';

                    const successMessage = hasTables
                        ? this.t.SUCCESS_TABLE.replace('%s', data.reservation_id)
                        : this.t.SUCCESS_REQUEST.replace('%s', data.reservation_id);
                    this.notice = {type: 'success', text: successMessage};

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
