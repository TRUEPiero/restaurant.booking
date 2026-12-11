(function () {
    'use strict';

    function mount() {
        const source = document.getElementById('booking-hostess-config');
        const root = document.getElementById('booking-hostess');
        if (!source || !root || root.__vue__ || typeof Vue === 'undefined') return;

        const config = JSON.parse(source.textContent);
        const timeOptions = Array.from({length: 144}, (_, index) => {
            const hours = String(Math.floor(index / 6)).padStart(2, '0');
            const minutes = String(index % 6 * 10).padStart(2, '0');
            return hours + ':' + minutes;
        });
        const timelineHours = Array.from({length: 25}, (_, hour) => String(hour).padStart(2, '0') + ':00');
        let stage = null;
        let tableBoxes = new Map();
        let tableNodes = new Map();
        let focusLayer = null;
        let focusShade = null;
        let focusedTableId = 0;
        let mapBounds = null;
        let roomBounds = null;
        let fitScale = 1;
        let renderFloor = null;
        let activePan = null;
        let resizeObserver = null;
        let loadVersion = 0;
        let selectionVersion = 0;
        let createVersion = 0;
        let timelineVersion = 0;
        let timelineRefreshTimer = null;
        let noticeTimer = null;
        let reservationNoticeTimer = null;

        new Vue({
            el: '#booking-hostess',
            data: {
                date: config.now.slice(0, 10),
                time: config.now.slice(11, 16),
                hallId: 0,
                halls: [],
                sourceHalls: [],
                items: [],
                tables: [],
                waitlist: [],
                waitlistHistory: [],
                collapsedGroups: {VISITS: false, UNASSIGNED: false, WAITLIST: false},
                waitlistChoice: {},
                waitlistTimes: {},
                suggestions: {},
                waitlistForm: null,
                waitlistError: '',
                closureForm: null,
                closureError: '',
                closureWarningIds: [],
                busyLabels: [],
                mapView: 'map',
                timeline: {visits: [], closures: [], openSlots: []},
                timelineHours,
                timelineSearch: {guests: 4, duration: 120},
                timelineAvailableIds: [],
                timelineChecking: false,
                timelineError: '',
                selectedMapTable: null,
                tablePopupStyle: {left: '12px', top: '12px'},
                statuses: config.statuses,
                actions: config.actions,
                hasMap: false,
                loading: false,
                loadingPlaces: false,
                saving: false,
                error: '',
                notice: '',
                selectedId: 0,
                assignmentHallId: 0,
                visitStart: '',
                visitEnd: '',
                placesReady: false,
                choices: [],
                selectedTables: [],
                createForm: null,
                createDate: '',
                createTime: '',
                createRequiresTable: false,
                createRequestedTableId: 0,
                createChoices: [],
                createLoading: false,
                createReady: false,
                createError: '',
                createdReservation: null,
            },
            watch: {
                notice(value) {
                    window.clearTimeout(noticeTimer);
                    if (value) {
                        noticeTimer = window.setTimeout(() => { this.notice = ''; }, 7000);
                    }
                },
                createdReservation(value) {
                    window.clearTimeout(reservationNoticeTimer);
                    if (value) {
                        reservationNoticeTimer = window.setTimeout(() => { this.createdReservation = null; }, 7000);
                    }
                },
            },
            computed: {
                currentGroupHallIds() {
                    const group = this.halls.find(item => item.id === this.hallId);
                    return group && group.hallIds ? group.hallIds : [this.hallId];
                },
                isCreateTimeValid() {
                    return !this.createForm || this.createForm.source !== 'phone'
                        || /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(this.createTime);
                },
                requestedTableUnavailable() {
                    return this.createReady && this.createForm
                        && this.createForm.source === 'walk_in' && this.createRequestedTableId > 0
                        && !this.createChoices.some(table => table.id === this.createRequestedTableId);
                },
                tableVisits() {
                    if (!this.selectedMapTable) return [];
                    const id = this.selectedMapTable.id;
                    return this.items.filter(item => item.tables.some(table => table.id === id));
                },
                matchingWaitlist() {
                    if (!this.selectedMapTable || this.selectedMapTable.state !== 'free') return [];
                    const ids = this.suggestions[this.selectedMapTable.id] || [];
                    return ids.map(id => this.waitlist.find(item => item.id === id)).filter(Boolean);
                },
                groups() {
                    return [
                        {key: 'VISITS', items: this.items.filter(item => item.tables.length)},
                        {key: 'UNASSIGNED', items: this.items.filter(item => !item.tables.length)},
                    ];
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
                t(key) { return config.messages[key] || key; },
                tableNames(item) { return item.tables.map(table => table.name).join(', '); },
                matchingTables(request) {
                    return this.tables.filter(table => (this.suggestions[table.id] || []).includes(request.id))
                        .sort((left, right) => (left.id === request.tableId ? -1 : 0)
                            - (right.id === request.tableId ? -1 : 0));
                },
                selectedWaitlistTable(request) {
                    const tables = this.matchingTables(request);
                    return tables.find(table => table.id === this.waitlistChoice[request.id]) || tables[0] || null;
                },
                visitActions(item) { return item.transitions.filter(status => this.actions[status]); },
                sourceName(item) { return this.t('SOURCE_' + (item.source || 'public').toUpperCase()); },
                guestName(item) { return item.name || this.t('NO_CONTACT'); },
                setMapView(view) {
                    if (this.mapView === view) return;
                    timelineVersion++;
                    this.timelineAvailableIds = [];
                    this.mapView = view;
                    if (view !== 'map') {
                        this.closeTable();
                        if (view === 'timeline') {
                            this.snapTimelineTime();
                            this.load();
                        }
                    } else {
                        this.$nextTick(() => {
                            this.fitMap();
                            if (renderFloor) renderFloor();
                        });
                    }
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
                changeFilterTime() {
                    if (this.mapView === 'timeline') this.snapTimelineTime();
                    this.load();
                },
                snapTimelineTime() {
                    if (!/^(?:[01]\d|2[0-3]):[0-5]\d$/.test(this.time)) return;
                    const minutes = Number(this.time.slice(0, 2)) * 60 + Number(this.time.slice(3, 5));
                    this.time = timeOptions[Math.min(143, Math.ceil(minutes / 10))];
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
                refreshTimelineIfVisible() {
                    if (this.mapView === 'timeline' && !document.hidden && !this.loading
                        && !this.saving && !this.createForm && !this.waitlistForm) {
                        this.load();
                    }
                },
                async loadTimelineAvailability() {
                    const version = ++timelineVersion;
                    this.timelineAvailableIds = [];
                    this.timelineError = '';
                    if (this.mapView !== 'timeline' || !this.hallId || !this.time
                        || !Number.isInteger(this.timelineSearch.guests) || this.timelineSearch.guests < 1
                        || !timeOptions.includes(this.time)) {
                        this.timelineChecking = false;
                        return;
                    }
                    this.timelineChecking = true;
                    try {
                        const hallIds = [...new Set(this.tables.map(table => table.hallId || this.hallId))];
                        const results = await Promise.all(hallIds.map(hallId => this.request('manual_available', {
                            hallId, source: 'phone', start: this.timelineSearchStart(),
                            duration: this.timelineSearch.duration,
                        })));
                        if (version !== timelineVersion) return;
                        this.timelineAvailableIds = results.flatMap(tables => tables.map(table => table.id));
                    } catch (error) {
                        if (version === timelineVersion) this.timelineError = error.message;
                    } finally {
                        if (version === timelineVersion) this.timelineChecking = false;
                    }
                },
                openTimelineBooking(table) {
                    if (!this.timelineFits(table)) return;
                    this.openCreate('phone', table, {
                        start: this.timelineSearchStart(), guests: this.timelineSearch.guests,
                        duration: this.timelineSearch.duration,
                    });
                },
                openTableFromList(table) {
                    this.mapView = 'map';
                    this.$nextTick(() => {
                        this.fitMap();
                        if (renderFloor) renderFloor();
                        this.selectMapTable(table);
                    });
                },
                selectMapTable(table) {
                    if (this.createForm && table) {
                        if (this.createForm.hallId !== (table.hallId || this.hallId)) {
                            this.createForm.hallId = table.hallId || this.hallId;
                            this.createForm.tableIds = [table.id];
                            this.loadCreateTables();
                            this.refreshMapSelection();
                            return;
                        }
                        const available = this.createChoices.some(choice => choice.id === table.id);
                        if (available) {
                            const index = this.createForm.tableIds.indexOf(table.id);
                            if (index >= 0) this.createForm.tableIds.splice(index, 1);
                            else this.createForm.tableIds.push(table.id);
                            this.changeCreateTables();
                            this.refreshMapSelection();
                        } else {
                            this.createError = this.t('SELECT_AVAILABLE_TABLE');
                        }
                        return;
                    }
                    this.selectedMapTable = table;
                    this.refreshMapSelection();
                    this.$nextTick(() => this.updateTableFocus());
                },
                closeTable() {
                    this.selectedMapTable = null;
                    this.refreshMapSelection();
                },
                refreshMapSelection() {
                    if (!stage) return;
                    this.updateTableFocus();
                },
                updateTableFocus() {
                    this.updateFocusLayer();
                    const table = this.selectedMapTable;
                    const box = table && tableBoxes.get(table.id);
                    const frame = this.$refs.map;
                    if (!stage || !box || !frame) {
                        return;
                    }

                    const scale = stage.scaleX();
                    const focus = {
                        x: stage.x() + box.x * scale,
                        y: stage.y() + box.y * scale,
                        width: box.width * scale,
                        height: box.height * scale,
                    };
                    const detail = this.$refs.tableDetail;
                    const popupWidth = detail ? detail.offsetWidth : Math.min(340, frame.clientWidth - 24);
                    const popupHeight = detail ? detail.offsetHeight : 260;
                    const gap = 12;
                    let left = focus.x + focus.width + gap;
                    if (left + popupWidth > frame.clientWidth - gap) {
                        left = focus.x - popupWidth - gap;
                    }
                    if (left < gap) {
                        left = Math.max(gap, Math.min(focus.x, frame.clientWidth - popupWidth - gap));
                    }
                    const top = Math.max(gap, Math.min(
                        focus.y + focus.height / 2 - popupHeight / 2,
                        frame.clientHeight - popupHeight - gap
                    ));
                    this.tablePopupStyle = {left: left + 'px', top: top + 'px'};
                },
                updateFocusLayer() {
                    if (!stage || !focusLayer) return;
                    const tableId = this.selectedMapTable ? this.selectedMapTable.id : 0;
                    if (tableId !== focusedTableId) {
                        focusLayer.destroyChildren();
                        focusShade = null;
                        focusedTableId = tableId;
                        const tableNode = tableNodes.get(tableId);
                        if (tableNode) {
                            focusShade = new Konva.Rect({fill: 'rgba(13,30,38,0.48)'});
                            focusLayer.add(focusShade);
                            const highlightedTable = Konva.Node.create(tableNode.toObject());
                            highlightedTable.position(tableNode.getAbsolutePosition(stage));
                            highlightedTable.listening(false);
                            highlightedTable.draggable(false);
                            focusLayer.add(highlightedTable);
                        }
                    }
                    if (focusShade) {
                        const scale = stage.scaleX();
                        focusShade.setAttrs({
                            x: -stage.x() / scale, y: -stage.y() / scale,
                            width: stage.width() / scale, height: stage.height() / scale,
                        });
                    }
                    focusLayer.batchDraw();
                },
                openCreate(source, table = null, preset = null) {
                    if (table && table.state !== 'free' && !preset) return;
                    this.closeWaitlistForm();
                    const localStart = preset ? preset.start : this.date + 'T' + this.time;
                    this.createForm = {
                        source, hallId: table ? (table.hallId || this.hallId) : 0,
                        tableIds: table ? [table.id] : [], start: localStart,
                        duration: preset ? preset.duration : 120,
                        guests: preset ? preset.guests : 2, name: '', phone: '', comment: '',
                    };
                    this.createDate = localStart.slice(0, 10);
                    this.createTime = localStart.slice(11, 16);
                    this.createRequiresTable = !!table;
                    this.createRequestedTableId = table ? table.id : 0;
                    this.selectedMapTable = null;
                    this.createError = '';
                    this.createdReservation = null;
                    this.loadCreateTables();
                    this.refreshMapSelection();
                },
                openClosure(table) {
                    this.closureForm = {
                        tableId: table.id, tableName: table.name,
                        start: this.date + 'T' + this.time, end: '', reason: '',
                    };
                    this.closureError = '';
                    this.closureWarningIds = [];
                    this.closeTable();
                },
                closeClosure() {
                    if (this.saving) return;
                    this.closureForm = null;
                    this.closureError = '';
                    this.closureWarningIds = [];
                },
                async submitClosure() {
                    if (!this.closureForm || this.saving) return;
                    const form = this.closureForm;
                    this.saving = true;
                    this.closureError = '';
                    try {
                        const values = {
                            tableId: form.tableId, start: form.start, end: form.end, reason: form.reason,
                        };
                        if (this.closureWarningIds.length) values.confirmedIds = this.closureWarningIds;
                        const outcome = await this.request('table_closure_create', values, true);
                        if (!outcome.id) {
                            this.closureWarningIds = outcome.affectedIds;
                            return;
                        }
                        this.closureForm = null;
                        this.closureWarningIds = [];
                        await this.load();
                        if (this.error) {
                            this.error = this.t('CLOSURE_SAVED') + ' ' + this.error;
                        } else {
                            this.notice = this.t('CLOSURE_SAVED');
                        }
                    } catch (error) {
                        this.closureError = error.message;
                    } finally {
                        this.saving = false;
                    }
                },
                closeCreate() {
                    createVersion++;
                    this.createForm = null;
                    this.createRequiresTable = false;
                    this.createRequestedTableId = 0;
                    this.createChoices = [];
                    this.createError = '';
                    this.refreshMapSelection();
                },
                openWaitlist() {
                    if (this.createForm) this.closeCreate();
                    this.waitlistForm = {
                        start: this.date + 'T' + this.time,
                        guests: 2, name: '', phone: '', comment: '',
                    };
                    this.waitlistError = '';
                },
                closeWaitlistForm() {
                    this.waitlistForm = null;
                    this.waitlistError = '';
                },
                async submitWaitlist() {
                    if (!this.waitlistForm || this.saving) return;
                    this.saving = true;
                    this.waitlistError = '';
                    try {
                        await this.request('waitlist_create', this.waitlistForm, true);
                        this.closeWaitlistForm();
                        await this.load();
                        if (!this.error) this.notice = this.t('WAITLIST_CREATED');
                    } catch (error) {
                        this.waitlistError = error.message;
                    } finally {
                        this.saving = false;
                    }
                },
                async closeWaitlist(item) {
                    if (this.saving || !window.confirm(this.t('WAITLIST_CLOSE_CONFIRM'))) return;
                    this.saving = true;
                    this.error = '';
                    try {
                        await this.request('waitlist_close', {id: item.id}, true);
                        await this.load();
                        if (!this.error) this.notice = this.t('WAITLIST_CLOSED');
                    } catch (error) {
                        this.error = error.message;
                    } finally {
                        this.saving = false;
                    }
                },
                async rescheduleWaitlist(item) {
                    const start = this.waitlistTimes[item.id];
                    if (this.saving || !start || start === item.start.replace(' ', 'T')) return;
                    this.saving = true;
                    this.error = '';
                    try {
                        await this.request('waitlist_reschedule', {id: item.id, start}, true);
                        [this.date, this.time] = start.split('T');
                        await this.load();
                        if (!this.error) this.notice = this.t('WAITLIST_TIME_SAVED');
                    } catch (error) {
                        this.error = error.message;
                    } finally {
                        this.saving = false;
                    }
                },
                async bookWaitlist(item, table) {
                    if (!table || this.saving) return;
                    this.saving = true;
                    this.error = '';
                    try {
                        const reservation = await this.request('waitlist_book', {
                            id: item.id, hallId: table.hallId || this.hallId, tableId: table.id,
                        }, true);
                        this.date = reservation.start.slice(0, 10);
                        this.time = reservation.start.slice(11, 16);
                        await this.load();
                        this.createdReservation = reservation;
                    } catch (error) {
                        this.error = error.message;
                        await this.load();
                        this.error = error.message;
                    } finally {
                        this.saving = false;
                    }
                },
                handleEscape(event) {
                    if (event.key === 'Escape' && this.waitlistForm) {
                        this.closeWaitlistForm();
                    } else if (event.key === 'Escape' && this.createForm) {
                        this.closeCreate();
                    } else if (event.key === 'Escape' && this.selectedMapTable) {
                        this.closeTable();
                    }
                },
                changeCreateTables() {
                    if (this.createForm.tableIds.length) this.createError = '';
                    if (this.createRequestedTableId
                        && !this.createForm.tableIds.includes(this.createRequestedTableId)) {
                        this.createRequestedTableId = 0;
                    }
                    this.refreshMapSelection();
                },
                changeCreateStart() {
                    if (!this.createForm) return;
                    if (!this.isCreateTimeValid) {
                        createVersion++;
                        this.createChoices = [];
                        this.createReady = false;
                        this.createLoading = false;
                        this.createError = this.t('INVALID_VISIT_TIME');
                        return;
                    }
                    this.createForm.start = this.createDate + 'T' + this.createTime;
                    this.loadCreateTables();
                },
                async loadCreateTables() {
                    const version = ++createVersion;
                    const form = this.createForm;
                    this.createChoices = [];
                    this.createReady = false;
                    this.createError = '';
                    if (!form || !form.hallId) {
                        if (form) {
                            form.tableIds = [];
                        }
                        this.createLoading = false;
                        this.createReady = true;
                        return;
                    }
                    this.createLoading = true;
                    try {
                        const tables = await this.request('manual_available', {
                            hallId: form.hallId, source: form.source,
                            start: form.start, duration: form.duration,
                        });
                        if (this.createForm !== form || version !== createVersion) return;
                        this.createChoices = tables;
                        const available = new Set(tables.map(table => table.id));
                        form.tableIds = form.tableIds.filter(id => available.has(id));
                        if (this.createRequestedTableId && available.has(this.createRequestedTableId)
                            && !form.tableIds.includes(this.createRequestedTableId)) {
                            form.tableIds.push(this.createRequestedTableId);
                        }
                        this.refreshMapSelection();
                        this.createReady = true;
                    } catch (error) {
                        if (this.createForm === form && version === createVersion) this.createError = error.message;
                    } finally {
                        if (this.createForm === form && version === createVersion) this.createLoading = false;
                    }
                },
                async submitCreate() {
                    const form = this.createForm;
                    if (!form || this.saving || this.createLoading || !this.createReady) return;
                    if (!this.isCreateTimeValid) {
                        this.createError = this.t('INVALID_VISIT_TIME');
                        return;
                    }
                    if (form.source === 'walk_in' && !form.tableIds.length) {
                        this.createError = this.t('SELECT_TABLE');
                        return;
                    }
                    if (this.createRequiresTable && !form.tableIds.length) {
                        this.createError = this.t('SELECT_AVAILABLE_TABLE');
                        return;
                    }
                    this.saving = true;
                    this.createError = '';
                    try {
                        const values = Object.assign({}, form, {tableIds: form.tableIds.slice()});
                        const reservation = await this.request('manual_create', values, true);
                        const group = this.halls.find(item => (item.hallIds || [item.id]).includes(reservation.hallId));
                        this.hallId = group ? group.id : this.hallId;
                        this.date = reservation.start.slice(0, 10);
                        this.time = reservation.start.slice(11, 16);
                        this.closeCreate();
                        await this.load();
                        this.createdReservation = reservation;
                    } catch (error) {
                        this.createError = error.message;
                        await this.loadCreateTables();
                        this.createError = error.message;
                    } finally {
                        this.saving = false;
                    }
                },
                detailUrl(id) {
                    const url = new URL('booking_reservation_board.php', location.href);
                    url.searchParams.set('booking', id);
                    url.searchParams.set('lang', new URL(config.api, location.href).searchParams.get('lang'));
                    return url.href;
                },
                async request(action, params, post = false) {
                    const url = new URL(config.api, location.href);
                    url.searchParams.set('action', action);
                    const options = {credentials: 'same-origin'};
                    if (post) {
                        options.method = 'POST';
                        options.body = new URLSearchParams({sessid: config.sessid});
                        Object.entries(params).forEach(([key, value]) => {
                            if (Array.isArray(value)) {
                                value.forEach(item => options.body.append(key + '[]', item));
                            } else {
                                options.body.set(key, value);
                            }
                        });
                    } else {
                        Object.entries(params).forEach(([key, value]) => url.searchParams.set(key, value));
                    }
                    const response = await fetch(url.href, options);
                    const result = await response.json().catch(() => null);
                    if (!response.ok || !result || !result.ok) {
                        throw new Error(result && result.error || this.t('ERROR'));
                    }
                    return result.data;
                },
                async load() {
                    if (this.mapView === 'timeline' && this.time) this.snapTimelineTime();
                    const version = ++loadVersion;
                    timelineVersion++;
                    this.timelineAvailableIds = [];
                    this.timelineChecking = false;
                    this.clearSelection();
                    this.error = '';
                    this.notice = '';
                    if (!this.date || !this.time) {
                        this.items = [];
                        this.tables = [];
                        this.timeline = {visits: [], closures: [], openSlots: []};
                        this.timelineAvailableIds = [];
                        this.waitlist = [];
                        this.waitlistHistory = [];
                        this.waitlistChoice = {};
                        this.waitlistTimes = {};
                        this.suggestions = {};
                        this.clearMap();
                        this.loading = false;
                        return;
                    }

                    this.loading = true;
                    try {
                        const params = {at: this.date + 'T' + this.time};
                        if (this.hallId) params.hallId = this.hallId;
                        const data = await this.request('hostess', params);
                        if (version !== loadVersion) return;
                        this.clearMap();
                        this.hallId = data.hallId;
                        this.halls = data.halls;
                        this.sourceHalls = data.sourceHalls || data.halls;
                        this.items = data.items;
                        this.tables = data.tables;
                        this.timeline = data.timeline || {visits: [], closures: [], openSlots: []};
                        this.waitlist = data.waitlist || [];
                        this.waitlistHistory = data.waitlistHistory || [];
                        this.waitlistChoice = {};
                        this.waitlistTimes = this.waitlist.reduce((times, item) => {
                            times[item.id] = item.start.replace(' ', 'T');
                            return times;
                        }, {});
                        this.suggestions = data.suggestions || {};
                        this.showMap(data.map, data.backgroundUrl, data.backgrounds);
                        await this.$nextTick();
                        if (this.hasMap) {
                            this.fitMap();
                            if (renderFloor) renderFloor();
                        }
                        if (this.mapView === 'timeline') {
                            this.loadTimelineAvailability();
                            this.scrollTimelineToTime();
                        }
                    } catch (error) {
                        if (version === loadVersion) {
                            this.error = error.message;
                            this.items = [];
                            this.tables = [];
                            this.timeline = {visits: [], closures: [], openSlots: []};
                            this.timelineAvailableIds = [];
                            this.waitlist = [];
                            this.waitlistHistory = [];
                            this.waitlistChoice = {};
                            this.waitlistTimes = {};
                            this.suggestions = {};
                            this.clearMap();
                        }
                    } finally {
                        if (version === loadVersion) this.loading = false;
                    }
                },
                clearMap() {
                    this.hasMap = false;
                    this.busyLabels = [];
                    this.selectedMapTable = null;
                    if (resizeObserver) resizeObserver.disconnect();
                    if (stage) stage.destroy();
                    tableBoxes = new Map();
                    tableNodes = new Map();
                    focusLayer = null;
                    focusShade = null;
                    focusedTableId = 0;
                    resizeObserver = null;
                    stage = null;
                    mapBounds = null;
                    roomBounds = null;
                    renderFloor = null;
                    activePan = null;
                },
                showMap(map, backgroundUrl, backgrounds = null) {
                    if (!window.Konva || !map || map.className !== 'Stage' || !map.attrs) return;
                    const width = Number(map.attrs.width);
                    const height = Number(map.attrs.height);
                    if (!(width > 0) || !(height > 0)) return;

                    try {
                        stage = Konva.Node.create(map, this.$refs.map);
                        window.RestaurantBookingLocalizeMap(stage, this.t);
                        stage.draggable(false);
                        stage.listening(true);
                        stage.getChildren().forEach(layer => layer.listening(false));
                        const content = stage.getClientRect({skipTransform: true});
                        const room = stage.find(node => node.getAttr('objectType') === 'room')[0];
                        roomBounds = backgrounds ? null : (room ? room.getClientRect({relativeTo: stage}) : null);
                        const left = Math.min(0, content.x - 20);
                        const top = Math.min(0, content.y - 20);
                        const right = Math.max(width, content.x + content.width + 20);
                        const bottom = Math.max(height, content.y + content.height + 20);
                        mapBounds = {left, top, width: right - left, height: bottom - top};
                        const background = map.attrs.background || {};
                        const floor = new Konva.Layer({listening: false});
                        stage.add(floor);
                        floor.moveToBottom();
                        renderFloor = () => {
                            const viewportWidth = stage.width() / fitScale;
                            const viewportHeight = stage.height() / fitScale;
                            if (backgrounds) {
                                floor.destroyChildren();
                                backgrounds.forEach(item => BookingMapBackground.render(floor,
                                    item.background, {x: item.x, y: item.y, width: item.width, height: item.height},
                                    item.url, {width: item.width, height: item.height}, true, item.clipPoints));
                            } else {
                                BookingMapBackground.render(floor, background, {
                                    x: left - viewportWidth, y: top - viewportHeight,
                                    width: viewportWidth * 3, height: viewportHeight * 3,
                                }, backgroundUrl, {width, height});
                            }
                        };
                        const labels = new Konva.Layer();
                        const tablesById = new Map(this.tables.map(table => [table.id, table]));
                        const tablesByCode = new Map(this.tables.filter(table => table.code).map(table => [table.code, table]));
                        const objects = stage.find(node => node.getAttr('objectType') === 'table'
                            || node.getAttr('tableId') != null);
                        objects.forEach(node => {
                            const table = tablesById.get(Number(node.getAttr('tableId')))
                                || tablesByCode.get(node.getAttr('uuid'));
                            if (!table) return;
                            const surface = node.getClassName() === 'Group'
                                ? node.findOne('.table-surface') : node;
                            if (surface && table.state === 'busy') {
                                surface.stroke('#dc2626');
                                surface.strokeWidth(4);
                            }
                            if (surface && table.state === 'closed') surface.fill('#7c8991');
                            const box = node.getClientRect({relativeTo: stage});
                            const circle = node.getClassName() === 'Circle' || node.getClassName() === 'Ellipse';
                            const outline = circle
                                ? new Konva.Ellipse({
                                    x: box.x + box.width / 2, y: box.y + box.height / 2,
                                    radiusX: box.width / 2, radiusY: box.height / 2,
                                })
                                : new Konva.Rect({x: box.x, y: box.y, width: box.width, height: box.height, cornerRadius: 4});
                            outline.setAttrs({fill: 'rgba(0,0,0,0.001)', strokeWidth: 0,
                                workspaceTableId: table.id});
                            labels.add(outline);
                            tableBoxes.set(table.id, box);
                            tableNodes.set(table.id, node);
                        });
                        stage.add(labels);
                        focusLayer = new Konva.Layer({listening: false});
                        stage.add(focusLayer);
                        this.refreshMapSelection();
                        this.hasMap = true;
                        const fit = () => {
                            if (!stage || !this.$refs.map.clientWidth) return;
                            this.fitMap();
                            renderFloor();
                        };
                        if (window.ResizeObserver) {
                            resizeObserver = new ResizeObserver(fit);
                            resizeObserver.observe(this.$refs.map);
                        }
                    } catch (error) {
                        this.clearMap();
                        this.error = this.t('ERROR');
                    }
                },
                fitMap() {
                    if (!stage || !mapBounds) return;
                    const width = this.$refs.map.clientWidth;
                    const height = this.$refs.map.clientHeight;
                    if (!width || !height) return;
                    fitScale = Math.min(width / mapBounds.width, height / mapBounds.height);
                    const centerX = roomBounds
                        ? roomBounds.x + roomBounds.width / 2
                        : mapBounds.left + mapBounds.width / 2;
                    const centerY = roomBounds
                        ? roomBounds.y + roomBounds.height / 2
                        : mapBounds.top + mapBounds.height / 2;
                    stage.size({width, height});
                    stage.scale({x: fitScale, y: fitScale});
                    stage.position({
                        x: width / 2 - centerX * fitScale,
                        y: height / 2 - centerY * fitScale,
                    });
                    stage.batchDraw();
                    this.updateBusyLabels();
                    this.updateTableFocus();
                },
                updateBusyLabels() {
                    if (!stage) {
                        this.busyLabels = [];
                        return;
                    }

                    const scale = stage.scaleX();
                    this.busyLabels = this.tables.filter(table => table.state === 'busy' && table.busyUntil)
                        .reduce((labels, table) => {
                            const box = tableBoxes.get(table.id);
                            if (!box) return labels;

                            const end = table.busyUntil;
                            const until = end.slice(0, 10) === this.date
                                ? end.slice(11, 16)
                                : `${end.slice(8, 10)}.${end.slice(5, 7)} ${end.slice(11, 16)}`;
                            const center = stage.x() + (box.x + box.width / 2) * scale;
                            const middle = stage.y() + (box.y + box.height / 2) * scale;
                            labels.push({
                                id: table.id,
                                text: this.t('BUSY_UNTIL').replace('#TIME#', until),
                                left: `${center}px`,
                                top: `${middle}px`,
                            });
                            return labels;
                        }, []);
                },
                zoomMap(factor, point) {
                    if (!stage) return;
                    const current = stage.scaleX();
                    const next = Math.min(fitScale * 4, Math.max(fitScale, current * factor));
                    if (next === fitScale) {
                        this.fitMap();
                        return;
                    }
                    const anchor = point || {x: stage.width() / 2, y: stage.height() / 2};
                    stage.position({
                        x: anchor.x - (anchor.x - stage.x()) * next / current,
                        y: anchor.y - (anchor.y - stage.y()) * next / current,
                    });
                    stage.scale({x: next, y: next});
                    stage.batchDraw();
                    this.updateBusyLabels();
                    this.updateTableFocus();
                },
                zoomWheel(event) {
                    const bounds = this.$refs.map.getBoundingClientRect();
                    this.zoomMap(event.deltaY < 0 ? 1.15 : 1 / 1.15, {
                        x: event.clientX - bounds.left, y: event.clientY - bounds.top,
                    });
                },
                startPan(event) {
                    if (!stage || event.button !== 0 || !event.isPrimary) return;
                    activePan = {
                        id: event.pointerId, startX: event.clientX, startY: event.clientY,
                        viewX: stage.x(), viewY: stage.y(), moved: false,
                    };
                    event.currentTarget.setPointerCapture(event.pointerId);
                },
                pan(event) {
                    if (!stage || !activePan || activePan.id !== event.pointerId) return;
                    const dx = event.clientX - activePan.startX;
                    const dy = event.clientY - activePan.startY;
                    if (Math.hypot(dx, dy) > 5) activePan.moved = true;
                    if (activePan.moved && stage.scaleX() > fitScale) {
                        stage.position({x: activePan.viewX + dx, y: activePan.viewY + dy});
                        stage.batchDraw();
                        this.updateBusyLabels();
                        this.updateTableFocus();
                    }
                },
                stopPan(event) {
                    if (!activePan || activePan.id !== event.pointerId) return;
                    const isClick = !activePan.moved && event.type === 'pointerup';
                    activePan = null;
                    if (!isClick || !stage) return;
                    const bounds = stage.content.getBoundingClientRect();
                    let node = stage.getIntersection({x: event.clientX - bounds.left, y: event.clientY - bounds.top});
                    while (node && !node.getAttr('workspaceTableId')) node = node.getParent();
                    if (node) {
                        this.selectMapTable(this.tables.find(table => table.id === node.getAttr('workspaceTableId')) || null);
                    } else if (this.selectedMapTable) {
                        this.closeTable();
                    }
                },
                clearSelection() {
                    selectionVersion++;
                    this.selectedId = 0;
                    this.choices = [];
                    this.selectedTables = [];
                    this.loadingPlaces = false;
                },
                choose(item) {
                    this.clearSelection();
                    this.selectedId = item.id;
                    this.assignmentHallId = item.hallId || (item.tables.length ? this.hallId : 0);
                    this.visitStart = item.start.replace(' ', 'T');
                    this.visitEnd = item.end.replace(' ', 'T');
                    this.selectedTables = item.tables.map(table => table.id);
                    return this.loadPlaces();
                },
                async loadPlaces() {
                    const version = ++selectionVersion;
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
                        const choices = await this.request('hostess_available', {
                            id: this.selectedId, hallId: this.assignmentHallId,
                            start: this.visitStart, end: this.visitEnd,
                        });
                        if (version !== selectionVersion) return;
                        this.choices = choices;
                        const available = new Set(choices.map(table => table.id));
                        this.selectedTables = this.selectedTables.filter(id => available.has(id));
                        this.placesReady = true;
                    } catch (error) {
                        if (version === selectionVersion) this.error = error.message;
                    } finally {
                        if (version === selectionVersion) this.loadingPlaces = false;
                    }
                },
                assign(item) {
                    if (!this.placesReady || this.loadingPlaces || (item.tables.length && !this.selectedTables.length)) return;
                    return this.save('move', {
                        id: this.selectedId, hallId: this.assignmentHallId, tableIds: this.selectedTables.slice(),
                        start: this.visitStart, end: this.visitEnd,
                    });
                },
                changeStatus(item, status) {
                    if (window.confirm(this.t(this.actions[status]) + '?')) {
                        return this.save('status', {id: item.id, status});
                    }
                },
                async save(action, params) {
                    if (this.saving || this.loading) return;
                    const destination = params.hallId;
                    this.saving = true;
                    this.error = '';
                    this.notice = '';
                    try {
                        await this.request(action, params, true);
                        if (destination) {
                            const group = this.halls.find(item => (item.hallIds || [item.id]).includes(destination));
                            this.hallId = group ? group.id : destination;
                        }
                        if (params.start) {
                            [this.date, this.time] = params.start.split('T');
                        }
                        await this.load();
                        if (!this.error) this.notice = this.t('SAVED');
                    } catch (error) {
                        this.error = error.message;
                    } finally {
                        this.saving = false;
                    }
                },
            },
            mounted() {
                window.addEventListener('keydown', this.handleEscape);
                window.addEventListener('focus', this.refreshTimelineIfVisible);
                timelineRefreshTimer = window.setInterval(this.refreshTimelineIfVisible, 60000);
                this.load();
            },
            beforeDestroy() {
                window.clearTimeout(noticeTimer);
                window.clearTimeout(reservationNoticeTimer);
                window.removeEventListener('keydown', this.handleEscape);
                window.removeEventListener('focus', this.refreshTimelineIfVisible);
                window.clearInterval(timelineRefreshTimer);
                this.clearMap();
            },
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', mount, {once: true});
    } else {
        mount();
    }
})();
