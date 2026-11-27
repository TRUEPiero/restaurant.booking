class ElementFactory {
    static types = {
        // bar: ,
        // window: ,
        // exit: ,
        rectangleTable: RectangleTable,
        circleTable: CircleTable,
    }

    static create(type, options = {}) {
        const ElementClass = this.types[type];

        if (!ElementClass) {
            throw new Error(`Неизвестный тип объекта: ${type}`);
        }

        return new ElementClass(options).create();
    }
}