(function () {
    'use strict';

    function createClient(config, multipart = false) {
        const t = key => config.messages[key] || key;

        async function request(action, params = {}, post = false) {
            const url = new URL(config.api, location.href);
            url.searchParams.set('action', config.board && action === 'occupancy' ? 'board_occupancy' : action);
            if (params.restaurant_id) url.searchParams.set('restaurant_id', params.restaurant_id);
            const options = {credentials: 'same-origin'};
            if (post) {
                options.method = 'POST';
                options.body = multipart ? new FormData() : new URLSearchParams();
                options.body.set('sessid', config.sessid);
                Object.entries(params).forEach(([key, value]) => {
                    if (Array.isArray(value)) {
                        value.forEach(item => options.body.append(key + '[]', item));
                    } else {
                        options.body.set(key, value);
                    }
                });
            } else {
                Object.entries(params).forEach(([key, value]) => {
                    if (value !== '') url.searchParams.set(key, value);
                });
            }
            const response = await fetch(url.href, options).catch(() => null);
            const result = response && await response.json().catch(() => null);
            if (!response?.ok || !result?.ok) {
                const error = new Error(result?.error || t('ERROR'));
                error.denied = [401, 403].includes(response?.status)
                    || (response?.ok && !result && response.headers.get('content-type')?.includes('text/html'));
                if (error.denied && typeof document !== 'undefined') {
                    const root = document.querySelector('[data-booking-config]');
                    if (root) root.replaceChildren(document.createTextNode(config.messages.DENIED || t('ERROR')));
                }
                throw error;
            }
            return result.data;
        }

        return {t, request};
    }

    function restaurantFilter(config) {
        return {
            props: {reports: Boolean},
            data() { return {filter: config.restaurantFilter}; },
            methods: {
                change(event) {
                    const url = new URL(location.href);
                    url.searchParams.set('restaurant_id', event.target.value);
                    for (const key of ['hall', 'booking', 'page', 'reports']) url.searchParams.delete(key);
                    if (this.reports) url.searchParams.set('reports', 'Y');
                    location.assign(url.href);
                }
            },
            template: `
                <label v-if="filter" class="rb-restaurant-filter">{{ filter.label }}
                    <select :value="filter.selected" @change="change">
                        <option v-for="(label, id) in filter.options" :key="id" :value="id">{{ label }}</option>
                    </select>
                </label>`
        };
    }

    function mount(id, start) {
        const init = () => {
            const root = document.getElementById(id);
            if (!root || root.__vue__) return;

            // Bitrix extracts inline scripts when rendering a page after login.
            const config = JSON.parse(root.dataset.bookingConfig);
            root.removeAttribute('data-booking-config');
            start(root, config);
        };
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', init, {once: true});
        } else {
            init();
        }
    }

    const occupancy = {
        props: ['at', 'occupancy', 'hallUrl', 't'],
        template: `
            <aside class="rb-panel rb-occupancy">
                <div class="rb-section-heading">
                    <h2>{{ t('OCCUPANCY') }}</h2>
                </div>
                <div class="rb-picker-field">
                    <span class="rb-picker-label">{{ t('AT') }}</span>
                    <rb-date-time-picker :value="at" @change="$emit('change', $event)">
                    </rb-date-time-picker>
                </div>
                <component :is="hallUrl ? 'a' : 'div'" v-for="hall in occupancy.halls" :key="hall.id" class="rb-hall" :class="{'rb-hall-link': hallUrl}" :href="hallUrl && hallUrl(hall.id)">
                    <div>
                        <strong>{{ hall.name }}</strong>
                        <span>{{ hall.busy }} / {{ hall.total }}</span>
                    </div>
                    <div class="rb-progress">
                        <i :style="{width: hall.total ? (hall.busy / hall.total * 100) + '%' : '0%'}">
                        </i>
                    </div>
                    <small>{{ t('FREE') }}: {{ hall.free }} · {{ t('CLOSED') }}: {{ hall.closed }} · {{ t('WITHOUT_PLACE') }}: {{ hall.unassigned }}</small>
                </component>
                <p v-if="occupancy.withoutHall">{{ t('WITHOUT_HALL') }}: {{ occupancy.withoutHall }}</p>
            </aside>`
    };

    function occupancyState(request, localNow) {
        return {
            data() {
                const now = new Date();
                return {
                    occupancyAt: localNow || new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 16),
                    occupancy: {halls: [], withoutHall: 0},
                    occupancyVersion: 0
                };
            },
            methods: {
                async loadOccupancy(at = this.occupancyAt) {
                    this.occupancyAt = at;
                    const version = ++this.occupancyVersion;
                    try {
                        const data = await request('occupancy', {at});
                        if (version === this.occupancyVersion) this.occupancy = data;
                    } catch (error) {
                        if (version === this.occupancyVersion) this.error = error.message;
                    }
                }
            },
            beforeDestroy() { this.occupancyVersion++; }
        };
    }

    window.BookingWorkspace = {mount, createClient, occupancy, occupancyState, restaurantFilter};
})();
