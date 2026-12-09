(function () {
    'use strict';

    function mount() {
        const root = document.getElementById('booking-hostess');
        if (!root || root.__vue__) return false;
        const source = document.getElementById('booking-hostess-config');
        if (!source || typeof Vue === 'undefined') return false;

        const config = JSON.parse(source.textContent);
        let stage = null;
        let mapBounds = null;
        let fitScale = 1;
        let activePan = null;
        let resizeObserver = null;
        let loadVersion = 0;
        let selectionVersion = 0;

        new Vue({
            el: '#booking-hostess',
            data: {
                date: config.now.slice(0, 10),
                time: config.now.slice(11),
                hallId: 0,
                halls: [],
                items: [],
                tables: [],
                selectedMapTable: null,
                statuses: config.statuses,
                actions: config.actions,
                hasMap: false,
                loading: false,
                loadingPlaces: false,
                saving: false,
                error: '',
                notice: '',
                selectedId: 0,
                assignmentHallId: 0,
                visitStart: '',
                visitEnd: '',
                placesReady: false,
                choices: [],
                selectedTables: [],
            },
            computed: {
                tableVisits() {
                    if (!this.selectedMapTable) return [];
                    const id = this.selectedMapTable.id;
                    return this.items.filter(item => item.tables.some(table => table.id === id));
                },
                groups() {
                    return [
                        {key: 'UNASSIGNED', items: this.items.filter(item => !item.tables.length)},
                        {key: 'VISITS', items: this.items.filter(item => item.tables.length)},
                    ];
                },
            },
            methods: {
                t(key) { return config.messages[key] || key; },
                tableNames(item) { return item.tables.map(table => table.name).join(', '); },
                visitActions(item) { return item.transitions.filter(status => this.actions[status]); },
                detailUrl(id) {
                    const url = new URL('booking_reservation_board.php', location.href);
                    url.searchParams.set('booking', id);
                    url.searchParams.set('lang', new URL(config.api, location.href).searchParams.get('lang'));
                    return url.href;
                },
                async request(action, params, post = false) {
                    const url = new URL(config.api, location.href);
                    url.searchParams.set('action', action);
                    const options = {credentials: 'same-origin'};
                    if (post) {
                        options.method = 'POST';
                        options.body = new URLSearchParams({sessid: config.sessid});
                        Object.entries(params).forEach(([key, value]) => {
                            if (Array.isArray(value)) {
                                value.forEach(item => options.body.append(key + '[]', item));
                            } else {
                                options.body.set(key, value);
                            }
                        });
                    } else {
                        Object.entries(params).forEach(([key, value]) => url.searchParams.set(key, value));
                    }
                    const response = await fetch(url.href, options);
                    const result = await response.json().catch(() => null);
                    if (!response.ok || !result || !result.ok) {
                        throw new Error(result && result.error || this.t('ERROR'));
                    }
                    return result.data;
                },
                async load() {
                    const version = ++loadVersion;
                    this.clearSelection();
                    this.error = '';
                    this.notice = '';
                    this.items = [];
                    this.tables = [];
                    this.clearMap();
                    if (!this.date || !this.time) {
                        this.loading = false;
                        return;
                    }

                    this.loading = true;
                    try {
                        const params = {at: this.date + 'T' + this.time};
                        if (this.hallId) params.hallId = this.hallId;
                        const data = await this.request('hostess', params);
                        if (version !== loadVersion) return;
                        this.hallId = data.hallId;
                        this.halls = data.halls;
                        this.items = data.items;
                        this.tables = data.tables;
                        this.showMap(data.map, data.backgroundUrl);
                    } catch (error) {
                        if (version === loadVersion) this.error = error.message;
                    } finally {
                        if (version === loadVersion) this.loading = false;
                    }
                },
                clearMap() {
                    this.hasMap = false;
                    this.selectedMapTable = null;
                    if (resizeObserver) resizeObserver.disconnect();
                    if (stage) stage.destroy();
                    resizeObserver = null;
                    stage = null;
                    mapBounds = null;
                    activePan = null;
                },
                showMap(map, backgroundUrl) {
                    if (!window.Konva || !map || map.className !== 'Stage' || !map.attrs) return;
                    const width = Number(map.attrs.width);
                    const height = Number(map.attrs.height);
                    if (!(width > 0) || !(height > 0)) return;

                    try {
                        stage = Konva.Node.create(map, this.$refs.map);
                        stage.draggable(false);
                        stage.listening(true);
                        stage.getChildren().forEach(layer => layer.listening(false));
                        const content = stage.getClientRect({skipTransform: true});
                        const left = Math.min(0, content.x - 20);
                        const top = Math.min(0, content.y - 20);
                        const right = Math.max(width, content.x + content.width + 20);
                        const bottom = Math.max(height, content.y + content.height + 20);
                        mapBounds = {left, top, width: right - left, height: bottom - top};
                        const background = map.attrs.background || {};
                        const floor = new Konva.Layer({listening: false});
                        stage.add(floor);
                        floor.moveToBottom();
                        const renderFloor = () => {
                            const viewportWidth = stage.width() / fitScale;
                            const viewportHeight = stage.height() / fitScale;
                            BookingMapBackground.render(floor, background, {
                                x: left - viewportWidth, y: top - viewportHeight,
                                width: viewportWidth * 3, height: viewportHeight * 3,
                            }, backgroundUrl, {width, height});
                        };
                        const labels = new Konva.Layer();
                        const tablesById = new Map(this.tables.map(table => [table.id, table]));
                        const tablesByCode = new Map(this.tables.filter(table => table.code).map(table => [table.code, table]));
                        const objects = stage.getChildren().flatMap(layer => Array.from(layer.getChildren()));
                        const colors = {free: '#237650', busy: '#a43e2d', closed: '#445363'};
                        const fills = {free: 'rgba(0,0,0,0.001)', busy: 'rgba(191,58,44,0.58)', closed: 'rgba(68,83,99,0.65)'};
                        objects.forEach(node => {
                            const table = tablesById.get(Number(node.getAttr('tableId')))
                                || tablesByCode.get(node.getAttr('uuid'));
                            if (!table) return;
                            const box = node.getClientRect({relativeTo: stage});
                            const color = colors[table.state];
                            const circle = node.getClassName() === 'Circle' || node.getClassName() === 'Ellipse';
                            const outline = circle
                                ? new Konva.Ellipse({
                                    x: box.x + box.width / 2, y: box.y + box.height / 2,
                                    radiusX: box.width / 2, radiusY: box.height / 2,
                                })
                                : new Konva.Rect({x: box.x, y: box.y, width: box.width, height: box.height, cornerRadius: 4});
                            outline.setAttrs({fill: fills[table.state], stroke: color, strokeWidth: 3, workspaceTableId: table.id});
                            labels.add(outline);
                        });
                        stage.add(labels);
                        this.hasMap = true;
                        const fit = () => {
                            if (!stage || !this.$refs.map.clientWidth) return;
                            this.fitMap();
                            renderFloor();
                        };
                        this.$nextTick(fit);
                        if (window.ResizeObserver) {
                            resizeObserver = new ResizeObserver(fit);
                            resizeObserver.observe(this.$refs.map);
                        }
                    } catch (error) {
                        this.clearMap();
                    }
                },
                fitMap() {
                    if (!stage || !mapBounds) return;
                    const width = this.$refs.map.clientWidth;
                    const height = this.$refs.map.clientHeight;
                    if (!width || !height) return;
                    fitScale = Math.min(width / mapBounds.width, height / mapBounds.height);
                    stage.size({width, height});
                    stage.scale({x: fitScale, y: fitScale});
                    stage.position({
                        x: (width - mapBounds.width * fitScale) / 2 - mapBounds.left * fitScale,
                        y: (height - mapBounds.height * fitScale) / 2 - mapBounds.top * fitScale,
                    });
                    stage.batchDraw();
                },
                zoomMap(factor, point) {
                    if (!stage) return;
                    const current = stage.scaleX();
                    const next = Math.min(fitScale * 4, Math.max(fitScale, current * factor));
                    if (next === fitScale) {
                        this.fitMap();
                        return;
                    }
                    const anchor = point || {x: stage.width() / 2, y: stage.height() / 2};
                    stage.position({
                        x: anchor.x - (anchor.x - stage.x()) * next / current,
                        y: anchor.y - (anchor.y - stage.y()) * next / current,
                    });
                    stage.scale({x: next, y: next});
                    stage.batchDraw();
                },
                zoomWheel(event) {
                    const bounds = this.$refs.map.getBoundingClientRect();
                    this.zoomMap(event.deltaY < 0 ? 1.15 : 1 / 1.15, {
                        x: event.clientX - bounds.left, y: event.clientY - bounds.top,
                    });
                },
                startPan(event) {
                    if (!stage || event.button !== 0 || !event.isPrimary) return;
                    activePan = {
                        id: event.pointerId, startX: event.clientX, startY: event.clientY,
                        viewX: stage.x(), viewY: stage.y(), moved: false,
                    };
                    event.currentTarget.setPointerCapture(event.pointerId);
                },
                pan(event) {
                    if (!stage || !activePan || activePan.id !== event.pointerId) return;
                    const dx = event.clientX - activePan.startX;
                    const dy = event.clientY - activePan.startY;
                    if (Math.hypot(dx, dy) > 5) activePan.moved = true;
                    if (activePan.moved && stage.scaleX() > fitScale) {
                        stage.position({x: activePan.viewX + dx, y: activePan.viewY + dy});
                        stage.batchDraw();
                    }
                },
                stopPan(event) {
                    if (!activePan || activePan.id !== event.pointerId) return;
                    const isClick = !activePan.moved && event.type === 'pointerup';
                    activePan = null;
                    if (!isClick || !stage) return;
                    const bounds = stage.content.getBoundingClientRect();
                    let node = stage.getIntersection({x: event.clientX - bounds.left, y: event.clientY - bounds.top});
                    while (node && !node.getAttr('workspaceTableId')) node = node.getParent();
                    if (node) {
                        this.selectedMapTable = this.tables.find(table => table.id === node.getAttr('workspaceTableId')) || null;
                    }
                },
                clearSelection() {
                    selectionVersion++;
                    this.selectedId = 0;
                    this.choices = [];
                    this.selectedTables = [];
                    this.loadingPlaces = false;
                },
                choose(item) {
                    this.clearSelection();
                    this.selectedId = item.id;
                    this.assignmentHallId = item.hallId || (item.tables.length ? this.hallId : 0);
                    this.visitStart = item.start.replace(' ', 'T');
                    this.visitEnd = item.end.replace(' ', 'T');
                    this.selectedTables = item.tables.map(table => table.id);
                    return this.loadPlaces();
                },
                async loadPlaces() {
                    const version = ++selectionVersion;
                    this.error = '';
                    this.choices = [];
                    this.placesReady = false;
                    this.loadingPlaces = false;
                    if (!this.visitStart || !this.visitEnd || this.visitStart >= this.visitEnd) return;
                    if (!this.assignmentHallId) {
                        this.selectedTables = [];
                        this.placesReady = true;
                        return;
                    }
                    this.loadingPlaces = true;
                    try {
                        const choices = await this.request('hostess_available', {
                            id: this.selectedId, hallId: this.assignmentHallId,
                            start: this.visitStart, end: this.visitEnd,
                        });
                        if (version !== selectionVersion) return;
                        this.choices = choices;
                        const available = new Set(choices.map(table => table.id));
                        this.selectedTables = this.selectedTables.filter(id => available.has(id));
                        this.placesReady = true;
                    } catch (error) {
                        if (version === selectionVersion) this.error = error.message;
                    } finally {
                        if (version === selectionVersion) this.loadingPlaces = false;
                    }
                },
                assign(item) {
                    if (!this.placesReady || this.loadingPlaces || (item.tables.length && !this.selectedTables.length)) return;
                    return this.save('move', {
                        id: this.selectedId, hallId: this.assignmentHallId, tableIds: this.selectedTables.slice(),
                        start: this.visitStart, end: this.visitEnd,
                    });
                },
                changeStatus(item, status) {
                    if (window.confirm(this.t(this.actions[status]) + '?')) {
                        return this.save('status', {id: item.id, status});
                    }
                },
                async save(action, params) {
                    if (this.saving || this.loading) return;
                    const destination = params.hallId;
                    this.saving = true;
                    this.error = '';
                    this.notice = '';
                    try {
                        await this.request(action, params, true);
                        if (destination) this.hallId = destination;
                        if (params.start) {
                            [this.date, this.time] = params.start.split('T');
                        }
                        await this.load();
                        if (!this.error) this.notice = this.t('SAVED');
                    } catch (error) {
                        this.error = error.message;
                    } finally {
                        this.saving = false;
                    }
                },
            },
            mounted() { this.load(); },
            beforeDestroy() { this.clearMap(); },
        });
        return true;
    }

    if (!mount()) {
        const observer = new MutationObserver(function () {
            if (mount()) observer.disconnect();
        });
        observer.observe(document.documentElement, {childList: true, subtree: true});
    }
})();
