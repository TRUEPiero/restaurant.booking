(function () {
    const t = key => bookingMessages[key] || key;
    const exceptionList = document.getElementById('booking-date-exceptions');
    document.getElementById('booking-add-exception').addEventListener('click', function () {
        const index = Date.now();
        const row = document.createElement('div');
        row.className = 'booking-exception-row';
        row.innerHTML = `<input type="date" name="DATE_EXCEPTIONS[${index}][DATE]" required>
            <select name="DATE_EXCEPTIONS[${index}][MODE]"><option value="closed">${t('closed')}</option>
            <option value="regular">${t('regularHours')}</option><option value="all_day">${t('allDay')}</option>
            <option value="hours">${t('specialHours')}</option></select>
            <input type="time" name="DATE_EXCEPTIONS[${index}][OPEN_TIME]">
            <input type="time" name="DATE_EXCEPTIONS[${index}][CLOSE_TIME]">
            <button type="button" class="booking-remove-exception">${t('delete')}</button>`;
        exceptionList.appendChild(row);
    });
    exceptionList.addEventListener('click', function (event) {
        if (event.target.classList.contains('booking-remove-exception')) {
            event.target.closest('.booking-exception-row').remove();
        }
    });
})();
