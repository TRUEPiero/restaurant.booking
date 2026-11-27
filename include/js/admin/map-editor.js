BX.ready(function () {
    new Vue({
        el: '#restaurant-editor',

        data() {
            return {
                stage: null,
                layer: null,
                form: null,
                newTables: [],
                // activeElement: null,
                activeUUID: null,
            }
        },

        mounted() {
            this.initEditor();
            this.loadProject();
            this.bindEditorEvents();

            this.form = document.getElementById('post_form');

            this.handleSubmit = () => {
                this.saveProjectToForm();
            };

            this.form.addEventListener('submit', this.handleSubmit);
        },

        computed: {
            activeElement() {
                if (!this.activeUUID) {
                    return null;
                }
                const element = this.layer.findOne((node) => {
                    return node.attrs.uuid === this.activeUUID;
                });
                return element.attrs;
            }
        },

        methods: {
            initEditor() {
                this.stage = new Konva.Stage({
                    container: 'canvas',
                    width: 1000,
                    height: 700
                });

                this.layer = new Konva.Layer();

                this.stage.add(this.layer);

                this.layer.draw();
            },

            /**
             * Сохранение JSON в textarea
             */
            saveProjectToForm() {
                document.querySelector('[name="MAP"]').value =
                    this.stage.toJSON();

                document.querySelector('[name="NEW_TABLES"]').value =
                    JSON.stringify(this.newTables);
                    
            },
            
            /**
             * Загрузка ранее сохранённой планировки
             */
            loadProject() {
                const textarea = document.querySelector(
                    'textarea[name="MAP"]'
                );

                if (!textarea || !textarea.value.trim()) {
                    return;
                }

                try {
                    const json = textarea.value;

                    this.stage.destroy();

                    this.stage = Konva.Node.create(
                        json,
                        document.getElementById('canvas')
                    );

                    this.layer = this.stage.findOne('Layer');

                    console.log('Планировка загружена');
                } catch (error) {
                    console.error('Ошибка загрузки планировки:', error);
                }
            },

            bindEditorEvents() {
                this.layer.on('mousedown click tap', (e) => {
                    this.activeUUID = e.target.attrs.uuid;
                });
            },

            addElement(shape, options = {}) {
                try {
                    const element = ElementFactory.create(shape, options);

                    this.layer.add(element);

                    return element;
                } catch (error) {
                    console.error(error.message);
                }
            },

            addTable(shape) {
                try {
                    const uuid = crypto.randomUUID();

                    const table = {
                        uuid,
                        tableId: 0,
                        name: '',
                        capacity: 1,
                        active: true
                    }
                    const element = this.addElement(shape, table);

                    if(element) {
                        this.newTables.push(table);
                        this.activeUUID = table.uuid;
                    }
                } catch (error) {
                    console.error('Ошибка создания столика:', error);
                }
            }
        },

        beforeDestroy() {
            if (this.stage) {
                this.stage.destroy();
            }
        }
    });
});