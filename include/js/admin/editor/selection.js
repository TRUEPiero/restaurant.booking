window.RestaurantEditorSelection = {
    select(node) {
        this.selectNodes(node ? [node] : []);
    },

    boundsOf(nodes) {
        const boxes = nodes.map(node => node.getClientRect({relativeTo: this.layer}));
        const left = Math.min(...boxes.map(box => box.x));
        const right = Math.max(...boxes.map(box => box.x + box.width));
        const top = Math.min(...boxes.map(box => box.y));
        const bottom = Math.max(...boxes.map(box => box.y + box.height));
        return {LEFT: left, RIGHT: right, TOP: top, BOTTOM: bottom,
            CENTER_X: (left + right) / 2, CENTER_Y: (top + bottom) / 2};
    },

    alignSelection(edge) {
        if (this.selectionLocked || !edge || this.selectionCount < 2) return;
        const parts = new Map();
        for (const node of this.selectedNodes) {
            const key = node.getAttr('groupId') || node;
            if (!parts.has(key)) parts.set(key, []);
            parts.get(key).push(node);
        }
        const target = this.boundsOf(this.selectedNodes)[edge];
        const horizontal = ['LEFT', 'RIGHT', 'CENTER_X'].includes(edge);
        for (const nodes of parts.values()) {
            const offset = target - this.boundsOf(nodes)[edge];
            nodes.forEach(node => node.move(horizontal ? {x: offset, y: 0} : {x: 0, y: offset}));
        }
        this.transformer.forceUpdate();
        this.layer.batchDraw();
    },

    snapSelection() {
        if (!this.snapEnabled || this.selectionLocked || !this.selectedNodes.length) return;
        const box = this.boundsOf(this.selectedNodes);
        const step = 24;
        const offset = value => Math.round(value / step) * step - value;
        const delta = {x: offset(box.CENTER_X), y: offset(box.CENTER_Y)};
        this.selectedNodes.forEach(node => node.move(delta));
        this.transformer.forceUpdate();
    },

    toggleGroup() {
        if (this.selectionLocked || this.selectionCount < 2) return;
        const id = this.grouped ? undefined : crypto.randomUUID();
        this.selectedNodes.forEach(node => node.setAttr('groupId', id));
        this.selectNodes(this.selectedNodes);
    },

    toggleLock() {
        const locked = !this.selectionLocked;
        this.selectedNodes.forEach(node => node.setAttr('locked', locked));
        this.selectNodes(this.selectedNodes);
    },

    selectNodes(nodes) {
        this.selectedNodes.forEach(item => item.draggable(!item.getAttr('locked')));
        const groups = new Set(nodes.map(item => item.getAttr('groupId')).filter(Boolean));
        if (groups.size) {
            nodes = this.layer.getChildren().filter(item => nodes.includes(item) || groups.has(item.getAttr('groupId')));
        }
        this.grouped = groups.size === 1 && nodes.every(item => item.getAttr('groupId'));
        this.selectionLocked = nodes.some(item => item.getAttr('locked'));
        nodes.forEach(item => item.draggable(!this.selectionLocked));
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
        this.transformer.nodes(this.selectionLocked ? [] : nodes);
        this.transformer.forceUpdate();
        this.transformer.moveToTop();
        if (node && node.getAttr('objectType') === 'room') {
            this.prepareRoom(node);
            if (!this.selectionLocked) this.showRoomAnchors(node);
            node.on('dragmove.roomEditor transform.roomEditor', () => this.positionRoomAnchors(node));
        }
        this.layer.batchDraw();
    },

    toggleSelection(node) {
        const nodes = this.selectedNodes.filter(item => item.getAttr('objectType') !== 'room');
        const index = nodes.indexOf(node);
        if (index >= 0) {
            const group = node.getAttr('groupId');
            if (group) {
                this.selectNodes(nodes.filter(item => item.getAttr('groupId') !== group));
                return;
            }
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

    removeSelected() {
        if (this.selectionLocked) return;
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
        const groups = new Map();
        const copies = this.clipboard.map(data => {
            const node = Konva.Node.create(data);
            const group = node.getAttr('groupId');
            if (group) {
                if (!groups.has(group)) groups.set(group, crypto.randomUUID());
                node.setAttr('groupId', groups.get(group));
            }
            node.draggable(!node.getAttr('locked'));
            node.setAttrs({
                uuid: crypto.randomUUID(),
                x: (Number(data.attrs.x) || 0) + offset,
                y: (Number(data.attrs.y) || 0) + offset
            });
            if (node.getAttr('objectType') === 'table') {
                node.setAttr('tableId', 0);
            }
            this.layer.add(node);
            if (node.getAttr('artId')) window.BookingTableArt(node, this.artUrls);
            return node;
        });
        this.selectNodes(copies);
        this.error = '';
        this.notice = this.t('PASTED_ELEMENTS').replace('%s', copies.length);
    },
};
