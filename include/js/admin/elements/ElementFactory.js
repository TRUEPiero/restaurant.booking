class ElementFactory {
    static create(type, options = {}) {
        if (type === 'table') {
            return new Table(options).create();
        }

        const attrs = {x: 200, y: 200, draggable: true, ...options, objectType: type};
        const group = new Konva.Group(attrs);
        const dark = '#647d77';
        const light = '#aab9b5';
        const rectangle = (x, y, width, height, fill, radius = 4) =>
            new Konva.Rect({x, y, width, height, fill, cornerRadius: radius, stroke: dark, strokeWidth: 2});

        switch (type) {
            case 'wall':
                group.add(rectangle(-80, -9, 160, 18, '#515b59', 0));
                break;
            case 'column':
                group.add(new Konva.Circle({radius: 34, fill: '#8f9b98', stroke: '#515b59', strokeWidth: 3}));
                group.add(new Konva.Circle({radius: 25, fill: '#b7c1bd', stroke: '#647d77', strokeWidth: 2}));
                break;
            case 'partition':
                group.add(rectangle(-80, -5, 160, 10, '#889a95', 0));
                break;
            case 'door':
            case 'exit':
                group.add(rectangle(-45, -5, 90, 10, dark, 0));
                group.add(new Konva.Line({points: [-45, 0, -45, 70, 25, 70], stroke: '#6c9b84', strokeWidth: 3}));
                break;
            case 'window':
                group.add(rectangle(-75, -7, 150, 14, '#9ed3de', 0));
                group.add(new Konva.Line({points: [0, -7, 0, 7], stroke: dark, strokeWidth: 3}));
                break;
            case 'stairs':
                group.add(rectangle(-60, -50, 120, 100, '#e1e6e2', 0));
                for (let y = -40; y <= 40; y += 20) {
                    group.add(new Konva.Line({points: [-60, y, 60, y], stroke: dark, strokeWidth: 2}));
                }
                break;
            case 'bar':
                group.add(rectangle(-75, -25, 150, 50, '#879a94', 12));
                group.add(rectangle(-70, -25, 140, 12, '#5e756d', 6));
                break;
            case 'hostess':
                group.add(rectangle(-55, -28, 110, 56, '#8faaa1', 12));
                group.add(new Konva.Text({x: -40, y: -10, width: 80, text: 'HOST', align: 'center', fontSize: 16, fill: '#273d35'}));
                break;
            case 'plant':
                group.add(new Konva.Circle({radius: 37, fill: '#6f9d79', stroke: '#526f5c', strokeWidth: 3}));
                group.add(new Konva.Circle({x: -12, y: -8, radius: 16, fill: '#90bc8c'}));
                group.add(new Konva.Circle({x: 14, y: 8, radius: 15, fill: '#4e825d'}));
                break;
            case 'label':
                group.add(new Konva.Text({text: attrs.text || 'Надпись', fontSize: 22, fill: '#33413e', width: 150, align: 'center'}));
                break;
            case 'chair':
            case 'armchair':
            case 'sofa':
            case 'corner-sofa':
            case 'bar-stool':
                this.addFurniture(group, type, rectangle, light, dark);
                break;
            default:
                throw new Error(`Неизвестный тип объекта: ${type}`);
        }
        return group;
    }

    static addFurniture(group, type, rectangle, light, dark) {
        if (type === 'bar-stool') {
            group.add(new Konva.Circle({radius: 28, fill: light, stroke: dark, strokeWidth: 3}));
            group.add(new Konva.Circle({radius: 19, stroke: dark, strokeWidth: 1}));
            return;
        }
        const wide = type === 'sofa' || type === 'corner-sofa';
        const width = wide ? 120 : 62;
        group.add(rectangle(-width / 2, -32, width, 64, light, 14));
        group.add(rectangle(-width / 2, -37, width, 13, dark, 7));
        if (type !== 'chair') {
            group.add(rectangle(-width / 2 - 6, -26, 12, 50, dark, 6));
            group.add(rectangle(width / 2 - 6, -26, 12, 50, dark, 6));
        }
        if (type === 'corner-sofa') {
            group.add(rectangle(24, 17, 55, 54, light, 8));
            group.add(rectangle(68, 17, 12, 54, dark, 6));
        }
    }
}
