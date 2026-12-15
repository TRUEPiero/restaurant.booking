(function () {
    'use strict';

    const {minutes, stamp} = window.BookingShift;

    function snapshot(visit) {
        const ids = visit.tables.map(table => table.id).sort((a, b) => a - b);
        return [visit.id, visit.hallId, visit.status, visit.guests, visit.start, visit.end, ids.join(',')].join('|');
    }

    function destination(visit, source, table, delta) {
        const ids = visit.tables.map(item => item.id === source ? table.id : item.id);
        if (new Set(ids).size !== ids.length || (ids.length > 1 && table.hallId !== visit.hallId)) return null;
        const initial = minutes(visit.start);
        const start = delta ? Math.round((initial + delta) / 10) * 10 : initial;
        if (start === initial && source === table.id) return null;
        return {
            id: visit.id, hallId: table.hallId, tableIds: ids,
            start: stamp(start), end: stamp(start + minutes(visit.end) - initial),
            gesture: 'Y', expectedVisit: snapshot(visit)
        };
    }

    function trackDrag(event, preview, finish) {
        const handle = event.currentTarget;
        const id = event.pointerId;
        let moved = false;
        handle.setPointerCapture(id);
        const move = current => {
            if (current.pointerId !== id) return;
            if (Math.hypot(current.clientX - event.clientX, current.clientY - event.clientY) >= 6) moved = true;
            if (moved) preview(current);
        };
        const release = current => {
            if (current.pointerId !== id) return;
            cleanup();
            if (moved) {
                const prevent = click => click.preventDefault();
                handle.addEventListener('click', prevent, {once: true});
                window.setTimeout(() => handle.removeEventListener('click', prevent), 400);
            }
            finish(moved && current.type === 'pointerup' ? current : null);
        };
        function cleanup() {
            handle.removeEventListener('pointermove', move);
            handle.removeEventListener('pointerup', release);
            handle.removeEventListener('pointercancel', release);
            handle.removeEventListener('lostpointercapture', release);
            if (handle.hasPointerCapture(id)) handle.releasePointerCapture(id);
        }
        handle.addEventListener('pointermove', move);
        handle.addEventListener('pointerup', release);
        handle.addEventListener('pointercancel', release);
        handle.addEventListener('lostpointercapture', release);
        return cleanup;
    }

    window.BookingShift.destination = destination;
    window.BookingShift.moveMixin = {
        data() {
            return {dragHint: null, moving: false};
        },
        beforeDestroy() {
            this.cancelMove();
        },
        methods: {
            cancelMove() {
                this.stopDrag?.();
                this.stopDrag = null;
                this.dragHint = null;
                this.moving = false;
            },
            startMove(event, id, source, timeline = false) {
                if (!event.isPrimary || event.button !== 0 || this.saving || this.loading || this.moving) return;
                const visit = this.items.find(row => row.id === id);
                if (!visit?.canAssign) return;
                const track = event.currentTarget.closest('.rb-hostess-timeline-track');
                const width = track?.getBoundingClientRect().width;
                const scroll = track?.closest('.rb-hostess-timeline-scroll');
                const origin = event.clientX + (scroll?.scrollLeft || 0);
                this.moving = true;
                const resolve = point => {
                    let table;
                    let delta = 0;
                    if (timeline) {
                        const row = document.elementFromPoint(point.clientX, point.clientY)?.closest('[data-shift-table]');
                        table = this.tables.find(item => item.id === Number(row?.dataset.shiftTable));
                        const dx = point.clientX + scroll.scrollLeft - origin;
                        if (Math.abs(dx) >= 6) delta = dx * 1440 / width;
                    } else {
                        const key = this.$refs.map?.viewer?.keyAt(point);
                        table = this.tables.find(item => this.mapKey(item) === key);
                    }
                    return table && destination(visit, source, table, delta);
                };
                this.stopDrag = trackDrag(event, point => {
                    const target = resolve(point);
                    this.dragHint = {
                        x: point.clientX, y: point.clientY,
                        text: target ? this.placeText(target) : '#' + visit.id
                    };
                }, point => {
                    this.cancelMove();
                    if (!point) return;
                    const target = resolve(point);
                    if (target) this.confirmMove(visit, target);
                });
            },
            placeText(target) {
                const hall = this.sourceHalls.find(item => item.id === target.hallId);
                const names = target.tableIds.map(id => {
                    const table = this.tables.find(item => item.id === id);
                    return table ? table.name + ' (#' + id + ')' : '#' + id;
                });
                return [hall?.name, names.join(', '), target.start.replace('T', ' ') + ' – ' + target.end.replace('T', ' ')].join(' · ');
            },
            async confirmMove(visit, target) {
                const current = this.items.find(row => row.id === visit.id);
                if (!current || snapshot(current) !== target.expectedVisit) {
                    this.error = this.t('MOVE_CONFLICT');
                    return;
                }
                const before = this.placeText({...visit, tableIds: visit.tables.map(table => table.id)});
                const lines = [
                    this.t('MOVE_VISIT') + ' #' + visit.id,
                    this.t('FROM_PLACE') + ' ' + before,
                    this.t('TO_PLACE') + ' ' + this.placeText(target)
                ];
                const capacity = this.tables.filter(table => target.tableIds.includes(table.id))
                    .reduce((sum, table) => sum + table.capacity, 0);
                if (capacity < visit.guests && this.capacityMode !== 'off') lines.push(this.t('CAPACITY_WARNING'));
                if (!window.confirm(lines.join('\n'))) return;
                await this.save('move', target);
                if (this.error) await this.load(true);
            }
        }
    };
})();
