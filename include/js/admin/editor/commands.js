window.RestaurantEditorCommands = {
    recordHistory() {
        if (this.drawingRoom || this.restoring || !this.snapshots) return;
        const map = this.serializeMap();
        const file = this.form.querySelector('[name="BACKGROUND_IMAGE"]')?.files[0];
        const previous = this.snapshots[this.historyIndex];
        if (previous?.map === map && previous.file === file) return;
        this.snapshots.splice(this.historyIndex + 1);
        this.snapshots.push({map, file});
        if (this.snapshots.length > 51) this.snapshots.shift();
        this.historyIndex = this.historyLast = this.snapshots.length - 1;
    },

    stepHistory(delta) {
        if (this.drawingRoom || this.restoring) return;
        const next = this.snapshots[this.historyIndex + delta];
        if (!next) return;
        this.restoring = true;
        const position = this.stage.position();
        const scale = this.stage.scale();
        this.select(null);
        this.historyIndex += delta;
        this.form.querySelector('[name="MAP"]').value = next.map;
        const input = this.form.querySelector('[name="BACKGROUND_IMAGE"]');
        if (this.previewUrl) URL.revokeObjectURL(this.previewUrl);
        this.previewUrl = next.file ? URL.createObjectURL(next.file) : '';
        this.backgroundUrl = this.previewUrl || this.initialBackgroundUrl;
        const transfer = new DataTransfer();
        if (next.file) transfer.items.add(next.file);
        input.files = transfer.files;
        this.loadProject();
        this.appliedThemeId = this.themeId;
        this.bindEvents();
        this.resizeStage();
        this.stage.position(position);
        this.stage.scale(scale);
        this.renderBackground();
        this.$nextTick(() => { this.restoring = false; });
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
            if (['KeyZ', 'KeyY'].includes(event.code)) {
                event.preventDefault();
                this.stepHistory(event.code === 'KeyZ' ? -1 : 1);
                return;
            }
            if ((event.code === 'KeyC' || key === 'c' || key === 'с') && this.selectedNodes.length) {
                event.preventDefault();
                this.copySelection();
            } else if ((event.code === 'KeyV' || key === 'v' || key === 'м')
                && (this.selectedNodes.length || this.clipboard.length)) {
                event.preventDefault();
                this.pasteSelection();
                this.recordHistory();
            }
            return;
        }
        if (event.key === 'Delete' && this.selectedNodes.length) {
            event.preventDefault();
            if (this.selectionLocked) return;
            if (this.currentNode && this.currentNode.getAttr('objectType') === 'room'
                && this.selectedCorner !== null) {
                this.removeRoomVertex();
            } else {
                this.removeSelected();
            }
            this.recordHistory();
        }
    },
};
