class BaseElement {
    constructor(options = {}) {
        this.options = {
            x: 200,
            y: 200,
            draggable: true,
            ...options
        };
    }

    create() {
        throw new Error('Метод create() должен быть реализован');
    }
}