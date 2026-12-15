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
                historyIndex: -1,
                historyLast: -1,
                hallId: Number(root.dataset.hallId || 0),
                combineHalls: root.dataset.combineHalls === 'Y',
                halls: JSON.parse(root.dataset.halls || '[]'),
                selected: null,
                selectionCount: 0,
                selectionLocked: false,
                grouped: false,
                snapEnabled: false,
                expanded: false,
                uploading: false,
                versions: JSON.parse(document.getElementById('rb-versions').value),
                layoutSource: 'main',
                createHall: !Number(root.dataset.hallId),
                layoutName: '',
                layoutMessage: '',
                layoutBusy: false,
                planConfirmed: false,
                preview: null,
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
            this.artUrls = JSON.parse(document.getElementById('rb-art-urls').value);
            this.snapshots = [];
            this.initialBackgroundUrl = this.backgroundUrl;
            this.createStage();
            this.loadProject();
            this.appliedThemeId = this.themeId;
            this.mapWidth = this.stage.width();
            this.mapHeight = this.stage.height();
            this.resizeStage();
            this.bindEvents();
            this.renderBackground();
            this.centerMap();
            this.recordHistory();
            this.trackEdit = () => this.$nextTick(this.recordHistory);
            for (const event of ['change', 'click']) this.$el.addEventListener(event, this.trackEdit);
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
            this.onKeyDown = event => {
                if (event.key === 'Escape' && this.expanded && !document.fullscreenElement
                    && !this.drawingRoom && !this.$el.querySelector('dialog[open]')) {
                    this.expanded = false;
                    return;
                }
                this.handleKeyDown(event);
            };
            document.addEventListener('fullscreenchange', this.screenChanged);
            this.onKeyUp = event => this.setRotationSnapping(event.ctrlKey);
            document.addEventListener('keydown', this.onKeyDown, true);
            document.addEventListener('keyup', this.onKeyUp);
        },

        beforeDestroy() {
            document.removeEventListener('fullscreenchange', this.screenChanged);
            for (const event of ['change', 'click']) this.$el.removeEventListener(event, this.trackEdit);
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
            ...window.RestaurantEditorLayouts,
            screenChanged() {
                this.expanded = document.fullscreenElement === this.$el;
            },
            async toggleScreen() {
                if (document.fullscreenElement === this.$el) {
                    await document.exitFullscreen();
                    return;
                }
                this.expanded = !this.expanded;
                if (!this.expanded || !this.$el.requestFullscreen) return;
                try {
                    await this.$el.requestFullscreen();
                } catch (error) {
                    // При запрете Fullscreen API оставляем редактор на всю область окна.
                    this.expanded = true;
                }
            },
            closeProfileOutside(event) {
                const dialog = event.currentTarget;
                const bounds = dialog.getBoundingClientRect();
                if (event.clientX < bounds.left || event.clientX > bounds.right
                    || event.clientY < bounds.top || event.clientY > bounds.bottom) {
                    dialog.close();
                }
            },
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
            async uploadArt(event) {
                const file = event.target.files[0];
                const node = this.currentNode;
                if (!file || this.uploading || !node) return;
                this.uploading = true;
                event.target.value = '';
                try {
                    const body = new FormData();
                    body.set('sessid', BX.bitrix_sessid());
                    body.set('uploadArt', 'Y');
                    body.set('ID', this.hallId);
                    body.set('art', file);
                    const response = await fetch(location.pathname + location.search, {method: 'POST', body});
                    const result = await response.json();
                    if (!response.ok || !result.id) {
                        this.error = result.error || t('IMAGE_INVALID');
                        return;
                    }
                    this.artUrls[result.id] = result.url;
                    if (node.getStage() === this.stage) this.setArt(node, result.id);
                } catch (error) {
                    this.error = t('IMAGE_INVALID');
                } finally {
                    this.uploading = false;
                }
            },

            setArt(node, id) {
                node.setAttr('artId', id || undefined);
                window.BookingTableArt(node, this.artUrls);
                if (this.currentNode === node) this.select(node);
                this.recordHistory();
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
                    if (newNode.getAttr('artId')) window.BookingTableArt(newNode, this.artUrls);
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
                if (replacement.getAttr('artId')) window.BookingTableArt(replacement, this.artUrls);
                replacement.zIndex(index);
                this.select(replacement);
            },

            saveProjectToForm() {
                if (this.uploading) return false;
                if (this.drawingRoom) {
                    this.error = this.t('ROOM_INCOMPLETE');
                    return false;
                }
                this.form.querySelector('[name="MAP"]').value = this.serializeMap();
                return true;
            },

            serializeMap() {
                const map = this.stage.toObject();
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
                    layer.children.forEach(node => {
                        if (node.attrs.objectType) node.attrs.draggable = !node.attrs.locked;
                    });
                });
                return JSON.stringify(map, (key, value) =>
                    key.startsWith('fillPattern') || key === 'fillPriority' ? undefined : value);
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
