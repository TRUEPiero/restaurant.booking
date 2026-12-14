window.RestaurantEditorRoom = {
    startRoom() {
        const existing = this.layer.getChildren().find(node => node.getAttr('objectType') === 'room');
        if (existing) {
            this.select(existing);
            this.error = this.t('ROOM_EXISTS');
            return;
        }
        this.select(null);
        this.error = '';
        this.drawingRoom = true;
        this.roomPoints = [];
        this.roomPreview = new Konva.Line({
            points: [], stroke: BookingMapThemes.getTheme(this.themeId).room.stroke, strokeWidth: 3,
            dash: [10, 6], listening: false, name: 'room-preview'
        });
        this.layer.add(this.roomPreview);
    },

    snapRoomPoint(pointer, snap) {
        if (!snap || this.roomPoints.length < 2) {
            return pointer;
        }
        const count = this.roomPoints.length;
        const origin = {x: this.roomPoints[count - 2], y: this.roomPoints[count - 1]};
        return this.snapFromPoint(origin, pointer);
    },

    snapFromPoint(origin, pointer) {
        const dx = pointer.x - origin.x;
        const dy = pointer.y - origin.y;
        const distance = Math.hypot(dx, dy);
        const angle = Math.round(Math.atan2(dy, dx) / (Math.PI / 4)) * Math.PI / 4;
        return {
            x: origin.x + distance * Math.cos(angle),
            y: origin.y + distance * Math.sin(angle)
        };
    },

    addRoomPoint(snap = false) {
        const pointer = this.stage.getRelativePointerPosition();
        if (!pointer) {
            return;
        }
        const point = this.snapRoomPoint(pointer, snap);
        const count = this.roomPoints.length;
        if (count >= 2 && Math.hypot(point.x - this.roomPoints[count - 2], point.y - this.roomPoints[count - 1]) < 12) {
            return;
        }
        if (count >= 100) {
            this.error = this.t('ROOM_TOO_MANY_CORNERS');
            return;
        }
        this.roomPoints.push(point.x, point.y);
        this.roomPreview.points(this.roomPoints);
        this.layer.batchDraw();
    },

    finishRoom() {
        if (this.roomPoints.length < 6) {
            this.error = this.t('ROOM_TOO_FEW_CORNERS');
            return;
        }
        const room = new Konva.Line({
            points: [...this.roomPoints], closed: true,
            roomVertices: [...this.roomPoints],
            cornerRadii: Array(this.roomPoints.length / 2).fill(0),
            ...BookingMapThemes.getTheme(this.themeId).room,
            draggable: true, objectType: 'room', uuid: crypto.randomUUID()
        });
        this.cancelRoom();
        this.layer.add(room);
        room.moveToBottom();
        this.select(room);
        this.error = '';
    },

    cancelRoom() {
        this.drawingRoom = false;
        this.roomPoints = [];
        if (this.roomPreview) {
            this.roomPreview.destroy();
            this.roomPreview = null;
        }
        this.layer.batchDraw();
    },

    clearRoomAnchors() {
        (this.roomAnchors || []).forEach(anchor => anchor.destroy());
        this.roomAnchors = [];
    },

    prepareRoom(room) {
        if (room.getAttr('roomVertices')) {
            return;
        }
        const vertices = room.points().slice();
        const legacyRadius = Math.min(100, (room.tension() || 0) * 100);
        room.setAttrs({
            roomVertices: vertices,
            cornerRadii: Array(vertices.length / 2).fill(legacyRadius),
            tension: 0
        });
        this.updateRoomShape(room);
    },

    updateRoomShape(room) {
        const vertices = room.getAttr('roomVertices');
        const radii = room.getAttr('cornerRadii');
        const count = vertices.length / 2;
        const points = [];
        for (let index = 0; index < count; index++) {
            const previous = (index - 1 + count) % count;
            const next = (index + 1) % count;
            const x = vertices[index * 2];
            const y = vertices[index * 2 + 1];
            const prevX = vertices[previous * 2];
            const prevY = vertices[previous * 2 + 1];
            const nextX = vertices[next * 2];
            const nextY = vertices[next * 2 + 1];
            const prevLength = Math.hypot(prevX - x, prevY - y);
            const nextLength = Math.hypot(nextX - x, nextY - y);
            const distance = Math.min(radii[index] || 0, prevLength / 2, nextLength / 2);
            if (!distance || !prevLength || !nextLength) {
                points.push(x, y);
                continue;
            }
            const startX = x + (prevX - x) * distance / prevLength;
            const startY = y + (prevY - y) * distance / prevLength;
            const endX = x + (nextX - x) * distance / nextLength;
            const endY = y + (nextY - y) * distance / nextLength;
            for (let step = 0; step <= 4; step++) {
                const t = step / 4;
                const oneMinusT = 1 - t;
                points.push(
                    oneMinusT * oneMinusT * startX + 2 * oneMinusT * t * x + t * t * endX,
                    oneMinusT * oneMinusT * startY + 2 * oneMinusT * t * y + t * t * endY
                );
            }
        }
        room.points(points);
        this.transformer.forceUpdate();
        this.layer.batchDraw();
    },

    setRoomCornerRadius(radius) {
        if (!this.currentNode || this.selectedCorner === null) {
            return;
        }
        const radii = this.currentNode.getAttr('cornerRadii').slice();
        radii[this.selectedCorner] = Number(radius);
        this.currentNode.setAttr('cornerRadii', radii);
        this.updateRoomShape(this.currentNode);
    },

    removeRoomVertex() {
        const room = this.currentNode;
        if (!room || room.getAttr('objectType') !== 'room' || this.selectedCorner === null) {
            return;
        }

        const vertices = room.getAttr('roomVertices').slice();
        if (vertices.length <= 6) {
            this.error = this.t('ROOM_TOO_FEW_CORNERS');
            return;
        }

        const radii = room.getAttr('cornerRadii').slice();
        vertices.splice(this.selectedCorner * 2, 2);
        radii.splice(this.selectedCorner, 1);
        room.setAttrs({roomVertices: vertices, cornerRadii: radii});
        this.selectedCorner = null;
        this.selectedCornerRadius = 0;
        this.clearRoomAnchors();
        this.updateRoomShape(room);
        this.showRoomAnchors(room);
        this.error = '';
    },

    insertRoomVertex(room) {
        const vertices = room.getAttr('roomVertices');
        const count = vertices.length / 2;
        if (count >= 50) {
            this.error = this.t('ROOM_TOO_MANY_CORNERS');
            return;
        }

        const pointer = this.stage.getPointerPosition();
        if (!pointer) {
            return;
        }
        const localPointer = room.getAbsoluteTransform().copy().invert().point(pointer);
        let nearest = null;
        for (let index = 0; index < count; index++) {
            const next = (index + 1) % count;
            const start = {x: vertices[index * 2], y: vertices[index * 2 + 1]};
            const end = {x: vertices[next * 2], y: vertices[next * 2 + 1]};
            const dx = end.x - start.x;
            const dy = end.y - start.y;
            const lengthSquared = dx * dx + dy * dy;
            if (!lengthSquared) {
                continue;
            }
            const progress = Math.max(0, Math.min(1,
                ((localPointer.x - start.x) * dx + (localPointer.y - start.y) * dy) / lengthSquared
            ));
            const point = {x: start.x + progress * dx, y: start.y + progress * dy};
            const distance = Math.hypot(localPointer.x - point.x, localPointer.y - point.y);
            if (!nearest || distance < nearest.distance) {
                nearest = {index, point, distance};
            }
        }

        if (!nearest || nearest.distance * this.stage.scaleX() > 16) {
            return;
        }

        const updated = vertices.slice();
        updated.splice((nearest.index + 1) * 2, 0, nearest.point.x, nearest.point.y);
        const radii = room.getAttr('cornerRadii').slice();
        radii.splice(nearest.index + 1, 0, 0);
        room.setAttrs({roomVertices: updated, cornerRadii: radii});
        this.selectedCorner = nearest.index + 1;
        this.selectedCornerRadius = 0;
        this.updateRoomShape(room);
        this.clearRoomAnchors();
        this.showRoomAnchors(room);
        this.error = '';
    },

    showRoomAnchors(room) {
        const points = room.getAttr('roomVertices');
        for (let index = 0; index < points.length; index += 2) {
            const anchor = new Konva.Circle({
                radius: 7, fill: '#ffffff', stroke: '#4c6c60', strokeWidth: 2,
                draggable: true, editorHandle: true, name: 'room-anchor'
            });
            anchor.on('dragmove', event => {
                let point = room.getTransform().copy().invert().point(anchor.position());
                const updated = room.getAttr('roomVertices').slice();
                if (event.evt.ctrlKey) {
                    const count = updated.length / 2;
                    const previous = (index / 2 - 1 + count) % count;
                    point = this.snapFromPoint({
                        x: updated[previous * 2], y: updated[previous * 2 + 1]
                    }, point);
                    anchor.position(room.getTransform().point(point));
                }
                updated[index] = point.x;
                updated[index + 1] = point.y;
                room.setAttr('roomVertices', updated);
                this.updateRoomShape(room);
            });
            anchor.on('click tap', event => {
                event.cancelBubble = true;
                this.selectedCorner = index / 2;
                this.selectedCornerRadius = room.getAttr('cornerRadii')[this.selectedCorner];
                this.roomAnchors.forEach(item => item.fill('#ffffff'));
                anchor.fill('#ffd166');
                this.layer.batchDraw();
            });
            this.layer.add(anchor);
            this.roomAnchors.push(anchor);
        }
        this.positionRoomAnchors(room);
    },

    positionRoomAnchors(room) {
        const points = room.getAttr('roomVertices');
        this.roomAnchors.forEach((anchor, index) => {
            anchor.position(room.getTransform().point({
                x: points[index * 2], y: points[index * 2 + 1]
            }));
        });
        this.layer.batchDraw();
    },
};
