(function () {
    'use strict';

    function mount() {
    const root = document.getElementById('booking-board');
    const config = window.bookingBoardConfig;
    if (!root || root.__vue__ || !config || typeof Vue === 'undefined') return false;

    const defaults = {search: '', from: '', to: '', hall: '', status: '', statusGroup: '', unassigned: '', sort: 'START_AT'};
    const query = new URLSearchParams(location.search);
    const initial = {};
    Object.keys(defaults).forEach(key => { initial[key] = query.get(key) || defaults[key]; });
    const now = new Date();
    const localNow = new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 16);

    new Vue({
        el: '#booking-board',
        data: {
            filters: initial, statuses: config.statuses, halls: [], items: [], total: 0,
            page: Math.max(1, Number(query.get('page')) || 1), loading: false, saving: false,
            error: '', notice: '', detail: null, assignHall: '', available: [], selectedTables: [],
            occupancyAt: localNow, occupancy: {halls: [], withoutHall: 0}, requestId: 0,
        },
        computed: {
            pageCount() { return Math.max(1, Math.ceil(this.total / 25)); },
        },
        methods: {
            t(key) { return config.messages[key] || key; },
            tableNames(item) { return item.tables.length ? item.tables.map(table => table.name || '#' + table.id).join(', ') : this.t('NO_TABLE'); },
            crmLabel(status) { return this.t('CRM_' + status.toUpperCase()); },
            async request(action, params, post) {
                const url = new URL(config.api, location.href);
                url.searchParams.set('action', action);
                let options = {credentials: 'same-origin'};
                if (post) {
                    const form = new FormData();
                    form.append('sessid', config.sessid);
                    Object.keys(params).forEach(key => {
                        if (Array.isArray(params[key])) {
                            params[key].forEach(value => form.append(key + '[]', value));
                        } else {
                            form.append(key, params[key]);
                        }
                    });
                    options = {method: 'POST', credentials: 'same-origin', body: form};
                } else {
                    Object.keys(params).forEach(key => { if (params[key] !== '') url.searchParams.set(key, params[key]); });
                }
                const response = await fetch(url.toString(), options);
                const result = await response.json();
                if (!response.ok || !result.ok) throw new Error(result.error || this.t('ERROR'));
                return result.data;
            },
            async loadList() {
                const id = ++this.requestId;
                this.loading = true;
                this.error = '';
                try {
                    const data = await this.request('list', Object.assign({}, this.filters, {page: this.page}));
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
            applyFilters() { if (this.filters.status) this.filters.statusGroup = ''; this.page = 1; this.loadList(); },
            resetFilters() { this.filters = Object.assign({}, defaults); this.page = 1; this.loadList(); },
            goPage(page) { this.page = page; this.loadList(); },
            async loadHalls() {
                try { this.halls = await this.request('halls', {}); }
                catch (error) { this.error = error.message; }
            },
            async loadOccupancy() {
                try { this.occupancy = await this.request('occupancy', {at: this.occupancyAt}); }
                catch (error) { this.error = error.message; }
            },
            async openDetail(id) {
                this.error = '';
                try {
                    this.detail = await this.request('detail', {id});
                    this.assignHall = this.detail.hallId ? String(this.detail.hallId) : '';
                    this.selectedTables = [];
                    this.available = [];
                    if (this.assignHall && !this.detail.tables.length) this.loadAvailable();
                } catch (error) { this.error = error.message; }
            },
            closeDetail() { this.detail = null; },
            async loadAvailable() {
                this.selectedTables = [];
                this.available = [];
                if (!this.assignHall || !this.detail) return;
                const hall = this.assignHall;
                try {
                    const tables = await this.request('available', {id: this.detail.id, hallId: hall});
                    if (hall === this.assignHall) this.available = tables;
                } catch (error) { this.error = error.message; }
            },
            async changeStatus(status) {
                if (this.saving) return;
                this.saving = true;
                this.error = '';
                try {
                    this.detail = await this.request('status', {id: this.detail.id, status}, true);
                    this.notice = this.t('SUCCESS');
                    await this.loadList();
                    await this.loadOccupancy();
                } catch (error) { this.error = error.message; }
                finally { this.saving = false; }
            },
            async assignTables() {
                if (this.saving || !this.selectedTables.length) return;
                this.saving = true;
                this.error = '';
                try {
                    this.detail = await this.request('assign', {id: this.detail.id, hallId: this.assignHall, tableIds: this.selectedTables}, true);
                    this.available = [];
                    this.notice = this.t('SUCCESS');
                    await this.loadList();
                    await this.loadOccupancy();
                } catch (error) {
                    this.error = error.message;
                    await this.loadAvailable();
                } finally { this.saving = false; }
            },
            async retryCrm() {
                if (this.saving || !this.detail) return;
                this.saving = true;
                this.error = '';
                try {
                    this.detail = await this.request('crm_retry', {id: this.detail.id}, true);
                    this.notice = this.t('SUCCESS');
                    await this.loadList();
                } catch (error) { this.error = error.message; }
                finally { this.saving = false; }
            },
        },
        mounted() {
            this.loadHalls();
            this.loadList();
            this.loadOccupancy();
            const bookingId = query.get('booking');
            if (bookingId && /^[1-9][0-9]*$/.test(bookingId)) this.openDetail(bookingId);
        },
    });
    return true;
    }

    if (!mount()) {
        const observer = new MutationObserver(function () {
            if (mount()) observer.disconnect();
        });
        observer.observe(document.documentElement, {childList: true, subtree: true});
    }
})();
