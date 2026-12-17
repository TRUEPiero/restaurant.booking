<?php
use Restaurant\Booking\StaffAccess;


use Bitrix\Main\Loader;
use Restaurant\Booking\HallService;
use Restaurant\Booking\Repo\HallRepositoryTable;

require_once $_SERVER['DOCUMENT_ROOT']
    . '/bitrix/modules/main/include/prolog_admin_before.php';

\CJSCore::RegisterExt('restaurant_booking_vue', [
    'js' => '/local/js/truepiero.booking/vue.min.js',
]);
\CJSCore::RegisterExt('restaurant_booking_konva', [
    'js' => '/local/js/truepiero.booking/konva.min.js',
]);
\CJSCore::RegisterExt('restaurant_booking_elements', [
    'js' => [
        '/local/js/truepiero.booking/admin/elements/BaseElements.js',
        '/local/js/truepiero.booking/admin/map-themes.js?v=' . filemtime(__DIR__ . '/../include/js/admin/map-themes.js'),
        '/local/js/truepiero.booking/admin/elements/Table.js',
        '/local/js/truepiero.booking/admin/elements/ElementFactory.js?v=' . filemtime(__DIR__ . '/../include/js/admin/elements/ElementFactory.js'),
    ],
    'rel' => [
        'restaurant_booking_konva',
    ],
]);

\CJSCore::RegisterExt('restaurant_booking_editor', [
    'js' => [
        '/local/js/truepiero.booking/admin/map-background.js?v=' . filemtime(__DIR__ . '/../include/js/admin/map-background.js'),
        '/local/js/truepiero.booking/map-labels.js?v=' . filemtime(__DIR__ . '/../include/js/map-labels.js'),
        '/local/js/truepiero.booking/admin/editor/scene.js?v=' . filemtime(__DIR__ . '/../include/js/admin/editor/scene.js'),
        '/local/js/truepiero.booking/admin/editor/selection.js?v=' . filemtime(__DIR__ . '/../include/js/admin/editor/selection.js'),
        '/local/js/truepiero.booking/admin/editor/room.js?v=' . filemtime(__DIR__ . '/../include/js/admin/editor/room.js'),
        '/local/js/truepiero.booking/admin/editor/commands.js?v=' . filemtime(__DIR__ . '/../include/js/admin/editor/commands.js'),
        '/local/js/truepiero.booking/admin/editor/layouts.js?v=' . filemtime(__DIR__ . '/../include/js/admin/editor/layouts.js'),
        '/local/js/truepiero.booking/admin/map-editor.js?v=' . filemtime(__DIR__ . '/../include/js/admin/map-editor.js'),
    ],
    'css' => '/local/css/truepiero.booking/admin/map-editor.css',
    'rel' => [
        'restaurant_booking_vue',
        'restaurant_booking_elements',
    ],
]);

\CJSCore::Init(['restaurant_booking_editor']);
CJSCore::Init(['translit']);

IncludeModuleLangFile(__FILE__);

$access = Loader::includeModule('truepiero.booking') ? StaffAccess::current() : null;
$restaurants = $access ? $access->restaurants(StaffAccess::DIRECTOR) : [];
if (!$restaurants) {
    $APPLICATION->AuthForm(GetMessage('RB_ACCESS_DENIED'));
    return;
}

$ID = (int)($_REQUEST['ID'] ?? 0);

$restaurantId = $ID ? \Restaurant\Booking\RestaurantService::forHall($ID) : (int)($_POST['restaurant_id'] ?? $_GET['restaurant_id'] ?? array_key_first($restaurants));
if (!isset($restaurants[$restaurantId])) {
    LocalRedirect('booking_hall_list.php?lang=' . LANGUAGE_ID);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['layoutAction'])) {
    $APPLICATION->RestartBuffer();
    header('Content-Type: application/json');
    try {
        if (!check_bitrix_sessid()) {
            throw new \DomainException(GetMessage('RB_SESSION_EXPIRED'));
        }
        $result = HallService::layout($ID, ['restaurant_id' => $restaurantId] + $_POST, (int)$USER->GetID());
        unset($result['confirmation']);
        echo \Bitrix\Main\Web\Json::encode($result);
    } catch (\Throwable $error) {
        http_response_code(400);
        echo json_encode(['error' => $error instanceof \DomainException ? $error->getMessage() : GetMessage('RB_HALL_SAVE_ERROR')]);
    }
    exit;
}

if (isset($_POST['uploadArt']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $APPLICATION->RestartBuffer();
    header('Content-Type: application/json');
    try {
        if (!check_bitrix_sessid()) {
            throw new \DomainException(GetMessage('RB_SESSION_EXPIRED'));
        }
        $fileId = \Restaurant\Booking\PlacementService::locked(static function () use ($ID) {
            \Restaurant\Booking\HallMedia::collect();
            return \Restaurant\Booking\HallMedia::upload($ID, $_FILES['art'] ?? [], 'art');
        });
        echo json_encode(['id' => $fileId, 'url' => CFile::GetPath($fileId)]);
    } catch (\Throwable $error) {
        http_response_code(400);
        echo json_encode(['error' => $error instanceof \DomainException ? $error->getMessage() : GetMessage('RB_IMAGE_INVALID')]);
    }
    exit;
}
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
        'RESTAURANT_ID' => $restaurantId,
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
if ($mapSettings) {
    \Restaurant\Booking\HallMedia::decorate($mapSettings);
}
$backgroundId = (int)($mapSettings['attrs']['background']['imageId'] ?? 0);
$backgroundUrl = $backgroundId > 0 ? (string)\CFile::GetPath($backgroundId) : '';
$versions = [];
if ($ID > 0) {
    $rows = \Restaurant\Booking\Repo\HallVersionTable::getList([
        'select' => ['ID', 'NAME', 'CREATED_AT', 'AUTHOR_ID'],
        'filter' => ['=HALL_ID' => $ID], 'order' => ['ID' => 'DESC'],
    ]);
    while ($row = $rows->fetch()) {
        $versions[] = ['id' => $row['ID'], 'name' => $row['NAME'] . ' · ' . $row['CREATED_AT'] . ' · #' . $row['AUTHOR_ID']];
    }
}
$editorMessageKeys = [
    'TABLE_VARIANT_CIRCLE', 'TABLE_VARIANT_SQUARE', 'TABLE_VARIANT_RECTANGLE', 'TABLE_VARIANT_OVAL',
    'TABLE_VARIANT_ROUND_4', 'TABLE_VARIANT_ROUND_6', 'TABLE_VARIANT_SQUARE_DRESSED',
    'TABLE_VARIANT_RECTANGLE_DRESSED', 'TABLE_VARIANT_OVAL_DRESSED', 'TABLE_VARIANT_BANQUET',
    'SEAT_CHAIR', 'SEAT_ARMCHAIR', 'SEAT_SOFA', 'SEAT_CORNER_SOFA', 'SEAT_BAR_STOOL',
    'MAP_INVALID', 'MAP_LAYER_MISSING', 'MAP_OPEN_ERROR', 'ROOM_EXISTS', 'ROOM_TOO_MANY_CORNERS',
    'ROOM_TOO_FEW_CORNERS', 'NEW_TABLE', 'NEW_LABEL', 'NEW_TRANSITION', 'COPY_SELECTION_ERROR',
    'COPIED_ELEMENTS', 'PASTE_EMPTY', 'PASTED_ELEMENTS', 'IMAGE_INVALID', 'ROOM_INCOMPLETE',
    'GROUP', 'UNGROUP', 'LOCK', 'UNLOCK', 'LOCKED', 'SNAP', 'ALIGN',
    'LEFT', 'CENTER_X', 'RIGHT', 'TOP', 'CENTER_Y', 'BOTTOM',
    'SCANDI', 'LOFT', 'ART', 'CLEAR_ART', 'SAVE_FIRST',
    'PROFILE', 'PROFILE_CLOSE', 'FULL_SCREEN', 'EXIT_SCREEN',
    'LAYOUTS', 'MAIN_PLAN', 'GARDEN_PLAN', 'CLONE', 'NEW_HALL', 'PLAN_NAME', 'VERSION', 'PREVIEW', 'REPLACE', 'ADDED', 'REMOVED', 'VISITS', 'LINKS', 'CONFIRM_PLAN', 'PLAN_ERROR', 'SAVED_ONLY', 'NEW_VERSION', 'DONE_VERSION', 'EXPORT',
    'UNDO', 'REDO',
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
    <?php if (count($restaurants) > 1): ?>
        <tr><td><?= GetMessage('RB_HALL_RESTAURANT') ?></td><td>
            <?php if ($ID): ?>
                <?= htmlspecialcharsbx($restaurants[$restaurantId]['LABEL']) ?>
            <?php else: ?>
                <select name="restaurant_id" onchange="location.href='?lang=<?= LANGUAGE_ID ?>&amp;restaurant_id='+this.value">
                    <?php foreach ($restaurants as $key => $restaurant): ?>
                        <option value="<?= $key ?>" <?= $restaurantId === $key ? 'selected' : '' ?>><?= htmlspecialcharsbx($restaurant['LABEL']) ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
        </td></tr>
    <?php endif; ?>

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

            <input id="rb-versions" type="hidden" value="<?= htmlspecialcharsbx(json_encode($versions)) ?>">
            <input id="rb-art-urls" type="hidden" value="<?= htmlspecialcharsbx(json_encode($mapSettings['attrs']['artUrls'] ?? (object)[])) ?>">
            <div id="restaurant-editor" class="hall-editor" :class="{'hall-editor--expanded': expanded, 'hall-editor--palette-collapsed': paletteCollapsed, 'hall-editor--settings-collapsed': settingsCollapsed}" data-background-url="<?= htmlspecialcharsbx($backgroundUrl) ?>" data-hall-id="<?= $ID ?>" data-restaurant-id="<?= $restaurantId ?>" data-combine-halls="<?= htmlspecialcharsbx(\Restaurant\Booking\BookingSettings::get($restaurantId)['COMBINE_HALLS']) ?>" data-halls="<?= htmlspecialcharsbx(json_encode(array_map(static function ($hall) { return ['id' => (int)$hall['ID'], 'name' => $hall['NAME'], 'map' => $hall['MAP'], 'active' => $hall['ACTIVE']]; }, \Restaurant\Booking\HallService::getWithTables($restaurantId)), JSON_UNESCAPED_UNICODE)) ?>" data-messages="<?= htmlspecialcharsbx(json_encode($editorMessages, JSON_UNESCAPED_UNICODE)) ?>">
                <div class="hall-editor__palette">
                    <button type="button" class="hall-editor__panel-toggle" :aria-expanded="String(!paletteCollapsed)" aria-controls="hall-editor-palette-content" @click="paletteCollapsed = !paletteCollapsed" :title="paletteCollapsed ? '<?= htmlspecialcharsbx(GetMessage('RB_EXPAND_ELEMENTS')) ?>' : '<?= htmlspecialcharsbx(GetMessage('RB_COLLAPSE_ELEMENTS')) ?>'">
                        <span v-show="!paletteCollapsed"><?= htmlspecialcharsbx(GetMessage('RB_ELEMENTS')) ?></span>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg>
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

                <div class="hall-editor__toolbar">
                    <button type="button" class="rb-history" :title="t('UNDO') + ' (Ctrl+Z)'" :aria-label="t('UNDO')"
                        :disabled="historyIndex < 1 || drawingRoom" @click.stop="stepHistory(-1)">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 5 3 11l6 6M3 11h11a6 6 0 0 1 6 6v2"/></svg>
                    </button>
                    <button type="button" class="rb-history" :title="t('REDO') + ' (Ctrl+Y)'" :aria-label="t('REDO')"
                        :disabled="historyIndex >= historyLast || drawingRoom" @click.stop="stepHistory(1)">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 5 6 6-6 6m6-6H10a6 6 0 0 0-6 6v2"/></svg>
                    </button>
                    <button type="button" class="rb-plans" @click="$refs.layouts.showModal()">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="3"/><path d="M11 3v18m0-10h10"/></svg>
                        {{ t('LAYOUTS') }}
                    </button>
                    <details ref="exportMenu" @keydown.esc="$refs.exportMenu.open = false"
                        @focusout="if (!$event.currentTarget.contains($event.relatedTarget)) $refs.exportMenu.open = false">
                        <summary>
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 16v4h16v-4"/></svg>
                            {{ t('EXPORT') }}
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m7 10 5 5 5-5"/></svg>
                        </summary>
                        <div>
                            <button type="button" v-for="format in ['PNG','PDF']" :disabled="layoutBusy"
                                @click="$refs.exportMenu.open = false; exportMap(format)">{{ t('EXPORT') }} {{ format }}</button>
                        </div>
                    </details>
                    <button type="button" class="rb-history" :aria-pressed="String(expanded)" @click.stop="toggleScreen"
                        :title="t(expanded ? 'EXIT_SCREEN' : 'FULL_SCREEN')" :aria-label="t(expanded ? 'EXIT_SCREEN' : 'FULL_SCREEN')">
                        <svg viewBox="0 0 24 24" aria-hidden="true">
                            <path v-if="expanded" d="M3 9h6V3m6 0v6h6M3 15h6v6m6 0v-6h6"/>
                            <path v-else d="M3 9V3h6m6 0h6v6M3 15v6h6m6 0h6v-6"/>
                        </svg>
                    </button>
                </div>
                <div class="hall-editor__canvas">
                    <div class="hall-editor__view-controls">
                        <button type="button" @click="zoomBy(1.2)" aria-label="<?= htmlspecialcharsbx(GetMessage('RB_ZOOM_IN')) ?>">+</button>
                        <button type="button" @click="zoomBy(1 / 1.2)" aria-label="<?= htmlspecialcharsbx(GetMessage('RB_ZOOM_OUT')) ?>">&minus;</button>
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
                        <span v-show="!settingsCollapsed"><?= htmlspecialcharsbx(GetMessage('RB_SETTINGS')) ?></span>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 5l7 7-7 7"/></svg>
                    </button>
                    <div v-show="!settingsCollapsed" id="hall-editor-settings-content" class="hall-editor__panel-content">
                        <dialog class="rb-profile-popup rb-layouts" ref="layouts" :aria-label="t('LAYOUTS')">
                            <header>{{ t('LAYOUTS') }}
                                <button type="button" :aria-label="t('PROFILE_CLOSE')" @click="$refs.layouts.close()">&times;</button>
                            </header>
                            <p class="rb-plan-note">{{ t('SAVED_ONLY') }}</p>
                            <label>{{ t('PLAN_NAME') }} <input type="text" maxlength="255" v-model="layoutName"></label>
                            <button type="button" class="rb-version" v-if="hallId" :disabled="layoutBusy || !layoutName.trim()" @click="layoutRequest('version')">{{ t('VERSION') }}</button>
                            <label>{{ t('LAYOUTS') }}
                                <select v-model="layoutSource" @change="preview = null; createHall = !hallId || layoutSource === 'copy'">
                                    <option value="main">{{ t('MAIN_PLAN') }}</option>
                                    <option value="garden">{{ t('GARDEN_PLAN') }}</option>
                                    <option value="copy" v-if="hallId">{{ t('CLONE') }}</option>
                                    <optgroup v-if="versions.length" :label="t('NEW_VERSION')">
                                        <option v-for="version in versions" :value="version.id">{{ version.name }}</option>
                                    </optgroup>
                                </select>
                            </label>
                            <label class="rb-check" v-if="hallId && ['main','garden'].includes(layoutSource)">
                                <input type="checkbox" v-model="createHall" @change="preview = null"> {{ t('NEW_HALL') }}
                            </label>
                            <button type="button" class="rb-primary" :disabled="layoutBusy" @click="layoutRequest('preview')">{{ t('PREVIEW') }}</button>
                            <p role="status" v-if="layoutMessage">{{ layoutMessage }}</p>
                            <template v-if="preview">
                                <img :src="preview.image" :alt="t('PREVIEW')">
                                <p>{{ t('ADDED') }} · {{ preview.added.join(', ') || '—' }}</p>
                                <p>{{ t('REMOVED') }} · {{ preview.removed.join(', ') || '—' }}</p>
                                <p>{{ t('LINKS') }} · {{ preview.transitions.join(', ') || '—' }} &rarr; {{ preview.targets.join(', ') || '—' }}</p>
                                <p v-if="preview.visits.length">{{ t('VISITS') }} · {{ preview.visits.join(', ') }}</p>
                                <label class="rb-check" v-if="preview.visits.length">
                                    <input type="checkbox" v-model="planConfirmed"> {{ t('CONFIRM_PLAN') }}
                                </label>
                                <button type="button" class="rb-primary" :disabled="layoutBusy || (preview.visits.length && !planConfirmed) || (createHall && !layoutName.trim())"
                                    @click="layoutRequest('apply')">{{ t(createHall ? 'NEW_HALL' : 'REPLACE') }}</button>
                            </template>
                        </dialog>
                        <label class="rb-check"><input type="checkbox" v-model="snapEnabled"> {{ t('SNAP') }}</label>
                        <div class="hall-editor__tools" v-if="selectionCount">
                            <button type="button" @click="toggleLock">{{ t(selectionLocked ? 'UNLOCK' : 'LOCK') }}</button>
                            <button type="button" v-if="selectionCount > 1 && !selectionLocked" @click="toggleGroup">
                                {{ t(grouped ? 'UNGROUP' : 'GROUP') }}
                            </button>
                            <select v-if="selectionCount > 1 && !grouped && !selectionLocked" @change="alignSelection($event.target.value); $event.target.value = ''">
                                <option value="" disabled selected>{{ t('ALIGN') }}</option>
                                <option v-for="axis in ['LEFT','CENTER_X','RIGHT','TOP','CENTER_Y','BOTTOM']" :value="axis">{{ t(axis) }}</option>
                            </select>
                            <span v-if="selectionLocked">{{ t('LOCKED') }}</span>
                        </div>
                    <div v-show="!selectionCount" class="hall-editor__background-settings">
                        <label><?= htmlspecialcharsbx(GetMessage('RB_EDITOR_ELEMENT_THEME')) ?>
                            <select v-model="themeId" @change="onThemeChange">
                                <option value="scandi">{{ t('SCANDI') }}</option>
                                <option value="loft">{{ t('LOFT') }}</option>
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

                    <div v-if="selectionCount > 1 && !selectionLocked" class="hall-editor__selection-actions">
                        <h3><?= htmlspecialcharsbx(GetMessage('RB_SELECTED_ELEMENTS')) ?>: {{ selectionCount }}</h3>
                        <button type="button" @click="removeSelected"><?= htmlspecialcharsbx(GetMessage('RB_DELETE_SELECTED')) ?></button>
                    </div>
                    <template v-if="selected && !selectionLocked">
                        <h3><?= htmlspecialcharsbx(GetMessage('RB_OBJECT')) ?></h3>
                        <template v-if="selected.tableId">
                            <button type="button" @click="$refs.profile.showModal()">{{ t('PROFILE') }}</button>
                            <dialog ref="profile" class="rb-profile-popup rb-table-profile" :aria-label="t('PROFILE')" @click.self="closeProfileOutside">
                                <header>{{ t('PROFILE') }}
                                    <button type="button" :aria-label="t('PROFILE_CLOSE')" @click="$refs.profile.close()">&times;</button>
                                </header>
                                <iframe loading="lazy" :title="t('PROFILE')" :src="'booking_table_edit.php?profile=Y&amp;lang=<?= LANGUAGE_ID ?>&amp;ID=' + selected.tableId"></iframe>
                            </dialog>
                        </template>
                        <p v-if="selected.tableId"><?= htmlspecialcharsbx(GetMessage('RB_TABLE')) ?> №{{ selected.tableId }}</p>
                        <label v-if="selected.objectType === 'table'"><?= htmlspecialcharsbx(GetMessage('RB_NAME')) ?>
                            <input type="text" v-model="selected.name" @input="changeProperty('name', selected.name)">
                        </label>
                        <div v-if="selected.objectType === 'table'">
                            <label>{{ t('ART') }}
                                <input v-if="hallId" type="file" accept="image/png,image/jpeg,image/webp" :disabled="uploading" @change="uploadArt">
                                <small v-else>{{ t('SAVE_FIRST') }}</small>
                            </label>
                            <button type="button" v-if="selected.artId" @click="setArt(currentNode, null)">{{ t('CLEAR_ART') }}</button>
                        </div>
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
