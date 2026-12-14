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
        '/local/js/restaurant.booking/map-labels.js?v=' . filemtime(__DIR__ . '/../include/js/map-labels.js'),
        '/local/js/restaurant.booking/admin/editor/scene.js?v=' . filemtime(__DIR__ . '/../include/js/admin/editor/scene.js'),
        '/local/js/restaurant.booking/admin/editor/selection.js?v=' . filemtime(__DIR__ . '/../include/js/admin/editor/selection.js'),
        '/local/js/restaurant.booking/admin/editor/room.js?v=' . filemtime(__DIR__ . '/../include/js/admin/editor/room.js'),
        '/local/js/restaurant.booking/admin/editor/commands.js?v=' . filemtime(__DIR__ . '/../include/js/admin/editor/commands.js'),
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
    $APPLICATION->AuthForm(GetMessage('RB_ACCESS_DENIED'));
}

$ID = (int)($_REQUEST['ID'] ?? 0);
$message = null;
$bVarsFromForm = false;

// Вкладки
$aTabs = [
    [
        'DIV' => 'edit1',
        'TAB' => GetMessage('RB_MAIN'),
        'ICON' => 'main_user_edit',
        'TITLE' => GetMessage('RB_HALL_PARAMETERS'),
    ],
    [
        'DIV' => 'edit2',
        'TAB' => GetMessage('RB_HALL_MAP'),
        'ICON' => 'main_user_edit',
        'TITLE' => GetMessage('RB_HALL_MAP'),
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
    $result = \Restaurant\Booking\PlacementService::change(true, $ID, null);

    if ($result->isSuccess()) {
        LocalRedirect(
            'booking_hall_list.php?lang=' . LANGUAGE_ID
        );
    }

    $message = new CAdminMessage([
        'MESSAGE' => GetMessage('RB_DELETE_ERROR'),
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
            throw new \DomainException(GetMessage('RB_SESSION_EXPIRED'));
        }
        $arFields['CONFIRM'] = (string)($_POST['placement_confirmation'] ?? '');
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
            'MESSAGE' => GetMessage('RB_SAVE_ERROR'),
            'DETAILS' => $e instanceof \DomainException ? $e->getMessage() : GetMessage('RB_HALL_SAVE_ERROR'),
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
$editorMessageKeys = [
    'TABLE_VARIANT_CIRCLE', 'TABLE_VARIANT_SQUARE', 'TABLE_VARIANT_RECTANGLE', 'TABLE_VARIANT_OVAL',
    'TABLE_VARIANT_ROUND_4', 'TABLE_VARIANT_ROUND_6', 'TABLE_VARIANT_SQUARE_DRESSED',
    'TABLE_VARIANT_RECTANGLE_DRESSED', 'TABLE_VARIANT_OVAL_DRESSED', 'TABLE_VARIANT_BANQUET',
    'SEAT_CHAIR', 'SEAT_ARMCHAIR', 'SEAT_SOFA', 'SEAT_CORNER_SOFA', 'SEAT_BAR_STOOL',
    'MAP_INVALID', 'MAP_LAYER_MISSING', 'MAP_OPEN_ERROR', 'ROOM_EXISTS', 'ROOM_TOO_MANY_CORNERS',
    'ROOM_TOO_FEW_CORNERS', 'NEW_TABLE', 'NEW_LABEL', 'NEW_TRANSITION', 'COPY_SELECTION_ERROR',
    'COPIED_ELEMENTS', 'PASTE_EMPTY', 'PASTED_ELEMENTS', 'IMAGE_INVALID', 'ROOM_INCOMPLETE',
    'UNKNOWN_OBJECT', 'CREATE_NOT_IMPLEMENTED', 'MAP_LABEL_EXIT', 'MAP_LABEL_BAR', 'MAP_LABEL_HOST',
];
$editorMessages = [];
foreach ($editorMessageKeys as $key) {
    $editorMessages[$key] = (string)GetMessage('RB_' . $key);
}


// ******************************************************************** //
//                           ЗАГОЛОВОК                                  //
// ******************************************************************** //

$APPLICATION->SetTitle(
    $ID > 0
        ? GetMessage('RB_EDIT_HALL') . ' #' . $ID
        : GetMessage('RB_ADD_HALL')
);

require $_SERVER['DOCUMENT_ROOT']
    . '/bitrix/modules/main/include/prolog_admin_after.php';


// ******************************************************************** //
//                         КОНТЕКСТНОЕ МЕНЮ                             //
// ******************************************************************** //

$aMenu = [
    [
        'TEXT' => GetMessage('RB_HALL_LIST'),
        'TITLE' => GetMessage('RB_HALL_LIST'),
        'LINK' => 'booking_hall_list.php?lang=' . LANGUAGE_ID,
        'ICON' => 'btn_list',
    ],
];

if ($ID > 0) {
    $aMenu[] = ['SEPARATOR' => 'Y'];

    $aMenu[] = [
        'TEXT' => GetMessage('RB_ADD_HALL'),
        'TITLE' => GetMessage('RB_ADD_HALL'),
        'LINK' => 'booking_hall_edit.php?lang=' . LANGUAGE_ID,
        'ICON' => 'btn_new',
    ];

    $aMenu[] = [
        'TEXT' => GetMessage('RB_DELETE_HALL'),
        'TITLE' => GetMessage('RB_DELETE_HALL'),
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
        'MESSAGE' => GetMessage('RB_HALL_SAVED'),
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
    <?php if ($confirmation = \Restaurant\Booking\PlacementService::confirmation()): ?>
        <label><input type="checkbox" name="placement_confirmation" value="<?= htmlspecialcharsbx($confirmation) ?>">
            <?= htmlspecialcharsbx(\Bitrix\Main\Localization\Loc::getMessage('RB_PLACEMENT_CONFIRM')) ?>
        </label>
    <?php endif ?>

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
        <td width="40%"><?= htmlspecialcharsbx(GetMessage('RB_ACTIVE')) ?>:</td>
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
        <td><?= htmlspecialcharsbx(GetMessage('RB_CODE')) ?>:</td>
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
                title="<?= htmlspecialcharsbx(GetMessage('RB_GENERATE_CODE')) ?>"
                class="linked" 
                src="/bitrix/themes/.default/icons/iblock/link.gif" 
            >
        </td>
    </tr>

    <tr>
        <td><?= htmlspecialcharsbx(GetMessage('RB_NAME')) ?>:</td>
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
                title="<?= htmlspecialcharsbx(GetMessage('RB_GENERATE_CODE')) ?>"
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

            <div id="restaurant-editor" class="hall-editor" :class="{'hall-editor--palette-collapsed': paletteCollapsed, 'hall-editor--settings-collapsed': settingsCollapsed}" data-background-url="<?= htmlspecialcharsbx($backgroundUrl) ?>" data-hall-id="<?= $ID ?>" data-combine-halls="<?= htmlspecialcharsbx(\Restaurant\Booking\BookingSettings::get()['COMBINE_HALLS']) ?>" data-halls="<?= htmlspecialcharsbx(json_encode(array_map(static function ($hall) { return ['id' => (int)$hall['ID'], 'name' => $hall['NAME'], 'map' => $hall['MAP'], 'active' => $hall['ACTIVE']]; }, \Restaurant\Booking\HallService::getWithTables()), JSON_UNESCAPED_UNICODE)) ?>" data-messages="<?= htmlspecialcharsbx(json_encode($editorMessages, JSON_UNESCAPED_UNICODE)) ?>">
                <div class="hall-editor__palette">
                    <button type="button" class="hall-editor__panel-toggle" :aria-expanded="String(!paletteCollapsed)" aria-controls="hall-editor-palette-content" @click="paletteCollapsed = !paletteCollapsed" :title="paletteCollapsed ? '<?= htmlspecialcharsbx(GetMessage('RB_EXPAND_ELEMENTS')) ?>' : '<?= htmlspecialcharsbx(GetMessage('RB_COLLAPSE_ELEMENTS')) ?>'">
                        <span v-show="!paletteCollapsed"><?= htmlspecialcharsbx(GetMessage('RB_ELEMENTS')) ?></span><span aria-hidden="true">{{ paletteCollapsed ? '›' : '‹' }}</span>
                    </button>
                    <div v-show="!paletteCollapsed" id="hall-editor-palette-content" class="hall-editor__panel-content">
                    <h3><?= htmlspecialcharsbx(GetMessage('RB_TABLES')) ?></h3>
                    <button type="button" @click="addElement('table')"><?= htmlspecialcharsbx(GetMessage('RB_TABLE')) ?></button>

                    <h3><?= htmlspecialcharsbx(GetMessage('RB_FURNITURE')) ?></h3>
                    <button type="button" @click="addElement('chair')"><?= htmlspecialcharsbx(GetMessage('RB_CHAIR')) ?></button>
                    <button type="button" @click="addElement('bar')"><?= htmlspecialcharsbx(GetMessage('RB_BAR')) ?></button>
                    <button type="button" @click="addElement('hostess')"><?= htmlspecialcharsbx(GetMessage('RB_HOSTESS')) ?></button>
                    <button type="button" @click="addElement('plant')"><?= htmlspecialcharsbx(GetMessage('RB_PLANT')) ?></button>

                    <h3><?= htmlspecialcharsbx(GetMessage('RB_ROOM')) ?></h3>
                    <button type="button" v-if="!drawingRoom" @click="startRoom"><?= htmlspecialcharsbx(GetMessage('RB_DRAW_HALL')) ?></button>
                    <button type="button" v-if="drawingRoom" @click="finishRoom"><?= htmlspecialcharsbx(GetMessage('RB_FINISH_OUTLINE')) ?></button>
                    <button type="button" v-if="drawingRoom" @click="cancelRoom"><?= htmlspecialcharsbx(GetMessage('RB_CANCEL')) ?></button>
                    <button type="button" @click="addElement('wall')"><?= htmlspecialcharsbx(GetMessage('RB_WALL')) ?></button>
                    <button type="button" @click="addElement('speaker')"><?= htmlspecialcharsbx(GetMessage('RB_COLUMN')) ?></button>
                    <button type="button" @click="addElement('partition')"><?= htmlspecialcharsbx(GetMessage('RB_PARTITION')) ?></button>
                    <button type="button" @click="addElement('stairs')"><?= htmlspecialcharsbx(GetMessage('RB_STAIRS')) ?></button>
                    <button type="button" @click="addElement('door')"><?= htmlspecialcharsbx(GetMessage('RB_DOOR')) ?></button>
                    <button v-if="combineHalls" type="button" @click="addElement('transition')"><?= htmlspecialcharsbx(GetMessage('RB_EDITOR_TRANSITION')) ?></button>
                    <button type="button" @click="addElement('window')"><?= htmlspecialcharsbx(GetMessage('RB_WINDOW')) ?></button>
                    <button type="button" @click="addElement('label')"><?= htmlspecialcharsbx(GetMessage('RB_LABEL')) ?></button>
                    </div>
                </div>

                <div class="hall-editor__canvas">
                    <div class="hall-editor__view-controls">
                        <button type="button" @click="zoomBy(1.2)" aria-label="<?= htmlspecialcharsbx(GetMessage('RB_ZOOM_IN')) ?>">+</button>
                        <button type="button" @click="zoomBy(1 / 1.2)" aria-label="<?= htmlspecialcharsbx(GetMessage('RB_ZOOM_OUT')) ?>">−</button>
                        <button type="button" @click="centerMap" aria-label="<?= htmlspecialcharsbx(GetMessage('RB_CENTER_MAP')) ?>" title="<?= htmlspecialcharsbx(GetMessage('RB_CENTER_MAP')) ?>">
                            <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">
                                <circle cx="12" cy="12" r="5" fill="none" stroke="currentColor" stroke-width="2"/>
                                <path d="M12 1v5m0 12v5M1 12h5m12 0h5" fill="none" stroke="currentColor" stroke-width="2"/>
                            </svg>
                        </button>
                    </div>
                    <div id="canvas"></div>
                </div>

                <div class="hall-editor__settings">
                    <button type="button" class="hall-editor__panel-toggle" :aria-expanded="String(!settingsCollapsed)" aria-controls="hall-editor-settings-content" @click="settingsCollapsed = !settingsCollapsed" :title="settingsCollapsed ? '<?= htmlspecialcharsbx(GetMessage('RB_EXPAND_SETTINGS')) ?>' : '<?= htmlspecialcharsbx(GetMessage('RB_COLLAPSE_SETTINGS')) ?>'">
                        <span v-show="!settingsCollapsed"><?= htmlspecialcharsbx(GetMessage('RB_SETTINGS')) ?></span><span aria-hidden="true">{{ settingsCollapsed ? '‹' : '›' }}</span>
                    </button>
                    <div v-show="!settingsCollapsed" id="hall-editor-settings-content" class="hall-editor__panel-content">
                    <div v-show="!selectionCount" class="hall-editor__background-settings">
                        <label><?= htmlspecialcharsbx(GetMessage('RB_EDITOR_ELEMENT_THEME')) ?>
                            <select v-model="themeId" @change="onThemeChange">
                                <option value="quiet-olive"><?= htmlspecialcharsbx(GetMessage('RB_EDITOR_THEME_QUIET_OLIVE')) ?></option>
                                <option value="warm-amber"><?= htmlspecialcharsbx(GetMessage('RB_EDITOR_THEME_WARM_AMBER')) ?></option>
                            </select>
                        </label>
                        <h3><?= htmlspecialcharsbx(GetMessage('RB_HALL_BACKGROUND')) ?></h3>
                        <label><?= htmlspecialcharsbx(GetMessage('RB_BACKGROUND_TYPE')) ?>
                            <select v-model="background.kind" @change="renderBackground">
                                <option value="color"><?= htmlspecialcharsbx(GetMessage('RB_COLOR')) ?></option>
                                <option value="grid"><?= htmlspecialcharsbx(GetMessage('RB_GRID')) ?></option>
                                <option value="tiles"><?= htmlspecialcharsbx(GetMessage('RB_TILES')) ?></option>
                                <option value="image"><?= htmlspecialcharsbx(GetMessage('RB_IMAGE')) ?></option>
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
                        <label><?= htmlspecialcharsbx(GetMessage('RB_COLOR')) ?> <input type="color" v-model="background.color" @input="renderBackground"></label>
                        <label><?= htmlspecialcharsbx(GetMessage('RB_IMAGE')) ?> <input type="file" name="BACKGROUND_IMAGE" accept="image/png,image/jpeg,image/webp" @change="onBackgroundFile"></label>
                    </div>

                    <div v-if="selectionCount > 1" class="hall-editor__selection-actions">
                        <h3><?= htmlspecialcharsbx(GetMessage('RB_SELECTED_ELEMENTS')) ?>: {{ selectionCount }}</h3>
                        <button type="button" @click="removeSelected"><?= htmlspecialcharsbx(GetMessage('RB_DELETE_SELECTED')) ?></button>
                    </div>
                    <template v-if="selected">
                        <h3><?= htmlspecialcharsbx(GetMessage('RB_OBJECT')) ?></h3>
                        <p v-if="selected.tableId"><?= htmlspecialcharsbx(GetMessage('RB_TABLE')) ?> №{{ selected.tableId }}</p>
                        <label v-if="selected.objectType === 'table'"><?= htmlspecialcharsbx(GetMessage('RB_NAME')) ?>
                            <input type="text" v-model="selected.name" @input="changeProperty('name', selected.name)">
                        </label>
                        <label v-if="selected.objectType === 'table'"><?= htmlspecialcharsbx(GetMessage('RB_TABLE_VARIANT')) ?>
                            <select v-model="selected.variant" @change="changeVariant(selected.variant)">
                                <option v-for="variant in tableVariants" :key="variant.value" :value="variant.value">{{ variant.label }}</option>
                            </select>
                        </label>
                        <label v-if="['chair', 'armchair', 'sofa', 'corner-sofa', 'bar-stool'].includes(selected.objectType)"><?= htmlspecialcharsbx(GetMessage('RB_SEAT_VARIANT')) ?>
                            <select v-model="selected.variant" @change="changeVariant(selected.variant)">
                                <option v-for="variant in seatVariants" :key="variant.value" :value="variant.value">{{ variant.label }}</option>
                            </select>
                        </label>
                        <label v-if="selected.objectType === 'table'"><?= htmlspecialcharsbx(GetMessage('RB_CAPACITY')) ?>
                            <input type="number" min="1" max="100" v-model.number="selected.capacity" @input="changeProperty('capacity', selected.capacity)">
                        </label>
                        <label v-if="selected.objectType === 'table'"><?= htmlspecialcharsbx(GetMessage('RB_ACTIVE')) ?>
                            <input type="checkbox" v-model="selected.active" @change="changeProperty('active', selected.active)">
                        </label>
                        <label v-if="selected.objectType === 'label'"><?= htmlspecialcharsbx(GetMessage('RB_TEXT')) ?>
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
                        <label v-if="selected.objectType === 'room'"><?= htmlspecialcharsbx(GetMessage('RB_ROOM_COLOR')) ?>
                            <input type="color" v-model="selected.fill" @input="changeProperty('fill', selected.fill)">
                        </label>
                        <label v-if="selected.objectType === 'room'"><?= htmlspecialcharsbx(GetMessage('RB_BORDER_COLOR')) ?>
                            <input type="color" v-model="selected.stroke" @input="changeProperty('stroke', selected.stroke)">
                        </label>
                        <label v-if="selected.objectType === 'room'"><?= htmlspecialcharsbx(GetMessage('RB_BORDER_WIDTH')) ?>: {{ selected.strokeWidth }}
                            <input type="range" min="0" max="30" step="1" v-model.number="selected.strokeWidth" @input="changeProperty('strokeWidth', selected.strokeWidth)">
                        </label>
                        <label v-if="selected.objectType === 'room'"><?= htmlspecialcharsbx(GetMessage('RB_ROOM_TRANSPARENCY')) ?>: {{ Math.round((1 - selected.opacity) * 100) }}%
                            <input type="range" min="0" max="1" step="0.05" v-model.number="selected.opacity" @input="changeProperty('opacity', selected.opacity)">
                        </label>
                        <label v-if="selected.objectType === 'room' && selectedCorner !== null"><?= htmlspecialcharsbx(GetMessage('RB_CORNER_RADIUS')) ?> {{ selectedCorner + 1 }}
                            <input type="range" min="0" max="100" step="5" v-model.number="selectedCornerRadius" @input="setRoomCornerRadius(selectedCornerRadius)">
                        </label>
                        <button v-if="selected.objectType === 'room' && selectedCorner !== null" type="button" @click="removeRoomVertex"><?= htmlspecialcharsbx(GetMessage('RB_DELETE_CORNER')) ?></button>
                        <p v-if="selected.objectType === 'room'"><?= htmlspecialcharsbx(GetMessage('RB_CORNER_HINT')) ?></p>
                        <button type="button" @click="removeSelected"><?= htmlspecialcharsbx(GetMessage('RB_DELETE_OBJECT')) ?></button>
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
        if (!confirm(<?= json_encode(GetMessage('RB_CONFIRM_DELETE_HALL'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>)) {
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
