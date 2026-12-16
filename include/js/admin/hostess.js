BookingWorkspace.mount('booking-hostess', (root, config) => {
    'use strict';

    const {t, request} = BookingWorkspace.createClient(config);
    const timeOptions = Array.from({length: 144}, (_, index) => {
        const hours = String(Math.floor(index / 6)).padStart(2, '0');
        const minutes = String(index % 6 * 10).padStart(2, '0');
        return hours + ':' + minutes;
    });
    let mapSignature = null;
    let loadVersion = 0;
    const {ShiftRefresh, minutes, stamp} = window.BookingShift;
    let updates;
    let watchAt = 0;
    let clockOffset = 0;
    let noticeTimer = null;
    let reservationNoticeTimer = null;

    function countdown(left, busy) {
        if (!(left > 0)) return '';
        const parts = [
            [Math.floor(left / 1440), 'DAY_UNIT'],
            [Math.floor(left / 60) % 24, 'HOUR_UNIT'],
            [left % 60, 'MINUTE_UNIT']
        ];
        const duration = parts.filter(([value]) => value)
            .map(([value, unit]) => value + ' ' + t(unit)).join(' ');
        return t(busy ? 'REMAINING' : 'NEXT_IN').replace('#TIME#', duration);
    }

    function detailUrl(id) {
        if (config.canBrowse === false) return '#rb-shift-visit-' + id;
        const url = new URL('booking_reservation_board.php', location.href);
        url.searchParams.set('booking', id);
        url.searchParams.set('restaurant_id', config.restaurantId);
        url.searchParams.set('lang', new URL(config.api, location.href).searchParams.get('lang'));
        return url.href;
    }

    const guestName = item => item.name || t('NO_CONTACT');
    const context = {t, request, detailUrl, guestName, capacityMode: config.capacityMode};

    new Vue({
        el: root,
        mixins: [window.BookingShift.moveMixin],
        components: {
            'rb-hall-map': window.RestaurantHallMap,
            ...window.bookingHostessTables(context),
            ...window.bookingHostessVisits(context),
            ...window.bookingHostessForms(context)
        },
        data: {
            restaurantId: config.restaurantId,
            restaurants: config.restaurants,
            date: config.now.slice(0, 10),
            live: true,
            expanded: false,
            capacityMode: config.capacityMode,
            stale: false,
            denied: false,
            time: config.now.slice(11, 16),
            hallId: 0,
            halls: [],
            sourceHalls: [],
            items: [],
            tables: [],
            waitlist: [],
            waitlistHistory: [],
            suggestions: {},
            waitlistForm: null,
            closureForm: null,
            mapHall: null,
            mapMessages: config.messages,
            mapView: 'map',
            timeline: {visits: [], closures: [], openSlots: []},
            selectedMapTable: null,
            statuses: config.statuses,
            actions: config.actions,
            hasMap: false,
            loading: false,
            saving: false,
            error: '',
            notice: '',
            selectedId: 0,
            createForm: null,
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
            mapTables() {
                return this.tables.map(table => {
                    const end = table.busyUntil;
                    let until = '';
                    if (table.state === 'busy' && end) {
                        until = end.slice(0, 10) === this.date
                            ? end.slice(11, 16)
                            : `${end.slice(8, 10)}.${end.slice(5, 7)} ${end.slice(11, 16)}`;
                    }
                    const target = table.state === 'busy' ? end : table.state === 'free' && table.nextStart;
                    const left = target && minutes(target) - minutes(this.date + 'T' + this.time);
                    return {
                        key: this.mapKey(table), id: table.id, code: table.code, name: table.name,
                        countdown: countdown(left, until),
                        state: table.state, source: table, enabled: true, until,
                        colors: table.state === 'closed' ? {fill: '#7c8991'} : null
                    };
                });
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
        },
        methods: {
            changeRestaurant(event) {
                const url = new URL(location.pathname, location.origin);
                url.searchParams.set('lang', new URL(config.api, location.href).searchParams.get('lang'));
                url.searchParams.set('restaurant_id', event.target.value);
                location.assign(url.href);
            },
            t, detailUrl, guestName,
            changeFilter(values) {
                if ('date' in values || 'time' in values) this.live = false;
                Object.assign(this, values);
                this.load();
            },
            setMapView(view) {
                if (this.mapView === view) return;
                this.mapView = view;
                if (view !== 'map') {
                    this.closeTable();
                    if (view === 'timeline') {
                        if (!this.live) this.snapTimelineTime();
                        this.load();
                    }
                }
            },
            snapTimelineTime() {
                if (!/^(?:[01]\d|2[0-3]):[0-5]\d$/.test(this.time)) return;
                const minutes = Number(this.time.slice(0, 2)) * 60 + Number(this.time.slice(3, 5));
                this.time = timeOptions[Math.min(143, Math.ceil(minutes / 10))];
            },
            syncClock() {
                if (!this.live || !clockOffset || this.loading) return false;
                const now = stamp((performance.now() + clockOffset) / 60000);
                if (now === this.date + 'T' + this.time) return false;
                [this.date, this.time] = now.split('T');
                return true;
            },
            showNow() {
                this.live = true;
                this.syncClock();
                this.load();
            },
            openTableFromList(table) {
                this.mapView = 'map';
                this.$nextTick(() => {
                    this.selectMapTable(table);
                });
            },
            selectMapTable(table) {
                if (this.createForm && table) {
                    this.$refs.dialog.selectTable(table);
                    return;
                }
                this.selectedMapTable = table;
            },
            closeTable() {
                this.selectedMapTable = null;
            },
            mapKey(table) {
                return (table.hallId || this.hallId) + ':' + table.id;
            },
            openCreate(source, table = null, preset = null) {
                if (table && table.state !== 'free' && !preset) return;
                const localStart = preset ? preset.start : this.date + 'T' + this.time;
                this.createForm = {
                    source, hallId: table ? (table.hallId || this.hallId) : 0,
                    tableIds: preset?.tableIds || (table ? [table.id] : []), start: localStart,
                    groupOwner: preset?.groupOwner || 0,
                    duration: preset ? preset.duration : 120,
                    guests: preset ? preset.guests : 2, name: '', phone: '', comment: '',
                };
                this.selectedMapTable = null;
                this.createdReservation = null;
            },
            openClosure(table) {
                this.closureForm = {
                    tableId: table.id, tableName: table.name,
                    start: this.date + 'T' + this.time, end: '', reason: '',
                };
                this.closeTable();
            },
            openWaitlist() {
                this.waitlistForm = {
                    start: this.date + 'T' + this.time,
                    guests: 2, name: '', phone: '', comment: '',
                };
            },
            closeDialog(saved = false) {
                if (saved !== true && this.$refs.dialog?.saving) return;
                this.waitlistForm = null;
                this.closureForm = null;
                this.createForm = null;
            },
            async toggleScreen() {
                if (document.fullscreenElement === this.$el) {
                    await document.exitFullscreen();
                    return;
                }
                this.expanded = !this.expanded;
                if (!this.expanded || !this.$el.requestFullscreen) return;
                try {
                    await this.$el.requestFullscreen();
                } catch (error) {
                    // Keep the viewport layout when native fullscreen is restricted.
                    this.expanded = true;
                }
            },
            screenChanged() {
                this.expanded = document.fullscreenElement === this.$el;
            },
            handleEscape(event) {
                if (event.key !== 'Escape') return;
                if (this.moving) return this.cancelMove();
                if (this.expanded) return this.toggleScreen();
                if (this.$refs.dialog) this.closeDialog();
                else if (this.selectedMapTable) this.closeTable();
                else if (!this.saving) this.selectedId = 0;
            },
            async onSaved(message) {
                this.closeDialog(true);
                await this.load();
                if (!this.error) this.notice = t(message);
                else this.error = t(message) + ' ' + this.error;
            },
            async onCreated(reservation) {
                this.live = false;
                this.closeDialog(true);
                const group = this.halls.find(item => (item.hallIds || [item.id]).includes(reservation.hallId));
                if (group) this.hallId = group.id;
                this.date = reservation.start.slice(0, 10);
                this.time = reservation.start.slice(11, 16);
                await this.load();
                this.createdReservation = reservation;
            },
            async closeWaitlist(item) {
                if (this.saving || !window.confirm(this.t('WAITLIST_CLOSE_CONFIRM'))) return;
                this.saving = true;
                this.error = '';
                try {
                    await request('waitlist_close', {id: item.id}, true);
                    await this.load();
                    if (!this.error) this.notice = this.t('WAITLIST_CLOSED');
                } catch (error) {
                    this.error = error.message;
                } finally {
                    this.saving = false;
                }
            },
            async rescheduleWaitlist(item, start) {
                if (this.saving || !start || start === item.start.replace(' ', 'T')) return;
                this.saving = true;
                this.error = '';
                try {
                    await request('waitlist_reschedule', {id: item.id, start}, true);
                    [this.date, this.time] = start.split('T');
                    this.live = false;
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
                    const reservation = await request('waitlist_book', {
                        id: item.id, hallId: table.hallId || this.hallId, tableId: table.id,
                    }, true);
                    this.date = reservation.start.slice(0, 10);
                    this.live = false;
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
            async load(background = false) {
                background = background === true;
                if (this.denied || (background && (this.loading || this.moving))) return;
                if (!background && !this.live && this.mapView === 'timeline' && this.time) this.snapTimelineTime();
                const version = ++loadVersion;
                if (!background) {
                    this.selectedId = 0;
                    this.error = '';
                    this.notice = '';
                }
                if (!this.date || !this.time) {
                    this.items = [];
                    this.tables = [];
                    this.timeline = {visits: [], closures: [], openSlots: []};
                    this.waitlist = [];
                    this.waitlistHistory = [];
                    this.suggestions = {};
                    this.clearMap();
                    this.loading = false;
                    return;
                }

                this.loading = !background;
                try {
                    const params = {at: this.date + 'T' + this.time};
                    if (config.pull && Date.now() >= watchAt) params.watch = 'Y';
                    if (this.hallId) params.hallId = this.hallId;
                    const data = await request('hostess', params);
                    if (version !== loadVersion) return;
                    if (params.watch) watchAt = Date.now() + 600000;
                    this.stale = false;
                    clockOffset = Date.parse(data.siteClock + 'Z') - performance.now();
                    this.selectedMapTable = background && this.selectedMapTable
                        ? data.tables.find(table => table.id === this.selectedMapTable.id) || null : null;
                    this.hallId = data.hallId;
                    this.halls = data.halls;
                    this.sourceHalls = data.sourceHalls || data.halls;
                    this.items = data.items;
                    this.tables = data.tables;
                    if (!background || JSON.stringify(data.timeline) !== JSON.stringify(this.timeline)) {
                        this.timeline = data.timeline || {visits: [], closures: [], openSlots: []};
                    }
                    this.waitlist = data.waitlist || [];
                    this.waitlistHistory = data.waitlistHistory || [];
                    this.suggestions = data.suggestions || {};
                    this.updateMap(data);
                } catch (error) {
                    if (version === loadVersion) {
                        if (error.denied) {
                            this.denied = true;
                            updates.stop();
                        } else if (background) {
                            this.stale = true;
                            return;
                        }
                        this.error = error.message;
                        this.items = [];
                        this.tables = [];
                        this.timeline = {visits: [], closures: [], openSlots: []};
                        this.waitlist = [];
                        this.waitlistHistory = [];
                        this.suggestions = {};
                        this.clearMap();
                    }
                } finally {
                    if (version === loadVersion) this.loading = false;
                }
            },
            updateMap(data) {
                const signature = JSON.stringify([
                    data.hallId, data.map, data.backgroundUrl, data.backgrounds,
                    data.tables.map(table => [table.hallId, table.id, table.code])
                ]);
                if (signature === mapSignature && this.hasMap) return;

                mapSignature = signature;
                this.hasMap = !!data.map;
                this.mapHall = data.map ? Object.freeze({
                    MAP: data.map, BACKGROUND_URL: data.backgroundUrl, BACKGROUNDS: data.backgrounds
                }) : null;
            },
            clearMap() {
                this.hasMap = false;
                this.mapHall = null;
                this.selectedMapTable = null;
                mapSignature = null;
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
                    await request(action, params, true);
                    if (destination) {
                        const group = this.halls.find(item => (item.hallIds || [item.id]).includes(destination));
                        this.hallId = group ? group.id : destination;
                    }
                    if (params.start) {
                        this.live = false;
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
            document.addEventListener('fullscreenchange', this.screenChanged);
            window.addEventListener('keydown', this.handleEscape);
            updates = new ShiftRefresh(() => this.load(true), this.syncClock);
            this.load();
            updates.start(config.pull && window.BX?.PULL);
        },
        beforeDestroy() {
            document.removeEventListener('fullscreenchange', this.screenChanged);
            loadVersion++;
            window.clearTimeout(noticeTimer);
            window.clearTimeout(reservationNoticeTimer);
            window.removeEventListener('keydown', this.handleEscape);
            updates.stop();
        },
    });
});
