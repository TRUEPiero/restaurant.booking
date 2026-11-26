(function () {
    'use strict';

    function start() {
        const host = document.getElementById('hall-map-editor');
        const input = document.getElementById('hall-map-data');
        const form = document.getElementById('post_form');
        if (!host || !input || !form) {
            return;
        }

        const documentData = JSON.parse(input.value);
        const details = new Map();
        documentData.objects.filter(object => object.type.startsWith('table-'))
            .forEach(object => details.set(object.key, {
                tableId: object.tableId,
                name: object.name,
                capacity: object.capacity,
                active: object.active
            }));

        const toolbar = document.createElement('div');
        toolbar.className = 'hall-editor-toolbar';
        const list = document.createElement('div');
        list.className = 'hall-editor-properties';
        const frame = document.createElement('iframe');
        frame.className = 'hall-editor-frame';
        frame.title = 'Редактор карты зала';
        frame.src = host.dataset.editorUrl;
        frame.style.width = '100%';
        frame.style.height = '600px';
        const origin = new URL(frame.src, location.href).origin;
        const status = document.createElement('p');
        status.className = 'hall-editor-status';
        status.textContent = 'Загрузка редактора…';
        host.append(toolbar, frame, list, status);

        let ready = false;
        let saving = false;
        let exportTimer = null;
        let snapshot = documentData;
        let submitter = null;

        const tools = [
            ['room', 'Помещение'],
            ['entrance', 'Вход'],
            ['window', 'Окно'],
            ['partition', 'Перегородка'],
            ['interior', 'Интерьер'],
            ['table-round', 'Круглый стол'],
            ['table-square', 'Квадратный стол'],
            ['table-rectangle', 'Прямоугольный стол']
        ];
        const geometry = {
            room: [600, 400], entrance: [80, 18], window: [100, 12],
            partition: [150, 12], interior: [70, 70],
            'table-round': [70, 70], 'table-square': [70, 70],
            'table-rectangle': [110, 60]
        };
        const styles = {
            room: 'rounded=0;fillColor=none;strokeColor=#596579;strokeWidth=3;',
            entrance: 'rounded=0;fillColor=#b7e4c7;strokeColor=#40916c;',
            window: 'rounded=0;fillColor=#a8dadc;strokeColor=#457b9d;',
            partition: 'rounded=0;fillColor=#9aa5b1;strokeColor=#596579;',
            interior: 'rounded=1;fillColor=#e9c46a;strokeColor=#b38636;',
            'table-round': 'shape=ellipse;fillColor=#f4a261;strokeColor=#a55e24;',
            'table-square': 'rounded=0;fillColor=#f4a261;strokeColor=#a55e24;',
            'table-rectangle': 'rounded=0;fillColor=#f4a261;strokeColor=#a55e24;'
        };

        function key() {
            return 'rb-' + Math.random().toString(36).slice(2, 12)
                + Date.now().toString(36);
        }

        function message(action) {
            frame.contentWindow.postMessage(JSON.stringify(action), origin);
        }

        function xmlFor(objects) {
            const xml = document.implementation.createDocument('', 'mxGraphModel');
            const root = xml.createElement('root');
            xml.documentElement.appendChild(root);
            for (const [id, parent] of [['0', null], ['1', '0']]) {
                const cell = xml.createElement('mxCell');
                cell.setAttribute('id', id);
                if (parent) cell.setAttribute('parent', parent);
                root.appendChild(cell);
            }
            for (const object of objects) {
                const wrapper = xml.createElement('object');
                wrapper.setAttribute('id', object.key);
                wrapper.setAttribute('label', object.type.startsWith('table-')
                    ? object.name : tools.find(item => item[0] === object.type)[1]);
                wrapper.setAttribute('rbType', object.type);
                wrapper.setAttribute('rbKey', object.key);
                const cell = xml.createElement('mxCell');
                cell.setAttribute('style', styles[object.type]);
                cell.setAttribute('vertex', '1');
                cell.setAttribute('parent', '1');
                const shape = xml.createElement('mxGeometry');
                for (const field of ['x', 'y', 'width', 'height']) {
                    shape.setAttribute(field, String(object[field]));
                }
                shape.setAttribute('as', 'geometry');
                cell.appendChild(shape);
                wrapper.appendChild(cell);
                root.appendChild(wrapper);
            }
            return new XMLSerializer().serializeToString(xml);
        }

        function readXml(value) {
            const xml = new DOMParser().parseFromString(value, 'application/xml');
            if (xml.querySelector('parsererror') || !xml.querySelector('mxGraphModel > root')) {
                throw new Error('Редактор вернул некорректную карту.');
            }
            if (xml.querySelector('root > mxCell[vertex="1"], root > mxCell[edge="1"]')) {
                throw new Error('На карте есть неподдерживаемая фигура. Удалите её перед сохранением.');
            }
            const seen = new Set();
            const objects = [];
            for (const wrapper of xml.querySelectorAll('root > object, root > UserObject')) {
                const type = wrapper.getAttribute('rbType');
                if (!styles[type]) {
                    throw new Error('На карте есть неподдерживаемая фигура. Удалите её перед сохранением.');
                }
                const shape = wrapper.querySelector('mxGeometry');
                if (!shape) continue;
                let objectKey = wrapper.getAttribute('id') || wrapper.getAttribute('rbKey');
                if (!objectKey || !/^[a-zA-Z0-9_-]{1,64}$/.test(objectKey)
                    || seen.has(objectKey)) objectKey = key();
                seen.add(objectKey);
                const object = {key: objectKey, type};
                for (const field of ['x', 'y', 'width', 'height']) {
                    object[field] = Number(shape.getAttribute(field));
                }
                if (type.startsWith('table-')) {
                    const saved = details.get(objectKey) || {};
                    object.tableId = saved.tableId || null;
                    object.name = saved.name || wrapper.getAttribute('label') || 'Новый стол';
                    object.capacity = Number(saved.capacity) || 2;
                    object.active = saved.active !== false;
                    details.set(objectKey, {
                        tableId: object.tableId, name: object.name,
                        capacity: object.capacity, active: object.active
                    });
                }
                objects.push(object);
            }
            return {version: 1, objects};
        }

        function renderProperties() {
            list.replaceChildren();
            const heading = document.createElement('h3');
            heading.textContent = 'Столы';
            list.appendChild(heading);
            const tables = snapshot.objects.filter(object => object.type.startsWith('table-'));
            if (!tables.length) {
                const empty = document.createElement('p');
                empty.textContent = 'Добавьте стол на карте.';
                list.appendChild(empty);
            }
            for (const table of tables) {
                const fieldset = document.createElement('fieldset');
                const legend = document.createElement('legend');
                legend.textContent = table.name + (table.tableId ? ' #' + table.tableId : ' (новый)');
                fieldset.appendChild(legend);
                for (const [field, label, type] of [
                    ['name', 'Название', 'text'],
                    ['capacity', 'Мест', 'number'],
                    ['active', 'Активен', 'checkbox']
                ]) {
                    const row = document.createElement('label');
                    row.textContent = label + ' ';
                    const control = document.createElement('input');
                    control.type = type;
                    if (type === 'checkbox') control.checked = table.active;
                    else control.value = table[field];
                    if (field === 'capacity') { control.min = '1'; control.max = '100'; }
                    control.addEventListener('change', () => {
                        table[field] = type === 'checkbox' ? control.checked
                            : type === 'number' ? Number(control.value) : control.value;
                        details.set(table.key, {
                            tableId: table.tableId, name: table.name,
                            capacity: table.capacity, active: table.active
                        });
                        if (field === 'name') legend.textContent = table.name;
                    });
                    row.appendChild(control);
                    fieldset.appendChild(row);
                }
                list.appendChild(fieldset);
            }
        }

        for (const [type, label] of tools) {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = label;
            button.addEventListener('click', () => {
                if (!ready) return;
                const [width, height] = geometry[type];
                const count = snapshot.objects.length;
                const object = {
                    key: key(), type,
                    x: Math.min(80 + (count % 7) * 80, 1000 - width),
                    y: Math.min(80 + (count % 5) * 60, 700 - height),
                    width, height
                };
                if (type.startsWith('table-')) {
                    Object.assign(object, {
                        tableId: null, name: 'Новый стол', capacity: 2, active: true
                    });
                    details.set(object.key, {
                        tableId: null, name: object.name,
                        capacity: object.capacity, active: true
                    });
                }
                message({action: 'merge', xml: xmlFor([object])});
            });
            toolbar.appendChild(button);
        }

        function receive(event) {
            if (event.origin !== origin || event.source !== frame.contentWindow) return;
            let payload;
            try { payload = JSON.parse(event.data); } catch (error) { return; }
            if (payload.event === 'init') {
                message({action: 'load', xml: xmlFor(documentData.objects), autosave: 1,
                    noSaveBtn: 1, noExitBtn: 1});
            } else if (payload.event === 'load') {
                ready = true;
                status.textContent = 'Добавляйте объекты кнопками над картой. Стандартные фигуры draw.io в плане зала не сохраняются.';
                renderProperties();
            } else if (payload.event === 'autosave' && payload.xml) {
                try {
                    snapshot = readXml(payload.xml);
                    renderProperties();
                } catch (error) {
                    status.textContent = error.message;
                }
            } else if (payload.event === 'merge') {
                if (payload.error) {
                    status.textContent = 'Не удалось добавить объект: ' + payload.error;
                } else {
                    message({action: 'export', format: 'xml'});
                }
            } else if (payload.event === 'export' && saving) {
                clearTimeout(exportTimer);
                try {
                    snapshot = readXml(payload.xml || payload.data);
                    input.value = JSON.stringify(snapshot);
                    if (submitter && submitter.name) {
                        const field = document.createElement('input');
                        field.type = 'hidden';
                        field.name = submitter.name;
                        field.value = submitter.value;
                        form.appendChild(field);
                    }
                    form.submit();
                } catch (error) {
                    saving = false;
                    status.textContent = error.message;
                }
            } else if (payload.event === 'export' && payload.xml) {
                try {
                    snapshot = readXml(payload.xml);
                    renderProperties();
                } catch (error) {
                    status.textContent = error.message;
                }
            }
        }
        window.addEventListener('message', receive);

        form.addEventListener('submit', event => {
            if (form.elements.action.value === 'delete') return;
            event.preventDefault();
            if (!ready || saving) return;
            submitter = event.submitter;
            saving = true;
            status.textContent = 'Сохраняем карту…';
            message({action: 'export', format: 'xml'});
            exportTimer = setTimeout(() => {
                saving = false;
                status.textContent = 'Редактор не ответил. Повторите сохранение.';
            }, 10000);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
