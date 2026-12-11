const t = key => (window.RestaurantBookingEditorMessages || {})[key] || key;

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
        throw new Error(t('CREATE_NOT_IMPLEMENTED'));
    }
}
