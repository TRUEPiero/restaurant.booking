class Table extends BaseElement {
     create() {
        return new Konva.Circle({
            name: 'table',
            objectType: 'table',
            radius: 50,
            fill: '#ddd',
            stroke: '#333',
            strokeWidth: 0,
            ...this.options
        });
    }
}