(function () {
    'use strict';

    const root = document.getElementById('guest-booking');
    if (!root) return;

    const {sessid, messages, statuses, accountMode, signedIn} = JSON.parse(root.dataset.config);
    let access = location.hash.slice(1);
    let page = 1;
    const notice = root.querySelector('[data-notice]');
    const card = root.querySelector('[data-card]');
    const details = root.querySelector('[data-details]');
    const cancel = root.querySelector('[data-cancel]');
    const confirm = root.querySelector('[data-confirm]');
    const keep = root.querySelector('[data-keep]');
    const submit = confirm.querySelector('[type=submit]');
    const list = root.querySelector('[data-list]');
    const bookings = root.querySelector('[data-bookings]');
    const previous = root.querySelector('[data-previous]');
    const next = root.querySelector('[data-next]');
    let pending = false;

    function displayList(result) {
        bookings.replaceChildren();
        result.items.forEach(booking => {
            const row = document.createElement('li');
            const button = document.createElement('button');
            button.type = 'button';
            button.dataset.bookingId = booking.id;
            button.className = 'booking-manage-button';
            button.textContent = '#' + booking.id + ' ? ' + booking.start + ' ? ' + statuses[booking.status];
            button.addEventListener('click', () => {
                if (pending) return;
                access = String(booking.id);
                card.hidden = true;
                request('view');
            });
            row.append(button);
            bookings.append(row);
        });
        previous.hidden = page <= 1;
        next.hidden = !result.hasMore;
        list.hidden = false;
    }

    function display(booking) {
        root.querySelector('h1').textContent = messages.TITLE + ' #' + booking.id;
        const values = {
            STATUS: statuses[booking.status],
            START: booking.start,
            END: booking.end,
            GUESTS: booking.guests,
            HALL: booking.hall || messages.NO_HALL,
            TABLES: booking.tables.join(', ') || messages.NO_TABLE,
        };
        details.replaceChildren();
        Object.entries(values).forEach(([key, value]) => {
            const term = document.createElement('dt');
            const description = document.createElement('dd');
            term.textContent = messages[key];
            description.textContent = value;
            details.append(term, description);
        });
        card.hidden = false;
        confirm.hidden = true;
        cancel.hidden = !booking.canCancel;
        const row = bookings && bookings.querySelector('[data-booking-id="' + booking.id + '"]');
        if (row) row.textContent = '#' + booking.id + ' ? ' + booking.start + ' ? ' + statuses[booking.status];
    }

    async function request(action) {
        if (pending) return;
        pending = true;
        submit.disabled = true;
        keep.disabled = true;
        notice.textContent = messages.LOADING;
        try {
            const endpoint = new URL(location.href);
            endpoint.hash = '';
            const body = new URLSearchParams({action, access, sessid, page});
            if (action === 'cancel') body.set('confirm', 'Y');
            const response = await fetch(endpoint.href, {method: 'POST', credentials: 'same-origin', body});
            const result = await response.json();
            if (Array.isArray(result.items)) {
                displayList(result);
                notice.textContent = result.items.length ? '' : messages.EMPTY;
                return;
            }
            if (result.booking) display(result.booking);
            notice.textContent = result.error || (action === 'cancel' ? messages.CANCELED : '');
        } catch (error) {
            notice.textContent = messages.ERROR;
        } finally {
            pending = false;
            submit.disabled = false;
            keep.disabled = false;
        }
    }

    cancel.addEventListener('click', () => {
        cancel.hidden = true;
        confirm.hidden = false;
        keep.focus();
    });
    keep.addEventListener('click', () => {
        confirm.hidden = true;
        cancel.hidden = false;
        cancel.focus();
    });
    confirm.addEventListener('submit', event => {
        event.preventDefault();
        request('cancel');
    });

    if (accountMode) {
        if (!signedIn) {
            notice.textContent = messages.LOGIN_REQUIRED;
            return;
        }
        previous.addEventListener('click', () => {
            if (pending || page <= 1) return;
            page--;
            card.hidden = true;
            request('list');
        });
        next.addEventListener('click', () => {
            if (pending) return;
            page++;
            card.hidden = true;
            request('list');
        });
        request('list');
    } else if (/^[1-9][0-9]{0,9}\.[a-f0-9]{64}$/.test(access)) {
        request('view');
    } else {
        notice.textContent = messages.INVALID_LINK;
    }
})();
