(function () {
    'use strict';

    class HallMap {
        constructor(container, options) {
            this.container = container;
            this.options = options;
            this.mapZoom = 1;
            this.nodes = new Map();
        }

        mount(hall, tables) {
            const json = typeof hall.MAP === 'string' ? JSON.parse(hall.MAP) : hall.MAP;
            if (json?.className !== 'Stage' || !(json.attrs.width > 0 && json.attrs.height > 0)) {
                throw new Error('INVALID_MAP');
            }
            this.hall = hall;
            this.stage = Konva.Node.create(json, this.container);
            this.stage.position({x: 0, y: 0});
            this.stage.scale({x: 1, y: 1});
            this.stage.find('Transformer').forEach(node => node.destroy());
            window.RestaurantBookingLocalizeMap(this.stage, this.options.t);
            this.mapWidth = this.stage.width();
            this.mapHeight = this.stage.height();
            this.mapBounds = this.measureMapBounds();
            this.renderBackground(json.attrs.background || {});
            this.stage.draggable(false);
            this.stage.listening(true);
            this.stage.find(node => node.draggable()).forEach(node => node.draggable(false));
            this.indexTables(tables);
            this.focusLayer = new Konva.Layer({listening: false});
            this.stage.add(this.focusLayer);
            this.observer = new ResizeObserver(() => this.resizeMap());
            this.observer.observe(this.container);
            this.resizeMap();
        }

        renderBackground(background) {
            const layer = new Konva.Layer({listening: false});
            const viewportWidth = this.mapBounds.width;
            const viewportHeight = this.mapBounds.height;
            const x = this.mapBounds.x - viewportWidth;
            const y = this.mapBounds.y - viewportHeight;
            const width = viewportWidth * 3;
            const height = viewportHeight * 3;
            this.stage.add(layer);
            layer.moveToBottom();
            if (this.hall.BACKGROUNDS) {
                this.hall.BACKGROUNDS.forEach(item => BookingMapBackground.render(layer,
                    item.background, {x: item.x, y: item.y, width: item.width, height: item.height},
                    item.url, {width: item.width, height: item.height}, true, item.clipPoints));
            } else {
                BookingMapBackground.render(layer, background, {x, y, width, height},
                    this.hall.BACKGROUND_URL, {width: this.mapWidth, height: this.mapHeight});
            }
        }

        measureMapBounds() {
            const room = this.stage.find(node => node.getAttr('objectType') === 'room')[0];
            const roomRect = room ? room.getClientRect({relativeTo: this.stage}) : null;
            const content = this.stage.getClientRect({skipTransform: true});
            const bounds = roomRect || (content.width && content.height ? content : {
                x: 0, y: 0, width: this.mapWidth, height: this.mapHeight
            });
            let left = bounds.x;
            let top = bounds.y;
            let right = bounds.x + bounds.width;
            let bottom = bounds.y + bounds.height;

            this.stage.find(node => node.getAttr('objectType') || node.getAttr('tableId') != null)
                .forEach(node => {
                    const rect = node.getClientRect({relativeTo: this.stage});
                    if (!Number.isFinite(rect.x) || !Number.isFinite(rect.y)
                        || !Number.isFinite(rect.width) || !Number.isFinite(rect.height)) {
                        return;
                    }
                    left = Math.min(left, rect.x);
                    top = Math.min(top, rect.y);
                    right = Math.max(right, rect.x + rect.width);
                    bottom = Math.max(bottom, rect.y + rect.height);
                });

            const padding = 20;
            return {
                x: left - padding, y: top - padding,
                width: right - left + padding * 2,
                height: bottom - top + padding * 2
            };
        }

        fitMapPosition(scale, width, height) {
            return {
                x: (width - this.mapBounds.width * scale) / 2 - this.mapBounds.x * scale,
                y: (height - this.mapBounds.height * scale) / 2 - this.mapBounds.y * scale
            };
        }

        resizeMap() {
            if (!this.stage) return;
            const width = this.container.clientWidth;
            const height = this.options.fixedHeight ? this.container.clientHeight
                : width * this.mapBounds.height / this.mapBounds.width;
            if (!width || !height) return;
            const previousWidth = this.stage.width();
            const previousHeight = this.stage.height();
            const previousScale = this.stage.scaleX();
            const previousPosition = this.stage.position();
            const center = this.mapViewportReady ? {
                x: (previousWidth / 2 - previousPosition.x) / previousScale,
                y: (previousHeight / 2 - previousPosition.y) / previousScale
            } : null;

            this.baseScale = Math.min(width / this.mapBounds.width, height / this.mapBounds.height);
            const scale = this.baseScale * this.mapZoom;

            this.stage.size({
                width: width,
                height: height
            });

            this.stage.scale({
                x: scale,
                y: scale
            });

            if (center) {
                this.stage.position({
                    x: width / 2 - center.x * scale,
                    y: height / 2 - center.y * scale
                });
            } else {
                this.stage.position(this.fitMapPosition(scale, width, height));
            }

            this.mapViewportReady = true;
            this.stage.batchDraw();
            this.sync();
        }

        zoomBy(factor, pointer = null) {
            if (!this.stage) {
                return;
            }
            const target = pointer || {x: this.stage.width() / 2, y: this.stage.height() / 2};
            const previous = this.stage.scaleX();
            const zoom = Math.max(1, Math.min(this.options.maxZoom, this.mapZoom * factor));
            if (zoom === this.mapZoom) {
                return;
            }
            const scale = previous * zoom / this.mapZoom;
            const point = {
                x: (target.x - this.stage.x()) / previous,
                y: (target.y - this.stage.y()) / previous
            };
            this.mapZoom = zoom;
            this.stage.scale({x: scale, y: scale});
            this.stage.position({x: target.x - point.x * scale, y: target.y - point.y * scale});
            this.stage.batchDraw();
            this.sync();
        }

        centerMap() {
            if (!this.stage) {
                return;
            }
            this.mapZoom = 1;
            this.stage.scale({x: this.baseScale, y: this.baseScale});
            this.stage.position(this.fitMapPosition(this.baseScale, this.stage.width(), this.stage.height()));
            this.stage.batchDraw();
            this.sync();
        }

        getTableShape(node) {
            if (node.getClassName() === 'Group') {
                return node.findOne('.table-surface')
                    || node.findOne('Circle')
                    || node.findOne('Rect')
                    || node.findOne('Ellipse');
            }

            return node;
        }

        indexTables(tables) {
            const byId = new Map(tables.map(table => [table.id, table]));
            const byCode = new Map(tables.filter(table => table.code).map(table => [table.code, table]));
            this.stage.getChildren().forEach(layer => layer.listening(false));
            const hits = new Konva.Layer();
            this.stage.add(hits);
            this.stage.find(node => node.getAttr('objectType') === 'table' || node.getAttr('tableId') != null)
                .forEach(node => {
                    const table = byId.get(Number(node.getAttr('tableId'))) || byCode.get(node.getAttr('uuid'));
                    if (!table) {
                        node.opacity(0.4);
                        return;
                    }
                    const shape = this.getTableShape(node);
                    if (node.getAttr('artId')) window.BookingTableArt(node, this.stage.getAttr('artUrls'));
                    const box = node.getClientRect({relativeTo: this.stage});
                    const hit = new Konva.Rect({...box, fill: 'transparent', tableKey: table.key});
                    hits.add(hit);
                    this.nodes.set(table.key, {node, shape, box, fill: shape?.fill(), stroke: shape?.stroke(),
                        strokeWidth: shape?.strokeWidth()});
                });
        }

        update(tables, focus, hover) {
            this.tables = tables;
            this.focus = focus;
            for (const table of tables) {
                const entry = this.nodes.get(table.key);
                if (!entry?.shape) continue;
                const {shape, fill, stroke, strokeWidth} = entry;
                if ('filtered' in table) entry.node.opacity(table.filtered ? 0.22 : 1);
                const busy = table.state === 'busy';
                shape.fill(table.colors?.fill ?? fill);
                shape.stroke(busy ? '#dc2626' : table.colors?.stroke ?? stroke);
                shape.strokeWidth(busy ? 4 : table.selected || hover === table.key ? 3 : table.colors ? 2 : strokeWidth);
            }
            this.focusLayer.destroyChildren();
            this.shade = null;
            const entry = this.nodes.get(focus);
            if (entry) {
                this.shade = new Konva.Rect({fill: 'rgba(13,30,38,0.48)'});
                const copy = entry.node.clone({listening: false, draggable: false});
                copy.position(entry.node.getAbsolutePosition(this.stage));
                this.focusLayer.add(this.shade);
                this.focusLayer.add(copy);
            }
            this.stage.batchDraw();
            this.sync();
        }

        screenBox(key) {
            const box = this.nodes.get(key)?.box;
            if (!box) return null;
            const scale = this.stage.scaleX();
            return {x: this.stage.x() + box.x * scale, y: this.stage.y() + box.y * scale,
                width: box.width * scale, height: box.height * scale};
        }

        sync() {
            if (!this.mapViewportReady) return;
            const scale = this.stage.scaleX();
            if (this.shade) {
                this.shade.setAttrs({
                    x: -this.stage.x() / scale, y: -this.stage.y() / scale,
                    width: this.stage.width() / scale, height: this.stage.height() / scale
                });
            }
            this.options.onMove();
        }

        point(event) {
            const rect = this.container.getBoundingClientRect();
            return {x: event.clientX - rect.left, y: event.clientY - rect.top};
        }

        keyAt(event) {
            return this.stage.getIntersection(this.point(event))?.getAttr('tableKey');
        }

        destroy() {
            this.observer?.disconnect();
            this.stage?.destroy();
            this.stage = null;
            this.nodes.clear();
        }
    }

    window.RestaurantHallMap = {
        props: {
            hall: Object, tables: Array, messages: Object, focus: String,
            fixed: Boolean, modal: Boolean
        },
        data() {
            return {labels: [], position: {}, hover: null};
        },
        computed: {
            current() {
                return this.tables.find(table => table.key === this.focus);
            }
        },
        watch: {
            hall: 'mountMap',
            tables: 'refresh',
            focus: 'refresh',
            hover: 'refresh'
        },
        mounted() {
            this.mountMap();
        },
        beforeDestroy() {
            this.viewer?.destroy();
            this.viewer = null;
        },
        methods: {
            t(key) { return this.messages[key] || key; },
            mountMap() {
                this.viewer?.destroy();
                this.viewer = null;
                this.drag = null;
                this.labels = [];
                this.hover = null;
                if (!this.hall?.MAP) {
                    this.$emit('map-error', this.t('MAP_MISSING'));
                    return;
                }
                try {
                    this.viewer = new HallMap(this.$refs.canvas, {
                        fixedHeight: this.fixed, maxZoom: this.fixed ? 4 : 2,
                        t: this.t, onMove: this.positionOverlays
                    });
                    this.viewer.mount(this.hall, this.tables);
                    this.refresh();
                    this.$emit('ready');
                } catch (error) {
                    this.viewer?.destroy();
                    this.viewer = null;
                    this.$emit('map-error', this.t('MAP_ERROR'));
                }
            },
            refresh() {
                this.viewer?.update(this.tables, this.fixed || this.modal ? this.focus : null, this.hover);
                this.$nextTick(this.placeCard);
            },
            positionOverlays() {
                this.labels = this.tables.filter(table => !table.filtered && (table.until || table.countdown)).flatMap(table => {
                    const box = this.viewer.screenBox(table.key);
                    if (!box) return [];
                    return [{
                        key: table.key, next: !table.until,
                        text: table.until ? this.t('BUSY_UNTIL').replace('#TIME#', table.until) : '',
                        countdown: table.countdown,
                        left: (box.x + box.width / 2) + 'px', top: (box.y + box.height / 2) + 'px'
                    }];
                });
                this.placeCard();
            },
            placeCard() {
                const frame = this.$refs.canvas;
                const detail = this.$refs.card;
                const focus = this.viewer?.screenBox(this.focus);
                if (!focus || !detail) {
                    this.position = {left: '12px', top: '12px'};
                    return;
                }
                const popupWidth = detail ? detail.offsetWidth : Math.min(340, frame.clientWidth - 24);
                const popupHeight = detail ? detail.offsetHeight : 260;
                const gap = 12;
                let left = focus.x + focus.width + gap;
                if (left + popupWidth > frame.clientWidth - gap) {
                    left = focus.x - popupWidth - gap;
                }
                if (left < gap) {
                    left = Math.max(gap, Math.min(focus.x, frame.clientWidth - popupWidth - gap));
                }
                const top = Math.max(gap, Math.min(
                    focus.y + focus.height / 2 - popupHeight / 2,
                    frame.clientHeight - popupHeight - gap
                ));
                this.position = {left: left + 'px', top: top + 'px'};
            },
            zoom(factor) { this.viewer?.zoomBy(factor); },
            reset() { this.viewer?.centerMap(); },
            wheel(event) {
                this.viewer?.zoomBy(event.deltaY > 0 ? 1 / 1.1 : 1.1, this.viewer.point(event));
            },
            startPan(event) {
                const stage = this.viewer?.stage;
                if (!stage || event.button !== 0 || !event.isPrimary) return;
                this.drag = {
                    id: event.pointerId, startX: event.clientX, startY: event.clientY,
                    viewX: stage.x(), viewY: stage.y(), moved: false,
                };
                event.currentTarget.setPointerCapture(event.pointerId);
            },
            pan(event) {
                const stage = this.viewer?.stage;
                if (!stage) return;
                const activePan = this.drag;
                if (!activePan) {
                    const key = this.viewer.keyAt(event);
                    const table = key && this.tables.find(item => item.key === key);
                    this.hover = table && (!this.modal || key !== this.focus) ? key : null;
                    this.$refs.canvas.style.cursor = table ? (table.enabled ? 'pointer' : 'not-allowed') : 'default';
                    return;
                }
                if (!stage || !activePan || activePan.id !== event.pointerId) return;
                const dx = event.clientX - activePan.startX;
                const dy = event.clientY - activePan.startY;
                if (Math.hypot(dx, dy) > 5) activePan.moved = true;
                if (activePan.moved && stage.scaleX() > this.viewer.baseScale) {
                    stage.position({x: activePan.viewX + dx, y: activePan.viewY + dy});
                    stage.batchDraw();
                    this.viewer.sync();
                }
            },
            stopPan(event) {
                if (this.drag?.id !== event.pointerId) return;
                const click = !this.drag.moved && event.type === 'pointerup';
                this.drag = null;
                if (!click || !this.viewer) return;
                const key = this.viewer.keyAt(event);
                const table = this.tables.find(item => item.key === key);
                if (table && !table.filtered) this.$emit('table-click', table.source);
                else if (this.focus) this.$emit('close');
            }
        },
        template: `
            <div :class="fixed ? 'rb-hostess-map-frame' : 'booking-map-wrapper'">
                <div ref="canvas" :class="fixed ? 'rb-hostess-map' : 'booking-map'"
                    @wheel.prevent="wheel" @pointerdown="startPan" @pointermove="pan" @pointerleave="hover = null"
                    @pointerup="stopPan" @pointercancel="stopPan" @lostpointercapture="stopPan"></div>
                <span v-for="badge in labels" :key="badge.key"
                    :class="[fixed ? 'rb-hostess-busy-label' : 'booking-map-busy-label', {
                        'rb-hostess-next-label': fixed && badge.next,
                        'rb-hostess-busy-label-muted': fixed && focus && focus !== badge.key,
                        'booking-map-busy-label--focused': modal && focus === badge.key
                    }]" :style="{left: badge.left, top: badge.top}">{{ badge.text }}<span v-if="badge.countdown" class="rb-hostess-countdown">{{ badge.countdown }}</span></span>
                <slot name="loading"></slot>
                <div :class="fixed ? 'rb-hostess-map-controls' : 'booking-map-controls'">
                    <button type="button" :class="{'rb-button': fixed}" :aria-label="t('ZOOM_IN')" @click="zoom(fixed ? 1.25 : 1.2)">+</button>
                    <button type="button" :class="{'rb-button': fixed}" :aria-label="t('ZOOM_OUT')" @click="zoom(fixed ? 0.8 : 1 / 1.2)">\u2212</button>
                    <button type="button" :class="{'rb-button': fixed}" :aria-label="t(fixed ? 'RESET_VIEW' : 'CENTER')" @click="reset">\u2316</button>
                </div>
                <div v-if="current" ref="card" role="dialog" :aria-label="current.name" :style="position"
                    :class="fixed ? 'rb-hostess-table-detail' : ['booking-table-dialog', {'booking-map-card': modal}]">
                    <div v-if="fixed || modal" :class="fixed ? 'rb-hostess-visit-heading' : 'booking-map-card__head'">
                        <strong>{{ current.name }}</strong>
                        <button type="button" :class="{'rb-hostess-table-close': fixed}" :aria-label="t('CLOSE')" @click="$emit('close')">\u00d7</button>
                    </div>
                    <template v-else>
                        <button type="button" class="booking-table-dialog__close" :aria-label="t('CLOSE')" @click="$emit('close')">\u00d7</button>
                        <strong>{{ current.name }}</strong>
                    </template>
                    <slot :table="current.source"></slot>
                </div>
            </div>`
    };
})();
