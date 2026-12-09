(function () {
    'use strict';
    function mount() {
        const root = document.getElementById('booking-dashboard');
        const config = window.bookingDashboardConfig;
        if (!root || root.__vue__ || !config || typeof Vue === 'undefined') return false;
        const now = new Date();
        const localNow = new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
        new Vue({
            el: '#booking-dashboard',
            data: {days: 7, data: null, occupancyAt: localNow, occupancy: {halls: [], withoutHall: 0}, loading: false, error: '', listUrl: config.listUrl},
            computed: {
                maxCount() { return Math.max(1, ...((this.data && this.data.series) || []).map(day => day.count)); },
                cards() {
                    if (!this.data) return [];
                    const base = {from: this.data.from, to: this.data.to};
                    const card = (key, label, params) => ({key, label: this.t(label), url: this.link(Object.assign({}, base, params))});
                    return [card('total', 'BOOKINGS'), card('guests', 'GUESTS', {statusGroup: 'guests'}),
                        card('new', 'NEW', {status: '1'}), card('unassigned', 'UNASSIGNED', {unassigned: 'Y', statusGroup: 'active'}),
                        card('canceled', 'CANCELED', {status: '2'})];
                },
            },
            methods: {
                t(key) { return config.messages[key] || key; },
                link(params) {
                    const url = new URL(config.listUrl, location.href);
                    Object.keys(params || {}).forEach(key => { if (params[key]) url.searchParams.set(key, params[key]); });
                    return url.toString();
                },
                hallUrl(id) { return this.link({hall: id, from: this.occupancyAt.slice(0, 10), to: this.occupancyAt.slice(0, 10)}); },
                async request(action, params) {
                    const url = new URL(config.api, location.href);
                    url.searchParams.set('action', action);
                    Object.keys(params).forEach(key => url.searchParams.set(key, params[key]));
                    const response = await fetch(url.toString(), {credentials: 'same-origin'});
                    const result = await response.json();
                    if (!response.ok || !result.ok) throw new Error(result.error || this.t('ERROR'));
                    return result.data;
                },
                async loadDashboard() {
                    this.loading = true;
                    this.error = '';
                    try { this.data = await this.request('dashboard', {days: this.days}); }
                    catch (error) { this.error = error.message; }
                    finally { this.loading = false; }
                },
                async loadOccupancy() {
                    try { this.occupancy = await this.request('occupancy', {at: this.occupancyAt}); }
                    catch (error) { this.error = error.message; }
                },
            },
            mounted() { this.loadDashboard(); this.loadOccupancy(); },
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
