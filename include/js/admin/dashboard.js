BookingWorkspace.mount('booking-dashboard', (root, config) => {
    'use strict';

    config.messages = {...config.reports, ...config.messages};
    const {t, request} = BookingWorkspace.createClient(config);
    let version = 0;

    const PeriodPicker = {
        components: {RestaurantFilter: BookingWorkspace.restaurantFilter(config)},
        props: ['data', 'days'],
        methods: {t},
        template: `
            <div class="rb-toolbar rb-period-toolbar">
                <restaurant-filter></restaurant-filter>
                <label>{{ t('PERIOD') }}
                    <select :value="days" @change="$emit('change', Number($event.target.value))">
                        <option :value="7">7 {{ t('DAYS') }}</option>
                        <option :value="30">30 {{ t('DAYS') }}</option>
                    </select>
                </label>
                <span v-if="data">{{ data.from }} — {{ data.to }}</span>
            </div>`
    };

    const MetricCards = {
        props: ['data', 'link'],
        methods: {t},
        computed: {
            cards() {
                if (!this.data) return [];
                const base = {from: this.data.from, to: this.data.to};
                const card = (key, label, params) => ({key, label: this.t(label), url: this.link(Object.assign({}, base, params))});
                return [card('total', 'BOOKINGS'), card('guests', 'GUESTS', {statusGroup: 'guests'}),
                    card('new', 'NEW', {status: '1'}), card('unassigned', 'UNASSIGNED', {unassigned: 'Y', statusGroup: 'active'}),
                    card('canceled', 'CANCELED', {status: '2'})];
            },
        },
        template: `
            <section v-if="data" class="rb-metrics">
                <a v-for="card in cards" :key="card.key" class="rb-panel rb-metric" :href="card.url">
                    <span>{{ card.label }}</span>
                    <strong>{{ data.metrics[card.key] }}</strong>
                    <small class="rb-direction rb-direction-diagonal rb-metric-direction" aria-hidden="true"></small>
                </a>
            </section>`
    };

    const DailyChart = {
        props: ['data', 'link'],
        methods: {t},
        computed: {
            maxCount() { return Math.max(1, ...((this.data && this.data.series) || []).map(day => day.count)); },
        },
        template: `
            <section class="rb-panel rb-chart-panel">
                <div class="rb-section-heading">
                    <h2>{{ t('DYNAMICS') }}</h2>
                </div>
                <div v-if="data && data.metrics.total" class="rb-chart" role="group" :aria-label="t('DYNAMICS')">
                    <a v-for="day in data.series" :key="day.date" class="rb-chart-column" :href="link({from: day.date, to: day.date})" :title="day.date + ': ' + day.count">
                        <span>{{ day.count || '' }}</span>
                        <i :style="{height: Math.max(3, day.count / maxCount * 100) + '%'}"></i>
                        <small>{{ day.date.slice(5) }}</small>
                    </a>
                </div>
                <div v-else class="rb-empty">{{ t('EMPTY') }}</div>
            </section>`
    };

    new Vue({
        el: root,
        components: {PeriodPicker, MetricCards, DailyChart, HallOccupancy: BookingWorkspace.occupancy,
            BookingReports: window.BookingReports(config, request)},
        mixins: [BookingWorkspace.occupancyState(request, config.now)],
        data: {reports: new URLSearchParams(location.search).get('reports') === 'Y', days: 7, data: null, loading: false, error: ''},
        methods: {
            t,
            link(params) {
                const url = new URL(config.listUrl, location.href);
                Object.keys(params || {}).forEach(key => { if (params[key]) url.searchParams.set(key, params[key]); });
                return url.toString();
            },
            hallUrl(id) { return this.link({hall: id, from: this.occupancyAt.slice(0, 10), to: this.occupancyAt.slice(0, 10)}); },
            async loadDashboard(days = this.days) {
                this.days = days;
                const current = ++version;
                this.loading = true;
                this.error = '';
                try {
                    const data = await request('dashboard', {days});
                    if (current === version) this.data = data;
                } catch (error) {
                    if (current === version) this.error = error.message;
                } finally {
                    if (current === version) this.loading = false;
                }
            }
        },
        mounted() {
            this.loadDashboard();
            this.loadOccupancy();
        },
        beforeDestroy() { version++; }
    });
});
