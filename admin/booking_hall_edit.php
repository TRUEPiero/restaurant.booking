<?php

use Bitrix\Main\Loader;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\TableRepositoryTable;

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
        '/local/js/restaurant.booking/admin/elements/CircleTable.js',
        '/local/js/restaurant.booking/admin/elements/RectangleTable.js',
        '/local/js/restaurant.booking/admin/elements/ElementFactory.js',
    ],
    'rel' => [
        'restaurant_booking_konva',
    ],
]);

\CJSCore::RegisterExt('restaurant_booking_editor', [
    'js' => '/local/js/restaurant.booking/admin/map-editor.js',
    'rel' => [
        'restaurant_booking_vue',
        'restaurant_booking_elements',
    ],
]);

\CJSCore::Init(['restaurant_booking_editor']);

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
    && check_bitrix_sessid()
) {
    $arFields = [
        'CODE' => trim($_POST['CODE'] ?? ''),
        'NAME' => trim($_POST['NAME'] ?? ''),
        'MAP' => trim($_POST['MAP'] ?? ''),
        'ACTIVE' => ($_POST['ACTIVE'] ?? 'N') === 'Y' ? 'Y' : 'N',
    ];
    
    $decodedMap = json_decode($_POST['MAP']);
    $newTables = json_decode($_POST['NEW_TABLES']);

    try {
        if ($ID <= 0) {
            // Добавление
            $result = HallRepositoryTable::add($arFields);

            if ($result->isSuccess()) {
                if ($ID === 0) 
                    $ID = (int)$result->getId();

            } else {
                $message = new CAdminMessage([
                    'MESSAGE' => 'Ошибка создания ',
                    'DETAILS' => implode('; ', $result->getErrorMessages()),
                    'TYPE' => 'ERROR',
                ]);

                $bVarsFromForm = true;
            }
        } 

        foreach ($newTables as $index => $table) {
            $tableData = [
                'HALL_ID' => $ID,
                'NAME' => $table->name,
                "CODE" => $table->uuid,
                "CAPACITY" => $table->capacity,
                "ACTIVE" => $table->active ? 'Y' : 'N',
            ];

            $result = TableRepositoryTable::add($tableData);
            if (!$result->isSuccess()) {
                $message = new CAdminMessage([
                    'MESSAGE' => 'Ошибка создания стола ',
                    'DETAILS' => implode('; ', $result->getErrorMessages()),
                    'TYPE' => 'ERROR',
                ]);

                $bVarsFromForm = true;
            }

            $tableId = (int)$result->getId();
            foreach ($decodedMap->children as $layer) {
                foreach ($layer->children as $item) {

                    if (isset($item->attrs->uuid) && $item->attrs->uuid === $table->uuid) {
                        $item->attrs->tableId = $tableId;
                        break 2;
                    }
                }
            }
        }

        $updated = HallRepositoryTable::update($ID, ['MAP' => json_encode($decodedMap)]);
        $message = new CAdminMessage([
            'MESSAGE' => 'Ошибка обновления ',
            'DETAILS' => implode('; ', $updated->getErrorMessages()),
            'TYPE' => 'ERROR',
        ]);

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
            'DETAILS' => $e,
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
    'NEW_TABLES' => '',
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
                type="text"
                name="CODE"
                value="<?= htmlspecialcharsbx($data['CODE']) ?>"
                size="50"
            >
        </td>
    </tr>

    <tr>
        <td>Название:</td>
        <td>
            <input
                type="text"
                name="NAME"
                value="<?= htmlspecialcharsbx($data['NAME']) ?>"
                size="50"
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

            <textarea
                name="NEW_TABLES"
                hidden
            ><?= htmlspecialcharsbx($data['NEW_TABLES']) ?></textarea>

            <div id="restaurant-editor">
                <div class="editor-action-bar">
                    <input type="button" value="Бар" @click="addElement('bar')">
                    <input type="button" value="Окно" @click="addElement('window')">
                    <input type="button" value="Вход" @click="addElement('exit')">
                    <input type="button" value="Квадратный стол" @click="addTable('rectangleTable')">
                    <input type="button" value="Круглый стол" @click="addTable('circleTable')">
                </div>
                <div id="canvas"></div>
                <div v-if="activeElement" class="element-editor">
                    <p>ID:{{ activeElement.tableId }}</p>

                    <label>
                        Элемент:
                        <input type="text" v-model="activeElement.name">
                    </label>
                    <label v-if="activeElement.capacity">
                        Вместимость:
                        <input type="number" v-model.number="activeElement.capacity">
                    </label>
                    <label v-if="activeElement.active !== undefined">
                        Активность:
                        <input type="checkbox" v-model="activeElement.active">
                    </label>
                    <label v-if="activeElement.width !== undefined">
                        Ширина:
                        <input type="number" v-model.number="activeElement.width">
                    </label>
                    <label v-if="activeElement.height !== undefined">
                        Высота:
                        <input type="number" v-model.number="activeElement.height">
                    </label>

                    <label v-if="activeElement.fill !== undefined">
                        Фон:
                        <input type="color" v-model="activeElement.fill">
                    </label>
                    <label v-if="activeElement.stroke !== undefined">
                        Обводка:
                        <input type="color" v-model="activeElement.stroke">
                    </label>
                    <!-- <pre v-text="JSON.stringify(activeElement, null, 4)"></pre> -->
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

<style>
    #restaurant-editor {
        display: flex;
    }

    .editor-action-bar {
        display: flex;
        flex-direction: column;
    }

    #canvas {
        width: 1000px;
        height: auto;
        border: 1px solid #ccc;
        background: #f8f9fa;
    }
</style>

<?php

$tabControl->ShowWarnings('post_form', $message);

require $_SERVER['DOCUMENT_ROOT']
    . '/bitrix/modules/main/include/epilog_admin.php';