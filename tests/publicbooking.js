// Run runBookingChecks() in a fixture page. The mock never forwards requests.
const calls = [];
window.fetch = async (url, options) => {
    const body = options.body;
    calls.push([...body.entries()]);
    const data = {
        id: 8, reservation_id: 8, busy_table_ids: [3], closed_table_ids: [4],
        busy_table_intervals: {3: [{start_at: body.get('start_at'), end_at: '2099-12-31T23:59'}]}
    };
    return {ok: true, json: async () => ({success: true, data})};
};

async function runBookingChecks(waitlist = false) {
    const root = document.querySelector('#restaurant-booking');
    const vm = root.__vue__;
    const tick = () => new Promise(resolve => setTimeout(resolve, 40));
    const input = (id, value) => {
        const field = document.getElementById('booking-' + id);
        field.value = value;
        field.dispatchEvent(new Event('input', {bubbles: true}));
    };
    const layout = [];
    for (const width of [360, 640, 1160]) {
        document.body.style.width = width + 'px';
        await tick();
        layout.push([...root.querySelectorAll('input,textarea,select,.booking-field,.booking-actions')]
            .map(el => [el.id, el.offsetWidth, el.offsetHeight]));
    }
    const hall = root.querySelector('#booking-hall');
    hall.value = '1';
    hall.dispatchEvent(new Event('change', {bubbles: true}));
    await tick();
    const visit = vm.$refs.visitFields;
    const date = visit.$children[0];
    const time = visit.$refs.bookingTimePicker;
    const before = calls.length;
    date.$emit('input', '2035-02-01');
    date.$emit('change', '2035-02-01');
    await tick();
    if (!time.open || calls.length !== before + 1) throw Error('date change');
    const trigger = time.$el.querySelector('input');
    trigger.focus();
    trigger.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
    if (time.open || document.activeElement !== trigger) throw Error('escape');
    time.$emit('input', '19:30');
    time.$emit('change', '19:30');
    await tick();
    if (calls.length !== before + 2) throw Error('time change');
    const settings = vm.bookingSettings;
    vm.bookingSettings = {...settings, ALL_DAY: 'N', OPEN_TIME: '18:00', CLOSE_TIME: '02:00'};
    if (!vm.timeOptions.includes('23:50') || !vm.timeOptions.includes('01:30')
        || vm.timeOptions.includes('01:40') || vm.isIntervalAllowed(vm.bookingDate, '00:10', 120)) {
        throw Error('night');
    }
    vm.bookingSettings = settings;

    const index = waitlist ? 2 : 0;
    if (vm.mapModal) {
        vm.choose(vm.activeTables[index]);
        await tick();
        vm.openTableForm(waitlist ? 'waitlist' : 'booking');
    } else {
        vm.selectPlaceView('list');
        await tick();
        const buttons = root.querySelectorAll('.booking-table-list button');
        buttons[0].click();
        buttons[1].click();
        if (vm.selected.length !== 2) throw Error('multiple tables');
        buttons[1].click();
        buttons[0].click();
        if (vm.focused || vm.selected.length) throw Error('deselect');
        buttons[index].click();
    }
    await tick();
    if (vm.mapModal && !!root.querySelector('.booking-duration') === waitlist) throw Error('duration');
    input('name', ' Test ');
    input('phone', '12345678901');
    input('guests', '2');
    input('comment', 'A & B');
    await tick();
    if (vm.userName !== 'Test' || vm.guestsCount !== 2) throw Error('fields');
    input('phone', '1');
    vm.validateField('phone');
    await tick();
    if (!vm.fieldErrors.phone || vm.comment !== 'A & B') throw Error('validation');
    input('phone', '12345678901');
    await tick();
    const button = root.querySelector(waitlist ? '.booking-waitlist-button' : '.booking-submit');
    button.click();
    button.click();
    await tick();
    const success = vm.success;
    const writes = calls.map(fields => Object.fromEntries(fields)).filter(data => data.action !== 'availability');
    if (!success || writes.length !== 1 || writes[0].action !== (waitlist ? 'waitlist_create' : 'create')) {
        throw Error('submission');
    }
    root.querySelector('.booking-notice__close')?.click();
    await tick();
    if (vm.selected.length || vm.bookingDialogOpen) throw Error('reset');
    return {layout, calls, success, dialog: vm.bookingDialogOpen, selected: vm.selected};
}

async function checkAvailabilityRace() {
    const vm = document.querySelector('#restaurant-booking').__vue__;
    vm.hallId = 1;
    vm.bookingDate = '2035-02-01';
    const original = vm.post;
    const pending = [];
    vm.post = () => new Promise(resolve => pending.push(resolve));
    try {
        const first = vm.loadAvailability();
        const second = vm.loadAvailability();
        pending[1]({busy_table_ids: [2], closed_table_ids: []});
        await second;
        pending[0]({busy_table_ids: [1], closed_table_ids: []});
        await first;
        if (vm.busy.join() !== '2') throw Error('stale availability');
    } finally {
        vm.post = original;
    }
}
