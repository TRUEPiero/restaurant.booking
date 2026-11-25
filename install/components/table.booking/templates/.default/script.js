window.addEventListener('load', function () {
    var root = document.getElementById('restaurant-booking');
    if (!root || !window.Vue) return;
    var config = JSON.parse(root.getAttribute('data-config'));
    new Vue({
        el: root,
        data: {
            halls: config.halls,
            authorized: config.authorized,
            loginUrl: config.loginUrl,
            endpoint: config.endpoint,
            sessid: config.sessid,
            hallId: config.halls.length ? Number(config.halls[0].ID) : 0,
            startAt: '', busy: [], selected: [], focused: null,
            comment: '', message: '', submitting: false, loadingAvailability: false, availabilityRequest: 0
        },
        computed: {
            hall: function () { return this.halls.find(function (hall) { return Number(hall.ID) === this.hallId; }, this); },
            activeTables: function () { return this.hall ? this.hall.TABLES.filter(function (table) { return table.ACTIVE === 'Y'; }) : []; }
        },
        methods: {
            post: function (fields) {
                var form = new URLSearchParams();
                form.append('sessid', this.sessid);
                Object.keys(fields).forEach(function (key) {
                    if (Array.isArray(fields[key])) fields[key].forEach(function (value) { form.append(key + '[]', value); });
                    else form.append(key, fields[key]);
                });
                return fetch(this.endpoint, { method: 'POST', credentials: 'same-origin', body: form })
                    .then(function (response) { return response.json(); })
                    .then(function (body) { if (!body.success) throw new Error(body.error); return body.data; });
            },
            changeHall: function () { this.selected = []; this.focused = null; this.loadAvailability(); },
            loadAvailability: function () {
                var requestId = ++this.availabilityRequest;
                this.busy = [];
                this.selected = [];
                this.loadingAvailability = !!(this.startAt && this.hallId);
                if (!this.loadingAvailability) return;
                this.message = '';
                this.post({ action: 'availability', hall_id: this.hallId, start_at: this.startAt })
                    .then(function (data) { if (requestId === this.availabilityRequest) { this.busy = data.busy_table_ids; this.loadingAvailability = false; } }.bind(this))
                    .catch(function (error) { if (requestId === this.availabilityRequest) { this.message = error.message; this.loadingAvailability = true; } }.bind(this));
            },
            isBusy: function (table) { return this.busy.indexOf(Number(table.ID)) !== -1; },
            tableClass: function (table) {
                if (this.isBusy(table)) return 'is-busy';
                return this.selected.indexOf(Number(table.ID)) !== -1 ? 'is-selected' : 'is-free';
            },
            choose: function (table) {
                this.focused = table;
                if (!this.startAt || this.loadingAvailability || this.isBusy(table)) return;
                var id = Number(table.ID), index = this.selected.indexOf(id);
                if (index === -1) this.selected.push(id); else this.selected.splice(index, 1);
            },
            submit: function () {
                this.submitting = true;
                this.message = '';
                this.post({ action: 'create', hall_id: this.hallId, start_at: this.startAt, table_ids: this.selected, comment: this.comment })
                    .then(function (data) {
                        this.selected = []; this.comment = ''; this.loadAvailability();
                        this.message = 'Бронь №' + data.reservation_id + ' создана.';
                    }.bind(this))
                    .catch(function (error) { this.loadAvailability(); this.message = error.message; }.bind(this))
                    .then(function () { this.submitting = false; }.bind(this));
            }
        }
    });
});
