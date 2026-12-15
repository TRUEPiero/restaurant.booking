(function () {
    const minScale = 0.4;
    const maxScale = 0.8;

    window.RestaurantEditorScene = {
        resizeStage() {
            const {clientWidth: width, clientHeight: height} = document.getElementById('canvas');
            if (!width || !height || !this.stage || (this.stage.width() === width && this.stage.height() === height)) {
                return;
            }
            this.stage.size({width, height});
            this.renderBackground();
        },

        createStage() {
            this.stage = new Konva.Stage({container: 'canvas', width: 1000, height: 700});
            this.layer = new Konva.Layer();
            this.stage.add(this.layer);
        },

        loadProject() {
            const source = this.form.querySelector('[name="MAP"]').value.trim();
            if (!source) {
                return;
            }
            try {
                const map = JSON.parse(source);
                if (map.className !== 'Stage') {
                    throw new Error(this.t('MAP_INVALID'));
                }
                this.stage.destroy();
                this.stage = Konva.Node.create(map, document.getElementById('canvas'));
                window.RestaurantBookingLocalizeMap(this.stage, this.t);
                const layers = this.stage.find('Layer');
                this.layer = layers[layers.length - 1];
                if (!this.layer) {
                    throw new Error(this.t('MAP_LAYER_MISSING'));
                }
                this.background = {...this.background, ...(map.attrs.background || {})};
                this.themeId = map.attrs.themeId || BookingMapThemes.defaultThemeId;
                ElementFactory.useTheme(this.themeId);
                Array.from(this.layer.getChildren()).forEach(node => {
                    if (!node.getAttr('uuid')) {
                        node.setAttr('uuid', crypto.randomUUID());
                    }
                    if (node.getAttr('tableId') != null && !node.getAttr('objectType')) {
                        node.setAttr('objectType', 'table');
                    }
                    if (['table', 'transition'].includes(node.getAttr('objectType'))) {
                        const index = node.getZIndex();
                        const updated = ElementFactory.create(node.getAttr('objectType'), node.getAttrs());
                        node.destroy();
                        this.layer.add(updated);
                        if (updated.getAttr('artId')) window.BookingTableArt(updated, this.artUrls);
                        updated.zIndex(index);
                    }
                });
            } catch (error) {
                this.error = this.t('MAP_OPEN_ERROR').replace('%s', error.message);
                if (this.stage) {
                    this.stage.destroy();
                }
                this.createStage();
            }
        },

        bindEvents() {
            this.backgroundLayer = new Konva.Layer({name: 'editor-background', listening: false});
            this.stage.add(this.backgroundLayer);
            this.backgroundLayer.moveToBottom();
            this.transformer = new Konva.Transformer({
                rotateEnabled: true,
                rotationSnaps: [],
                rotationSnapTolerance: 23,
                keepRatio: false,
                enabledAnchors: [
                    'top-left', 'top-center', 'top-right',
                    'middle-left', 'middle-right',
                    'bottom-left', 'bottom-center', 'bottom-right'
                ],
                boundBoxFunc: (oldBox, newBox) => {
                    const type = this.currentNode && this.currentNode.getAttr('objectType');
                    const isNarrow = type === 'wall' || type === 'partition';
                    const minHeight = isNarrow ? 4 : 15;
                    return Math.abs(newBox.width) < 15 || Math.abs(newBox.height) < minHeight
                        ? oldBox : newBox;
                }
            });
            this.layer.add(this.transformer);
            this.layer.getChildren().forEach(node => {
                if (node.getAttr('locked')) node.draggable(false);
            });
            this.transformer.on('transformend', this.trackEdit || (() => this.$nextTick(this.recordHistory)));
            this.stage.on('mousemove', event => this.setRotationSnapping(event.evt.ctrlKey));
            this.layer.on('dragstart', event => {
                if (this.selectedNodes.length < 2 || !this.selectedNodes.includes(event.target)) {
                    return;
                }
                this.groupDrag = {
                    source: event.target,
                    positions: this.selectedNodes.map(node => ({node, position: {...node.position()}}))
                };
            });
            this.layer.on('dragmove', event => {
                if (!this.groupDrag || event.target !== this.groupDrag.source) {
                    return;
                }
                const source = this.groupDrag.positions.find(item => item.node === event.target);
                const dx = event.target.x() - source.position.x;
                const dy = event.target.y() - source.position.y;
                this.groupDrag.positions.forEach(item => {
                    if (item.node !== event.target) {
                        item.node.position({x: item.position.x + dx, y: item.position.y + dy});
                    }
                });
                this.transformer.forceUpdate();
                this.layer.batchDraw();
            });
            this.layer.on('dragend', event => {
                if (this.selectedNodes.includes(event.target)) this.snapSelection();
                this.groupDrag = null;
                this.$nextTick(this.recordHistory);
            });

            this.stage.on('mousedown touchstart', event => {
                if (this.drawingRoom || event.target.getAttr('editorHandle')) {
                    return;
                }
                if (event.target === this.stage) {
                    if (event.evt.shiftKey) {
                        this.startMarquee();
                        return;
                    }
                    this.select(null);
                    this.panPointer = this.stage.getPointerPosition();
                    return;
                }
                let node = event.target;
                while (node && node.getParent() !== this.layer) {
                    node = node.getParent();
                }
                if (!node || node === this.transformer) {
                    if (event.target === this.stage) {
                        this.select(null);
                    }
                    return;
                }
                if (event.evt.shiftKey && node.getAttr('objectType') === 'room') {
                    node.draggable(false);
                    this.marqueeRoom = node;
                    this.startMarquee();
                    return;
                }
                if (event.evt.shiftKey && node.getAttr('objectType') !== 'room') {
                    this.toggleSelection(node);
                } else if (!this.selectedNodes.includes(node)) {
                    this.select(node);
                }
            });
            this.stage.on('mousemove touchmove', () => {
                if (this.marquee) {
                    this.updateMarquee();
                    return;
                }
                if (!this.panPointer) {
                    return;
                }
                const pointer = this.stage.getPointerPosition();
                if (!pointer) {
                    return;
                }
                this.stage.position({
                    x: this.stage.x() + pointer.x - this.panPointer.x,
                    y: this.stage.y() + pointer.y - this.panPointer.y
                });
                this.panPointer = pointer;
                this.stage.batchDraw();
            });
            this.stage.on('mouseup touchend mouseleave', () => {
                this.panPointer = null;
                if (this.marqueeRoom) {
                    this.marqueeRoom.draggable(!this.marqueeRoom.getAttr('locked'));
                    this.marqueeRoom = null;
                }
                if (this.marquee) {
                    this.finishMarquee();
                }
            });
            this.stage.on('wheel', event => {
                event.evt.preventDefault();
                const pointer = this.stage.getPointerPosition();
                const direction = event.evt.deltaY > 0 ? 1 / 1.1 : 1.1;
                this.zoomBy(direction, pointer);
            });
            this.stage.on('click tap', event => {
                if (this.drawingRoom) {
                    this.addRoomPoint(event.evt.ctrlKey);
                }
            });
            this.stage.on('dblclick dbltap', event => {
                if (this.drawingRoom) {
                    this.finishRoom();
                } else if (event.target === this.currentNode && this.currentNode.getAttr('objectType') === 'room') {
                    this.insertRoomVertex(this.currentNode);
                }
            });
            this.stage.on('mousemove touchmove', event => {
                if (!this.drawingRoom || !this.roomPreview || !this.roomPoints.length) {
                    return;
                }
                const pointer = this.stage.getRelativePointerPosition();
                if (pointer) {
                    const point = this.snapRoomPoint(pointer, event.evt.ctrlKey);
                    this.roomPreview.points([...this.roomPoints, point.x, point.y]);
                    this.layer.batchDraw();
                }
            });
        },

        zoomBy(factor, pointer = null) {
            if (!this.stage) {
                return;
            }
            const target = pointer || {x: this.stage.width() / 2, y: this.stage.height() / 2};
            const oldScale = this.stage.scaleX();
            const scale = Math.max(minScale, Math.min(maxScale, oldScale * factor));
            if (scale === oldScale) {
                return;
            }
            const point = {
                x: (target.x - this.stage.x()) / oldScale,
                y: (target.y - this.stage.y()) / oldScale
            };
            this.stage.scale({x: scale, y: scale});
            this.stage.position({x: target.x - point.x * scale, y: target.y - point.y * scale});
            this.stage.batchDraw();
        },

        centerMap() {
            this.panPointer = null;
            this.stage.scale({x: minScale, y: minScale});
            this.stage.position({x: 0, y: 0});
            this.stage.batchDraw();
        },

        setRotationSnapping(enabled) {
            if (!this.transformer) {
                return;
            }
            this.transformer.rotationSnaps(enabled
                ? [0, 45, 90, 135, 180, 225, 270, 315]
                : []);
        },

        setBackground(kind) {
            this.background.kind = kind;
            this.renderBackground();
        },

        onBackgroundFile(event) {
            const file = event.target.files[0];
            if (!file) {
                return;
            }
            if (!['image/png', 'image/jpeg', 'image/webp'].includes(file.type) || file.size > 5242880) {
                this.error = this.t('IMAGE_INVALID');
                event.target.value = '';
                return;
            }
            if (this.previewUrl) {
                URL.revokeObjectURL(this.previewUrl);
            }
            this.previewUrl = URL.createObjectURL(file);
            this.backgroundUrl = this.previewUrl;
            this.setBackground('image');
        },

        renderBackground() {
            if (!this.backgroundLayer) {
                return;
            }
            const width = this.stage.width() / minScale;
            const height = this.stage.height() / minScale;
            BookingMapBackground.render(this.backgroundLayer, this.background, {
                x: -width, y: -height, width: width * 3, height: height * 3,
            }, this.backgroundUrl, {width: this.mapWidth, height: this.mapHeight});
        },
    };
})();
