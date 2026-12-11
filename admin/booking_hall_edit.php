<?php

use Bitrix\Main\Loader;
use Restaurant\Booking\HallService;
use Restaurant\Booking\Repo\HallRepositoryTable;

require_once $_SERVER['DOCUMENT_ROOT']
    . '/bitrix/modules/main/include/prolog_admin_before.php';

\CJSCore::RegisterExt('restaurant_booking_vue', [
    'js' => '/local/js/restaurant.booking/vue.min.js',
]);
\CJSCore::RegisterExt('restaurant_booking_konva', [
    'js' => '/local/js/restaurant.booking/konva.min.js',
]);
\CJSCore::RegisterExt('restaurant_booking_elements', [
    'js' => [
        '/local/js/restaurant.booking/admin/elements/BaseElements.js',
        '/local/js/restaurant.booking/admin/map-themes.js?v=' . filemtime(__DIR__ . '/../include/js/admin/map-themes.js'),
        '/local/js/restaurant.booking/admin/elements/Table.js',
        '/local/js/restaurant.booking/admin/elements/ElementFactory.js?v=' . filemtime(__DIR__ . '/../include/js/admin/elements/ElementFactory.js'),
    ],
    'rel' => [
        'restaurant_booking_konva',
    ],
]);

\CJSCore::RegisterExt('restaurant_booking_editor', [
    'js' => [
        '/local/js/restaurant.booking/admin/map-background.js?v=' . filemtime(__DIR__ . '/../include/js/admin/map-background.js'),
        '/local/js/restaurant.booking/admin/map-editor.js?v=' . filemtime(__DIR__ . '/../include/js/admin/map-editor.js'),
    ],
    'css' => '/local/css/restaurant.booking/admin/map-editor.css',
    'rel' => [
        'restaurant_booking_vue',
        'restaurant_booking_elements',
    ],
]);

\CJSCore::Init(['restaurant_booking_editor']);
CJSCore::Init(['translit']);

IncludeModuleLangFile(__FILE__);

if (!$USER->IsAdmin() || !Loader::includeModule('restaurant.booking')) {
    $APPLICATION->AuthForm('Доступ запрещён');
}

$ID = (int)($_REQUEST['ID'] ?? 0);
$message = null;
$bVarsFromForm = false;

// Вкладки
$aTabs = [
    [
        'DIV' => 'edit1',
        'TAB' => 'Основное',
        'ICON' => 'main_user_edit',
        'TITLE' => 'Основные параметры зала',
    ],
    [
        'DIV' => 'edit2',
        'TAB' => 'Карта зала',
        'ICON' => 'main_user_edit',
        'TITLE' => 'Карта зала',
    ],
];

$tabControl = new CAdminTabControl('tabControl', $aTabs);


// ******************************************************************** //
//                           УДАЛЕНИЕ                                   //
// ******************************************************************** //

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'delete'
    && $ID > 0
    && check_bitrix_sessid()
) {
    $result = HallRepositoryTable::delete($ID);

    if ($result->isSuccess()) {
        LocalRedirect(
            'booking_hall_list.php?lang=' . LANGUAGE_ID
        );
    }

    $message = new CAdminMessage([
        'MESSAGE' => 'Ошибка удаления',
        'DETAILS' => implode('; ', $result->getErrorMessages()),
        'TYPE' => 'ERROR',
    ]);
}


// ******************************************************************** //
//                          СОХРАНЕНИЕ                                  //
// ******************************************************************** //

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') !== 'delete'
) {
    $arFields = [
        'CODE' => trim($_POST['CODE'] ?? ''),
        'NAME' => trim($_POST['NAME'] ?? ''),
        'MAP' => trim($_POST['MAP'] ?? ''),
        'ACTIVE' => ($_POST['ACTIVE'] ?? 'N') === 'Y' ? 'Y' : 'N',
    ];
    try {
        if (!check_bitrix_sessid()) {
            throw new \DomainException('Сессия истекла. Обновите страницу.');
        }
        $ID = HallService::save($ID, $arFields, $arFields['MAP'], $_FILES['BACKGROUND_IMAGE'] ?? []);

        if (!empty($_POST['apply'])) {
            LocalRedirect(
                'booking_hall_edit.php?ID=' . $ID
                . '&mess=ok&lang=' . LANGUAGE_ID
                . '&' . $tabControl->ActiveTabParam()
            );
        } else {
            LocalRedirect(
                'booking_hall_list.php?lang=' . LANGUAGE_ID
            );
        }

    } catch (\Throwable $e) {
        $message = new CAdminMessage([
            'MESSAGE' => 'Ошибка сохранения',
            'DETAILS' => $e instanceof \DomainException ? $e->getMessage() : 'Не удалось сохранить зал и карту.',
            'TYPE' => 'ERROR',
        ]);

        $bVarsFromForm = true;
    }
}


// ******************************************************************** //
//                       ПОДГОТОВКА ДАННЫХ                              //
// ******************************************************************** //

$data = [
    'CODE' => '',
    'NAME' => '',
    'MAP' => '',
    'ACTIVE' => 'Y',
];

if ($ID > 0) {
    $row = HallRepositoryTable::getById($ID)->fetch();

    if ($row) {
        $data = array_merge($data, $row);
    } else {
        LocalRedirect(
            'booking_hall_list.php?lang=' . LANGUAGE_ID
        );
    }
}

if ($bVarsFromForm) {
    $data = array_merge($data, $arFields);
}

$mapSettings = json_decode((string)$data['MAP'], true);
$backgroundId = (int)($mapSettings['attrs']['background']['imageId'] ?? 0);
$backgroundUrl = $backgroundId > 0 ? (string)\CFile::GetPath($backgroundId) : '';


// ******************************************************************** //
//                           ЗАГОЛОВОК                                  //
// ******************************************************************** //

$APPLICATION->SetTitle(
    $ID > 0
        ? 'Редактирование зала #' . $ID
        : 'Добавление зала'
);

require $_SERVER['DOCUMENT_ROOT']
    . '/bitrix/modules/main/include/prolog_admin_after.php';


// ******************************************************************** //
//                         КОНТЕКСТНОЕ МЕНЮ                             //
// ******************************************************************** //

$aMenu = [
    [
        'TEXT' => 'Список залов',
        'TITLE' => 'Список залов',
        'LINK' => 'booking_hall_list.php?lang=' . LANGUAGE_ID,
        'ICON' => 'btn_list',
    ],
];

if ($ID > 0) {
    $aMenu[] = ['SEPARATOR' => 'Y'];

    $aMenu[] = [
        'TEXT' => 'Добавить зал',
        'TITLE' => 'Добавить зал',
        'LINK' => 'booking_hall_edit.php?lang=' . LANGUAGE_ID,
        'ICON' => 'btn_new',
    ];

    $aMenu[] = [
        'TEXT' => 'Удалить зал',
        'TITLE' => 'Удалить зал',
        'LINK' => 'javascript:deleteHall();',
        'ICON' => 'btn_delete',
    ];
}

$context = new CAdminContextMenu($aMenu);
$context->Show();


// ******************************************************************** //
//                            СООБЩЕНИЯ                                //
// ******************************************************************** //

if (($_REQUEST['mess'] ?? '') === 'ok' && $ID > 0) {
    CAdminMessage::ShowMessage([
        'MESSAGE' => 'Зал успешно сохранён',
        'TYPE' => 'OK',
    ]);
}

if ($message) {
    echo $message->Show();
}

?>

<form
    method="POST"
    enctype="multipart/form-data"
    action="<?= htmlspecialcharsbx($APPLICATION->GetCurPage()) ?>"
    name="post_form"
    id="post_form"
>

    <?= bitrix_sessid_post() ?>

    <input type="hidden" name="ID" value="<?= $ID ?>">
    <input type="hidden" name="lang" value="<?= LANGUAGE_ID ?>">
    <input type="hidden" name="action" value="">

    <?php $tabControl->Begin(); ?>


    <!-- ************************************************************ -->
    <!--                    ВКЛАДКА: ОСНОВНОЕ                        -->
    <!-- ************************************************************ -->

    <?php $tabControl->BeginNextTab(); ?>

    <?php if ($ID > 0): ?>
        <tr>
            <td width="40%">ID:</td>
            <td width="60%"><?= $ID ?></td>
        </tr>
    <?php endif; ?>

    <tr>
        <td width="40%">Активность:</td>
        <td width="60%">
            <input
                type="checkbox"
                name="ACTIVE"
                value="Y"
                <?= $data['ACTIVE'] === 'Y' ? 'checked' : '' ?>
            >
        </td>
    </tr>

    <tr>
        <td>Символьный код:</td>
        <td>
            <input
                id="CODE"
                type="text"
                name="CODE"
                value="<?= htmlspecialcharsbx($data["CODE"]) ?>"
                size="50"
            >
            <input type="hidden" name="LINKED" id="linked_state" value="Y">
            <img 
                id="code_link" 
                title="Генерация кода из названия" 
                class="linked" 
                src="/bitrix/themes/.default/icons/iblock/link.gif" 
            >
        </td>
    </tr>

    <tr>
        <td>Название:</td>
        <td>
            <input
                id="NAME"
                type="text"
                name="NAME"
                value="<?= htmlspecialcharsbx($data['NAME']) ?>"
                size="50"
            >
            <img 
                id="name_link" 
                title="Генерация кода из названия" 
                class="linked" 
                src="/bitrix/themes/.default/icons/iblock/link.gif" 
            >
        </td>
    </tr>


    <!-- ************************************************************ -->
    <!--                    ВКЛАДКА: КАРТА ЗАЛА                      -->
    <!-- ************************************************************ -->

    <?php $tabControl->BeginNextTab(); ?>

    <tr>
        <td colspan="2">
            <textarea
                name="MAP"
                hidden
            ><?= htmlspecialcharsbx($data['MAP']) ?></textarea>

            <div id="restaurant-editor" class="hall-editor" :class="{'hall-editor--palette-collapsed': paletteCollapsed, 'hall-editor--settings-collapsed': settingsCollapsed}" data-background-url="<?= htmlspecialcharsbx($backgroundUrl) ?>" data-hall-id="<?= $ID ?>" data-combine-halls="<?= htmlspecialcharsbx(\Restaurant\Booking\BookingSettings::get()['COMBINE_HALLS']) ?>" data-halls="<?= htmlspecialcharsbx(json_encode(array_map(static function ($hall) { return ['id' => (int)$hall['ID'], 'name' => $hall['NAME'], 'map' => $hall['MAP'], 'active' => $hall['ACTIVE']]; }, \Restaurant\Booking\HallService::getWithTables()), JSON_UNESCAPED_UNICODE)) ?>">
                <div class="hall-editor__palette">
                    <button type="button" class="hall-editor__panel-toggle" :aria-expanded="String(!paletteCollapsed)" aria-controls="hall-editor-palette-content" @click="paletteCollapsed = !paletteCollapsed" :title="paletteCollapsed ? 'Развернуть элементы' : 'Свернуть элементы'">
                        <span v-show="!paletteCollapsed">Элементы</span><span aria-hidden="true">{{ paletteCollapsed ? '›' : '‹' }}</span>
                    </button>
                    <div v-show="!paletteCollapsed" id="hall-editor-palette-content" class="hall-editor__panel-content">
                    <h3>Столы</h3>
                    <button type="button" @click="addElement('table')">Стол</button>

                    <h3>Мебель</h3>
                    <button type="button" @click="addElement('chair')">Стул</button>
                    <button type="button" @click="addElement('bar')">Барная стойка</button>
                    <button type="button" @click="addElement('hostess')">Стойка хостеса</button>
                    <button type="button" @click="addElement('plant')">Растение</button>

                    <h3>Помещение</h3>
                    <button type="button" v-if="!drawingRoom" @click="startRoom">Нарисовать зал</button>
                    <button type="button" v-if="drawingRoom" @click="finishRoom">Завершить контур</button>
                    <button type="button" v-if="drawingRoom" @click="cancelRoom">Отмена</button>
                    <button type="button" @click="addElement('wall')">Стена</button>
                    <!-- <button type="button" @click="addElement('column')">Колонка</button> -->
                    <button type="button" @click="addElement('speaker')">Колонка</button>
                    <button type="button" @click="addElement('partition')">Перегородка</button>
                    <button type="button" @click="addElement('stairs')">Лестница</button>
                    <button type="button" @click="addElement('door')">Дверь</button>
                    <button v-if="combineHalls" type="button" @click="addElement('transition')"><?= htmlspecialcharsbx(GetMessage('RB_EDITOR_TRANSITION')) ?></button>
                    <button type="button" @click="addElement('window')">Окно</button>
                    <button type="button" @click="addElement('label')">Надпись</button>
                    </div>
                </div>

                <div class="hall-editor__canvas">
                    <div class="hall-editor__view-controls">
                        <button type="button" @click="zoomBy(1.2)" aria-label="Приблизить карту">+</button>
                        <button type="button" @click="zoomBy(1 / 1.2)" aria-label="Отдалить карту">−</button>
                        <button type="button" @click="centerMap" aria-label="Отцентровать карту" title="Отцентровать карту">
                            <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">
                                <circle cx="12" cy="12" r="5" fill="none" stroke="currentColor" stroke-width="2"/>
                                <path d="M12 1v5m0 12v5M1 12h5m12 0h5" fill="none" stroke="currentColor" stroke-width="2"/>
                            </svg>
                        </button>
                    </div>
                    <div id="canvas"></div>
                </div>

                <div class="hall-editor__settings">
                    <button type="button" class="hall-editor__panel-toggle" :aria-expanded="String(!settingsCollapsed)" aria-controls="hall-editor-settings-content" @click="settingsCollapsed = !settingsCollapsed" :title="settingsCollapsed ? 'Развернуть настройки' : 'Свернуть настройки'">
                        <span v-show="!settingsCollapsed">Настройки</span><span aria-hidden="true">{{ settingsCollapsed ? '‹' : '›' }}</span>
                    </button>
                    <div v-show="!settingsCollapsed" id="hall-editor-settings-content" class="hall-editor__panel-content">
                    <div v-show="!selectionCount" class="hall-editor__background-settings">
                        <label><?= htmlspecialcharsbx(GetMessage('RB_EDITOR_ELEMENT_THEME')) ?>
                            <select v-model="themeId" @change="onThemeChange">
                                <option value="quiet-olive"><?= htmlspecialcharsbx(GetMessage('RB_EDITOR_THEME_QUIET_OLIVE')) ?></option>
                                <option value="warm-amber"><?= htmlspecialcharsbx(GetMessage('RB_EDITOR_THEME_WARM_AMBER')) ?></option>
                            </select>
                        </label>
                        <h3>Фон зала</h3>
                        <label>Тип фона
                            <select v-model="background.kind" @change="renderBackground">
                                <option value="color">Цвет</option>
                                <option value="grid">Сетка</option>
                                <option value="tiles">Плитка</option>
                                <option value="image">Изображение</option>
                                <option value="theme"><?= htmlspecialcharsbx(GetMessage('RB_EDITOR_BACKGROUND_THEME')) ?></option>
                            </select>
                        </label>
                        <label v-if="background.kind === 'theme'"><?= htmlspecialcharsbx(GetMessage('RB_EDITOR_BACKGROUND_PRESET')) ?>
                            <select v-model="background.presetId" @change="renderBackground">
                                <option value="olive-mist"><?= htmlspecialcharsbx(GetMessage('RB_EDITOR_PRESET_OLIVE_MIST')) ?></option>
                                <option value="warm-sand"><?= htmlspecialcharsbx(GetMessage('RB_EDITOR_PRESET_WARM_SAND')) ?></option>
                                <option value="light-slate"><?= htmlspecialcharsbx(GetMessage('RB_EDITOR_PRESET_LIGHT_SLATE')) ?></option>
                            </select>
                        </label>
                        <label>Цвет <input type="color" v-model="background.color" @input="renderBackground"></label>
                        <label>Изображение <input type="file" name="BACKGROUND_IMAGE" accept="image/png,image/jpeg,image/webp" @change="onBackgroundFile"></label>
                    </div>

                    <div v-if="selectionCount > 1" class="hall-editor__selection-actions">
                        <h3>Выбрано элементов: {{ selectionCount }}</h3>
                        <button type="button" @click="removeSelected">Удалить выбранные</button>
                    </div>
                    <template v-if="selected">
                        <h3>Объект</h3>
                        <p v-if="selected.tableId">Стол №{{ selected.tableId }}</p>
                        <label v-if="selected.objectType === 'table'">Название
                            <input type="text" v-model="selected.name" @input="changeProperty('name', selected.name)">
                        </label>
                        <label v-if="selected.objectType === 'table'">Вид стола
                            <select v-model="selected.variant" @change="changeVariant(selected.variant)">
                                <option v-for="variant in tableVariants" :key="variant.value" :value="variant.value">{{ variant.label }}</option>
                            </select>
                        </label>
                        <label v-if="['chair', 'armchair', 'sofa', 'corner-sofa', 'bar-stool'].includes(selected.objectType)">Вид сиденья
                            <select v-model="selected.variant" @change="changeVariant(selected.variant)">
                                <option v-for="variant in seatVariants" :key="variant.value" :value="variant.value">{{ variant.label }}</option>
                            </select>
                        </label>
                        <label v-if="selected.objectType === 'table'">Вместимость
                            <input type="number" min="1" max="100" v-model.number="selected.capacity" @input="changeProperty('capacity', selected.capacity)">
                        </label>
                        <label v-if="selected.objectType === 'table'">Активен
                            <input type="checkbox" v-model="selected.active" @change="changeProperty('active', selected.active)">
                        </label>
                        <label v-if="selected.objectType === 'label'">Текст
                            <input type="text" v-model="selected.text" @input="changeProperty('text', selected.text)">
                        </label>
                        <template v-if="selected.objectType === 'transition'">
                            <label><?= htmlspecialcharsbx(GetMessage('RB_EDITOR_TARGET_HALL')) ?>
                                <select v-model.number="selected.targetHallId" @change="changeProperty('targetHallId', selected.targetHallId)">
                                    <option :value="0"><?= htmlspecialcharsbx(GetMessage('RB_EDITOR_CHOOSE_HALL')) ?></option>
                                    <option v-for="hall in targetHalls" :key="hall.id" :value="hall.id">{{ hall.name }}</option>
                                </select>
                            </label>
                            <label><?= htmlspecialcharsbx(GetMessage('RB_EDITOR_TRANSITION_LABEL')) ?>
                                <input type="text" v-model="selected.name" @input="changeProperty('name', selected.name)">
                            </label>
                            <p v-if="selected.targetHallId && !hasReciprocalTransition(selected.targetHallId)"><?= htmlspecialcharsbx(GetMessage('RB_EDITOR_TRANSITION_UNPAIRED')) ?></p>
                        </template>
                        <label v-if="selected.objectType === 'room'">Цвет зала
                            <input type="color" v-model="selected.fill" @input="changeProperty('fill', selected.fill)">
                        </label>
                        <label v-if="selected.objectType === 'room'">Цвет границы
                            <input type="color" v-model="selected.stroke" @input="changeProperty('stroke', selected.stroke)">
                        </label>
                        <label v-if="selected.objectType === 'room'">Ширина границы: {{ selected.strokeWidth }}
                            <input type="range" min="0" max="30" step="1" v-model.number="selected.strokeWidth" @input="changeProperty('strokeWidth', selected.strokeWidth)">
                        </label>
                        <label v-if="selected.objectType === 'room'">Прозрачность зала: {{ Math.round((1 - selected.opacity) * 100) }}%
                            <input type="range" min="0" max="1" step="0.05" v-model.number="selected.opacity" @input="changeProperty('opacity', selected.opacity)">
                        </label>
                        <label v-if="selected.objectType === 'room' && selectedCorner !== null">Скругление угла {{ selectedCorner + 1 }}
                            <input type="range" min="0" max="100" step="5" v-model.number="selectedCornerRadius" @input="setRoomCornerRadius(selectedCornerRadius)">
                        </label>
                        <button v-if="selected.objectType === 'room' && selectedCorner !== null" type="button" @click="removeRoomVertex">Удалить выбранный угол</button>
                        <p v-if="selected.objectType === 'room'">Дважды щёлкните по стороне, чтобы добавить угол. Выберите маркер угла, чтобы переместить, скруглить или удалить его кнопкой либо клавишей Delete.</p>
                        <button type="button" @click="removeSelected">Удалить объект</button>
                    </template>
                    <p v-if="error" class="hall-editor__error" role="alert">{{ error }}</p>
                    <p v-if="notice" class="hall-editor__notice" role="status">{{ notice }}</p>
                    </div>
                </div>
            </div>
        </td>
    </tr>


    <!-- ************************************************************ -->
    <!--                          КНОПКИ                             -->
    <!-- ************************************************************ -->

    <?php

    $tabControl->Buttons([
        'disabled' => false,
        'back_url' => 'booking_hall_list.php?lang=' . LANGUAGE_ID,
    ]);

    $tabControl->End();

    ?>

</form>

<script>
    function deleteHall() {
        if (!confirm('Вы действительно хотите удалить зал?')) {
            return;
        }

        const form = document.getElementById('post_form');

        form.elements['action'].value = 'delete';
        form.submit();
    }
</script>

<?php

$tabControl->ShowWarnings('post_form', $message);

require $_SERVER['DOCUMENT_ROOT']
    . '/bitrix/modules/main/include/epilog_admin.php';
