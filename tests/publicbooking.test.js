const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const Vue = require('../include/js/vue.min.js');

const config = {
    halls: [{ID: 1, TABLES: []}],
    serverUtcOffsetMinutes: 0,
    bookingSettings: {ALL_DAY: 'Y', TIME_STEP: 10},
    messages: {}
};
const root = {getAttribute: () => JSON.stringify(config)};
const context = vm.createContext({
    document: {readyState: 'complete', querySelectorAll: () => [root], querySelector: () => root},
    window: {Vue},
    Vue: function ({data, computed, methods}) {
        // Запускаем модель без DOM, сетевых запросов и обработчиков страницы.
        root.__vue__ = new Vue({data, computed, methods});
    }
});

const scripts = ['availability', 'requests', 'dialog', 'submission', 'booking']
    .map(name => '../install/components/table.booking/assets/' + name + '.js');
for (const file of [...scripts, 'publicbooking.js']) {
    vm.runInContext(fs.readFileSync(path.join(__dirname, file), 'utf8'), context, {filename: file});
}

async function checkAvailability() {
    const assert = require('node:assert/strict');
    vm.runInContext(fs.readFileSync(path.join(__dirname, '../include/js/admin/hostess-tables.js'), 'utf8'), context);
    const schedule = context.window.bookingHostessTables({}).TableSchedule;
    const search = {
        tables: [{id: 1, capacity: 8}, {id: 2, capacity: 3, joinIds: [3]}, {id: 3, capacity: 3}],
        timelineSearch: {guests: 6}, timelineAvailableIds: [1, 2, 3]
    };
    assert(schedule.methods.timelineFits.call(search, search.tables[0]));
    assert.equal(schedule.computed.joinedOptions.call(search).length, 1);
    search.timelineAvailableIds.pop();
    assert.equal(schedule.computed.joinedOptions.call(search).length, 0);
    search.timelineAvailableIds.push(3);
    search.tables[2].hallId = 2;
    assert.equal(schedule.computed.joinedOptions.call(search).length, 0);
    search.tables[1].joinIds = [];
    assert.equal(schedule.computed.joinedOptions.call(search).length, 0);
    await context.checkAvailabilityRace();
    const app = root.__vue__;
    const table = {ID: 1, ACTIVE: 'Y', CAPACITY: 4};
    app.bookingTime = '19:00';
    app.guestsCount = 2;
    app.busyIntervals = {
        1: [{start_at: '2035-02-01T19:30', end_at: '2035-02-01T21:00'}],
        2: [{start_at: '2035-02-01T20:30', end_at: '2035-02-01T22:00'}]
    };
    app.selected = [1, 2];
    app.fitDuration();
    assert.equal(app.durationMinutes, 30);
    assert.deepEqual([...app.durationOptions], [30]);
    assert.equal(app.isWaitlistEligible(table), true);
    app.closedIntervals = {1: app.busyIntervals[2]};
    assert.equal(app.isWaitlistEligible(table), false);
    app.closedIntervals = {};
    app.bookingSettings = {TIME_STEP: 10, ALL_DAY: 'N', OPEN_TIME: '10:00', CLOSE_TIME: '19:30'};
    assert.equal(app.isWaitlistEligible(table), false);
    assert.equal(app.timeOptions.includes('19:00'), true);
    app.bookingSettings = {TIME_STEP: 10, ALL_DAY: 'N', OPEN_TIME: '18:00', CLOSE_TIME: '02:00'};
    app.bookingTime = '23:50';
    assert.equal(app.durationOptions.at(-1), 120);
    app.halls = [{ID: 1, TABLES: [
        {...table, HALL_ID: 1, FEATURES: {1: 'A'}},
        {...table, ID: 2, HALL_ID: 2, FEATURES: {1: 'A', 2: 'B'}}
    ]}];
    app.hallId = 1;
    app.selected = [1];
    app.focused = table;
    app.setFilters(['1', '2']);
    assert.equal(app.matchingTables.length, 1);
    assert.equal(app.matchingTables[0].ID, 2);
    assert.equal(app.selected.length, 0);
    assert.equal(app.focused, null);
    app.setFilters([]);
    assert.equal(app.matchingTables.length, 2);
}

checkAvailability().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
