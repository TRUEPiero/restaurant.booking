window.addEventListener('load', () => {
    const root = document.getElementById('restaurant-booking');

    if (!root || !window.Vue || !window.Konva) {
        return;
    }

    const config = JSON.parse(root.getAttribute('data-config'));

    new Vue({
        el: root,

        data: {
            // Конфигурация
            halls: config.halls || [],
            endpoint: config.endpoint,
            sessid: config.sessid,
            bookingSettings: config.bookingSettings,

            // Параметры бронирования
            hallId: 0,

            bookingDate: '',
            bookingTime: '',
            userName: config.userName || '',
            userPhone: config.userPhone || '',
            comment: '',
            guestsCount: 0,
            durationMinutes: 120,
            durationOptions: Array.from({length: 10}, (_, index) => (index + 1) * 30),

            // Состояние столиков
            busy: [],
            selected: [],
            focused: null,

            // Состояние карты
            hoveredTable: null,
            tooltipX: 0,
            tooltipY: 0,
            mapError: '',

            // Состояние интерфейса
            message: '',
            submitting: false,
            loadingAvailability: false,
            availabilityLoaded: false,
            availabilityRequest: 0,

            success: false,
            successMessage: '',
            error: false
        },

        computed: {
            startAt() {
                return this.bookingDate && this.bookingTime
                    ? `${this.bookingDate}T${this.bookingTime}`
                    : '';
            },

            timeStep() {
                return Number(this.bookingSettings.TIME_STEP);
            },

            timeOptions() {
                if (this.timeStep === 1) {
                    return [];
                }

                return Array.from({length: 1440 / this.timeStep}, (_, index) => {
                    const minutes = index * this.timeStep;
                    return `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`;
                });
            },

            workingHoursText() {
                if (this.bookingSettings.ALL_DAY === 'Y') {
                    return 'Ресторан работает круглосуточно.';
                }

                const start = this.bookingSettings.OPEN_TIME;
                const end = this.bookingSettings.CLOSE_TIME;
                const nextDay = end < start ? ' следующего дня' : '';
                return `Время работы: ${start}–${end}${nextDay}. Весь визит должен пройти в это время.`;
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

            canSubmit() {
                return !this.submitting
                    && Boolean(this.startAt)
                    && Boolean(this.userName.trim())
                    && Boolean(this.userPhone.trim())
                    && Number(this.guestsCount) > 0
                    && (!this.selected.length
                        || (this.hallId && this.availabilityLoaded && !this.loadingAvailability));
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

            selected() {
                this.updateTableColors();
            },

            availabilityLoaded() {
                this.updateTableColors();
            },

            loadingAvailability() {
                this.updateTableColors();
            },

            success(value) {
                if (value && !this.error) {
                    this.resizeObserver?.disconnect();
                    this.destroyMap();
                }
            }
        },

        mounted() {
            // Объекты Konva не помещаем в реактивный data.
            this.stage = null;
            this.tableNodes = new Map();
            this.resizeObserver = null;

            // Исходные размеры планировки.
            this.mapWidth = 0;
            this.mapHeight = 0;
            this.mapZoom = 1;
            this.panPointer = null;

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

            this.destroyMap();
        },

        methods: {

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

                if (!this.hall || !this.hall.MAP) {
                    this.mapError = 'Планировка зала отсутствует.';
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

                    this.renderBackground(json.attrs.background || {});

                    // Удаляем элементы управления редактора.
                    this.stage.find('Transformer').forEach(node => {
                        node.destroy();
                    });

                    // Блокируем перемещение.
                    this.disableDragging();

                    // Добавляем обработчики столиков.
                    this.bindTableEvents();
                    this.bindMapZoom();

                    // Устанавливаем цвета столиков.
                    this.updateTableColors();

                    // Подгоняем карту под контейнер.
                    this.resizeMap();

                    this.stage.batchDraw();

                } catch (error) {
                    this.destroyMap();

                    this.mapError =
                        'Не удалось загрузить карту зала.';

                    console.error(
                        'Ошибка загрузки Konva:',
                        error
                    );
                }
            },

            renderBackground(background) {
                const layer = new Konva.Layer({listening: false});
                const x = -this.mapWidth;
                const y = -this.mapHeight;
                const width = this.mapWidth * 3;
                const height = this.mapHeight * 3;
                layer.add(new Konva.Rect({x, y, width, height, fill: background.color || '#ffffff', listening: false}));
                if (background.kind === 'tiles') {
                    const tile = document.createElement('canvas');
                    tile.width = tile.height = 96;
                    const context = tile.getContext('2d');
                    context.fillStyle = '#e5e9e5';
                    context.globalAlpha = 0.45;
                    context.fillRect(0, 0, 48, 48);
                    context.fillRect(48, 48, 48, 48);
                    layer.add(new Konva.Rect({x, y, width, height, fillPatternImage: tile, listening: false}));
                }
                if (background.kind === 'grid') {
                    const spacing = 24;
                    for (let lineX = x; lineX <= x + width; lineX += spacing) {
                        layer.add(new Konva.Line({points: [lineX, y, lineX, y + height], stroke: '#d7ded9', strokeWidth: 1, listening: false}));
                    }
                    for (let lineY = y; lineY <= y + height; lineY += spacing) {
                        layer.add(new Konva.Line({points: [x, lineY, x + width, lineY], stroke: '#d7ded9', strokeWidth: 1, listening: false}));
                    }
                }
                if (background.kind === 'image' && this.hall.BACKGROUND_URL) {
                    const image = new Image();
                    image.onload = () => {
                        if (!this.stage || layer.getStage() !== this.stage) {
                            return;
                        }
                        layer.destroyChildren();
                        layer.add(new Konva.Rect({
                            x, y, width, height,
                            fillPatternImage: image,
                            fillPatternScaleX: this.mapWidth * 0.75 / image.width,
                            fillPatternScaleY: this.mapHeight * 0.75 / image.height,
                            listening: false
                        }));
                        layer.batchDraw();
                    };
                    image.src = this.hall.BACKGROUND_URL;
                }
                this.stage.add(layer);
                layer.moveToBottom();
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
            },

            centerMap() {
                if (!this.stage) {
                    return;
                }
                this.panPointer = null;
                this.mapZoom = 1;
                this.stage.scale({x: this.stage.width() / this.mapWidth, y: this.stage.width() / this.mapWidth});
                this.stage.position({x: 0, y: 0});
                this.stage.batchDraw();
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

                    // Удаляем ранее назначенные обработчики.
                    node.off('.booking');

                    // Наведение на столик.
                    node.on('mouseenter.booking', () => {
                        this.hoveredTable = table;

                        this.updateTooltipPosition();

                        this.stage.container().style.cursor =
                            this.canChoose(table)
                                ? 'pointer'
                                : 'not-allowed';

                        this.updateTableColors();
                    });

                    // Перемещение курсора.
                    node.on('mousemove.booking', () => {
                        this.updateTooltipPosition();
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

                if (!this.tableNodes.size) {
                    console.warn(
                        'На карте отсутствуют объекты с tableId.'
                    );
                }
            },

            /**
             * Позиционирование всплывающей подсказки.
             */
            updateTooltipPosition() {
                if (!this.stage) {
                    return;
                }

                const position = this.stage.getPointerPosition();

                if (!position) {
                    return;
                }

                const container = this.$refs.mapContainer;

                this.tooltipX = Math.max(
                    0,
                    Math.min(
                        position.x + 15,
                        container.clientWidth - 190
                    )
                );

                this.tooltipY = position.y + 15;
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
                        && Number(this.hoveredTable.ID) === tableId;

                    nodes.forEach(node => {
                        const shape = this.getTableShape(node);

                        if (
                            !shape ||
                            typeof shape.fill !== 'function'
                        ) {
                            return;
                        }

                        shape.fill(colors.fill);
                        shape.stroke(colors.stroke);

                        shape.strokeWidth(
                            this.isSelected(table) || hovered
                                ? 3
                                : 2
                        );
                    });
                });

                this.stage.batchDraw();
            },

            /**
             * Цвет столика в зависимости от состояния.
             */
            getTableColors(table) {
                // Занят.
                if (this.isBusy(table)) {
                    return {
                        fill: '#fecaca',
                        stroke: '#dc2626'
                    };
                }

                // Выбран.
                if (this.isSelected(table)) {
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
                    return 'Проверка доступности...';
                }

                if (!this.startAt) {
                    return 'Выберите дату и время';
                }

                if (!this.availabilityLoaded) {
                    return 'Доступность не проверена';
                }

                if (this.isBusy(table)) {
                    return 'Занят';
                }

                if (this.isSelected(table)) {
                    return 'Выбран';
                }

                return 'Свободен';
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

                const previousWidth = this.stage.width();
                const scale = width / this.mapWidth * this.mapZoom;

                this.stage.size({
                    width: width,
                    height: this.mapHeight * width / this.mapWidth
                });

                this.stage.scale({
                    x: scale,
                    y: scale
                });

                if (previousWidth > 0 && previousWidth !== width) {
                    this.stage.position({
                        x: this.stage.x() * width / previousWidth,
                        y: this.stage.y() * width / previousWidth
                    });
                }

                this.stage.batchDraw();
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
                this.mapZoom = 1;
                this.panPointer = null;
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

                Object.entries(fields).forEach(([key, value]) => {
                    if (Array.isArray(value)) {
                        value.forEach(item => {
                            form.append(`${key}[]`, item);
                        });
                    } else {
                        form.append(key, value);
                    }
                });

                const response = await fetch(this.endpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: form
                });

                const body = await response.json();

                if (!body.success || !response.ok) {
                    throw new Error(
                        body.error || 'Ошибка выполнения запроса.'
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
                this.hoveredTable = null;

                return this.loadAvailability();
            },

            changeDuration(minutes) {
                this.durationMinutes = minutes;
                return this.loadAvailability();
            },

            durationLabel(minutes) {
                const hours = Math.floor(minutes / 60);
                const halfHour = minutes % 60;
                return hours ? `${hours} ч${halfHour ? ' 30 мин' : ''}` : '30 мин';
            },

            /**
             * Загрузка списка занятых столиков.
             */
            async loadAvailability() {
                const requestId = ++this.availabilityRequest;

                this.busy = [];
                this.availabilityLoaded = false;
                this.loadingAvailability = false;

                if (!this.startAt || !this.hallId) {
                    return;
                }

                this.loadingAvailability = true;
                this.message = '';

                try {
                    const data = await this.post({
                        action: 'availability',
                        hall_id: this.hallId,
                        start_at: this.startAt,
                        duration_minutes: this.durationMinutes
                    });

                    // Игнорируем устаревший ответ.
                    if (requestId !== this.availabilityRequest) {
                        return;
                    }

                    this.busy = data.busy_table_ids.map(Number);
                    this.selected = this.selected.filter(id => !this.busy.includes(id));
                    this.availabilityLoaded = true;

                } catch (error) {
                    if (requestId === this.availabilityRequest) {
                        this.message = error.message;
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
                    (!this.availabilityLoaded || !this.isBusy(table))
                );
            },

            /**
             * CSS-класс для HTML-списка столиков.
             */
            tableClass(table) {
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
                this.focused = table;

                if (!this.canChoose(table)) {
                    return;
                }

                const id = Number(table.ID);
                const index = this.selected.indexOf(id);

                if (index === -1) {
                    this.selected.push(id);
                } else {
                    this.selected.splice(index, 1);
                }
            },

            /**
             * Создание бронирования.
             */
            async submit() {
                if (
                    this.submitting ||
                    !this.canSubmit
                ) {
                    return;
                }

                this.success = false;
                this.error = false;
                this.submitting = true;
                this.message = '';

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

                    this.successMessage = hasTables
                        ? `Бронь №${data.reservation_id} создана.`
                        : `Заявка №${data.reservation_id} создана без выбранного места.`;
                    this.message = this.successMessage;

                    this.success = true;

                } catch (error) {
                    await this.loadAvailability();

                    this.message = error.message;
                    this.error = true;

                } finally {
                    this.submitting = false;
                }
            }
        }
    });
});
