BX.ready(function () {
    const minScale = 0.4;
    const maxScale = 0.8;
    const root = document.getElementById('restaurant-editor');
    if (!root || !window.Vue || !window.Konva) {
        return;
    }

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
                selected: null,
                selectedCorner: null,
                selectedCornerRadius: 0,
                drawingRoom: false,
                paletteCollapsed: false,
                settingsCollapsed: false,
                background: {kind: 'color', color: '#ffffff', imageId: 0},
                backgroundUrl: root.dataset.backgroundUrl || '',
                error: '',
                tableVariants: [
                    {value: 'circle', label: 'Круг'},
                    {value: 'square', label: 'Квадрат'},
                    {value: 'rectangle', label: 'Прямоугольник'},
                    {value: 'oval', label: 'Овал'},
                    {value: 'round-4', label: 'Круглый, 4 места'},
                    {value: 'round-6', label: 'Круглый, 6 мест'},
                    {value: 'square-dressed', label: 'Квадратный с креслами'},
                    {value: 'rectangle-dressed', label: 'Прямоугольный с креслами'},
                    {value: 'oval-dressed', label: 'Овальный с креслами'},
                    {value: 'banquet', label: 'Банкетный'}
                ],
                seatVariants: [
                    {value: 'chair', label: 'Стул'},
                    {value: 'armchair', label: 'Кресло'},
                    {value: 'sofa', label: 'Диван'},
                    {value: 'corner-sofa', label: 'Угловой диван'},
                    {value: 'bar-stool', label: 'Барный стул'}
                ]
            };
        },

        mounted() {
            this.stage = null;
            this.layer = null;
            this.backgroundLayer = null;
            this.transformer = null;
            this.currentNode = null;
            this.panPointer = null;
            this.roomPoints = [];
            this.roomPreview = null;
            this.roomAnchors = [];
            this.form = document.getElementById('post_form');
            this.createStage();
            this.loadProject();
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
            document.addEventListener('keydown', this.onKeyDown);
        },

        beforeDestroy() {
            this.clearRoomAnchors();
            this.resizeObserver.disconnect();
            window.removeEventListener('resize', this.onWindowResize);
            this.form.removeEventListener('submit', this.onSubmit);
            document.removeEventListener('keydown', this.onKeyDown);
            if (this.previewUrl) {
                URL.revokeObjectURL(this.previewUrl);
            }
            if (this.stage) {
                this.stage.destroy();
            }
        },

        methods: {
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
                        throw new Error('Некорректный формат карты.');
                    }
                    this.stage.destroy();
                    this.stage = Konva.Node.create(map, document.getElementById('canvas'));
                    const layers = this.stage.find('Layer');
                    this.layer = layers[layers.length - 1];
                    if (!this.layer) {
                        throw new Error('Слой карты отсутствует.');
                    }
                    this.background = map.attrs.background || this.background;
                    this.layer.getChildren().forEach(node => {
                        if (!node.getAttr('uuid')) {
                            node.setAttr('uuid', crypto.randomUUID());
                        }
                        if (node.getAttr('tableId') != null && !node.getAttr('objectType')) {
                            node.setAttr('objectType', 'table');
                        }
                    });
                } catch (error) {
                    this.error = 'Не удалось открыть карту зала: ' + error.message;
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

                this.stage.on('mousedown touchstart', event => {
                    if (this.drawingRoom || event.target.getAttr('editorHandle')) {
                        return;
                    }
                    if (event.target === this.stage) {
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
                    this.select(node);
                });
                this.stage.on('mousemove touchmove', () => {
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
                this.stage.on('dblclick dbltap', () => {
                    if (this.drawingRoom) {
                        this.finishRoom();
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

            select(node) {
                if (this.currentNode) {
                    this.currentNode.off('.roomEditor');
                }
                this.clearRoomAnchors();
                this.selectedCorner = null;
                this.currentNode = node;
                this.activeUUID = node ? node.getAttr('uuid') : null;
                this.selected = node ? {...node.getAttrs()} : null;
                this.transformer.nodes(node ? [node] : []);
                this.transformer.forceUpdate();
                this.transformer.moveToTop();
                if (node && node.getAttr('objectType') === 'room') {
                    this.prepareRoom(node);
                    this.showRoomAnchors(node);
                    node.on('dragmove.roomEditor transform.roomEditor', () => this.positionRoomAnchors(node));
                }
                this.layer.batchDraw();
            },

            startRoom() {
                const existing = this.layer.getChildren().find(node => node.getAttr('objectType') === 'room');
                if (existing) {
                    this.select(existing);
                    this.error = 'Зал уже нарисован. Измените его контур или удалите перед созданием нового.';
                    return;
                }
                this.select(null);
                this.error = '';
                this.drawingRoom = true;
                this.roomPoints = [];
                this.roomPreview = new Konva.Line({
                    points: [], stroke: '#4c6c60', strokeWidth: 3,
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
                    this.error = 'Контур зала может содержать не более 50 углов.';
                    return;
                }
                this.roomPoints.push(point.x, point.y);
                this.roomPreview.points(this.roomPoints);
                this.layer.batchDraw();
            },

            finishRoom() {
                if (this.roomPoints.length < 6) {
                    this.error = 'Укажите хотя бы три угла зала.';
                    return;
                }
                const room = new Konva.Line({
                    points: [...this.roomPoints], closed: true,
                    roomVertices: [...this.roomPoints],
                    cornerRadii: Array(this.roomPoints.length / 2).fill(0),
                    fill: '#b8cbc2', stroke: '#4c6c60', strokeWidth: 8,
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

            showRoomAnchors(room) {
                const points = room.getAttr('roomVertices');
                for (let index = 0; index < points.length; index += 2) {
                    const anchor = new Konva.Circle({
                        radius: 7, fill: '#ffffff', stroke: '#4c6c60', strokeWidth: 2,
                        draggable: true, editorHandle: true, name: 'room-anchor'
                    });
                    anchor.on('dragmove', () => {
                        const point = room.getTransform().copy().invert().point(anchor.position());
                        const updated = room.getAttr('roomVertices').slice();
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
                        options.name = 'Новый стол';
                    } else if (this.seatVariants.some(item => item.value === type)) {
                        options.variant = type;
                    } else if (type === 'label') {
                        options.text = 'Надпись';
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
                if (!this.currentNode) {
                    return;
                }
                this.currentNode.destroy();
                this.select(null);
            },

            handleKeyDown(event) {
                if (event.key === 'Escape' && this.drawingRoom) {
                    this.cancelRoom();
                    return;
                }
                if (event.key !== 'Delete' || !this.currentNode) {
                    return;
                }
                const target = event.target;
                if (target instanceof Element && target.closest('input, textarea, select, [contenteditable="true"]')) {
                    return;
                }
                event.preventDefault();
                this.removeSelected();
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
                    this.error = 'Выберите PNG, JPEG или WebP до 5 МБ.';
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
                this.backgroundLayer.destroyChildren();
                const viewportWidth = this.stage.width() / minScale;
                const viewportHeight = this.stage.height() / minScale;
                const x = -viewportWidth;
                const y = -viewportHeight;
                const width = viewportWidth * 3;
                const height = viewportHeight * 3;
                this.backgroundLayer.add(new Konva.Rect({
                    x, y, width, height, fill: this.background.color || '#ffffff', listening: false
                }));
                if (this.background.kind === 'tiles') {
                    const tile = document.createElement('canvas');
                    tile.width = tile.height = 96;
                    const context = tile.getContext('2d');
                    context.fillStyle = '#e5e9e5';
                    context.globalAlpha = 0.45;
                    context.fillRect(0, 0, 48, 48);
                    context.fillRect(48, 48, 48, 48);
                    this.backgroundLayer.add(new Konva.Rect({
                        x, y, width, height, fillPatternImage: tile, listening: false
                    }));
                }
                if (this.background.kind === 'grid') {
                    const spacing = 24;
                    for (let lineX = x; lineX <= x + width; lineX += spacing) {
                        this.backgroundLayer.add(new Konva.Line({points: [lineX, y, lineX, y + height], stroke: '#d7ded9', strokeWidth: 1, listening: false}));
                    }
                    for (let lineY = y; lineY <= y + height; lineY += spacing) {
                        this.backgroundLayer.add(new Konva.Line({points: [x, lineY, x + width, lineY], stroke: '#d7ded9', strokeWidth: 1, listening: false}));
                    }
                }
                if (this.background.kind === 'image' && this.backgroundUrl) {
                    const url = this.backgroundUrl;
                    const image = new Image();
                    image.onload = () => {
                        if (this.background.kind === 'image' && this.backgroundUrl === url) {
                            this.backgroundLayer.destroyChildren();
                            this.backgroundLayer.add(new Konva.Rect({
                                x, y, width, height,
                                fillPatternImage: image,
                                fillPatternScaleX: this.mapWidth * 0.75 / image.width,
                                fillPatternScaleY: this.mapHeight * 0.75 / image.height,
                                listening: false
                            }));
                            this.backgroundLayer.batchDraw();
                        }
                    };
                    image.src = url;
                }
                this.backgroundLayer.batchDraw();
            },

            saveProjectToForm() {
                if (this.drawingRoom) {
                    this.error = 'Завершите контур зала перед сохранением.';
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
                map.children = map.children.filter(layer => layer.attrs.name !== 'editor-background');
                map.children.forEach(layer => {
                    layer.children = (layer.children || []).filter(node =>
                        node.className !== 'Transformer'
                        && node.attrs.name !== 'room-anchor'
                        && node.attrs.name !== 'room-preview'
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
