window.bookingHostessVisits = function (context) {
    'use strict';

    const {t, request, detailUrl, guestName} = context;

    const VisitEditor = {
        props: ['item', 'sourceHalls', 'hallId', 'saving', 'loading'],
        data() {
            return {
                assignmentHallId: this.item.hallId || (this.item.tables.length ? this.hallId : 0),
                visitStart: this.item.start.replace(' ', 'T'),
                visitEnd: this.item.end.replace(' ', 'T'),
                selectedTables: this.item.tables.map(table => table.id),
                version: 0, choices: [], placesReady: false, loadingPlaces: false, error: ''
            };
        },
        computed: {
            capacityWarning() {
                return context.capacityMode !== 'off' && this.placesReady && this.selectedTables.length > 0
                    && this.choices.filter(table => this.selectedTables.includes(table.id))
                        .reduce((sum, table) => sum + table.capacity, 0) < this.item.guests;
            }
        },
        mounted() { this.loadPlaces(); },
        beforeDestroy() { this.version++; },
        methods: {
            t,
            async loadPlaces() {
                const version = ++this.version;
                this.error = '';
                this.choices = [];
                this.placesReady = false;
                this.loadingPlaces = false;
                if (!this.visitStart || !this.visitEnd || this.visitStart >= this.visitEnd) return;
                if (!this.assignmentHallId) {
                    this.selectedTables = [];
                    this.placesReady = true;
                    return;
                }
                this.loadingPlaces = true;
                try {
                    const choices = await request('hostess_available', {
                        id: this.item.id, hallId: this.assignmentHallId,
                        start: this.visitStart, end: this.visitEnd,
                    });
                    if (version !== this.version) return;
                    this.choices = choices;
                    const available = new Set(choices.map(table => table.id));
                    this.selectedTables = this.selectedTables.filter(id => available.has(id));
                    this.placesReady = true;
                } catch (error) {
                    if (version === this.version) this.error = error.message;
                } finally {
                    if (version === this.version) this.loadingPlaces = false;
                }
            },
            assign(item) {
                if (!this.placesReady || this.loadingPlaces || (item.tables.length && !this.selectedTables.length)) return;
                return this.$emit('move', {
                    id: this.item.id, hallId: this.assignmentHallId, tableIds: this.selectedTables.slice(),
                    start: this.visitStart, end: this.visitEnd,
                });
            },
        },
        template: `
            <form class="rb-hostess-assignment" @submit.prevent="assign(item)">
                <fieldset :disabled="saving || loading">
                    <p v-if="error" role="alert">{{ error }}</p>
                    <legend>{{ t('EDIT') }}</legend>
                    <p v-if="capacityWarning" role="alert">{{ t('CAPACITY_WARNING') }}</p>
                    <div class="rb-picker-field"><span class="rb-picker-label">{{ t('VISIT_START') }}</span>
                        <rb-date-time-picker v-model="visitStart" required @change="loadPlaces"></rb-date-time-picker>
                    </div>
                    <div class="rb-picker-field"><span class="rb-picker-label">{{ t('VISIT_END') }}</span>
                        <rb-date-time-picker v-model="visitEnd" required @change="loadPlaces"></rb-date-time-picker>
                    </div>
                    <p v-if="visitStart && visitEnd && visitStart >= visitEnd">{{ t('INVALID_INTERVAL') }}</p>
                    <label>{{ t('HALL') }}
                        <select v-model.number="assignmentHallId" @change="loadPlaces(item)">
                            <option v-for="hall in sourceHalls" :key="hall.id" :value="hall.id">{{ hall.name }}</option>
                        </select>
                    </label>
                    <p v-if="loadingPlaces" role="status">{{ t('LOADING') }}</p>
                    <label v-for="table in choices" :key="table.id">
                        <input type="checkbox" v-model="selectedTables" :value="table.id">
                        {{ table.name }} · {{ t('GUESTS') }}: {{ table.capacity }}
                    </label>
                    <p v-if="placesReady && assignmentHallId && !choices.length">{{ t('NO_TABLES') }}</p>
                    <button type="submit" class="rb-button rb-primary"
                        :disabled="!placesReady || loadingPlaces || (item.tables.length > 0 && !selectedTables.length)">
                        {{ t('SAVE') }}
                    </button>
                    <button type="button" class="rb-button" @click="$emit('cancel')">{{ t('CANCEL') }}</button>
                </fieldset>
            </form>`
    };

    const VisitCard = {
        props: ['item', 'statuses', 'actions', 'loading', 'saving'],
        methods: {
            t, detailUrl, guestName,
            tableNames(item) { return item.tables.map(table => table.name).join(', '); },
            visitActions(item) { return item.transitions.filter(status => this.actions[status]); },
            sourceName(item) { return this.t('SOURCE_' + (item.source || 'public').toUpperCase()); },
        },
        template: `
            <article :id="'rb-shift-visit-' + item.id" class="rb-hostess-visit">
                <div class="rb-hostess-visit-heading">
                    <a :href="detailUrl(item.id)"><strong>#{{ item.id }} · {{ guestName(item) }}</strong></a>
                    <span class="rb-status" :class="'rb-status-' + item.status">{{ statuses[item.status] }}</span>
                </div>
                <div>{{ item.start }} – {{ item.end }} · {{ t('GUESTS') }}: {{ item.guests }}</div>
                <div class="rb-hostess-source">{{ sourceName(item) }}</div>
                <div v-if="item.phone">{{ item.phone }}</div>
                <div v-if="item.comment" class="rb-hostess-source">{{ item.comment }}</div>
                <div v-if="item.tables.length">{{ item.hallName }} · {{ tableNames(item) }}</div>
                <div class="rb-hostess-actions">
                    <button v-if="item.canAssign" type="button" class="rb-button"
                        :disabled="loading || saving" @click="$emit('edit', item.id)">{{ t('EDIT') }}</button>
                    <button v-for="status in visitActions(item)" :key="status" type="button" class="rb-button"
                        :disabled="loading || saving" @click="$emit('status', item, status)">{{ t(actions[status]) }}</button>
                </div>
                <slot></slot>
            </article>`
    };

    const VisitGroups = {
        components: {VisitCard, VisitEditor},
        props: ['items', 'statuses', 'actions', 'loading', 'saving', 'sourceHalls', 'hallId', 'selectedId'],
        data() { return {collapsedGroups: {VISITS: false, UNASSIGNED: false}}; },
        computed: {
            groups() {
                return [
                    {key: 'VISITS', items: this.items.filter(item => item.tables.length)},
                    {key: 'UNASSIGNED', items: this.items.filter(item => !item.tables.length)},
                ];
            },
        },
        methods: {
            t,
            changeStatus(item, status) { this.$emit('status', item, status); }
        },
        template: `
            <section class="rb-panel rb-hostess-panel rb-hostess-visits-panel" :aria-busy="loading">
                <template v-for="group in groups">
                    <div :key="group.key + '-heading'" class="rb-hostess-group-heading">
                        <button type="button" class="rb-hostess-group-toggle" :aria-expanded="!collapsedGroups[group.key]"
                            @click="$set(collapsedGroups, group.key, !collapsedGroups[group.key])">
                            <span class="rb-hostess-chevron" aria-hidden="true"></span>
                            <span>{{ t(group.key) }}</span>
                            <span class="rb-hostess-count">{{ group.items.length }}</span>
                        </button>
                    </div>
                    <p v-if="!collapsedGroups[group.key] && !group.items.length && !loading" :key="group.key + '-empty'" class="rb-empty">{{ t('NO_VISITS') }}</p>
                    <visit-card v-for="item in group.items" v-show="!collapsedGroups[group.key]" :key="item.id"
                        :item="item" :statuses="statuses" :actions="actions" :loading="loading" :saving="saving"
                        @edit="$emit('edit', $event)" @status="changeStatus">
                        <visit-editor v-if="selectedId === item.id" :item="item" :source-halls="sourceHalls"
                            :hall-id="hallId" :loading="loading" :saving="saving"
                            @move="$emit('move', $event)" @cancel="$emit('edit', 0)"></visit-editor>
                    </visit-card>
                </template>
                <slot></slot>
            </section>`
    };

    const WaitlistQueue = {
        props: ['waitlist', 'waitlistHistory', 'tables', 'suggestions', 'saving', 'loading'],
        data() { return {collapsed: false, waitlistChoice: {}, waitlistTimes: {}}; },
        watch: {
            waitlist: {
                immediate: true,
                handler(items, previous = []) {
                    const starts = new Map(previous.map(item => [item.id, item.start]));
                    const choices = {};
                    const times = {};
                    for (const item of items) {
                        const unchanged = starts.get(item.id) === item.start;
                        const selected = this.waitlistChoice[item.id];
                        if (unchanged && this.matchingTables(item).some(table => table.id === selected)) {
                            choices[item.id] = selected;
                        }
                        times[item.id] = unchanged ? this.waitlistTimes[item.id] : item.start.replace(' ', 'T');
                    }
                    this.waitlistChoice = choices;
                    this.waitlistTimes = times;
                }
            }
        },
        methods: {
            t, detailUrl,
            matchingTables(request) {
                return this.tables.filter(table => (this.suggestions[table.id] || []).includes(request.id))
                    .sort((left, right) => (left.id === request.tableId ? -1 : 0)
                        - (right.id === request.tableId ? -1 : 0));
            },
            selectedWaitlistTable(request) {
                const tables = this.matchingTables(request);
                return tables.find(table => table.id === this.waitlistChoice[request.id]) || tables[0] || null;
            },
        },
        template: `
            <div>
                <div class="rb-hostess-visit-heading rb-hostess-waitlist-heading">
                    <button type="button" class="rb-hostess-group-toggle" :aria-expanded="!collapsed"
                        @click="collapsed = !collapsed">
                        <span class="rb-hostess-chevron" aria-hidden="true"></span>
                        <span>{{ t('WAITLIST') }}</span>
                        <span class="rb-hostess-count">{{ waitlist.length }}</span>
                    </button>
                    <button type="button" class="rb-button" @click="$emit('add')">{{ t('WAITLIST_ADD') }}</button>
                </div>
                <p v-if="!collapsed && !waitlist.length && !loading" class="rb-empty">{{ t('WAITLIST_EMPTY') }}</p>
                <article v-for="(request, index) in waitlist" v-show="!collapsed" :key="'waitlist-' + request.id" class="rb-hostess-visit">
                    <div class="rb-hostess-visit-heading">
                        <strong>#{{ index + 1 }} · {{ request.start }}</strong>
                        <span>{{ t('GUESTS') }}: {{ request.guests }}</span>
                    </div>
                    <div>{{ request.name || t('NO_CONTACT') }}<span v-if="request.phone"> · {{ request.phone }}</span></div>
                    <div v-if="request.tableName" class="rb-hostess-source">{{ t('WAITLIST_PREFERRED') }}: {{ request.tableName }}</div>
                    <div v-if="request.comment" class="rb-hostess-source">{{ request.comment }}</div>
                    <div class="rb-hostess-waitlist-assignment">
                        <div class="rb-picker-field"><span class="rb-picker-label">{{ t('VISIT_START') }}</span>
                            <rb-date-time-picker :value="waitlistTimes[request.id]" @input="$set(waitlistTimes, request.id, $event)"></rb-date-time-picker>
                        </div>
                        <button type="button" class="rb-button" :disabled="saving || loading || !waitlistTimes[request.id] || waitlistTimes[request.id] === request.start.replace(' ', 'T')"
                            @click="$emit('reschedule', request, waitlistTimes[request.id])">{{ t('WAITLIST_CHANGE_TIME') }}</button>
                    </div>
                    <div v-if="matchingTables(request).length" class="rb-hostess-waitlist-assignment">
                        <label>{{ t('WAITLIST_CHOOSE_TABLE') }}
                            <select :value="selectedWaitlistTable(request).id" @change="$set(waitlistChoice, request.id, Number($event.target.value))">
                                <option v-for="table in matchingTables(request)" :key="table.id" :value="table.id">
                                    {{ table.name }} · {{ t('SEATS') }}: {{ table.capacity }}{{ table.id === request.tableId ? ' · ' + t('WAITLIST_PREFERRED') : '' }}
                                </option>
                            </select>
                        </label>
                    </div>
                    <p v-else class="rb-hostess-source">{{ t('WAITLIST_NO_TABLE') }}</p>
                    <div class="rb-hostess-actions">
                        <button v-if="matchingTables(request).length" type="button" class="rb-button rb-primary" :disabled="saving || loading"
                            @click="$emit('book', request, selectedWaitlistTable(request))">{{ t('WAITLIST_BOOK') }}</button>
                        <button type="button" class="rb-button" :disabled="saving || loading" @click="$emit('close', request)">{{ t('WAITLIST_CLOSE') }}</button>
                    </div>
                </article>
                <details v-if="!collapsed && waitlistHistory.length" class="rb-hostess-waitlist-history">
                    <summary>{{ t('WAITLIST_HISTORY') }} ({{ waitlistHistory.length }})</summary>
                    <article v-for="request in waitlistHistory" :key="'history-' + request.id" class="rb-hostess-visit">
                        <strong>{{ request.start }} · {{ t('GUESTS') }}: {{ request.guests }}</strong>
                        <div>{{ request.name || t('NO_CONTACT') }} · {{ t(request.status === 'booked' ? 'WAITLIST_BOOKED_STATUS' : 'WAITLIST_CLOSED_STATUS') }}</div>
                        <a v-if="request.reservationId" :href="detailUrl(request.reservationId)">#{{ request.reservationId }}</a>
                    </article>
                </details>
            </div>`
    };

    return {VisitGroups, WaitlistQueue};
};
