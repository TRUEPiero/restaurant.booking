window.bookingHostessTables = function (context) {
    'use strict';

    const {t, request, detailUrl} = context;

    const ShiftFilter = {
        props: ['date', 'time', 'hallId', 'halls', 'mapView', 'live'],
        methods: {t},
        template: `
            <div class="rb-toolbar">
                <div class="rb-picker-field rb-hostess-filter-date"><span class="rb-picker-label">{{ t('DATE') }}</span><rb-date-picker :value="date" @change="$emit('filter', {date: $event})"></rb-date-picker></div>
                <div class="rb-picker-field rb-hostess-filter-time"><span class="rb-picker-label">{{ t(mapView === 'timeline' ? 'TIMELINE_START' : 'TIME') }}</span><rb-time-picker :value="time" @change="$emit('filter', {time: $event})"></rb-time-picker></div>
                <button type="button" class="rb-button" :aria-pressed="String(live)" @click="$emit('now')">{{ t('NOW') }}</button>
                <slot></slot>
                <label class="rb-hostess-filter-hall">{{ t('HALL') }}
                    <select :value="hallId" @change="$emit('filter', {hallId: Number($event.target.value)})">
                        <option v-if="!halls.length" :value="0">—</option>
                        <option v-for="hall in halls" :key="hall.id" :value="hall.id">{{ hall.name }}</option>
                    </select>
                </label>
                <button type="button" class="rb-button rb-primary" @click="$emit('create', 'phone')">{{ t('NEW_BOOKING') }}</button>
                <button type="button" class="rb-button" @click="$emit('waitlist')">{{ t('WAITLIST_ADD') }}</button>
            </div>`
    };

    const TableList = {
        props: ['tables', 'loading', 'selected'],
        methods: {t},
        template: `
            <ul class="rb-hostess-tables">
                <li v-for="table in tables" :key="table.id" :data-state="table.state"
                    :data-selected="selected.includes(table.id) ? 'Y' : null">
                    <button type="button" class="rb-hostess-table-button" :disabled="loading" @click="$emit('select', table)">
                        <strong>{{ table.name }}</strong>
                        <span v-if="table.pos && table.pos !== 'stale'">{{ t('POS_OPEN') }} {{ table.pos }}</span>
                        <span v-if="table.hallName">{{ table.hallName }}</span>
                        <span>{{ t('SEATS') }}: {{ table.capacity }}</span>
                        <span class="rb-hostess-table-state">{{ t(table.state.toUpperCase()) }}</span>
                    </button>
                </li>
            </ul>`
    };

    const TableSchedule = {
        props: ['timeline', 'tables', 'hallId', 'date', 'time', 'statuses', 'loading', 'active'],
        data() {
            const timelineHours = Array.from({length: 25}, (_, hour) => String(hour).padStart(2, '0') + ':00');
            return {
                version: 0,
                timelineHours,
                timelineSearch: {guests: 4, duration: 120},
                timelineAvailableIds: [],
                timelineChecking: false,
                timelineError: '',
            };
        },
        watch: {
            time() {
                if (this.active && !this.loading) this.loadTimelineAvailability();
            },
            timeline() {
                if (!this.active) return;
                this.loadTimelineAvailability();
                if (this.scrollOnLoad) this.scrollTimelineToTime();
                this.scrollOnLoad = false;
            },
            active(value) { if (!value) this.invalidate(); },
            loading(value) {
                if (value) {
                    this.scrollOnLoad = true;
                    this.invalidate();
                }
            }
        },
        beforeDestroy() { this.invalidate(); },
        computed: {
            joinedOptions() {
                if (this.timelineChecking) return [];
                const available = new Set(this.timelineAvailableIds);
                const byId = new Map(this.tables.map(table => [table.id, table]));
                const groups = new Map();
                for (const owner of this.tables) {
                    if (!owner.joinIds?.length) continue;
                    const ids = [owner.id, ...owner.joinIds].sort((a, b) => a - b);
                    const tables = ids.map(id => byId.get(id));
                    if (tables.some(table => !table || table.hallId !== owner.hallId || !available.has(table.id))) continue;
                    const capacity = tables.reduce((sum, table) => sum + table.capacity, 0);
                    if (capacity >= this.timelineSearch.guests) {
                        groups.set(ids.join(','), {owner, ids, capacity, label: tables.map(table => table.name).join(' + ')});
                    }
                }
                return [...groups.values()];
            },
            timelineRows() {
                return this.tables.map(table => ({
                    table,
                    visits: this.timeline.visits.filter(visit => visit.tableId === table.id),
                    closures: this.timeline.closures.filter(closure => closure.tableId === table.id),
                }));
            },
            timelineOpenSegments() {
                const segments = [];
                let start = -1;
                this.timeline.openSlots.forEach((open, index) => {
                    if (open && start < 0) start = index;
                    if (!open && start >= 0) {
                        segments.push({start, end: index});
                        start = -1;
                    }
                });
                if (start >= 0) segments.push({start, end: this.timeline.openSlots.length});
                return segments;
            },
        },
        methods: {
            t, detailUrl,
            invalidate() {
                this.version++;
                this.timelineChecking = false;
                this.timelineAvailableIds = [];
            },
            timelineClock(value) {
                const [date, time] = value.split('T');
                const [year, month, day] = date.split('-').map(Number);
                const [hour, minute] = time.split(':').map(Number);
                return Date.UTC(year, month - 1, day, hour, minute);
            },
            timelineBlockStyle(start, end) {
                const dayStart = this.timelineClock(this.date + 'T00:00');
                const first = Math.max(0, (this.timelineClock(start) - dayStart) / 60000);
                const last = Math.min(1440, (this.timelineClock(end) - dayStart) / 60000);
                return {
                    left: (first / 1440 * 100) + '%',
                    width: (Math.max(0, last - first) / 1440 * 100) + '%',
                };
            },
            timelineSlotStyle(segment) {
                return {
                    left: (segment.start / 144 * 100) + '%',
                    width: ((segment.end - segment.start) / 144 * 100) + '%',
                };
            },
            timelineVisitTitle(visit) {
                return '#' + visit.id + ' · ' + visit.start.replace('T', ' ') + ' – '
                    + visit.end.replace('T', ' ') + ' · ' + this.statuses[visit.status]
                    + ' · ' + this.t('GUESTS') + ': ' + visit.guests;
            },
            timelineSearchStart() {
                return this.date + 'T' + this.time;
            },
            timelineSearchEnd() {
                const start = this.timelineClock(this.timelineSearchStart());
                const end = new Date(start + this.timelineSearch.duration * 60000);
                return end.toISOString().slice(0, 16);
            },
            timelineFits(table) {
                return !this.timelineChecking && this.timelineAvailableIds.includes(table.id)
                    && table.capacity >= this.timelineSearch.guests;
            },
            scrollTimelineToTime() {
                this.$nextTick(() => {
                    const scroll = this.$refs.timelineScroll;
                    if (!scroll) return;
                    const minutes = Number(this.time.slice(0, 2)) * 60
                        + Number(this.time.slice(3, 5));
                    scroll.scrollLeft = 160 + minutes * 2 - scroll.clientWidth * 0.3;
                });
            },
            async loadTimelineAvailability() {
                const version = ++this.version;
                this.timelineAvailableIds = [];
                this.timelineError = '';
                if (!this.active || !this.hallId || !this.time
                    || !Number.isInteger(this.timelineSearch.guests) || this.timelineSearch.guests < 1
                    || !/^\d\d:\d\d$/.test(this.time)) {
                    this.timelineChecking = false;
                    return;
                }
                this.timelineChecking = true;
                try {
                    const hallIds = [...new Set(this.tables.map(table => table.hallId || this.hallId))];
                    const results = await Promise.all(hallIds.map(hallId => request('manual_available', {
                        hallId, source: 'phone', start: this.timelineSearchStart(),
                        duration: this.timelineSearch.duration,
                    })));
                    if (version !== this.version) return;
                    this.timelineAvailableIds = results.flatMap(tables => tables.map(table => table.id));
                } catch (error) {
                    if (version === this.version) this.timelineError = error.message;
                } finally {
                    if (version === this.version) this.timelineChecking = false;
                }
            },
            openTimelineBooking(table, group = null) {
                if (!group && !this.timelineFits(table)) return;
                this.$emit('create', 'phone', table, {
                    groupOwner: group?.owner.id || 0, tableIds: group?.ids,
                    start: this.timelineSearchStart(), guests: this.timelineSearch.guests,
                    duration: this.timelineSearch.duration,
                });
            },
        },
        template: `
            <div class="rb-hostess-timeline">
                <div class="rb-hostess-timeline-search">
                    <label>{{ t('GUESTS') }}<input type="number" v-model.number="timelineSearch.guests" min="1" max="1000" @input="loadTimelineAvailability"></label>
                    <label>{{ t('DURATION') }}
                        <select v-model.number="timelineSearch.duration" @change="loadTimelineAvailability">
                            <option v-for="minutes in [30, 60, 90, 120, 150, 180, 210, 240, 270, 300]" :key="minutes" :value="minutes">{{ minutes }} {{ t('MINUTES') }}</option>
                        </select>
                    </label>
                    <span v-if="timelineChecking" class="rb-hostess-timeline-hint">{{ t('LOADING') }}</span>
                    <span v-else-if="timelineError" class="rb-hostess-timeline-hint">{{ timelineError }}</span>
                    <span v-else class="rb-hostess-timeline-hint">{{ t('TIMELINE_MATCH') }}: {{ timelineRows.filter(row => timelineFits(row.table)).length }}</span>
                </div>
                <div v-if="joinedOptions.length" class="rb-actions">
                    <button v-for="group in joinedOptions" :key="group.owner.id" type="button" class="rb-button"
                        @click="openTimelineBooking(group.owner, group)">
                        {{ group.label }} · {{ t('SEATS') }}: {{ group.capacity }}
                    </button>
                </div>
                <div class="rb-hostess-timeline-legend">
                    <span class="rb-hostess-timeline-key rb-hostess-timeline-key-free">{{ t('FREE') }}</span>
                    <span class="rb-hostess-timeline-key rb-hostess-timeline-key-busy">{{ t('BUSY') }}</span>
                    <span class="rb-hostess-timeline-key rb-hostess-timeline-key-closed">{{ t('CLOSED') }}</span>
                </div>
                <div v-if="timelineRows.length" ref="timelineScroll" class="rb-hostess-timeline-scroll">
                    <div class="rb-hostess-timeline-grid">
                        <div class="rb-hostess-timeline-label rb-hostess-timeline-corner">{{ t('SEATS') }}</div>
                        <div class="rb-hostess-timeline-axis">
                            <span v-for="(hour, index) in timelineHours" :key="hour"
                                :class="{'rb-hostess-timeline-last-hour': index === 24}"
                                :style="{left: (index / 24 * 100) + '%'}">{{ hour }}</span>
                        </div>
                        <template v-for="row in timelineRows">
                            <div :key="'label-' + row.table.id" class="rb-hostess-timeline-label">
                                <strong>{{ row.table.name }}</strong>
                                <small v-if="row.table.pos && row.table.pos !== 'stale'">{{ t('POS_OPEN') }} {{ row.table.pos }}</small>
                                <small v-if="row.table.hallName">{{ row.table.hallName }}</small><small>{{ row.table.capacity }} {{ t('SEATS') }}</small>
                            </div>
                            <div :key="'track-' + row.table.id" class="rb-hostess-timeline-track" :data-shift-table="row.table.id">
                                <span v-for="(segment, index) in timelineOpenSegments" :key="'open-' + index"
                                    class="rb-hostess-timeline-open" :style="timelineSlotStyle(segment)"></span>
                                <span v-for="(closure, index) in row.closures" :key="'closure-' + index"
                                    class="rb-hostess-timeline-closure" :style="timelineBlockStyle(closure.start, closure.end)"
                                    :title="t('CLOSED') + ': ' + closure.start.replace('T', ' ') + ' – ' + closure.end.replace('T', ' ')"></span>
                                <a v-for="visit in row.visits" :key="'visit-' + visit.id" :href="detailUrl(visit.id)"
                                    draggable="false" @pointerdown="$emit('drag-visit', $event, visit.id, row.table.id, true)"
                                    class="rb-hostess-timeline-visit" :class="'rb-hostess-timeline-' + visit.state"
                                    :style="timelineBlockStyle(visit.start, visit.end)" :title="timelineVisitTitle(visit)">
                                    #{{ visit.id }} · {{ visit.start.slice(11, 16) }}–{{ visit.end.slice(11, 16) }}
                                </a>
                                <button v-if="timelineFits(row.table)" type="button" class="rb-hostess-timeline-choice"
                                    :style="timelineBlockStyle(timelineSearchStart(), timelineSearchEnd())"
                                    :aria-label="t('TIMELINE_BOOK') + ': ' + row.table.name"
                                    :title="t('TIMELINE_BOOK') + ': ' + row.table.name" @click="openTimelineBooking(row.table)">{{ t('TIMELINE_BOOK') }}</button>
                            </div>
                        </template>
                    </div>
                </div>
                <p v-else-if="!loading" class="rb-empty">{{ t('NO_HALL_TABLES') }}</p>
            </div>`
    };

    return {ShiftFilter, TableList, TableSchedule};
};
