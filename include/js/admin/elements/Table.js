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
        const attrs = {...this.options, objectType: 'table', variant, capacity};

        if (variant === 'circle') {
            return new Konva.Circle({radius: 48, fill: '#69ad87', stroke: '#47735d', strokeWidth: 3, ...attrs});
        }
        if (variant === 'square' || variant === 'rectangle') {
            return new Konva.Rect({
                width: variant === 'square' ? 90 : 140,
                height: 90,
                cornerRadius: 5,
                fill: '#69ad87',
                stroke: '#47735d',
                strokeWidth: 3,
                ...attrs
            });
        }
        if (variant === 'oval') {
            return new Konva.Ellipse({radiusX: 70, radiusY: 45, fill: '#69ad87', stroke: '#47735d', strokeWidth: 3, ...attrs});
        }

        const group = new Konva.Group(attrs);
        group.add(this.createSurface(variant));
        this.addSeats(group, variant);
        return group;
    }

    createSurface(variant) {
        const common = {name: 'table-surface', fill: '#69ad87', stroke: '#47735d', strokeWidth: 3};
        if (variant === 'round-4' || variant === 'round-6') {
            return new Konva.Circle({radius: 48, ...common});
        }
        if (variant === 'oval-dressed') {
            return new Konva.Ellipse({radiusX: 70, radiusY: 45, ...common});
        }
        const dimensions = {
            'square-dressed': [90, 90],
            'rectangle-dressed': [140, 80],
            banquet: [150, 100]
        };
        const [width, height] = dimensions[variant] || dimensions['square-dressed'];
        return new Konva.Rect({x: -width / 2, y: -height / 2, width, height, cornerRadius: 7, ...common});
    }

    addSeats(group, variant) {
        const positions = [];
        if (variant === 'round-4' || variant === 'round-6' || variant === 'oval-dressed') {
            const count = variant === 'round-4' ? 4 : 6;
            const radiusX = variant === 'oval-dressed' ? 90 : 68;
            const radiusY = variant === 'oval-dressed' ? 65 : 68;
            for (let index = 0; index < count; index++) {
                const angle = (index * Math.PI * 2) / count;
                positions.push([Math.sin(angle) * radiusX, -Math.cos(angle) * radiusY, index * 360 / count]);
            }
        } else {
            const halfWidth = variant === 'square-dressed' ? 45 : 70;
            const halfHeight = variant === 'banquet' ? 50 : variant === 'square-dressed' ? 45 : 40;
            positions.push([0, -halfHeight - 18, 0], [0, halfHeight + 18, 180]);
            const sideRows = variant === 'banquet' ? [-30, 0, 30]
                : variant === 'square-dressed' ? [0] : [-22, 22];
            for (const y of sideRows) {
                positions.push([-halfWidth - 18, y, -90], [halfWidth + 18, y, 90]);
            }
        }
        positions.forEach(([x, y, rotation]) => {
            group.add(new Konva.Rect({
                x, y, width: 26, height: 26, offsetX: 13, offsetY: 13, rotation,
                cornerRadius: 7, fill: '#a8c5b5', stroke: '#47735d', strokeWidth: 2
            }));
        });
    }
}
