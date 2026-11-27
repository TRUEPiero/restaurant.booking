class RectangleTable extends BaseElement {
     create() {
        return new Konva.Rect({
            name: 'table',
            objectType: 'rectangleTable',
            cornerRadius: 5,
            width: 100,
            height: 50,
            fill: '#ddd',
            stroke: '#333',
            strokeWidth: 0,
            ...this.options
        });
    }
}