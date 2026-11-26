window.addEventListener('load', () => {
    const root = document.getElementById('restaurant-booking');

    if (!root || !window.Vue) {
        return;
    }

    const config = JSON.parse(root.getAttribute('data-config'));

    new Vue({
        el: root,

        data: {
            // Конфигурация
            halls: config.halls,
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

            // Состояние интерфейса
            message: '',
            submitting: false,
            loadingAvailability: false,
            availabilityLoaded: false,
            availabilityRequest: 0,

            success: false,
            error: false,
        },

        computed: {
            hall() {
                return this.halls.find(
                    hall => Number(hall.ID) === Number(this.hallId)
                );
            },

            activeTables() {
                if (!this.hall) {
                    return [];
                }

                return this.hall.TABLES.filter(
                    table => table.ACTIVE === 'Y'
                );
            },

            mapObjects() {
                return this.hall && this.hall.HAS_CUSTOM_MAP
                    ? this.hall.MAP_OBJECTS.filter(item => !item.type.startsWith('table-'))
                    : [];

            },

            visibleTables() {
                if (!this.hall) return [];
                if (!this.hall.HAS_CUSTOM_MAP) {
                    return this.activeTables.map(table => ({
                        ...table, x: Number(table.POS_X), y: Number(table.POS_Y),
                        width: 14, height: 14, type: 'table-round'
                    }));
                }
                const byId = new Map(this.activeTables.map(table => [Number(table.ID), table]));
                return this.hall.MAP_OBJECTS
                    .filter(item => item.type.startsWith('table-') && byId.has(Number(item.tableId)))
                    .map(item => ({...byId.get(Number(item.tableId)), ...item,
                        ID: Number(item.tableId)}));
            }
        },

        methods: {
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

            /**
             * Смена зала.
             */
            changeHall() {
                this.selected = [];
                this.focused = null;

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

                    // Игнорируем ответ устаревшего запроса.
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
             * Определение CSS-класса столика.
             */
            tableClass(table) {
                if (this.isBusy(table)) {
                    return 'is-busy';
                }

                if (this.isSelected(table)) {
                    return 'is-selected';
                }

                return 'is-free';
            },

            /**
             * Выбор или отмена выбора столика.
             */
            choose(table) {
                this.focused = table;

                if (
                    !this.startAt ||
                    this.loadingAvailability ||
                    !this.availabilityLoaded ||
                    this.submitting ||
                    this.isBusy(table)
                ) {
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

                this.succes = false;
                this.error = null;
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

                    await this.loadAvailability();

                    this.message =
                        `Бронь №${data.reservation_id} создана.`;
                    this.success = true;


                } catch (error) {
                    await this.loadAvailability();

                    this.message = error.message;

                } finally {
                    this.submitting = false;
                }
            }
        }
    });
});
