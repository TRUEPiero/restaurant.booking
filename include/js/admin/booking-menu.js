(function () {
    'use strict';
    document.addEventListener('click', function (event) {
        const target = event.target.closest('a[href*="booking_dashboard.php"]');
        if (!target || (!target.closest('#global_menu_booking') && target.id !== 'global_menu_booking')
            || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        location.assign(target.href);
    }, true);
})();
