const assert = require('node:assert/strict');
const {test} = require('node:test');
const fs = require('node:fs');
const vm = require('node:vm');

function fixture() {
    const listeners = new Map();
    const browser = {
        performance: {now: () => browser.now},
        now: 0,
        setInterval(fn) { browser.tick = fn; },
        clearInterval() { browser.tick = null; },
        addEventListener(key, fn) { listeners.set(key, fn); },
        removeEventListener(key) { listeners.delete(key); },
        document: null,
        listeners,
        BookingWorkspace: {
            mount(id, fn) { fn({}, {now: '2026-12-15T12:00', messages: {}}); },
            createClient() { return {t: key => key, request: () => browser.request()}; }
        },
        bookingHostessTables: () => ({}),
        bookingHostessForms: () => ({}),
        bookingHostessVisits: () => ({}),
        Vue: function (options) {
            browser.app = Object.assign(options.data, options.methods);
            browser.app.syncClock = browser.app.syncClock.bind(browser.app);
            browser.options = options;
        }
    };
    browser.window = browser.document = browser;
    for (const file of ['hostess-live', 'hostess-move', 'hostess']) {
        vm.runInNewContext(fs.readFileSync(__dirname + '/../include/js/admin/' + file + '.js', 'utf8'), browser);
    }
    return browser;
}

test('polling, coalescing, suspension and reconnect', async () => {
    const env = fixture();
    let connected = false;
    let receive;
    let calls = 0;
    const flush = () => new Promise(resolve => setImmediate(resolve));
    const refresh = new env.BookingShift.ShiftRefresh(() => calls++, () => false);
    refresh.start({
        subscribe({moduleId, command, callback}) {
            assert.equal(moduleId, 'restaurant.booking');
            assert.equal(command, 'shiftChanged');
            receive = callback;
            return () => { receive = null; };
        },
        isConnected: () => connected
    });
    env.now = 9999;
    env.tick();
    assert.equal(calls, 0);
    env.now++;
    env.tick();
    await flush();
    connected = true;
    env.tick();
    await flush();
    assert.equal(calls, 2);
    env.now += 59999;
    env.tick();
    assert.equal(calls, 2);
    env.now++;
    env.tick();
    receive({});
    receive({});
    await flush();
    assert.equal(calls, 4);
    env.hidden = true;
    env.now += 60000;
    env.tick();
    assert.equal(calls, 4);
    env.hidden = false;
    env.listeners.get('visibilitychange')();
    await flush();
    connected = false;
    env.tick();
    assert.equal(calls, 6);
    refresh.stop();
    assert.equal(env.listeners.size, 0);
    assert.equal(receive, null);
});

test('POS state refreshes without Push and Pull', async () => {
    const env = fixture();
    const app = env.app;
    const table = {id: 5, pos: null};
    const data = {hallId: 1, tables: [table], map: {}, items: [], siteClock: '2026-12-15T12:00:00'};
    env.request = async () => data;
    await app.load();
    app.selectedMapTable = table;
    const timer = new env.BookingShift.ShiftRefresh(() => app.load(true), () => false);
    timer.start(false);
    for (const pos of ['12:00', 'stale', null]) {
        data.tables = [{id: 5, pos}];
        env.now += 10000;
        env.tick();
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(app.tables[0].pos, pos);
        assert.equal(app.selectedMapTable.pos, pos);
    }
    timer.stop();
});

test('background responses preserve selection, draft, map and last good data', async () => {
    const env = fixture();
    const app = env.app;
    const draft = app.createForm = {name: 'A'};
    const map = {children: []};
    const data = {hallId: 1, tables: [{id: 5}], map, items: [], siteClock: '2026-12-15T12:00:00'};
    let resolve;
    env.request = () => new Promise(done => { resolve = done; });
    const slow = app.load(true);
    env.request = async () => data;
    await app.load();
    const before = app.mapHall;
    app.selectedMapTable = data.tables[0];
    app.selectedId = 42;
    await app.load(true);
    resolve({...data, hallId: 9});
    await slow;
    assert.equal(app.hallId, 1);
    assert.equal(app.selectedId, 42);
    assert.equal(app.selectedMapTable.id, 5);
    assert.equal(app.mapHall, before);
    assert.equal(app.createForm, draft);
    env.request = async () => { throw new Error('offline'); };
    await app.load(true);
    assert.ok(app.stale);
    assert.equal(app.mapHall, before);
    env.request = async () => data;
    await app.load(true);
    assert.ok(!app.stale);
    env.now += 60000;
    app.syncClock();
    assert.equal(app.time, '12:01');
    app.live = false;
    env.now += 60000;
    app.syncClock();
    assert.equal(app.time, '12:01');
    env.request = async () => { throw Object.assign(new Error(), {denied: true}); };
    env.options.mounted.call(app);
    await new Promise(resolve => setImmediate(resolve));
    assert.ok(app.denied);
    assert.equal(app.mapHall, null);
    assert.equal(env.tick, null);
});

test('move preserves assignment, duration and exact minutes unless shifted', () => {
    const {destination, minutes} = fixture().BookingShift;
    const visit = {id: 1, hallId: 1, start: '2026-12-15 23:43', end: '2026-12-16 00:43',
        status: 1, guests: 4, tables: [{id: 1}, {id: 2}]};
    const table = {id: 3, hallId: 1};
    const move = destination(visit, 1, table, 0);
    assert.equal(move.tableIds.join(), '3,2');
    assert.equal(move.start, '2026-12-15T23:43');
    assert.equal(destination(visit, 1, {...table, hallId: 2}, 0), null);
    assert.equal(destination(visit, 1, {...table, id: 2}, 0), null);
    const shifted = destination(visit, 1, table, 9);
    assert.equal(shifted.start, '2026-12-15T23:50');
    assert.equal(shifted.end, '2026-12-16T00:50');
    assert.equal(minutes('2026-12-16 00:10') - minutes(shifted.start), 20);
});
