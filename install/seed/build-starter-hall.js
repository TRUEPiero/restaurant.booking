// Generates the editable Konva map from the same element definitions as the editor.
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const moduleRoot = path.resolve(__dirname, '../..');
const allowed = new Set([
    'x', 'y', 'data', 'width', 'height', 'radius', 'radiusX', 'radiusY', 'rotation',
    'scaleX', 'scaleY', 'offsetX', 'offsetY', 'skewX', 'skewY', 'points', 'fill',
    'stroke', 'strokeWidth', 'cornerRadius', 'opacity', 'visible', 'listening',
    'draggable', 'name', 'uuid', 'tableId', 'objectType', 'variant', 'capacity',
    'active', 'text', 'fontSize', 'fontFamily', 'fontStyle', 'align', 'verticalAlign',
    'padding', 'letterSpacing', 'lineCap', 'lineJoin', 'closed', 'dash', 'tension', 'background',
    'strokeEnabled',
    'roomVertices', 'cornerRadii', 'themeId'
]);

class Node {
    constructor(attrs = {}) {
        this.attrs = attrs;
        this.children = [];
        this.className = this.constructor.name;
    }
    add(child) { this.children.push(child); return this; }
    getChildren() { return this.children; }
    moveTo(parent) { parent.add(this); }
    destroy() { this.children = []; }
    setAttrs(attrs) { Object.assign(this.attrs, attrs); }
    toObject() {
        const attrs = Object.fromEntries(Object.entries(this.attrs).filter(([key]) => allowed.has(key)));
        const result = {className: this.className, attrs};
        if (this.children.length) {
            result.children = this.children.map(child => child.toObject());
        }
        return result;
    }
}
const Konva = Object.fromEntries(['Group', 'Circle', 'Rect', 'Ellipse', 'Line', 'Text', 'Path']
    .map(name => [name, {[name]: class extends Node {}}[name]]));
const context = vm.createContext({Konva, window: {}});
for (const file of ['map-themes.js', 'elements/BaseElements.js', 'elements/Table.js', 'elements/ElementFactory.js']) {
    const source = fs.readFileSync(path.join(moduleRoot, 'include/js/admin', file), 'utf8');
    vm.runInContext(source, context, {filename: file});
    if (file === 'map-themes.js') {
        context.BookingMapThemes = context.window.BookingMapThemes;
    }
}
const create = vm.runInContext('ElementFactory.create.bind(ElementFactory)', context);
const theme = context.window.BookingMapThemes.getTheme('quiet-olive');
const objects = [];
const roomPoints = [80, 80, 1520, 80, 1520, 920, 80, 920];
objects.push({className: 'Line', attrs: {
    points: roomPoints, roomVertices: roomPoints, cornerRadii: [0, 0, 0, 0],
    closed: true, draggable: true, objectType: 'room', uuid: 'starter-room', ...theme.room
}});

const placements = [];
let tableNumber = 0;
function place(type, x, y, details = {}) {
    const options = {x, y, draggable: true, uuid: `starter-${type}-${placements.length + 1}`, ...details};
    if (type === 'table') {
        tableNumber++;
        Object.assign(options, {tableId: 0, active: true, name: `@TABLE_${tableNumber}@`});
    }
    objects.push(create(type, options).toObject());
    placements.push({type, x, y, variant: options.variant, rotation: options.rotation || 0});
}

// Окна и вход стоят на контуре; мебель отделена проходами между зонами.
[300, 550, 800, 1050].forEach(x => place('window', x, 80));
place('window', 80, 390, {rotation: 90});
place('window', 80, 650, {rotation: 90});
place('window', 1520, 390, {rotation: 90});
place('exit', 800, 910);
place('hostess', 1020, 820);
place('label', 800, 150, {text: '@MAIN_HALL_LABEL@'});

// Барная зона и мягкая зона ожидания.
place('bar', 1300, 190);
place('bar-stool', 1260, 310);
place('bar-stool', 1360, 310);
place('partition', 1180, 430);
place('partition', 840, 705);
place('label', 420, 700, {text: '@LOUNGE_LABEL@'});
place('sofa', 280, 800);
place('armchair', 470, 810);
place('sofa', 620, 800);

[[140, 145], [1460, 145], [140, 860], [1450, 860], [910, 770]]
    .forEach(([x, y]) => place('plant', x, y));

// Столы сгруппированы по трём зонам; вокруг каждого остаётся место для стульев.
place('table', 245, 300, {variant: 'round-4', capacity: 4});
place('table', 475, 300, {variant: 'round-4', capacity: 4});
place('table', 745, 300, {variant: 'rectangle-dressed', capacity: 6});
place('table', 1050, 310, {variant: 'round-4', capacity: 4});
place('table', 260, 560, {variant: 'round-6', capacity: 6});
place('table', 500, 560, {variant: 'square-dressed', capacity: 4});
place('table', 765, 560, {variant: 'oval-dressed', capacity: 6});
place('table', 1050, 570, {variant: 'rectangle-dressed', capacity: 6});
place('table', 1320, 570, {variant: 'banquet', capacity: 8});
place('table', 1300, 790, {variant: 'round-4', capacity: 4});

const footprints = {
    window: [160, 20], exit: [100, 80], hostess: [80, 80],
    label: [200, 26], bar: [180, 120], 'bar-stool': [60, 60],
    partition: [170, 18], sofa: [160, 90], armchair: [90, 90],
    plant: [70, 70],
    'round-4': [180, 180], 'round-6': [200, 200],
    'square-dressed': [180, 180], 'rectangle-dressed': [230, 150],
    'oval-dressed': [220, 190], banquet: [250, 190]
};
const clearance = 12;
const boxes = placements.map(item => {
    const [baseWidth, baseHeight] = footprints[item.variant || item.type];
    const sideways = Math.abs(item.rotation % 180) === 90;
    const width = sideways ? baseHeight : baseWidth;
    const height = sideways ? baseWidth : baseHeight;
    const centerY = item.type === 'exit' ? item.y - height / 2 : item.y;
    return {name: `${item.type} (${item.x}, ${item.y})`,
        left: item.x - width / 2, right: item.x + width / 2,
        top: centerY - height / 2, bottom: centerY + height / 2};
});
boxes.forEach((box, index) => {
    boxes.slice(index + 1).forEach(other => {
        if (box.left < other.right + clearance && box.right + clearance > other.left
            && box.top < other.bottom + clearance && box.bottom + clearance > other.top) {
            throw new Error(`Objects overlap: ${box.name} and ${other.name}`);
        }
    });
});

const map = {
    className: 'Stage',
    attrs: {
        width: 1600, height: 1000, themeId: 'quiet-olive',
        background: {kind: 'theme', color: '#ffffff', imageId: 0, presetId: 'olive-mist'}
    },
    children: [{className: 'Layer', attrs: {}, children: objects}]
};
fs.writeFileSync(path.join(__dirname, 'starter-hall.json'), JSON.stringify(map, null, 2) + '\n');

objects.length = 0;
placements.length = 0;
tableNumber = 0;
const gardenRoom = [100, 90, 1450, 90, 1450, 800, 900, 800, 900, 930, 100, 930];
objects.push({className: 'Line', attrs: {
    points: gardenRoom, roomVertices: gardenRoom, cornerRadii: [0, 0, 0, 0, 0, 0],
    closed: true, draggable: true, objectType: 'room', uuid: 'garden-room', ...theme.room
}});

[300, 600, 900, 1200].forEach(x => place('window', x, 90));
place('window', 1450, 370, {rotation: 90});
place('window', 1450, 620, {rotation: 90});
place('exit', 500, 930);
place('hostess', 850, 780);
place('label', 780, 160, {text: '@GARDEN_HALL_LABEL@'});
place('plant', 180, 170);
place('plant', 1360, 170);
place('plant', 160, 780);
place('plant', 820, 900);

place('table', 350, 350, {variant: 'round-4', capacity: 4});
place('table', 650, 350, {variant: 'round-6', capacity: 6});
place('table', 950, 350, {variant: 'oval-dressed', capacity: 6});
place('table', 1250, 350, {variant: 'round-4', capacity: 4});
place('table', 350, 590, {variant: 'square-dressed', capacity: 4});
place('table', 650, 590, {variant: 'round-4', capacity: 4});
place('table', 950, 590, {variant: 'round-6', capacity: 6});
place('table', 1250, 590, {variant: 'rectangle-dressed', capacity: 6});
place('sofa', 300, 820);
place('sofa', 650, 820);
place('bar', 1260, 760);

const gardenBoxes = placements.map(item => {
    const [baseWidth, baseHeight] = footprints[item.variant || item.type];
    const sideways = Math.abs(item.rotation % 180) === 90;
    const width = sideways ? baseHeight : baseWidth;
    const height = sideways ? baseWidth : baseHeight;
    const centerY = item.type === 'exit' ? item.y - height / 2 : item.y;
    return {name: `${item.type} (${item.x}, ${item.y})`,
        left: item.x - width / 2, right: item.x + width / 2,
        top: centerY - height / 2, bottom: centerY + height / 2};
});
gardenBoxes.forEach((box, index) => {
    gardenBoxes.slice(index + 1).forEach(other => {
        if (box.left < other.right + clearance && box.right + clearance > other.left
            && box.top < other.bottom + clearance && box.bottom + clearance > other.top) {
            throw new Error(`Garden objects overlap: ${box.name} and ${other.name}`);
        }
    });
});

const gardenMap = {
    className: 'Stage',
    attrs: {
        width: 1600, height: 1000, themeId: 'quiet-olive',
        background: {kind: 'theme', color: '#ffffff', imageId: 0, presetId: 'light-slate'}
    },
    children: [{className: 'Layer', attrs: {}, children: objects}]
};
fs.writeFileSync(path.join(__dirname, 'starter-garden-hall.json'), JSON.stringify(gardenMap, null, 2) + '\n');
