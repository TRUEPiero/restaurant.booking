window.bookingHostessForms = function (context) {
    'use strict';

    const {t, request, detailUrl} = context;

    const WaitlistForm = {
        props: ['initial'],
        data() {
            return {waitlistForm: {...this.initial}, waitlistError: '', saving: false};
        },
        methods: {
            t,
            closeWaitlistForm() { this.$emit('close'); },
            async submitWaitlist() {
                if (!this.waitlistForm || this.saving) return;
                this.saving = true;
                this.waitlistError = '';
                try {
                    await request('waitlist_create', this.waitlistForm, true);
                    this.$emit('saved', 'WAITLIST_CREATED');
                } catch (error) {
                    this.waitlistError = error.message;
                } finally {
                    this.saving = false;
                }
            },
        },
        template: `
            <section class="rb-panel rb-hostess-create" role="dialog" aria-modal="true" aria-labelledby="rb-hostess-waitlist-title">
                <div class="rb-hostess-visit-heading">
                    <h2 id="rb-hostess-waitlist-title">{{ t('WAITLIST_ADD') }}</h2>
                    <button type="button" class="rb-button" @click="closeWaitlistForm">{{ t('CANCEL') }}</button>
                </div>
                <p v-if="waitlistError" class="rb-alert rb-error" role="alert">{{ waitlistError }}</p>
                <form @submit.prevent="submitWaitlist">
                    <fieldset :disabled="saving">
                        <div class="rb-hostess-create-fields">
                            <div class="rb-picker-field"><span class="rb-picker-label">{{ t('VISIT_START') }}</span><rb-date-time-picker v-model="waitlistForm.start" required></rb-date-time-picker></div>
                            <label>{{ t('GUESTS') }}
                                <input type="number" v-model.number="waitlistForm.guests" min="1" max="1000" required></label>
                            <label>{{ t('NAME') }}
                                <input type="text" v-model.trim="waitlistForm.name" maxlength="255"></label>
                            <label>{{ t('PHONE') }}
                                <input type="tel" v-model.trim="waitlistForm.phone" maxlength="50"></label>
                        </div>
                        <p class="rb-hostess-form-note">{{ t('WAITLIST_DURATION') }}</p>
                        <label>{{ t('COMMENT') }}<textarea v-model.trim="waitlistForm.comment" maxlength="8000" rows="3"></textarea></label>
                        <div class="rb-hostess-actions">
                            <button type="submit" class="rb-button rb-primary" :disabled="saving">{{ t('CREATE') }}</button>
                            <button type="button" class="rb-button" @click="closeWaitlistForm">{{ t('CANCEL') }}</button>
                        </div>
                    </fieldset>
                </form>
            </section>`
    };

    const ClosureForm = {
        props: ['initial'],
        data() {
            return {closureForm: {...this.initial}, closureError: '', closureWarningIds: [], saving: false};
        },
        methods: {
            t, detailUrl,
            closeClosure() { this.$emit('close'); },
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
                    const outcome = await request('table_closure_create', values, true);
                    if (!outcome.id) {
                        this.closureWarningIds = outcome.affectedIds;
                        return;
                    }
                    this.$emit('saved', 'CLOSURE_SAVED');
                } catch (error) {
                    this.closureError = error.message;
                } finally {
                    this.saving = false;
                }
            },
        },
        template: `
            <section class="rb-panel rb-hostess-create rb-hostess-closure" role="dialog" aria-modal="true" aria-labelledby="rb-hostess-closure-title">
                <div class="rb-hostess-visit-heading">
                    <h2 id="rb-hostess-closure-title">{{ t('CLOSE_TABLE') }} · {{ closureForm.tableName }}</h2>
                    <button type="button" class="rb-button" @click="closeClosure">{{ t('CANCEL') }}</button>
                </div>
                <p v-if="closureError" class="rb-alert rb-error" role="alert">{{ closureError }}</p>
                <form @submit.prevent="submitClosure">
                    <fieldset :disabled="saving">
                        <div class="rb-hostess-create-fields">
                            <div class="rb-picker-field"><span class="rb-picker-label">{{ t('CLOSURE_START') }}</span><rb-date-time-picker v-model="closureForm.start" required @input="closureWarningIds = []"></rb-date-time-picker></div>
                            <div class="rb-picker-field"><span class="rb-picker-label">{{ t('CLOSURE_END') }}</span><rb-date-time-picker v-model="closureForm.end" required @input="closureWarningIds = []"></rb-date-time-picker></div>
                        </div>
                        <label>{{ t('CLOSURE_REASON') }}
                            <input type="text" v-model.trim="closureForm.reason" maxlength="1000"></label>
                        <div v-if="closureWarningIds.length" class="rb-alert rb-hostess-closure-warning" role="alert">
                            <p>{{ t('CLOSURE_WARNING').replace('#COUNT#', closureWarningIds.length) }}</p>
                            <a v-for="id in closureWarningIds" :key="id" :href="detailUrl(id)">#{{ id }}</a>
                        </div>
                        <div class="rb-hostess-actions">
                            <button type="submit" class="rb-button rb-primary" :disabled="saving">{{ t(closureWarningIds.length ? 'CLOSURE_CONFIRM' : 'CLOSE_TABLE') }}</button>
                            <button type="button" class="rb-button" @click="closeClosure">{{ t('CANCEL') }}</button>
                        </div>
                    </fieldset>
                </form>
            </section>`
    };

    const ManualReservation = {
        props: ['initial', 'sourceHalls', 'hallId'],
        data() {
            const {start, tableIds} = this.initial;
            return {
                createForm: {...this.initial, tableIds: tableIds.slice()},
                createDate: start.slice(0, 10), createTime: start.slice(11, 16),
                createRequiresTable: !!tableIds.length, createRequestedTableId: tableIds[0] || 0,
                version: 0, saving: false,
                createChoices: [],
                createLoading: false,
                createReady: false,
                createError: '',
            };
        },
        computed: {
            capacityWarning() {
                const form = this.createForm;
                return context.capacityMode !== 'off' && this.createReady && form.tableIds.length > 0
                    && this.createChoices.filter(table => form.tableIds.includes(table.id))
                        .reduce((sum, table) => sum + table.capacity, 0) < form.guests;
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
        },
        methods: {
            t,
            closeCreate() { this.$emit('close'); },
            selectTable(table) {
                if (this.createForm && table) {
                    if (this.createForm.hallId !== (table.hallId || this.hallId)) {
                        this.createForm.hallId = table.hallId || this.hallId;
                        this.createForm.tableIds = [table.id];
                        this.loadCreateTables();
                        return;
                    }
                    const available = this.createChoices.some(choice => choice.id === table.id);
                    if (available) {
                        const index = this.createForm.tableIds.indexOf(table.id);
                        if (index >= 0) this.createForm.tableIds.splice(index, 1);
                        else this.createForm.tableIds.push(table.id);
                        this.changeCreateTables();
                    } else {
                        this.createError = this.t('SELECT_AVAILABLE_TABLE');
                    }
                    return;
                }
            },
            changeCreateTables() {
                if (this.createForm.tableIds.length) this.createError = '';
                if (this.createRequestedTableId
                    && !this.createForm.tableIds.includes(this.createRequestedTableId)) {
                    this.createRequestedTableId = 0;
                }
            },
            changeCreateStart() {
                if (!this.createForm) return;
                if (!this.isCreateTimeValid) {
                    this.version++;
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
                const version = ++this.version;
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
                    const tables = await request('manual_available', {
                        hallId: form.hallId, source: form.source,
                        start: form.start, duration: form.duration,
                    });
                    if (this.createForm !== form || version !== this.version) return;
                    this.createChoices = tables;
                    const available = new Set(tables.map(table => table.id));
                    if (form.groupOwner && this.initial.tableIds.some(id => !available.has(id))) {
                        this.createError = this.t('SELECT_AVAILABLE_TABLE');
                        return;
                    }
                    form.tableIds = form.tableIds.filter(id => available.has(id));
                    if (this.createRequestedTableId && available.has(this.createRequestedTableId)
                        && !form.tableIds.includes(this.createRequestedTableId)) {
                        form.tableIds.push(this.createRequestedTableId);
                    }
                    this.createReady = true;
                } catch (error) {
                    if (this.createForm === form && version === this.version) this.createError = error.message;
                } finally {
                    if (this.createForm === form && version === this.version) this.createLoading = false;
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
                if (form.groupOwner && (form.tableIds.length !== this.initial.tableIds.length
                    || this.initial.tableIds.some(id => !form.tableIds.includes(id)))) {
                    this.createError = this.t('SELECT_AVAILABLE_TABLE');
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
                    const reservation = await request('manual_create', values, true);
                    this.$emit('created', reservation);
                } catch (error) {
                    this.createError = error.message;
                    await this.loadCreateTables();
                    this.createError = error.message;
                } finally {
                    this.saving = false;
                }
            },
        },
        mounted() { this.loadCreateTables(); },
        beforeDestroy() { this.version++; },
        template: `
            <section class="rb-panel rb-hostess-create" aria-labelledby="rb-hostess-create-title" role="dialog" aria-modal="true">
                <div class="rb-hostess-visit-heading">
                    <h2 id="rb-hostess-create-title">{{ t(createForm.source === 'walk_in' ? 'WALK_IN' : 'NEW_BOOKING') }}</h2>
                    <button type="button" class="rb-button" @click="closeCreate">{{ t('CANCEL') }}</button>
                </div>
                <p v-if="capacityWarning" role="alert">{{ t('CAPACITY_WARNING') }}</p>
                <p v-if="createError" class="rb-alert rb-error" role="alert">{{ createError }}</p>
                <p v-if="createForm.source === 'walk_in'" class="rb-hostess-form-note">{{ t('WALK_IN_NOW') }}</p>
                <form @submit.prevent="submitCreate">
                    <fieldset :disabled="saving">
                        <div class="rb-hostess-create-fields">
                            <div v-if="createForm.source === 'phone'" class="rb-picker-field"><span class="rb-picker-label">{{ t('VISIT_DATE') }}</span>
                                <rb-date-picker v-model="createDate" @change="changeCreateStart"></rb-date-picker>
                            </div>
                            <div v-if="createForm.source === 'phone'" class="rb-picker-field"><span class="rb-picker-label">{{ t('VISIT_TIME') }}</span>
                                <rb-time-picker v-model="createTime" required @change="changeCreateStart"></rb-time-picker>
                            </div>
                            <label>{{ t('GUESTS') }}
                                <input type="number" v-model.number="createForm.guests" min="1" max="1000" required></label>
                            <label>{{ t('DURATION') }}
                                <select v-model.number="createForm.duration" @change="loadCreateTables">
                                    <option v-for="minutes in [30, 60, 90, 120, 150, 180, 210, 240, 270, 300]" :key="minutes" :value="minutes">{{ minutes }} {{ t('MINUTES') }}</option>
                                </select>
                            </label>
                            <label>{{ t('NAME') }}
                                <input type="text" v-model.trim="createForm.name" maxlength="255"></label>
                            <label>{{ t('PHONE') }}
                                <input type="tel" v-model.trim="createForm.phone" maxlength="50"></label>
                            <label class="rb-hostess-create-hall">{{ t('HALL') }}
                                <select v-model.number="createForm.hallId" @change="loadCreateTables">
                                    <option v-if="createForm.source === 'phone'" :value="0">{{ t('WITHOUT_HALL') }}</option>
                                    <option v-for="hall in sourceHalls" :key="hall.id" :value="hall.id">{{ hall.name }}</option>
                                </select>
                            </label>
                        </div>
                        <div v-if="createForm.hallId" class="rb-hostess-create-tables">
                            <strong>{{ t('AVAILABLE_TABLES') }}</strong>
                            <p v-if="createLoading">{{ t('LOADING') }}</p>
                            <p v-else-if="requestedTableUnavailable" class="rb-hostess-form-note">{{ t('SELECTED_TABLE_UNAVAILABLE') }}</p>
                            <p v-else-if="createReady && !createChoices.length">{{ t('NO_TABLES') }}</p>
                            <label v-for="table in createChoices" :key="table.id" class="rb-table-option rb-hostess-table-option" :class="{'rb-hostess-table-option-selected': createForm.tableIds.includes(table.id)}">
                                <input type="checkbox" v-model="createForm.tableIds" :value="table.id" @change="changeCreateTables">
                                <span>{{ table.name }} · {{ t('SEATS') }}: {{ table.capacity }}</span>
                            </label>
                        </div>
                        <label>{{ t('COMMENT') }}<textarea v-model.trim="createForm.comment" maxlength="8000" rows="3"></textarea></label>
                        <div class="rb-hostess-actions">
                            <button class="rb-button rb-primary" type="submit" :disabled="saving || createLoading || !createReady || !isCreateTimeValid || ((createForm.source === 'walk_in' || createRequiresTable) && !createForm.tableIds.length)">{{ t('CREATE') }}</button>
                            <button class="rb-button" type="button" @click="closeCreate">{{ t('CANCEL') }}</button>
                        </div>
                    </fieldset>
                </form>
            </section>`
    };

    return {ManualReservation, ClosureForm, WaitlistForm};
};
