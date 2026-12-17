BookingWorkspace.mount('booking-board', (root, config) => {
    'use strict';

    const {t, request} = BookingWorkspace.createClient(config, true);
    const defaults = {search: '', from: '', to: '', hall: '', status: '', statusGroup: '', unassigned: '', sort: 'START_AT'};
    const query = new URLSearchParams(location.search);
    const initial = {};
    Object.keys(defaults).forEach(key => { initial[key] = query.get(key) || defaults[key]; });

    const formatters = {
        t,
        tableNames(item) { return item.tables.length ? item.tables.map(table => table.name || '#' + table.id).join(', ') : this.t('NO_TABLE'); },
        sourceName(item) { return this.t('SOURCE_' + (item.source || 'public').toUpperCase()); },
        crmLabel(status) { return this.t('CRM_' + status.toUpperCase()); },
    };

    const BoardFilters = {
        components: {RestaurantFilter: BookingWorkspace.restaurantFilter(config)},
        props: ['value', 'halls', 'statuses'],
        data() { return {filters: {...this.value}}; },
        watch: {
            value(value) { this.filters = {...value}; }
        },
        methods: {
            t,
            applyFilters() { this.$emit('apply', {...this.filters, sort: this.value.sort}); },
            resetFilters() { this.$emit('reset'); }
        },
        template: `
            <section class="rb-panel rb-filters">
                <label>{{ t('SEARCH') }}
                    <input v-model.trim="filters.search" type="search" @keyup.enter="applyFilters"></label>
                <div class="rb-picker-field"><span class="rb-picker-label">{{ t('FROM') }}</span><rb-date-picker v-model="filters.from"></rb-date-picker></div>
                <div class="rb-picker-field"><span class="rb-picker-label">{{ t('TO') }}</span><rb-date-picker v-model="filters.to"></rb-date-picker></div>
                <restaurant-filter></restaurant-filter>
                <label>{{ t('HALL') }}
                    <select v-model="filters.hall">
                        <option value="">{{ t('ALL') }}</option>
                        <option value="none">{{ t('WITHOUT_HALL') }}</option>
                        <option v-for="hall in halls" :key="hall.id" :value="String(hall.id)">{{ hall.name }}</option>
                    </select>
                </label>
                <label>{{ t('STATUS') }}
                    <select v-model="filters.status" @change="filters.statusGroup = ''">
                        <option value="">{{ t('ALL') }}</option>
                        <option v-for="(name, id) in statuses" :key="id" :value="String(id)">{{ name }}</option>
                    </select><small v-if="filters.statusGroup">{{ filters.statusGroup === 'guests' ? t('GUEST_STATUSES') : t('ACTIVE_STATUSES') }}</small></label>
                <label class="rb-check"><input v-model="filters.unassigned" type="checkbox" true-value="Y" false-value=""><span>{{ t('UNASSIGNED') }}</span></label>
                <div class="rb-filter-actions">
                    <button class="rb-button rb-primary" type="button" @click="applyFilters">{{ t('APPLY') }}</button>
                    <button class="rb-button" type="button" @click="resetFilters">{{ t('RESET') }}</button></div>
            </section>`
    };

    const ReservationTable = {
        data() { return {canCrm: config.canCrm}; },
        props: ['items', 'total', 'page', 'loading', 'statuses', 'sort'],
        computed: {
            pageCount() { return Math.max(1, Math.ceil(this.total / 25)); },
        },
        methods: formatters,
        template: `
            <main class="rb-panel rb-list">
                <div class="rb-section-heading rb-list-heading">
                    <h2>{{ t('FOUND') }}: {{ total }}</h2>
                    <div class="rb-list-tools">
                        <span v-if="loading">{{ t('LOADING') }}</span>
                        <label>{{ t('SORT') }}
                            <select :value="sort" @change="$emit('sort', $event.target.value)">
                                <option value="START_AT">{{ t('START_SORT') }}</option>
                                <option value="CREATED_AT">{{ t('CREATED_SORT') }}</option>
                            </select>
                        </label>
                    </div>
                </div>
                <div v-if="!loading && !items.length" class="rb-empty">{{ t('NO_RESULTS') }} <button class="rb-link-button" @click="$emit('reset')">{{ t('RESET') }}</button>
                </div>
                <div v-else class="rb-table-wrap">
                    <table class="rb-table">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>{{ t('VISIT') }}</th>
                                <th>{{ t('GUEST') }}</th>
                                <th>{{ t('HALL') }} / {{ t('TABLES') }}</th>
                                <th>{{ t('STATUS') }}</th>
                                <th v-if="canCrm">{{ t('CRM_HEADER') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="item in items" :key="item.id" tabindex="0" @click="$emit('open', item.id)" @keyup.enter="$emit('open', item.id)">
                                <td>
                                    <strong>#{{ item.id }}</strong>
                                    <small>{{ item.created }}</small>
                                </td>
                                <td>{{ item.start }}
                                    <small>{{ item.end }}</small>
                                </td>
                                <td>{{ item.name || t('NO_CONTACT') }}
                                    <small>{{ item.phone || t('NO_PHONE') }} · {{ item.guests }}</small>
                                    <small>{{ sourceName(item) }}</small>
                                </td>
                                <td><small v-if="item.restaurant">{{ item.restaurant }}</small>{{ item.hallName || t('WITHOUT_HALL') }}
                                    <small :class="{'rb-warning': !item.tables.length}">{{ tableNames(item) }}</small>
                                </td>
                                <td>
                                    <span class="rb-status" :class="'rb-status-' + item.status">{{ statuses[item.status] }}</span>
                                </td>
                                <td v-if="item.integrations">
                                    <div v-for="(result, provider) in item.integrations" :key="provider">
                                        {{ t('LOG_' + provider.toUpperCase()) }} · {{ crmLabel(result.status) }}
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="rb-pagination">
                    <button class="rb-button" :disabled="page <= 1 || loading" @click="$emit('page', page - 1)">{{ t('PREVIOUS') }}</button>
                    <span>{{ page }} / {{ pageCount }}</span>
                    <button class="rb-button" :disabled="page >= pageCount || loading" @click="$emit('page', page + 1)">{{ t('NEXT') }}</button>
                </div>
            </main>`
    };

    const TableAssignment = {
        props: ['detail', 'halls', 'saving'],
        computed: {
            capacityWarning() {
                return this.detail.capacityMode !== 'off' && this.selectedTables.length > 0
                    && this.available.filter(table => this.selectedTables.includes(table.id))
                        .reduce((sum, table) => sum + table.capacity, 0) < this.detail.guests;
            }
        },
        data() {
            return {
                assignHall: this.detail.hallId ? String(this.detail.hallId) : '',
                selectedTables: [], available: [], version: 0
            };
        },
        methods: {
            t,
            async loadAvailable(preserve = false) {
                const version = ++this.version;
                if (!preserve) {
                    this.selectedTables = [];
                    this.available = [];
                }
                if (!this.assignHall) return;
                try {
                    const tables = await request('available', {restaurant_id: this.detail.restaurantId, id: this.detail.id, hallId: this.assignHall});
                    if (version !== this.version) return;
                    this.available = tables;
                    this.selectedTables = this.selectedTables.filter(id => tables.some(table => table.id === id));
                } catch (error) {
                    if (version === this.version) this.$emit('error', error.message);
                }
            },
            assignTables() {
                this.$emit('assign', {hallId: this.assignHall, tableIds: this.selectedTables.slice()});
            }
        },
        mounted() { this.loadAvailable(); },
        beforeDestroy() { this.version++; },
        template: `
            <div class="rb-assignment">
                <h3>{{ t('ASSIGN') }}</h3>
                <label>{{ t('ASSIGN_HALL') }}
                    <select v-model="assignHall" :disabled="saving" @change="loadAvailable(false)">
                        <option value="">{{ t('HALL') }}</option>
                        <option v-for="hall in halls" :key="hall.id" :value="String(hall.id)">{{ hall.name }}</option>
                    </select>
                </label>
                <p v-if="assignHall && !available.length">{{ t('NO_AVAILABLE') }}</p>
                <label v-for="table in available" :key="table.id" class="rb-table-option">
                    <input :disabled="saving" v-model="selectedTables" type="checkbox" :value="table.id">
                    <span>{{ table.name }} · {{ table.capacity }}</span>
                </label>
                <p v-if="capacityWarning" role="alert">{{ t('CAPACITY_WARNING') }}</p>
                <button class="rb-button rb-primary" :disabled="saving || !selectedTables.length" @click="assignTables">{{ t('SAVE') }}</button>
            </div>`
    };

    const ReservationDrawer = {
        components: {TableAssignment},
        props: ['id', 'statuses', 'halls'],
        data() { return {detail: null, saving: false, error: ''}; },
        async mounted() {
            try {
                const detail = await request('detail', {id: this.id});
                if (!this._isDestroyed) this.detail = detail;
            } catch (error) {
                this.$emit('error', error.message);
                this.$emit('close');
            }
        },
        methods: {
            ...formatters,
            closeDetail() { if (!this.saving) this.$emit('close'); },
            changeStatus(status) { this.save('status', {status}); },
            retryCrm(provider, result) {
                let resolution = '';
                if (result.pending) {
                    const entity = this.t('AMO_' + result.pending.toUpperCase());
                    resolution = window.prompt(entity + ' · ' + this.t('AMO_VERIFY'));
                    if (!resolution) return;
                }
                this.save('crm_retry', {provider, resolution});
            },
            async save(action, params = {}) {
                if (this.saving) return;
                this.saving = true;
                this.error = '';
                try {
                    this.detail = await request(action, {restaurant_id: this.detail.restaurantId, id: this.id, ...params, includeJournal: 'Y'}, true);
                    this.$emit('saved', action);
                } catch (error) {
                    this.error = error.message;
                    if (action === 'assign') await this.$refs.assignment.loadAvailable(true);
                } finally {
                    this.saving = false;
                }
            }
        },
        template: `
            <div v-if="detail" class="rb-overlay" @click.self="closeDetail">
                <section class="rb-drawer" role="dialog" aria-modal="true">
                    <div class="rb-section-heading">
                        <h2>#{{ detail.id }} · {{ detail.name || t('NO_CONTACT') }}</h2>
                        <button class="rb-icon-button" :aria-label="t('CLOSE')" @click="closeDetail">\u00d7</button>
                    </div>
                    <dl class="rb-details">
                        <dt>{{ t('SOURCE') }}</dt>
                        <dd>{{ sourceName(detail) }}</dd>
                        <dt>{{ t('PHONE') }}</dt>
                        <dd>{{ detail.phone || t('NO_PHONE') }}</dd>
                        <dt>{{ t('GUEST') }}</dt>
                        <dd>{{ detail.guests }}</dd>
                        <dt>{{ t('VISIT') }}</dt>
                        <dd>{{ detail.start }} – {{ detail.end }}</dd>
                        <dt>{{ t('HALL') }}</dt>
                        <dd><small>{{ detail.restaurant }}</small>{{ detail.hallName || t('WITHOUT_HALL') }}</dd>
                        <dt>{{ t('TABLES') }}</dt>
                        <dd>{{ tableNames(detail) }}</dd>
                        <dt>{{ t('USER') }}</dt>
                        <dd>{{ detail.userName || t('GUEST_USER') }}</dd>
                        <dt>{{ t('CREATED') }}</dt>
                        <dd>{{ detail.created }}</dd>
                        <dt>{{ t('COMMENT') }}</dt>
                        <dd class="rb-comment">{{ detail.comment || t('NO_COMMENT') }}</dd>
                        <template v-for="(result, provider) in detail.integrations">
                            <dt :key="provider">{{ t('LOG_' + provider.toUpperCase()) }}</dt>
                            <dd :key="provider + '-result'">{{ crmLabel(result.status) }}
                                <span v-if="result.error"> · {{ t(result.error) }}</span>
                                <div v-if="result.multiple">{{ t('AMO_MULTIPLE') }}</div>
                                <div v-for="(url, type) in result.links" :key="provider + type">
                                    <a :href="url" target="_blank" rel="noopener noreferrer">{{ type }} <span class="rb-direction rb-direction-diagonal" aria-hidden="true"></span>
                                    </a>
                                </div>
                                <button v-if="result.status === 'error'" class="rb-button" :disabled="saving" @click="retryCrm(provider, result)">{{ t('CRM_RETRY') }}</button>
                            </dd>
                        </template>
                    </dl>
                    <details v-if="detail.journal && detail.journal.length">
                        <summary>{{ t('LOG') }}</summary>
                        <p v-for="entry in detail.journal" :key="entry.ID">
                            {{ entry.CREATED_AT }} · {{ t('LOG_' + entry.PROVIDER.toUpperCase()) }}
                            · {{ t('LOG_' + entry.OPERATION.toUpperCase()) }}
                            <span v-if="Number(entry.REVISION)"> · {{ t('LOG_VERSION') }} {{ entry.REVISION }}</span>
                            · {{ t('LOG_ATTEMPT') }} {{ entry.ATTEMPT }}
                            · {{ t('LOG_' + entry.OUTCOME.toUpperCase()) }}
                            <span v-if="entry.ERROR_CODE"> · {{ t(entry.ERROR_CODE) }}</span>
                        </p>
                    </details>
                    <div class="rb-actions">
                        <button v-for="status in detail.transitions" :key="status" class="rb-button" :disabled="saving" @click="changeStatus(status)">{{ statuses[status] }}</button>
                    </div>
                    <p v-if="error" class="rb-alert rb-error" role="alert">{{ error }}</p>
                    <table-assignment v-if="!detail.tables.length && detail.transitions.length" ref="assignment" :detail="detail" :saving="saving" :halls="halls.filter(hall => hall.restaurantId === detail.restaurantId)" @assign="save('assign', $event)" @error="error = $event"></table-assignment>
                </section>
            </div>`
    };

    new Vue({
        el: root,
        components: {BoardFilters, ReservationTable, ReservationDrawer, HallOccupancy: BookingWorkspace.occupancy},
        mixins: [BookingWorkspace.occupancyState(request, config.now)],
        data: {
            filters: initial, statuses: config.statuses, halls: [], items: [], total: 0,
            page: Math.max(1, Number(query.get('page')) || 1), loading: false,
            error: '', notice: '', detailId: null, requestId: 0,
        },
        methods: {
            t,
            async loadList() {
                const id = ++this.requestId;
                this.loading = true;
                this.error = '';
                try {
                    const data = await request('list', Object.assign({}, this.filters, {page: this.page}));
                    if (id !== this.requestId) return;
                    this.items = data.items;
                    this.total = data.total;
                    this.page = data.page;
                    this.syncUrl();
                } catch (error) {
                    if (id === this.requestId) this.error = error.message;
                } finally {
                    if (id === this.requestId) this.loading = false;
                }
            },
            syncUrl() {
                const url = new URL(location.href);
                Object.keys(defaults).forEach(key => {
                    if (this.filters[key]) url.searchParams.set(key, this.filters[key]);
                    else url.searchParams.delete(key);
                });
                if (this.page > 1) url.searchParams.set('page', this.page);
                else url.searchParams.delete('page');
                history.replaceState(null, '', url.toString());
            },
            applyFilters(filters) {
                this.filters = filters;
                if (filters.status) this.filters.statusGroup = '';
                this.goPage(1);
            },
            sortBy(sort) {
                this.filters.sort = sort;
                this.goPage(1);
            },
            resetFilters() { this.filters = Object.assign({}, defaults); this.page = 1; this.loadList(); },
            goPage(page) { this.page = page; this.loadList(); },
            async loadHalls() {
                try { this.halls = await request('halls', {}); }
                catch (error) { this.error = error.message; }
            },
            openDetail(id) { this.detailId = id; },
            refresh(action) {
                this.notice = t('SUCCESS');
                this.loadList();
                if (action !== 'crm_retry') this.loadOccupancy();
            }
        },
        beforeDestroy() { this.requestId++; },
        mounted() {
            this.loadHalls();
            this.loadList();
            this.loadOccupancy();
            const bookingId = query.get('booking');
            if (bookingId && /^[1-9][0-9]*$/.test(bookingId)) this.openDetail(bookingId);
        },
    });
});
