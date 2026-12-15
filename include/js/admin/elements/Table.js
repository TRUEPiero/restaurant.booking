class Table extends BaseElement {
    static capacities = {
        'round-4': 4,
        'round-6': 6,
        'square-dressed': 4,
        'rectangle-dressed': 6,
        'oval-dressed': 6,
        banquet: 8
    };

    create() {
        const variant = this.options.variant || 'circle';
        const capacity = this.options.capacity || Table.capacities[variant] || 1;
        const attrs = {
            ...this.options,
            objectType: 'table',
            variant,
            capacity
        };
        const surface = this.createSurface(variant);
        for (const key of Object.keys(attrs)) {
            if (key.startsWith('fillPattern') || key === 'fillPriority') delete attrs[key];
        }
        if (!Table.capacities[variant]) {
            const style = {...surface.getAttrs()};
            surface.setAttrs(attrs);
            surface.setAttrs({...style, name: attrs.name});
            return surface;
        }

        const group = new Konva.Group(attrs);
        group.add(surface);
        group.add(this.createSurfaceDetail(variant));
        this.addSeats(group, variant);

        return group;
    }

    createSurface(variant) {
        const colors = ElementFactory.colors;
        const warm = ElementFactory.themeId === 'warm-amber';
        const common = {
            name: 'table-surface',
            fill: colors.tableTop,
            stroke: colors.tableEdge,
            strokeWidth: warm ? 5 : 2.5
        };

        if (variant === 'circle' || variant === 'round-4' || variant === 'round-6') {
            return new Konva.Circle({radius: 48, ...common});
        }
        if (variant === 'oval' || variant === 'oval-dressed') {
            return new Konva.Ellipse({radiusX: 70, radiusY: 45, ...common});
        }

        const dimensions = this.getDimensions(variant);
        return new Konva.Rect({
            x: variant === 'square' || variant === 'rectangle' ? 0 : -dimensions.width / 2,
            y: variant === 'square' || variant === 'rectangle' ? 0 : -dimensions.height / 2,
            width: dimensions.width,
            height: dimensions.height,
            cornerRadius: warm ? 18 : 7,
            ...common
        });
    }

    createSurfaceDetail(variant) {
        const colors = ElementFactory.colors;
        if (ElementFactory.themeId === 'loft') {
            const rails = new Konva.Group({name: 'table-detail', listening: false});
            const box = this.createSurface(variant).getSelfRect();
            const curved = ['round-4', 'round-6', 'oval-dressed'].includes(variant);
            for (let x = -box.width / 2 + 16; x < box.width / 2 - 6; x += 16) {
                const half = box.height / 2 * (curved ? Math.sqrt(1 - (2 * x / box.width) ** 2) : 1) - 5;
                rails.add(new Konva.Line({points: [x, -half, x, half], stroke: colors.tableDetail, strokeWidth: 2}));
            }
            return rails;
        }
        if (ElementFactory.themeId === 'warm-amber') {
            const detail = new Konva.Group({name: 'table-detail', listening: false});
            const common = {stroke: colors.tableDetail, strokeWidth: 2, listening: false};
            if (variant === 'circle' || variant === 'round-4' || variant === 'round-6') {
                detail.add(new Konva.Circle({radius: 37, ...common}));
            } else if (variant === 'oval' || variant === 'oval-dressed') {
                detail.add(new Konva.Ellipse({radiusX: 59, radiusY: 34, ...common}));
            } else {
                const dimensions = this.getDimensions(variant);
                detail.add(new Konva.Rect({
                    x: -dimensions.width / 2 + 11, y: -dimensions.height / 2 + 11,
                    width: dimensions.width - 22, height: dimensions.height - 22,
                    cornerRadius: 10, ...common
                }));
            }
            detail.add(new Konva.Circle({radius: 7, fill: colors.cushion,
                stroke: colors.tableEdge, strokeWidth: 1.5, listening: false}));
            return detail;
        }
        const common = {
            name: 'table-detail',
            stroke: colors.border,
            strokeWidth: 1.5,
            listening: false
        };

        if (variant === 'circle' || variant === 'round-4' || variant === 'round-6') {
            return new Konva.Circle({radius: 41, ...common});
        }
        if (variant === 'oval' || variant === 'oval-dressed') {
            return new Konva.Ellipse({radiusX: 63, radiusY: 38, ...common});
        }

        const dimensions = this.getDimensions(variant);
        return new Konva.Rect({
            x: -dimensions.width / 2 + 7,
            y: -dimensions.height / 2 + 7,
            width: dimensions.width - 14,
            height: dimensions.height - 14,
            cornerRadius: 4,
            ...common
        });
    }

    getDimensions(variant) {
        const dimensions = {
            square: {width: 90, height: 90},
            rectangle: {width: 140, height: 90},
            'square-dressed': {width: 90, height: 90},
            'rectangle-dressed': {width: 140, height: 80},
            banquet: {width: 150, height: 100}
        };
        return dimensions[variant] || dimensions.square;
    }

    addSeats(group, variant) {
        const positions = [];
        if (variant === 'round-4' || variant === 'round-6' || variant === 'oval-dressed') {
            const count = variant === 'round-4' ? 4 : 6;
            const radiusX = variant === 'oval-dressed' ? 90 : 68;
            const radiusY = variant === 'oval-dressed' ? 65 : 68;
            for (let index = 0; index < count; index++) {
                const angle = index * Math.PI * 2 / count;
                positions.push([
                    Math.sin(angle) * radiusX,
                    -Math.cos(angle) * radiusY,
                    index * 360 / count
                ]);
            }
        } else {
            const dimensions = this.getDimensions(variant);
            const halfWidth = dimensions.width / 2;
            const halfHeight = dimensions.height / 2;
            positions.push([0, -halfHeight - 18, 0], [0, halfHeight + 18, 180]);
            const sideRows = variant === 'banquet' ? [-30, 0, 30]
                : variant === 'square-dressed' ? [0] : [-22, 22];
            for (const y of sideRows) {
                positions.push([-halfWidth - 18, y, -90], [halfWidth + 18, y, 90]);
            }
        }

        positions.forEach(([x, y, rotation]) => group.add(this.createSeat(x, y, rotation)));
    }

    createSeat(x, y, rotation) {
        const seat = new Konva.Group({x, y, rotation, scaleX: 0.58, scaleY: 0.58});
        const chair = ElementFactory.create('chair');
        Array.from(chair.getChildren()).forEach(part => part.moveTo(seat));
        chair.destroy();
        return seat;
    }
}
