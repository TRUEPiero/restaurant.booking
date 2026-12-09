(function () {
    'use strict';

    const themes = {
        'quiet-olive': {
            colors: {
                surface: '#ffffff', surfaceStroke: '#617c6e', dark: '#53665b',
                light: '#dce5df', muted: '#82968a', border: '#b0beb4',
                cushion: '#f3f6f3', upholstery: '#c6d1ca', wall: '#66776e', wallDetail: '#a9b7ae',
                wallStroke: '#4d6155', glass: '#e0f0f3', glassStroke: '#86a4af',
                plant: '#bfd2c1', plantStroke: '#829c86', text: '#53665b',
                tableTop: '#ffffff', tableEdge: '#617c6e', tableDetail: '#b0beb4'
            },
            room: {fill: '#dce5df', stroke: '#617c6e', strokeWidth: 6, opacity: 0.9}
        },
        'warm-amber': {
            colors: {
                surface: '#fff7eb', surfaceStroke: '#8a6249', dark: '#5b4038',
                light: '#e8d5bd', muted: '#a67b61', border: '#c9a987',
                cushion: '#f7e8d7', upholstery: '#c88365', wall: '#715649', wallDetail: '#b8997d',
                wallStroke: '#4c382f', glass: '#d9eef1', glassStroke: '#7ea7ac',
                plant: '#9cb79a', plantStroke: '#617f66', text: '#5b4038',
                tableTop: '#d8aa75', tableEdge: '#76503d', tableDetail: '#fff2db'
            },
            room: {fill: '#ebdcc7', stroke: '#765643', strokeWidth: 10, opacity: 1}
        }
    };
    const backgrounds = {
        'olive-mist': ['#f4f7f1', '#dae6d8'],
        'warm-sand': ['#fbf6ed', '#e9d9c3'],
        'light-slate': ['#f2f7f9', '#d8e5ea']
    };

    window.BookingMapThemes = {
        defaultThemeId: 'quiet-olive',
        themes,
        backgrounds,
        getTheme(id) { return themes[id] || themes[this.defaultThemeId]; },
        getBackground(id) { return backgrounds[id] || null; }
    };
})();
