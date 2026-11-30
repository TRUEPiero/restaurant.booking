BX.ready(function () {
    const root = document.getElementById('restaurant-editor');
    if (!root || !window.Vue || !window.Konva) {
        return;
    }

    new Vue({
        el: root,

        data() {
            return {
                activeUUID: null,
                selected: null,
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
            this.form = document.getElementById('post_form');
            this.createStage();
            this.loadProject();
            this.bindEvents();
            this.renderBackground();
            this.onSubmit = () => this.saveProjectToForm();
            this.form.addEventListener('submit', this.onSubmit);
            this.onKeyDown = event => this.handleKeyDown(event);
            document.addEventListener('keydown', this.onKeyDown);
        },

        beforeDestroy() {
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
                    boundBoxFunc: (oldBox, newBox) =>
                        Math.abs(newBox.width) < 15 || Math.abs(newBox.height) < 15 ? oldBox : newBox
                });
                this.layer.add(this.transformer);

                this.stage.on('mousedown touchstart', event => {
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
            },

            zoomBy(factor, pointer = null) {
                if (!this.stage) {
                    return;
                }
                const target = pointer || {x: this.stage.width() / 2, y: this.stage.height() / 2};
                const oldScale = this.stage.scaleX();
                const scale = Math.max(0.4, Math.min(3, oldScale * factor));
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
                this.stage.scale({x: 1, y: 1});
                this.stage.position({x: 0, y: 0});
                this.stage.batchDraw();
            },

            select(node) {
                this.currentNode = node;
                this.activeUUID = node ? node.getAttr('uuid') : null;
                this.selected = node ? {...node.getAttrs()} : null;
                this.transformer.nodes(node ? [node] : []);
                this.transformer.moveToTop();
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
                const width = this.stage.width();
                const height = this.stage.height();
                this.backgroundLayer.add(new Konva.Rect({
                    width, height, fill: this.background.color || '#ffffff', listening: false
                }));
                if (this.background.kind === 'tiles') {
                    for (let x = 0; x < width; x += 80) {
                        for (let y = 0; y < height; y += 80) {
                            if ((x + y) / 80 % 2 === 0) {
                                this.backgroundLayer.add(new Konva.Rect({
                                    x, y, width: 80, height: 80, fill: '#e5e9e5', opacity: 0.45, listening: false
                                }));
                            }
                        }
                    }
                }
                if (this.background.kind === 'grid') {
                    const spacing = 40;
                    for (let x = spacing; x < width; x += spacing) {
                        this.backgroundLayer.add(new Konva.Line({points: [x, 0, x, height], stroke: '#d7ded9', strokeWidth: 1, listening: false}));
                    }
                    for (let y = spacing; y < height; y += spacing) {
                        this.backgroundLayer.add(new Konva.Line({points: [0, y, width, y], stroke: '#d7ded9', strokeWidth: 1, listening: false}));
                    }
                }
                if (this.background.kind === 'image' && this.backgroundUrl) {
                    const url = this.backgroundUrl;
                    const image = new Image();
                    image.onload = () => {
                        if (this.background.kind === 'image' && this.backgroundUrl === url) {
                            this.backgroundLayer.destroyChildren();
                            this.backgroundLayer.add(new Konva.Image({image, width, height, listening: false}));
                            this.backgroundLayer.batchDraw();
                        }
                    };
                    image.src = url;
                }
                this.backgroundLayer.batchDraw();
            },

            saveProjectToForm() {
                const map = JSON.parse(this.stage.toJSON());
                map.attrs.x = 0;
                map.attrs.y = 0;
                map.attrs.scaleX = 1;
                map.attrs.scaleY = 1;
                map.attrs.background = this.background;
                map.children = map.children.filter(layer => layer.attrs.name !== 'editor-background');
                map.children.forEach(layer => {
                    layer.children = (layer.children || []).filter(node => node.className !== 'Transformer');
                });
                this.form.querySelector('[name="MAP"]').value = JSON.stringify(map);
            }
        }
    });
});
