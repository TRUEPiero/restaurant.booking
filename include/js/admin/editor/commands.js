window.RestaurantEditorCommands = {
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
            if ((event.code === 'KeyC' || key === 'c' || key === 'с') && this.selectedNodes.length) {
                event.preventDefault();
                this.copySelection();
            } else if ((event.code === 'KeyV' || key === 'v' || key === 'м')
                && (this.selectedNodes.length || this.clipboard.length)) {
                event.preventDefault();
                this.pasteSelection();
            }
            return;
        }
        if (event.key === 'Delete' && this.selectedNodes.length) {
            event.preventDefault();
            if (this.currentNode && this.currentNode.getAttr('objectType') === 'room'
                && this.selectedCorner !== null) {
                this.removeRoomVertex();
            } else {
                this.removeSelected();
            }
        }
    },
};
