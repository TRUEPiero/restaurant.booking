window.RestaurantEditorSelection = {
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
};
