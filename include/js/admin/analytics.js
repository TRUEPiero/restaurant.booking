window.BookingReports = function (config, request) {
    'use strict';

    const messages = {...config.messages, ...config.reports};
    const t = key => messages[key];
    const format = value => value == null ? '—' : value;
    const period = p => p.from + ' – ' + p.to;
    const color = (value, peak) => {
        if (value == null) return '#e7ebef';
        const ratio = peak ? value / peak : 0;
        return 'hsl(170, 55%, ' + (97 - 69 * ratio) + '%)';
    };

    const Heatmap = {
        props: ['periods'],
        computed: {
            peak() { return Math.max(0, ...this.periods.flatMap(p => p.heat.flat())); }
        },
        methods: {t, format, period, color},
        template: `
            <section class="rb-panel">
                <h2>{{ t('HEAT') }}</h2>
                <p>{{ t('HEAT_NOTE') }}</p>
                <div class="rb-scale">0 <i></i> {{ peak }}</div>
                <div class="rb-report-scroll">
                    <table v-for="(p,i) in periods" :key="i" class="rb-heat">
                        <caption>{{ period(p) }}</caption>
                        <thead><tr><th></th><th v-for="h in 24">{{ h-1 }}</th></tr></thead>
                        <tbody><tr v-for="(row,day) in p.heat">
                            <th>{{ t('WEEK').split(',')[day] }}</th>
                            <td v-for="v in row" :style="{background:color(v,peak),color:v > peak*.62 ? 'white' : '#173747'}">{{ format(v) }}</td>
                        </tr></tbody>
                    </table>
                </div>
            </section>`
    };

    const Popularity = {
        props: ['report', 'hall'],
        components: {HallMap: window.RestaurantHallMap},
        data: () => ({index: 0, selected: null, failed: false, messages}),
        computed: {
            peak() { return Math.max(0, ...this.report.tables.flatMap(row => row.counts)); },
            tables() {
                return this.report.tables.map(row => ({
                    ...row, enabled: true, source: row,
                    colors: {fill: color(row.counts[this.index], this.peak), stroke: '#47756f'}
                }));
            }
        },
        methods: {t, format, period, select(table) { this.selected = table; }},
        template: `
            <section class="rb-panel">
                <h2>{{ t('TABLES') }}</h2>
                <p v-if="!hall">{{ t('CHOOSE') }}</p>
                <p v-else-if="failed || !report.map">{{ t('MAP_ERROR') }}</p>
                <template v-else>
                    <div class="rb-report-tabs">
                        <button v-for="(p,i) in report.periods" class="rb-button" type="button"
                            :aria-pressed="String(i === index)" @click="index=i">{{ period(p) }}</button>
                    </div>
                    <p>{{ t('MAP_NOTE') }}</p>
                    <div class="rb-scale">0 <i></i> {{ peak }}</div>
                    <hall-map fixed :hall="report.map" :tables="tables" :messages="messages"
                        @map-error="failed=true" @table-click="select" @close="selected=null"></hall-map>
                    <p v-if="selected" role="status"><strong>{{ selected.name }}</strong> · {{ t('VISITS') }} {{ format(selected.counts[index]) }} · {{ t('MINUTES') }} {{ format(selected.minutes[index]) }}</p>
                </template>
                <div class="rb-report-scroll">
                    <table>
                        <thead><tr><th>{{ t('HALL') }}</th><th>{{ t('TABLE') }}</th>
                            <template v-for="p in report.periods"><th>{{ t('VISITS') }}<br>{{ period(p) }}</th><th>{{ t('MINUTES') }}<br>{{ period(p) }}</th></template>
                        </tr></thead>
                        <tbody><tr v-for="row in report.tables" :key="row.key">
                            <td>{{ row.hallName }}</td><td>{{ row.name }} · #{{ row.id }}</td>
                            <template v-for="(p,i) in report.periods"><td>{{ format(row.counts[i]) }}</td><td>{{ format(row.minutes[i]) }}</td></template>
                        </tr></tbody>
                    </table>
                </div>
            </section>`
    };

    return {
        components: {Heatmap, Popularity, RestaurantFilter: BookingWorkspace.restaurantFilter(config)},
        data: () => ({
            filters: {from: config.from, to: config.to, mode: 'plan', hall: 0, compare: 'none', otherFrom: '', otherTo: ''},
            halls: [], applied: {}, report: null, version: 0, reportId: 0, loading: false, downloading: false, error: ''
        }),
        computed: {
            compared() { return this.report.periods.length === 2; },
            dirty() { return Object.keys(this.filters).some(key => this.filters[key] !== this.applied[key]); }
        },
        methods: {
            t, period, format,
            async load() {
                const version = ++this.version;
                const params = {...this.filters};
                this.loading = true;
                this.error = '';
                try {
                    const data = await request('analytics', params);
                    if (version !== this.version) return;
                    this.applied = params;
                    this.report = data;
                    this.reportId++;
                } catch (error) {
                    if (version === this.version) this.error = error.message;
                } finally {
                    if (version === this.version) this.loading = false;
                }
            },
            async download() {
                if (this.downloading || this.dirty) return;
                this.downloading = true;
                this.error = '';
                try {
                    const response = await fetch(config.api, {
                        method: 'POST', credentials: 'same-origin',
                        body: new URLSearchParams({...this.applied, action: 'analytics_export', sessid: config.sessid})
                    });
                    if (!response.ok || !response.headers.get('content-type')?.includes('spreadsheetml')) {
                        throw new Error(t('EXPORT_ERROR'));
                    }
                    const link = document.createElement('a');
                    link.href = URL.createObjectURL(await response.blob());
                    link.download = 'booking-' + this.applied.from + '-' + this.applied.to + '.xlsx';
                    link.click();
                    setTimeout(() => URL.revokeObjectURL(link.href), 10000);
                } catch (error) {
                    this.error = t('EXPORT_ERROR');
                } finally {
                    this.downloading = false;
                }
            }
        },
        mounted() {
            request('halls').then(rows => { this.halls = rows; }).catch(error => { this.error = error.message; });
            this.load();
        },
        beforeDestroy() { this.version++; },
        template: `
            <div class="rb-reports">
                <form class="rb-panel rb-toolbar" @submit.prevent="load">
                    <restaurant-filter reports></restaurant-filter>
                    <div v-for="key in ['from','to']" class="rb-picker-field">
                        <span class="rb-picker-label">{{ t(key.toUpperCase()) }}</span><rb-date-picker v-model="filters[key]"></rb-date-picker>
                    </div>
                    <label>{{ t('HALL') }}<select v-model="filters.hall">
                        <option :value="0">{{ t('ALL') }}</option><option v-for="hall in halls" :value="hall.id">{{ hall.name }}</option>
                    </select></label>
                    <label>{{ t('MODE') }}<select v-model="filters.mode">
                        <option value="plan">{{ t('PLAN') }}</option><option value="actual">{{ t('ACTUAL') }}</option>
                    </select></label>
                    <label>{{ t('COMPARE') }}<select v-model="filters.compare">
                        <option v-for="mode in ['none','previous','custom']" :value="mode">{{ t(mode.toUpperCase()) }}</option>
                    </select></label>
                    <template v-if="filters.compare === 'custom'">
                        <div class="rb-picker-field"><span class="rb-picker-label">{{ t('OTHER_FROM') }}</span><rb-date-picker v-model="filters.otherFrom"></rb-date-picker></div>
                        <div class="rb-picker-field"><span class="rb-picker-label">{{ t('OTHER_TO') }}</span><rb-date-picker v-model="filters.otherTo"></rb-date-picker></div>
                    </template>
                    <button class="rb-button" type="submit" :disabled="loading">{{ t(loading ? 'LOADING' : 'APPLY') }}</button>
                    <button class="rb-button" type="button" :disabled="dirty || !report || loading || downloading" @click="download">{{ t('EXPORT') }}</button>
                </form>
                <p v-if="error" class="rb-alert rb-error" role="alert">{{ error }}</p>
                <template v-if="report">
                    <section class="rb-panel">
                        <h2>{{ t(report.mode.toUpperCase()) }} · {{ report.hallName || t('ALL') }}</h2>
                        <p>{{ t('GENERATED') }} {{ report.generated }} · {{ t('SINCE') }} {{ report.since }}</p>
                        <p v-for="p in report.periods">{{ period(p) }} · {{ t('DAYS') }} {{ p.days }}
                            <strong v-if="p.partial"> · {{ t('PARTIAL') }}</strong>
                            <strong v-if="p.unavailable"> · {{ t('NO_DATA') }}</strong>
                            <strong v-else-if="p.incomplete"> · {{ t('INCOMPLETE') }}</strong>
                        </p>
                        <p>{{ t('NOTE') }}</p>
                        <div class="rb-report-scroll"><table>
                            <thead><tr><th>{{ t('VALUE') }}</th><th v-for="p in report.periods">{{ period(p) }}</th>
                                <template v-if="compared"><th>{{ t('DELTA') }}</th><th>{{ t('GROWTH') }}</th></template>
                            </tr></thead>
                            <tbody><template v-for="row in report.metrics">
                                <tr v-if="row.key === 'MISSING'"><th :colspan="compared ? 5 : 2">{{ t('BASE') }} · {{ t('BASE_NOTE') }}</th></tr>
                                <tr><td>{{ t(row.key) }}</td><td v-for="(v,i) in row.values.slice(0,compared ? 4 : 1)">
                                    {{ format(v) }} {{ i===2 && row.percent && v!=null ? t('POINTS') : '' }}
                                </td></tr>
                            </template></tbody>
                        </table></div>
                    </section>
                    <heatmap :periods="report.periods"></heatmap>
                    <section class="rb-panel"><h2>{{ t('RANKING') }}</h2>
                        <div class="rb-report-scroll"><table><thead><tr><th>{{ t('HALL') }}</th>
                            <th v-for="p in report.periods">{{ t('VISITS') }} · {{ period(p) }}</th></tr></thead>
                            <tbody><tr v-for="hall in report.ranking"><td>{{ hall.name }}</td><td v-for="v in hall.values">{{ format(v) }}</td></tr></tbody>
                        </table></div>
                    </section>
                    <popularity :key="reportId" :report="report" :hall="applied.hall"></popularity>
                </template>
            </div>`
    };
};
