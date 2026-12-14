BX.ready(function () {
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
            ...window.RestaurantEditorScene,
            ...window.RestaurantEditorSelection,
            ...window.RestaurantEditorRoom,
            ...window.RestaurantEditorCommands,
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
