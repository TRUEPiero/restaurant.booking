BX.ready(function () {
    const minScale = 0.4;
    const maxScale = 0.8;
    const root = document.getElementById('restaurant-editor');
    if (!root || !window.Vue || !window.Konva) {
        return;
    }
    const messages = JSON.parse(root.dataset.messages || '{}');
    const t = key => messages[key] || key;
    window.RestaurantBookingEditorMessages = messages;

    let linked = BX('linked_state');
    let linkedState = BX('linked_state');

    const name = BX('NAME');
    const code = BX('CODE');
    const code_link = BX('code_link');
    const name_link = BX('name_link');

    const translitOptions = {
        max_len: 100,
        change_case: 'L',
        replace_space: '_',
        replace_other: '_',
        delete_repeat_replace: true,
        use_google: false
    };

    new Vue({
        el: root,

        data() {
            return {
                activeUUID: null,
                hallId: Number(root.dataset.hallId || 0),
                combineHalls: root.dataset.combineHalls === 'Y',
                halls: JSON.parse(root.dataset.halls || '[]'),
                selected: null,
                selectionCount: 0,
                selectedCorner: null,
                selectedCornerRadius: 0,
                drawingRoom: false,
                paletteCollapsed: false,
                settingsCollapsed: false,
                background: {kind: 'color', color: '#ffffff', imageId: 0, presetId: 'olive-mist'},
                themeId: BookingMapThemes.defaultThemeId,
                backgroundUrl: root.dataset.backgroundUrl || '',
                error: '',
                notice: '',
                tableVariants: [
                    {value: 'circle', label: t('TABLE_VARIANT_CIRCLE')},
                    {value: 'square', label: t('TABLE_VARIANT_SQUARE')},
                    {value: 'rectangle', label: t('TABLE_VARIANT_RECTANGLE')},
                    {value: 'oval', label: t('TABLE_VARIANT_OVAL')},
                    {value: 'round-4', label: t('TABLE_VARIANT_ROUND_4')},
                    {value: 'round-6', label: t('TABLE_VARIANT_ROUND_6')},
                    {value: 'square-dressed', label: t('TABLE_VARIANT_SQUARE_DRESSED')},
                    {value: 'rectangle-dressed', label: t('TABLE_VARIANT_RECTANGLE_DRESSED')},
                    {value: 'oval-dressed', label: t('TABLE_VARIANT_OVAL_DRESSED')},
                    {value: 'banquet', label: t('TABLE_VARIANT_BANQUET')}
                ],
                seatVariants: [
                    {value: 'chair', label: t('SEAT_CHAIR')},
                    {value: 'armchair', label: t('SEAT_ARMCHAIR')},
                    {value: 'sofa', label: t('SEAT_SOFA')},
                    {value: 'corner-sofa', label: t('SEAT_CORNER_SOFA')},
                    {value: 'bar-stool', label: t('SEAT_BAR_STOOL')}
                ]
            };
        },

        computed: {
            targetHalls() {
                return this.halls.filter(hall => hall.active === 'Y' && hall.id !== this.hallId);
            }
        },

        mounted() {
            this.stage = null;
            this.layer = null;
            this.backgroundLayer = null;
            this.transformer = null;
            this.currentNode = null;
            this.selectedNodes = [];
            this.marquee = null;
            this.marqueeRoom = null;
            this.groupDrag = null;
            this.clipboard = [];
            this.pasteCount = 0;
            this.panPointer = null;
            this.roomPoints = [];
            this.roomPreview = null;
            this.roomAnchors = [];
            this.form = document.getElementById('post_form');
            this.createStage();
            this.loadProject();
            this.appliedThemeId = this.themeId;
            this.mapWidth = this.stage.width();
            this.mapHeight = this.stage.height();
            this.resizeStage();
            this.bindEvents();
            this.renderBackground();
            this.centerMap();
            this.resizeObserver = new ResizeObserver(() => this.resizeStage());
            this.resizeObserver.observe(root);
            this.resizeObserver.observe(document.getElementById('canvas'));
            this.onWindowResize = () => this.resizeStage();
            window.addEventListener('resize', this.onWindowResize);
            this.onSubmit = event => {
                if (!this.saveProjectToForm()) {
                    event.preventDefault();
                }
            };
            this.form.addEventListener('submit', this.onSubmit);
            this.onKeyDown = event => this.handleKeyDown(event);
            this.onKeyUp = event => this.setRotationSnapping(event.ctrlKey);
            document.addEventListener('keydown', this.onKeyDown, true);
            document.addEventListener('keyup', this.onKeyUp);
        },

        beforeDestroy() {
            this.clearRoomAnchors();
            this.resizeObserver.disconnect();
            window.removeEventListener('resize', this.onWindowResize);
            this.form.removeEventListener('submit', this.onSubmit);
            document.removeEventListener('keydown', this.onKeyDown, true);
            document.removeEventListener('keyup', this.onKeyUp);
            if (this.previewUrl) {
                URL.revokeObjectURL(this.previewUrl);
            }
            if (this.stage) {
                this.stage.destroy();
            }
        },

        methods: {
            t,
            hasReciprocalTransition(targetHallId) {
                const hall = this.halls.find(item => item.id === Number(targetHallId));
                if (!hall || !hall.map) {
                    return false;
                }
                try {
                    const map = JSON.parse(hall.map);
                    return (map.children || []).some(layer => (layer.children || []).some(node =>
                        node.attrs && node.attrs.objectType === 'transition'
                        && Number(node.attrs.targetHallId) === this.hallId));
                } catch (error) {
                    return false;
                }
            },
            onThemeChange() {
                const previousTheme = BookingMapThemes.getTheme(this.appliedThemeId);
                const nextTheme = BookingMapThemes.getTheme(this.themeId);
                if (previousTheme === nextTheme) {
                    return;
                }

                ElementFactory.useTheme(this.themeId);
                const replacements = [];
                try {
                    this.layer.getChildren().forEach(node => {
                        const type = node.getAttr('objectType');
                        if (!type || type === 'room' || type === 'column') {
                            return;
                        }
                        replacements.push({
                            oldNode: node,
                            newNode: ElementFactory.create(type, {...node.getAttrs()}),
                            index: node.getZIndex()
                        });
                    });
                } catch (error) {
                    ElementFactory.useTheme(this.appliedThemeId);
                    this.themeId = this.appliedThemeId;
                    this.error = error.message;
                    return;
                }

                const selectedIds = this.selectedNodes.map(node => node.getAttr('uuid'));
                this.select(null);
                replacements.forEach(({oldNode, newNode, index}) => {
                    oldNode.destroy();
                    this.layer.add(newNode);
                    newNode.zIndex(index);
                });
                this.layer.getChildren().forEach(node => {
                    if (node.getAttr('objectType') !== 'room') {
                        return;
                    }
                    ['fill', 'stroke', 'strokeWidth', 'opacity'].forEach(property => {
                        const value = node.getAttr(property);
                        const oldValue = previousTheme.room[property];
                        if (value === oldValue || (typeof value === 'string' && typeof oldValue === 'string'
                            && value.toLowerCase() === oldValue.toLowerCase())) {
                            node.setAttr(property, nextTheme.room[property]);
                        }
                    });
                });
                if (this.roomPreview) {
                    this.roomPreview.stroke(nextTheme.room.stroke);
                }

                this.appliedThemeId = this.themeId;
                this.selectNodes(this.layer.getChildren().filter(node => selectedIds.includes(node.getAttr('uuid'))));
                this.error = '';
                this.layer.batchDraw();
            },

            resizeStage() {
                const width = document.getElementById('canvas').clientWidth;
                if (!width || !this.stage || this.stage.width() === width) {
                    return;
                }
                this.stage.width(width);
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
                this.layer.on('dragend', () => {
                    this.groupDrag = null;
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
                        this.marqueeRoom.draggable(true);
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

            select(node) {
                this.selectNodes(node ? [node] : []);
            },

            selectNodes(nodes) {
                if (this.currentNode) {
                    this.currentNode.off('.roomEditor');
                }
                this.clearRoomAnchors();
                this.selectedCorner = null;
                this.selectedNodes = nodes;
                this.selectionCount = nodes.length;
                const node = nodes.length === 1 ? nodes[0] : null;
                this.currentNode = node;
                this.activeUUID = node ? node.getAttr('uuid') : null;
                this.selected = node ? {...node.getAttrs()} : null;
                if (node && node.getAttr('objectType') === 'room') {
                    this.selected.stroke = node.stroke() || '#4c6c60';
                    this.selected.strokeWidth = node.strokeWidth();
                    this.selected.opacity = node.opacity();
                }
                this.transformer.nodes(nodes);
                this.transformer.forceUpdate();
                this.transformer.moveToTop();
                if (node && node.getAttr('objectType') === 'room') {
                    this.prepareRoom(node);
                    this.showRoomAnchors(node);
                    node.on('dragmove.roomEditor transform.roomEditor', () => this.positionRoomAnchors(node));
                }
                this.layer.batchDraw();
            },

            toggleSelection(node) {
                const nodes = this.selectedNodes.filter(item => item.getAttr('objectType') !== 'room');
                const index = nodes.indexOf(node);
                if (index >= 0) {
                    nodes.splice(index, 1);
                } else {
                    nodes.push(node);
                }
                this.selectNodes(nodes);
            },

            startMarquee() {
                const pointer = this.stage.getRelativePointerPosition();
                if (!pointer) {
                    return;
                }
                this.marquee = new Konva.Rect({
                    x: pointer.x, y: pointer.y, width: 0, height: 0,
                    fill: 'rgba(58, 124, 99, 0.12)', stroke: '#3a7c63',
                    dash: [6, 4], listening: false, name: 'selection-marquee'
                });
                this.layer.add(this.marquee);
                this.marquee.moveToTop();
            },

            updateMarquee() {
                const pointer = this.stage.getRelativePointerPosition();
                if (!pointer) {
                    return;
                }
                this.marquee.width(pointer.x - this.marquee.x());
                this.marquee.height(pointer.y - this.marquee.y());
                this.layer.batchDraw();
            },

            finishMarquee() {
                const box = this.marquee.getClientRect({relativeTo: this.layer});
                this.marquee.destroy();
                this.marquee = null;
                if (box.width < 4 && box.height < 4) {
                    return;
                }
                const nodes = this.layer.getChildren().filter(node =>
                    node !== this.transformer
                    && node.getAttr('objectType') !== 'room'
                    && !!node.getAttr('objectType')
                    && Konva.Util.haveIntersection(box, node.getClientRect({relativeTo: this.layer}))
                );
                this.selectNodes(nodes);
            },

            startRoom() {
                const existing = this.layer.getChildren().find(node => node.getAttr('objectType') === 'room');
                if (existing) {
                    this.select(existing);
                    this.error = this.t('ROOM_EXISTS');
                    return;
                }
                this.select(null);
                this.error = '';
                this.drawingRoom = true;
                this.roomPoints = [];
                this.roomPreview = new Konva.Line({
                    points: [], stroke: BookingMapThemes.getTheme(this.themeId).room.stroke, strokeWidth: 3,
                    dash: [10, 6], listening: false, name: 'room-preview'
                });
                this.layer.add(this.roomPreview);
            },

            snapRoomPoint(pointer, snap) {
                if (!snap || this.roomPoints.length < 2) {
                    return pointer;
                }
                const count = this.roomPoints.length;
                const origin = {x: this.roomPoints[count - 2], y: this.roomPoints[count - 1]};
                return this.snapFromPoint(origin, pointer);
            },

            snapFromPoint(origin, pointer) {
                const dx = pointer.x - origin.x;
                const dy = pointer.y - origin.y;
                const distance = Math.hypot(dx, dy);
                const angle = Math.round(Math.atan2(dy, dx) / (Math.PI / 4)) * Math.PI / 4;
                return {
                    x: origin.x + distance * Math.cos(angle),
                    y: origin.y + distance * Math.sin(angle)
                };
            },

            addRoomPoint(snap = false) {
                const pointer = this.stage.getRelativePointerPosition();
                if (!pointer) {
                    return;
                }
                const point = this.snapRoomPoint(pointer, snap);
                const count = this.roomPoints.length;
                if (count >= 2 && Math.hypot(point.x - this.roomPoints[count - 2], point.y - this.roomPoints[count - 1]) < 12) {
                    return;
                }
                if (count >= 100) {
                    this.error = this.t('ROOM_TOO_MANY_CORNERS');
                    return;
                }
                this.roomPoints.push(point.x, point.y);
                this.roomPreview.points(this.roomPoints);
                this.layer.batchDraw();
            },

            finishRoom() {
                if (this.roomPoints.length < 6) {
                    this.error = this.t('ROOM_TOO_FEW_CORNERS');
                    return;
                }
                const room = new Konva.Line({
                    points: [...this.roomPoints], closed: true,
                    roomVertices: [...this.roomPoints],
                    cornerRadii: Array(this.roomPoints.length / 2).fill(0),
                    ...BookingMapThemes.getTheme(this.themeId).room,
                    draggable: true, objectType: 'room', uuid: crypto.randomUUID()
                });
                this.cancelRoom();
                this.layer.add(room);
                room.moveToBottom();
                this.select(room);
                this.error = '';
            },

            cancelRoom() {
                this.drawingRoom = false;
                this.roomPoints = [];
                if (this.roomPreview) {
                    this.roomPreview.destroy();
                    this.roomPreview = null;
                }
                this.layer.batchDraw();
            },

            clearRoomAnchors() {
                (this.roomAnchors || []).forEach(anchor => anchor.destroy());
                this.roomAnchors = [];
            },

            prepareRoom(room) {
                if (room.getAttr('roomVertices')) {
                    return;
                }
                const vertices = room.points().slice();
                const legacyRadius = Math.min(100, (room.tension() || 0) * 100);
                room.setAttrs({
                    roomVertices: vertices,
                    cornerRadii: Array(vertices.length / 2).fill(legacyRadius),
                    tension: 0
                });
                this.updateRoomShape(room);
            },

            updateRoomShape(room) {
                const vertices = room.getAttr('roomVertices');
                const radii = room.getAttr('cornerRadii');
                const count = vertices.length / 2;
                const points = [];
                for (let index = 0; index < count; index++) {
                    const previous = (index - 1 + count) % count;
                    const next = (index + 1) % count;
                    const x = vertices[index * 2];
                    const y = vertices[index * 2 + 1];
                    const prevX = vertices[previous * 2];
                    const prevY = vertices[previous * 2 + 1];
                    const nextX = vertices[next * 2];
                    const nextY = vertices[next * 2 + 1];
                    const prevLength = Math.hypot(prevX - x, prevY - y);
                    const nextLength = Math.hypot(nextX - x, nextY - y);
                    const distance = Math.min(radii[index] || 0, prevLength / 2, nextLength / 2);
                    if (!distance || !prevLength || !nextLength) {
                        points.push(x, y);
                        continue;
                    }
                    const startX = x + (prevX - x) * distance / prevLength;
                    const startY = y + (prevY - y) * distance / prevLength;
                    const endX = x + (nextX - x) * distance / nextLength;
                    const endY = y + (nextY - y) * distance / nextLength;
                    for (let step = 0; step <= 4; step++) {
                        const t = step / 4;
                        const oneMinusT = 1 - t;
                        points.push(
                            oneMinusT * oneMinusT * startX + 2 * oneMinusT * t * x + t * t * endX,
                            oneMinusT * oneMinusT * startY + 2 * oneMinusT * t * y + t * t * endY
                        );
                    }
                }
                room.points(points);
                this.transformer.forceUpdate();
                this.layer.batchDraw();
            },

            setRoomCornerRadius(radius) {
                if (!this.currentNode || this.selectedCorner === null) {
                    return;
                }
                const radii = this.currentNode.getAttr('cornerRadii').slice();
                radii[this.selectedCorner] = Number(radius);
                this.currentNode.setAttr('cornerRadii', radii);
                this.updateRoomShape(this.currentNode);
            },

            removeRoomVertex() {
                const room = this.currentNode;
                if (!room || room.getAttr('objectType') !== 'room' || this.selectedCorner === null) {
                    return;
                }

                const vertices = room.getAttr('roomVertices').slice();
                if (vertices.length <= 6) {
                    this.error = this.t('ROOM_TOO_FEW_CORNERS');
                    return;
                }

                const radii = room.getAttr('cornerRadii').slice();
                vertices.splice(this.selectedCorner * 2, 2);
                radii.splice(this.selectedCorner, 1);
                room.setAttrs({roomVertices: vertices, cornerRadii: radii});
                this.selectedCorner = null;
                this.selectedCornerRadius = 0;
                this.clearRoomAnchors();
                this.updateRoomShape(room);
                this.showRoomAnchors(room);
                this.error = '';
            },

            insertRoomVertex(room) {
                const vertices = room.getAttr('roomVertices');
                const count = vertices.length / 2;
                if (count >= 50) {
                    this.error = this.t('ROOM_TOO_MANY_CORNERS');
                    return;
                }

                const pointer = this.stage.getPointerPosition();
                if (!pointer) {
                    return;
                }
                const localPointer = room.getAbsoluteTransform().copy().invert().point(pointer);
                let nearest = null;
                for (let index = 0; index < count; index++) {
                    const next = (index + 1) % count;
                    const start = {x: vertices[index * 2], y: vertices[index * 2 + 1]};
                    const end = {x: vertices[next * 2], y: vertices[next * 2 + 1]};
                    const dx = end.x - start.x;
                    const dy = end.y - start.y;
                    const lengthSquared = dx * dx + dy * dy;
                    if (!lengthSquared) {
                        continue;
                    }
                    const progress = Math.max(0, Math.min(1,
                        ((localPointer.x - start.x) * dx + (localPointer.y - start.y) * dy) / lengthSquared
                    ));
                    const point = {x: start.x + progress * dx, y: start.y + progress * dy};
                    const distance = Math.hypot(localPointer.x - point.x, localPointer.y - point.y);
                    if (!nearest || distance < nearest.distance) {
                        nearest = {index, point, distance};
                    }
                }

                if (!nearest || nearest.distance * this.stage.scaleX() > 16) {
                    return;
                }

                const updated = vertices.slice();
                updated.splice((nearest.index + 1) * 2, 0, nearest.point.x, nearest.point.y);
                const radii = room.getAttr('cornerRadii').slice();
                radii.splice(nearest.index + 1, 0, 0);
                room.setAttrs({roomVertices: updated, cornerRadii: radii});
                this.selectedCorner = nearest.index + 1;
                this.selectedCornerRadius = 0;
                this.updateRoomShape(room);
                this.clearRoomAnchors();
                this.showRoomAnchors(room);
                this.error = '';
            },

            showRoomAnchors(room) {
                const points = room.getAttr('roomVertices');
                for (let index = 0; index < points.length; index += 2) {
                    const anchor = new Konva.Circle({
                        radius: 7, fill: '#ffffff', stroke: '#4c6c60', strokeWidth: 2,
                        draggable: true, editorHandle: true, name: 'room-anchor'
                    });
                    anchor.on('dragmove', event => {
                        let point = room.getTransform().copy().invert().point(anchor.position());
                        const updated = room.getAttr('roomVertices').slice();
                        if (event.evt.ctrlKey) {
                            const count = updated.length / 2;
                            const previous = (index / 2 - 1 + count) % count;
                            point = this.snapFromPoint({
                                x: updated[previous * 2], y: updated[previous * 2 + 1]
                            }, point);
                            anchor.position(room.getTransform().point(point));
                        }
                        updated[index] = point.x;
                        updated[index + 1] = point.y;
                        room.setAttr('roomVertices', updated);
                        this.updateRoomShape(room);
                    });
                    anchor.on('click tap', event => {
                        event.cancelBubble = true;
                        this.selectedCorner = index / 2;
                        this.selectedCornerRadius = room.getAttr('cornerRadii')[this.selectedCorner];
                        this.roomAnchors.forEach(item => item.fill('#ffffff'));
                        anchor.fill('#ffd166');
                        this.layer.batchDraw();
                    });
                    this.layer.add(anchor);
                    this.roomAnchors.push(anchor);
                }
                this.positionRoomAnchors(room);
            },

            positionRoomAnchors(room) {
                const points = room.getAttr('roomVertices');
                this.roomAnchors.forEach((anchor, index) => {
                    anchor.position(room.getTransform().point({
                        x: points[index * 2], y: points[index * 2 + 1]
                    }));
                });
                this.layer.batchDraw();
            },

            addElement(type, variant = '') {
                try {
                    const options = {uuid: crypto.randomUUID(), name: '', draggable: true};
                    if (variant) {
                        options.variant = variant;
                    }
                    if (type === 'table') {
                        options.tableId = 0;
                        options.capacity = Table.capacities[variant] || 1;
                        options.active = true;
                        options.name = this.t('NEW_TABLE');
                    } else if (this.seatVariants.some(item => item.value === type)) {
                        options.variant = type;
                    } else if (type === 'label') {
                        options.text = this.t('NEW_LABEL');
                    } else if (type === 'transition') {
                        options.targetHallId = 0;
                        options.name = this.t('NEW_TRANSITION');
                    }
                    const node = ElementFactory.create(type, options);
                    this.layer.add(node);
                    this.select(node);
                    this.error = '';
                } catch (error) {
                    this.error = error.message;
                }
            },

            changeProperty(name, value) {
                if (!this.currentNode) {
                    return;
                }
                this.currentNode.setAttr(name, value);
                if (name === 'name' && this.currentNode.getAttr('objectType') === 'transition') {
                    const caption = this.currentNode.findOne('Text');
                    if (caption) {
                        caption.text(value);
                    }
                }
                if (name === 'text' && this.currentNode.getClassName() === 'Group') {
                    const textNode = this.currentNode.findOne('Text');
                    if (textNode) {
                        textNode.text(value);
                    }
                }
                this.layer.batchDraw();
            },

            changeVariant(variant) {
                if (!this.currentNode || !this.selected) {
                    return;
                }
                const oldNode = this.currentNode;
                const oldAttrs = {...oldNode.getAttrs()};
                const type = oldAttrs.objectType === 'table' ? 'table' : variant;
                if (type === 'table' && Table.capacities[variant]) {
                    oldAttrs.capacity = Table.capacities[variant];
                }
                const replacement = ElementFactory.create(type, {...oldAttrs, variant});
                const index = oldNode.getZIndex();
                oldNode.destroy();
                this.layer.add(replacement);
                replacement.zIndex(index);
                this.select(replacement);
            },

            removeSelected() {
                if (!this.selectedNodes.length) {
                    return;
                }
                const nodes = [...this.selectedNodes];
                this.select(null);
                nodes.forEach(node => node.destroy());
                this.layer.batchDraw();
            },

            copySelection() {
                const nodes = this.selectedNodes.filter(node => node.getAttr('objectType') !== 'room');
                if (!nodes.length) {
                    this.clipboard = [];
                    this.pasteCount = 0;
                    this.notice = '';
                    this.error = this.t('COPY_SELECTION_ERROR');
                    return;
                }
                this.clipboard = nodes.map(node => node.toObject());
                this.pasteCount = 0;
                this.error = '';
                this.notice = this.t('COPIED_ELEMENTS').replace('%s', nodes.length);
            },

            pasteSelection() {
                if (!this.clipboard.length) {
                    this.notice = '';
                    this.error = this.t('PASTE_EMPTY');
                    return;
                }
                this.pasteCount++;
                const offset = this.pasteCount * 24;
                const copies = this.clipboard.map(data => {
                    const node = Konva.Node.create(data);
                    node.setAttrs({
                        uuid: crypto.randomUUID(),
                        x: (Number(data.attrs.x) || 0) + offset,
                        y: (Number(data.attrs.y) || 0) + offset
                    });
                    if (node.getAttr('objectType') === 'table') {
                        node.setAttr('tableId', 0);
                    }
                    this.layer.add(node);
                    return node;
                });
                this.selectNodes(copies);
                this.error = '';
                this.notice = this.t('PASTED_ELEMENTS').replace('%s', copies.length);
            },

            handleKeyDown(event) {
                this.setRotationSnapping(event.ctrlKey);
                if (event.key === 'Escape' && this.drawingRoom) {
                    this.cancelRoom();
                    return;
                }
                const target = event.target;
                if (target instanceof Element && target.closest('input, textarea, select, [contenteditable="true"]')) {
                    return;
                }
                if (event.ctrlKey && !event.altKey) {
                    const key = event.key.toLowerCase();
                    if ((event.code === 'KeyC' || key === 'c' || key === 'с') && this.selectedNodes.length) {
                        event.preventDefault();
                        this.copySelection();
                    } else if ((event.code === 'KeyV' || key === 'v' || key === 'м')
                        && (this.selectedNodes.length || this.clipboard.length)) {
                        event.preventDefault();
                        this.pasteSelection();
                    }
                    return;
                }
                if (event.key === 'Delete' && this.selectedNodes.length) {
                    event.preventDefault();
                    if (this.currentNode && this.currentNode.getAttr('objectType') === 'room'
                        && this.selectedCorner !== null) {
                        this.removeRoomVertex();
                    } else {
                        this.removeSelected();
                    }
                }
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

            saveProjectToForm() {
                if (this.drawingRoom) {
                    this.error = this.t('ROOM_INCOMPLETE');
                    return false;
                }
                const map = JSON.parse(this.stage.toJSON());
                map.attrs.x = 0;
                map.attrs.y = 0;
                map.attrs.scaleX = 1;
                map.attrs.scaleY = 1;
                map.attrs.width = this.mapWidth;
                map.attrs.height = this.mapHeight;
                map.attrs.background = this.background;
                map.attrs.themeId = this.themeId;
                map.children = map.children.filter(layer => layer.attrs.name !== 'editor-background');
                map.children.forEach(layer => {
                    layer.children = (layer.children || []).filter(node =>
                        node.className !== 'Transformer'
                        && node.attrs.name !== 'room-anchor'
                        && node.attrs.name !== 'room-preview'
                        && node.attrs.name !== 'selection-marquee'
                    );
                });
                this.form.querySelector('[name="MAP"]').value = JSON.stringify(map);
                return true;
            }
        }
    });

    BX.bind(name, 'input', function () {
        generateCode();
    });

    BX.bind(code_link, 'click', setLinked);
    BX.bind(name_link, 'click', setLinked);


    function setLinked() {
        linked = !linked;

        linkedState.value = linked ? 'Y' : 'N';

        code_link.src = linked
            ? '/bitrix/themes/.default/icons/iblock/link.gif'
            : '/bitrix/themes/.default/icons/iblock/unlink.gif';
        name_link.src = linked
            ? '/bitrix/themes/.default/icons/iblock/link.gif'
            : '/bitrix/themes/.default/icons/iblock/unlink.gif';

        if (linked) {
            generateCode();
        }
    }

    function generateCode() {
        if (!linked) {
            return;
        }

        code.value = BX.translit(name.value, translitOptions);
    }
});
