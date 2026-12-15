(function () {
    'use strict';

    window.BookingTableArt = function (node, urls) {
        const id = node.getAttr('artId');
        const url = urls?.[id];
        const shape = node.getClassName() === 'Group' ? node.findOne('.table-surface') : node;
        if (!shape) return;
        shape.fillPriority('color');
        if (!url) return;
        const image = new Image();
        image.onload = () => {
            if (!node.getStage() || node.getAttr('artId') !== id) return;
            const rect = shape.getSelfRect();
            const scale = Math.max(rect.width / image.width, rect.height / image.height);
            shape.setAttrs({
                fillPatternImage: image, fillPatternRepeat: 'no-repeat',
                fillPatternScaleX: scale, fillPatternScaleY: scale,
                fillPatternX: rect.x + (rect.width - image.width * scale) / 2,
                fillPatternY: rect.y + (rect.height - image.height * scale) / 2,
                fillPriority: 'pattern'
            });
            node.getLayer().batchDraw();
        };
        image.src = url;
        return image;
    };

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
