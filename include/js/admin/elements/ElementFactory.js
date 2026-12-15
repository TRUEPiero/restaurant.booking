class ElementFactory {
    static themeId = BookingMapThemes.defaultThemeId;
    static colors = BookingMapThemes.getTheme(BookingMapThemes.defaultThemeId).colors;

    static t(key) {
        return (window.RestaurantBookingEditorMessages || {})[key] || key;
    }

    static useTheme(themeId) {
        this.themeId = themeId;
        this.colors = BookingMapThemes.getTheme(themeId).colors;
    }

    static create(type, options = {}) {
        if (type === 'table') {
            return new Table(options).create();
        }

        const attrs = {
            x: 200,
            y: 200,
            draggable: true,
            ...options,
            objectType: type
        };

        const group = new Konva.Group(attrs);
        const colors = this.colors;

        const rectangle = (x, y, width, height, fill, radius = 4, extra = {}) =>
            new Konva.Rect({
                x, y, width, height,
                fill,
                cornerRadius: radius,
                stroke: colors.surfaceStroke,
                strokeWidth: 2,
                ...extra
            });

        const circle = (x, y, radius, fill, extra = {}) =>
            new Konva.Circle({
                x, y, radius, fill,
                stroke: colors.surfaceStroke,
                strokeWidth: 2,
                ...extra
            });

        const line = (points, stroke = colors.muted, strokeWidth = 2, extra = {}) =>
            new Konva.Line({
                points,
                stroke,
                strokeWidth,
                lineCap: 'round',
                lineJoin: 'round',
                ...extra
            });

        const text = (value, x, y, width, fontSize = 14, extra = {}) =>
            new Konva.Text({
                x, y, width,
                text: value,
                fontSize,
                fontFamily: 'Arial',
                align: 'center',
                fill: colors.text,
                ...extra
            });

        if (type === 'chair' && ['scandi', 'loft'].includes(this.themeId)) {
            const loft = this.themeId === 'loft';
            group.add(rectangle(-23, -18, 46, 42, colors.upholstery, loft ? 5 : 18));
            group.add(rectangle(-26, -28, 52, 13, colors.tableTop, loft ? 2 : 7));
            if (loft) {
                for (const x of [-24, 19]) group.add(rectangle(x, -25, 5, 42, colors.dark, 2));
            } else {
                group.add(new Konva.Ellipse({radiusX: 16, radiusY: 13, y: 4, fill: colors.cushion}));
            }
            return group;
        }
        if (this.themeId === 'warm-amber'
            && this.addWarmElement(group, type, attrs, rectangle, circle, line, text, colors)) {
            return group;
        }

        switch (type) {
            case 'transition':
                group.add(rectangle(-36, -24, 72, 48, colors.surface, 12, {
                    stroke: colors.surfaceStroke,
                    strokeWidth: 3
                }));
                group.add(line([-14, 0, 14, 0, 5, -9, 14, 0, 5, 9], colors.dark, 3));
                group.add(text(attrs.name || this.t('NEW_TRANSITION'), -70, 87, 140, 14, {
                    fontStyle: 'bold'
                }));
                break;
            case 'wall':
                group.add(rectangle(
                    -80, -10, 160, 20,
                    colors.wall, 1,
                    {stroke: colors.wallStroke}
                ));

                group.add(line(
                    [-76, -5, 76, -5],
                    colors.wallDetail, 1.5
                ));

                break;

            case 'partition':
                group.add(rectangle(
                    -80, -6, 160, 12,
                    colors.light, 2,
                    {stroke: colors.muted}
                ));

                for (let x = -40; x <= 40; x += 40) {
                    group.add(line([x, -6, x, 6], colors.muted, 1.5));
                }

                break;

            case 'door':
            case 'exit':
                // Дверной проём
                group.add(rectangle(-50, -6, 10, 12, colors.wall, 1));
                group.add(rectangle(40, -6, 10, 12, colors.wall, 1));

                // Дверное полотно
                group.add(rectangle(
                    -43, -80, 6, 80,
                    colors.upholstery, 1
                ));

                // Дуга открывания
                group.add(new Konva.Path({
                    data: 'M -40 -80 A 80 80 0 0 1 40 0',
                    stroke: colors.muted,
                    strokeWidth: 1.5,
                    dash: [5, 4]
                }));

                // Петля и ручка
                group.add(circle(-40, 0, 3, colors.dark));
                group.add(line([-40, -70, -30, -70], colors.dark, 2.5));

                if (type === 'exit') {
                    group.add(rectangle(
                        -24, -45, 48, 22,
                        colors.light, 4
                    ));

                    group.add(text(ElementFactory.t('MAP_LABEL_EXIT'), -24, -40, 48, 12, {
                        localizationKey: 'MAP_LABEL_EXIT',
                        fontStyle: 'bold'
                    }));
                }

                break;

            case 'window':
                group.add(rectangle(
                    -75, -9, 150, 18,
                    colors.glass, 1,
                    {stroke: colors.glassStroke}
                ));

                group.add(line(
                    [-75, 0, 75, 0],
                    colors.glassStroke, 1.5
                ));

                for (let x = -25; x <= 25; x += 50) {
                    group.add(line(
                        [x, -9, x, 9],
                        colors.glassStroke, 2
                    ));
                }

                group.add(line([-70, -5, 70, -5], '#ffffff', 1.5));

                break;

            case 'stairs':
                group.add(rectangle(
                    -60, -50, 120, 100,
                    colors.surface, 2
                ));

                // Ступени
                for (let y = -40; y <= 40; y += 10) {
                    group.add(line(
                        [-59, y, 59, y],
                        colors.border, 1.5
                    ));
                }

                // Направление движения
                group.add(line([0, 35, 0, -35], colors.dark, 2.5));
                group.add(new Konva.Line({
                    points: [-8, -27, 0, -35, 8, -27],
                    closed: true,
                    fill: colors.dark,
                    stroke: colors.dark,
                    strokeWidth: 1
                }));

                break;

            case 'bar':
                // Корпус барной стойки
                group.add(rectangle(
                    -78, -35, 156, 70,
                    colors.surface, 7
                ));

                // Рабочая поверхность
                group.add(rectangle(
                    -70, -29, 140, 57,
                    colors.cushion, 4,
                    {stroke: colors.border, strokeWidth: 1}
                ));

                // Бокалы
                [-23, 23].forEach(x => {
                    group.add(new Konva.Line({
                        points: [
                            x - 10, -19,
                            x + 10, -19,
                            x, -4
                        ],
                        closed: true,
                        stroke: colors.dark,
                        strokeWidth: 2.5,
                        lineJoin: 'round'
                    }));

                    group.add(line(
                        [x, -4, x, 9],
                        colors.dark, 2.5
                    ));

                    group.add(line(
                        [x - 8, 9, x + 8, 9],
                        colors.dark, 2.5
                    ));
                });

                // Передняя часть стойки
                group.add(rectangle(
                    -84, 15, 168, 27,
                    colors.light, 5
                ));

                group.add(text(ElementFactory.t('MAP_LABEL_BAR'), -84, 22, 168, 14, {
                    localizationKey: 'MAP_LABEL_BAR',
                    fontStyle: 'bold',
                    letterSpacing: 5
                }));

                // Барные стулья
                [-50, 0, 50].forEach(x => {
                    group.add(circle(
                        x, 61, 13,
                        colors.surface,
                        {stroke: colors.muted}
                    ));

                    group.add(circle(
                        x, 61, 9,
                        colors.upholstery,
                        {stroke: colors.border, strokeWidth: 1}
                    ));
                });

                break;

            case 'hostess':
                // Корпус стойки
                group.add(rectangle(
                    -36, -37, 72, 74,
                    colors.surface, 9
                ));

                // Рабочая поверхность
                group.add(rectangle(
                    -31, -32, 62, 64,
                    colors.cushion, 5,
                    {stroke: colors.border, strokeWidth: 1}
                ));

                // Планшет
                group.add(rectangle(
                    -18, -25, 36, 40,
                    colors.dark, 4
                ));

                // Экран планшета
                group.add(rectangle(
                    -14, -21, 28, 30,
                    colors.light, 2,
                    {strokeEnabled: false}
                ));

                // Список бронирований
                for (let y = -15; y <= -1; y += 7) {
                    group.add(line(
                        [-9, y, -7, y + 2, -3, y - 2],
                        colors.surfaceStroke, 1.5
                    ));

                    group.add(line(
                        [1, y, 9, y],
                        colors.muted, 1.5
                    ));
                }

                group.add(circle(
                    0, 12, 1.5,
                    colors.border,
                    {strokeEnabled: false}
                ));

                group.add(text(ElementFactory.t('MAP_LABEL_HOST'), -36, 22, 72, 11, {
                    localizationKey: 'MAP_LABEL_HOST',
                    fontStyle: 'bold',
                    letterSpacing: 2
                }));

                break;

            case 'plant':
                // Горшок
                group.add(circle(
                    0, 0, 34,
                    colors.surface,
                    {stroke: colors.muted}
                ));

                group.add(circle(
                    0, 0, 28,
                    colors.cushion,
                    {stroke: colors.border, strokeWidth: 1}
                ));

                // Листья растения
                for (let i = 0; i < 6; i++) {
                    const angle = i * Math.PI / 3;

                    group.add(new Konva.Ellipse({
                        x: Math.sin(angle) * 13,
                        y: -Math.cos(angle) * 13,
                        radiusX: 10,
                        radiusY: 19,
                        rotation: i * 60,
                        fill: colors.plant,
                        stroke: colors.plantStroke,
                        strokeWidth: 1.5
                    }));
                }

                group.add(circle(
                    0, 0, 7,
                    colors.plantStroke,
                    {strokeEnabled: false}
                ));

                break;

            case 'speaker':
                // Корпус акустической колонки
                group.add(rectangle(
                    -28, -42, 56, 84,
                    colors.dark, 7
                ));

                // Передняя панель
                group.add(rectangle(
                    -23, -37, 46, 74,
                    colors.upholstery, 5
                ));

                // Верхний динамик
                group.add(circle(
                    0, -14, 11,
                    colors.surface
                ));

                group.add(circle(
                    0, -14, 5,
                    colors.muted,
                    {strokeWidth: 1}
                ));

                // Нижний динамик
                group.add(circle(
                    0, 16, 17,
                    colors.surface
                ));

                group.add(circle(
                    0, 16, 12,
                    colors.light,
                    {stroke: colors.border, strokeWidth: 1}
                ));

                group.add(circle(
                    0, 16, 6,
                    colors.muted,
                    {strokeWidth: 1}
                ));

                // Индикатор питания
                group.add(circle(
                    0, -32, 2,
                    '#ffffff',
                    {strokeEnabled: false}
                ));

                break;

            case 'label':
                group.add(text(
                    attrs.text || this.t('NEW_LABEL'),
                    -100, -12, 200, 22,
                    {fontStyle: 'normal'}
                ));

                break;

            case 'chair':
            case 'armchair':
            case 'sofa':
            case 'corner-sofa':
            case 'bar-stool':
                this.addFurniture(
                    group,
                    type,
                    rectangle,
                    circle,
                    line,
                    colors
                );

                break;

            default:
                throw new Error(this.t('UNKNOWN_OBJECT').replace('%s', type));
        }

        return group;
    }

    static addWarmElement(group, type, attrs, rectangle, circle, line, text, colors) {
        switch (type) {
            case 'wall':
                group.add(rectangle(-80, -12, 160, 24, colors.wall, 3, {stroke: colors.wallStroke, strokeWidth: 3}));
                group.add(line([-76, -6, 76, -6], colors.wallDetail, 2));
                group.add(line([-76, 6, 76, 6], colors.wallDetail, 2));
                return true;

            case 'partition':
                group.add(rectangle(-80, -9, 160, 18, colors.wall, 3, {stroke: colors.wallStroke}));
                for (let x = -65; x <= 65; x += 22) {
                    group.add(line([x, -7, x, 7], colors.wallDetail, 2));
                }
                return true;

            case 'door':
            case 'exit':
                group.add(rectangle(-50, -6, 12, 12, colors.wall, 2));
                group.add(rectangle(38, -6, 12, 12, colors.wall, 2));
                group.add(rectangle(-39, -70, 8, 70, colors.wall, 3, {stroke: colors.wallStroke}));
                group.add(line([-37, -60, -37, -10], colors.wallDetail, 2));
                group.add(new Konva.Path({
                    data: 'M -38 -70 A 70 70 0 0 1 32 0',
                    stroke: colors.muted, strokeWidth: 2, dash: [6, 4]
                }));
                group.add(circle(-37, -12, 4, colors.tableTop, {stroke: colors.tableEdge}));
                if (type === 'exit') {
                    group.add(rectangle(-22, -39, 44, 20, colors.cushion, 5, {stroke: colors.border}));
                    group.add(text(ElementFactory.t('MAP_LABEL_EXIT'), -22, -35, 44, 11, {
                        fontStyle: 'bold', localizationKey: 'MAP_LABEL_EXIT'
                    }));
                }
                return true;

            case 'window':
                group.add(rectangle(-76, -12, 152, 24, colors.wall, 3, {stroke: colors.wallStroke}));
                group.add(rectangle(-70, -8, 140, 16, colors.glass, 2, {stroke: colors.glassStroke}));
                [-35, 0, 35].forEach(x => group.add(line([x, -8, x, 8], colors.wallDetail, 2)));
                return true;

            case 'stairs':
                group.add(rectangle(-60, -50, 120, 100, colors.light, 7, {stroke: colors.wallStroke}));
                for (let y = -38; y <= 38; y += 12) {
                    group.add(line([-53, y, 53, y], colors.wallDetail, 3));
                }
                return true;

            case 'bar':
                group.add(rectangle(-82, -38, 164, 80, colors.wall, 14, {stroke: colors.wallStroke, strokeWidth: 3}));
                group.add(rectangle(-74, -32, 148, 55, colors.tableTop, 11,
                    {stroke: colors.tableEdge, strokeWidth: 3}));
                group.add(rectangle(-76, 16, 152, 22, colors.upholstery, 5, {stroke: colors.wallStroke}));
                for (let x = -62; x <= 62; x += 20) {
                    group.add(line([x, 20, x, 35], colors.wallDetail, 1.5));
                }
                group.add(text(ElementFactory.t('MAP_LABEL_BAR'), -35, -13, 70, 18, {
                    fontStyle: 'bold', localizationKey: 'MAP_LABEL_BAR'
                }));
                [-50, 0, 50].forEach(x => {
                    group.add(circle(x, 65, 16, colors.wall, {stroke: colors.tableEdge}));
                    group.add(circle(x, 65, 11, colors.upholstery, {stroke: colors.tableDetail}));
                });
                return true;

            case 'hostess':
                group.add(new Konva.Ellipse({radiusX: 44, radiusY: 37, fill: colors.wall,
                    stroke: colors.wallStroke, strokeWidth: 3}));
                group.add(new Konva.Ellipse({radiusX: 36, radiusY: 29, fill: colors.tableTop,
                    stroke: colors.tableEdge, strokeWidth: 2}));
                group.add(rectangle(-15, -20, 30, 30, colors.dark, 4, {stroke: colors.wallStroke}));
                group.add(rectangle(-11, -16, 22, 21, colors.cushion, 2, {stroke: colors.border}));
                group.add(line([-24, 21, 24, 21], colors.tableEdge, 2));
                return true;

            case 'plant':
                group.add(rectangle(-31, -31, 62, 62, colors.wall, 12,
                    {stroke: colors.wallStroke, strokeWidth: 3}));
                group.add(rectangle(-25, -25, 50, 50, colors.cushion, 9, {stroke: colors.border}));
                [[0, -13], [-13, 0], [13, 0], [-8, 12], [8, 12]].forEach(([x, y]) => {
                    group.add(new Konva.Ellipse({x, y, radiusX: 10, radiusY: 16,
                        rotation: x * 2, fill: colors.plant, stroke: colors.plantStroke, strokeWidth: 2}));
                });
                group.add(circle(0, 2, 5, colors.plantStroke, {strokeWidth: 1}));
                return true;

            case 'speaker':
                group.add(rectangle(-30, -44, 60, 88, colors.wall, 8,
                    {stroke: colors.wallStroke, strokeWidth: 3}));
                group.add(rectangle(-23, -37, 46, 74, colors.light, 5, {stroke: colors.tableEdge}));
                group.add(circle(0, -16, 11, colors.tableTop, {stroke: colors.tableEdge}));
                group.add(circle(0, 17, 18, colors.upholstery, {stroke: colors.tableEdge}));
                group.add(circle(0, 17, 9, colors.wall, {stroke: colors.wallStroke}));
                return true;

            case 'label':
                group.add(text(attrs.text || this.t('NEW_LABEL'), -100, -15, 200, 22, {fontStyle: 'bold'}));
                group.add(line([-42, 13, 42, 13], colors.tableEdge, 2));
                return true;

            case 'chair':
            case 'armchair':
            case 'sofa':
            case 'corner-sofa':
            case 'bar-stool':
                this.addWarmFurniture(group, type, rectangle, circle, line, colors);
                return true;

            default:
                return false;
        }
    }

    static addWarmFurniture(group, type, rectangle, circle, line, colors) {
        if (type === 'bar-stool') {
            group.add(circle(0, 0, 28, colors.wall, {stroke: colors.wallStroke, strokeWidth: 3}));
            group.add(rectangle(-18, -18, 36, 36, colors.upholstery, 10,
                {stroke: colors.tableDetail, strokeWidth: 2}));
            group.add(line([-11, 0, 11, 0], colors.tableDetail, 2));
            return;
        }

        if (type === 'chair') {
            group.add(rectangle(-24, -23, 48, 47, colors.wall, 10,
                {stroke: colors.wallStroke, strokeWidth: 3}));
            group.add(rectangle(-19, -4, 38, 25, colors.upholstery, 8,
                {stroke: colors.tableDetail, strokeWidth: 2}));
            group.add(rectangle(-18, -19, 36, 13, colors.cushion, 6,
                {stroke: colors.border, strokeWidth: 1.5}));
            return;
        }

        const corner = type === 'corner-sofa';
        const sofa = type === 'sofa' || corner;
        const width = sofa ? 156 : 74;
        const left = -width / 2;
        const seats = sofa ? 3 : 1;
        group.add(rectangle(left, -38, width, 78, colors.wall, 14,
            {stroke: colors.wallStroke, strokeWidth: 3}));
        group.add(rectangle(left + 8, -31, width - 16, 62, colors.upholstery, 11,
            {stroke: colors.tableDetail, strokeWidth: 2}));
        const cushionWidth = (width - 30) / seats;
        for (let index = 0; index < seats; index++) {
            const x = left + 15 + cushionWidth * index;
            group.add(rectangle(x + 2, -3, cushionWidth - 4, 29, colors.cushion, 7,
                {stroke: colors.border, strokeWidth: 1.5}));
            group.add(circle(x + cushionWidth / 2, -20, 2.5, colors.tableDetail, {strokeWidth: 1}));
        }
        group.add(line([left + 11, -29, left + width - 11, -29], colors.tableEdge, 2));
        if (corner) {
            group.add(rectangle(width / 2 - 48, 28, 48, 57, colors.wall, 11,
                {stroke: colors.wallStroke, strokeWidth: 3}));
            group.add(rectangle(width / 2 - 41, 32, 34, 46, colors.upholstery, 8,
                {stroke: colors.tableDetail, strokeWidth: 2}));
        }
    }

    static addFurniture(group, type, rectangle, circle, line, colors) {
        if (type === 'bar-stool') {
            // Внешний контур
            group.add(circle(
                0, 0, 28,
                colors.surface,
                {stroke: colors.muted}
            ));

            // Сиденье
            group.add(circle(
                0, 0, 22,
                colors.upholstery,
                {stroke: colors.border, strokeWidth: 1.5}
            ));

            group.add(circle(
                0, 0, 18,
                colors.cushion,
                {strokeEnabled: false}
            ));

            return;
        }

        if (type === 'chair') {
            // Сиденье
            group.add(rectangle(
                -22, -12, 44, 36,
                colors.surface, 10,
                {stroke: colors.muted}
            ));

            // Закруглённая спинка
            group.add(new Konva.Path({
                data: [
                    'M -26 6',
                    'V -16',
                    'Q -26 -32 -10 -32',
                    'H 10',
                    'Q 26 -32 26 -16',
                    'V 6',
                    'H 18',
                    'V -16',
                    'Q 18 -22 10 -22',
                    'H -10',
                    'Q -18 -22 -18 -16',
                    'V 6',
                    'Z'
                ].join(' '),
                fill: colors.upholstery,
                stroke: colors.muted,
                strokeWidth: 2,
                lineJoin: 'round'
            }));

            return;
        }

        const isSofa = type === 'sofa' || type === 'corner-sofa';
        const isCorner = type === 'corner-sofa';

        const width = isSofa ? 150 : 70;
        const height = 72;

        const x = -width / 2;
        const y = -height / 2;

        const seats = isSofa ? 3 : 1;
        const padding = 15;
        const gap = 4;

        const seatWidth = width - padding * 2;
        const cushionWidth = (seatWidth - gap * (seats - 1)) / seats;

        // Основание мебели
        group.add(rectangle(
            x, y, width, height,
            colors.surface, 12,
            {stroke: colors.muted}
        ));

        // Подушки сидений
        for (let i = 0; i < seats; i++) {
            const cushionX = x + padding + i * (cushionWidth + gap);

            group.add(rectangle(
                cushionX, y + 18,
                cushionWidth, height - 23,
                colors.cushion, 7,
                {
                    stroke: colors.border,
                    strokeWidth: 1.5
                }
            ));
        }

        // Спинка
        group.add(rectangle(
            x, y - 3, width, 16,
            colors.upholstery, 7,
            {stroke: colors.muted}
        ));

        // Левый подлокотник
        group.add(rectangle(
            x - 3, y + 9, 15, height - 9,
            colors.upholstery, 6,
            {stroke: colors.muted}
        ));

        if (!isCorner) {
            // Правый подлокотник
            group.add(rectangle(
                x + width - 12, y + 9,
                15, height - 9,
                colors.upholstery, 6,
                {stroke: colors.muted}
            ));
        }

        if (isCorner) {
            // Дополнительная угловая секция
            group.add(rectangle(
                width / 2 - 48, 24,
                48, 65,
                colors.surface, 8,
                {stroke: colors.muted}
            ));

            // Подушка угловой секции
            group.add(rectangle(
                width / 2 - 43, 29,
                31, 54,
                colors.cushion, 6,
                {
                    stroke: colors.border,
                    strokeWidth: 1.5
                }
            ));

            // Удлинённый подлокотник
            group.add(rectangle(
                width / 2 - 12, y + 9,
                15, 116,
                colors.upholstery, 6,
                {stroke: colors.muted}
            ));
        }
    }
}
