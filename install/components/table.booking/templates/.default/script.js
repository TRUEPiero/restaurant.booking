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
            authorized: config.authorized,
            loginUrl: config.loginUrl,
            endpoint: config.endpoint,
            sessid: config.sessid,

            // Параметры бронирования
            hallId: config.halls.length
                ? Number(config.halls[0].ID)
                : 0,

            startAt: '',
            userName: '',
            userPhone: '',
            comment: '',
            guestsCount: 0,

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
            error: false
        },

        computed: {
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
            }
        },

        watch: {
            hallId() {
                this.$nextTick(() => {
                    this.renderMap();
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

                    // Удаляем элементы управления редактора.
                    this.stage.find('Transformer').forEach(node => {
                        node.destroy();
                    });

                    // Блокируем перемещение.
                    this.disableDragging();

                    // Добавляем обработчики столиков.
                    this.bindTableEvents();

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
                    return node.getAttr('tableId') != null;
                });

                nodes.forEach(node => {
                    const tableId = Number(
                        node.getAttr('tableId')
                    );

                    const table = this.activeTables.find(
                        item => Number(item.ID) === tableId
                    );

                    // Столик отсутствует в БД или неактивен.
                    if (!table) {
                        node.opacity(0.4);
                        node.listening(false);

                        return;
                    }

                    node.draggable(false);
                    node.listening(true);

                    // Сохраняем ссылку на объект Konva.
                    if (!this.tableNodes.has(tableId)) {
                        this.tableNodes.set(tableId, []);
                    }

                    this.tableNodes.get(tableId).push(node);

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

                const scale = width / this.mapWidth;

                this.stage.size({
                    width: width,
                    height: this.mapHeight * scale
                });

                this.stage.scale({
                    x: scale,
                    y: scale
                });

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

            /**
             * Загрузка списка занятых столиков.
             */
            async loadAvailability() {
                const requestId = ++this.availabilityRequest;

                this.busy = [];
                this.selected = [];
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
                        start_at: this.startAt
                    });

                    // Игнорируем устаревший ответ.
                    if (requestId !== this.availabilityRequest) {
                        return;
                    }

                    this.busy = data.busy_table_ids.map(Number);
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
                    this.startAt &&
                    !this.loadingAvailability &&
                    this.availabilityLoaded &&
                    !this.submitting &&
                    !this.isBusy(table)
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
                    !this.authorized ||
                    this.submitting ||
                    this.loadingAvailability ||
                    !this.availabilityLoaded ||
                    !this.hallId ||
                    !this.startAt ||
                    !this.selected.length
                ) {
                    return;
                }

                this.success = false;
                this.error = false;
                this.submitting = true;
                this.message = '';

                try {
                    const data = await this.post({
                        action: 'create',
                        hall_id: this.hallId,
                        start_at: this.startAt,
                        table_ids: [...this.selected],
                        comment: this.comment
                    });

                    this.selected = [];
                    this.comment = '';

                    this.message =
                        `Бронь №${data.reservation_id} создана.`;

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