const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const context = vm.createContext({window: {}, Element: class {}});
const editor = {};
for (const part of ['scene', 'commands', 'selection', 'room']) {
    const file = path.join(__dirname, '../include/js/admin/editor', part + '.js');
    vm.runInContext(fs.readFileSync(file, 'utf8'), context, {filename: file});
}
for (const methods of Object.values(context.window)) {
    for (const [name, method] of Object.entries(methods)) {
        assert.equal(editor[name], undefined, name);
        editor[name] = method;
    }
}
const point = editor.snapFromPoint({x: 0, y: 0}, {x: 3, y: 4});
assert(Math.abs(point.x - point.y) < 1e-8);
assert(Math.abs(Math.hypot(point.x, point.y) - 5) < 1e-8);
const calls = [];
Object.assign(editor, {
    selectedNodes: [{}], selectedCorner: 0, currentNode: {getAttr: () => 'room'},
    setRotationSnapping: enabled => calls.push(enabled),
    removeRoomVertex: () => calls.push('corner'),
    copySelection: () => calls.push('copy'),
    pasteSelection: () => calls.push('paste'),
});
for (const key of ['Delete', 'c', 'v']) {
    editor.handleKeyDown({key, ctrlKey: key !== 'Delete', preventDefault() {}});
}
assert.deepEqual(calls, [false, 'corner', true, 'copy', true, 'paste']);

let state = 'initial';
Object.assign(editor, {
    snapshots: [], historyIndex: -1, serializeMap: () => state,
    form: {querySelector: () => null}
});
for (state of ['initial', 'paste', 'paste', 'room']) editor.recordHistory();
assert.equal(editor.historyLast, 2);
editor.historyIndex = 1;
state = 'rotation';
editor.recordHistory();
assert.deepEqual(editor.snapshots.map(entry => entry.map), ['initial', 'paste', 'rotation']);
const input = new context.Element();
input.closest = () => true;
editor.handleKeyDown({key: 'z', code: 'KeyZ', ctrlKey: true, target: input});
assert.equal(editor.historyIndex, 2);

function item(x, group) {
    return {
        x, getAttr: key => key === 'groupId' ? group : null,
        getClientRect() { return {x: this.x, y: 0, width: 10, height: 8}; },
        move(delta) { this.x += delta.x; }
    };
}
const nodes = [item(10, 'a'), item(30, 'a'), item(70)];
Object.assign(editor, {
    selectedNodes: nodes, selectionCount: 3, snapEnabled: true,
    transformer: {forceUpdate() {}}, layer: {batchDraw() {}}
});
editor.alignSelection('LEFT');
assert.deepEqual(nodes.map(node => node.x), [10, 30, 10]);
editor.snapSelection();
assert.equal(editor.boundsOf(nodes).CENTER_X, 24);
assert.equal(nodes[1].x - nodes[0].x, 20);
editor.selectionLocked = true;
editor.alignSelection('RIGHT');
assert.equal(nodes[2].x, nodes[0].x);
