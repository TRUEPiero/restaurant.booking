(function () {
    'use strict';

    window.BookingMapBackground = {
        render(layer, background, bounds, imageUrl, mapSize, append = false, clipPoints = null) {
            if (!append) {
                layer.destroyChildren();
            }
            let target = layer;
            if (Array.isArray(clipPoints) && clipPoints.length >= 6) {
                target = new Konva.Group({
                    listening: false,
                    clipFunc(context) {
                        context.beginPath();
                        context.moveTo(clipPoints[0], clipPoints[1]);
                        for (let index = 2; index < clipPoints.length; index += 2) {
                            context.lineTo(clipPoints[index], clipPoints[index + 1]);
                        }
                        context.closePath();
                    },
                });
                layer.add(target);
            }
            const {x, y} = bounds;
            const base = new Konva.Rect({...bounds, fill: background.color || '#ffffff', listening: false});
            target.add(base);

            if (background.kind === 'theme') {
                const colors = BookingMapThemes.getBackground(background.presetId);
                if (colors) {
                    target.add(new Konva.Rect({
                        ...bounds, listening: false,
                        fillLinearGradientStartPoint: {x: -x, y: -y},
                        fillLinearGradientEndPoint: {x: mapSize.width - x, y: mapSize.height - y},
                        fillLinearGradientColorStops: [0, colors[0], 1, colors[1]]
                    }));
                }
            }

            const addPattern = (image, scaleX = 1, scaleY = 1) => {
                target.add(new Konva.Rect({
                    ...bounds, fillPatternImage: image, fillPatternScaleX: scaleX, fillPatternScaleY: scaleY,
                    fillPatternOffsetX: x / scaleX, fillPatternOffsetY: y / scaleY, listening: false,
                }));
                layer.batchDraw();
            };

            if (background.kind === 'grid' || background.kind === 'tiles') {
                const grid = background.kind === 'grid';
                const tile = document.createElement('canvas');
                tile.width = tile.height = grid ? 24 : 96;
                const context = tile.getContext('2d');
                if (grid) {
                    context.fillStyle = '#d7ded9';
                    context.fillRect(0, 0, 1, tile.height);
                    context.fillRect(0, 0, tile.width, 1);
                } else {
                    context.fillStyle = '#e5e9e5';
                    context.globalAlpha = 0.45;
                    context.fillRect(0, 0, 48, 48);
                    context.fillRect(48, 48, 48, 48);
                }
                addPattern(tile);
            } else if (background.kind === 'image' && imageUrl) {
                const image = new Image();
                image.onload = () => {
                    if (base.getLayer() === layer && layer.getStage()) {
                        addPattern(image, mapSize.width * 0.75 / image.width, mapSize.height * 0.75 / image.height);
                    }
                };
                image.src = imageUrl;
                layer.batchDraw();
                return image;
            }
            layer.batchDraw();
        },
    };
})();
