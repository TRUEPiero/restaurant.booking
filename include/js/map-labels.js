(function () {
    'use strict';

    const labels = {
        EXIT: 'MAP_LABEL_EXIT',
        BAR: 'MAP_LABEL_BAR',
        HOST: 'MAP_LABEL_HOST'
    };

    window.RestaurantBookingLocalizeMap = function (stage, t) {
        stage.find('Text').forEach(node => {
            const key = node.getAttr('localizationKey') || labels[node.text()];
            if (key) {
                node.text(t(key));
            }
        });
    };
}());
