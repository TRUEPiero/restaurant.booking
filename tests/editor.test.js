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
