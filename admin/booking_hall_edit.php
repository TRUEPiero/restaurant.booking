<?php

use Bitrix\Main\Loader;
use Bitrix\Main\Page\Asset;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\HallMapDocument;
use Restaurant\Booking\HallMapService;
use Restaurant\Booking\TableService;

require_once $_SERVER['DOCUMENT_ROOT']
    . '/bitrix/modules/main/include/prolog_admin_before.php';

IncludeModuleLangFile(__FILE__);

if (!$USER->IsAdmin() || !Loader::includeModule('restaurant.booking')) {
    $APPLICATION->AuthForm('Доступ запрещён');
}

$ID = (int)($_REQUEST['ID'] ?? 0);
$message = null;
$bVarsFromForm = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !check_bitrix_sessid()) {
    $message = new CAdminMessage([
        'MESSAGE' => 'Сессия истекла. Обновите страницу и повторите действие.',
        'TYPE' => 'ERROR',
    ]);
}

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
        'ACTIVE' => ($_POST['ACTIVE'] ?? 'N') === 'Y' ? 'Y' : 'N',
    ];

    try {
        $ID = HallMapService::save(
            $ID,
            $arFields,
            (string)($_POST['MAP'] ?? ''),
            (int)($_POST['MAP_REV'] ?? 0),
            array_map('intval', (array)($_POST['KNOWN_TABLE_IDS'] ?? []))
        );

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
            'DETAILS' => $e->getMessage(),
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
    'MAP_REV' => 0,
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
    $data['MAP'] = (string)($_POST['MAP'] ?? '');
    $data['MAP_REV'] = (int)($_POST['MAP_REV'] ?? 0);
}

$tables = $ID > 0 ? TableService::getByHall($ID) : [];
try {
    $mapDocument = $bVarsFromForm && $data['MAP'] !== ''
        ? HallMapDocument::decode($data['MAP'])
        : HallMapService::forHall($data, $tables);
} catch (\Throwable $error) {
    $mapDocument = HallMapService::initialDocument($tables);
}


// ******************************************************************** //
//                           ЗАГОЛОВОК                                  //
// ******************************************************************** //

$APPLICATION->SetTitle(
    $ID > 0
        ? 'Редактирование зала #' . $ID
        : 'Добавление зала'
);

Asset::getInstance()->addJs('/bitrix/js/restaurant.booking/hall-editor.js');
Asset::getInstance()->addCss('/bitrix/js/restaurant.booking/hall-editor.css');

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
    <input type="hidden" name="MAP_REV" value="<?= (int)$data['MAP_REV'] ?>">
    <?php foreach ($tables as $table): ?>
        <input type="hidden" name="KNOWN_TABLE_IDS[]" value="<?= (int)$table['ID'] ?>">
    <?php endforeach; ?>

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
            <textarea name="MAP" id="hall-map-data" hidden><?= htmlspecialcharsbx(HallMapDocument::encode($mapDocument)) ?></textarea>
            <div id="hall-map-editor" data-editor-url="/bitrix/js/restaurant.booking/drawio/index.html?embed=1&amp;proto=json&amp;ui=kennedy&amp;lang=ru&amp;gapi=0&amp;od=0&amp;ms365=0&amp;gh=0&amp;gl=0&amp;plugins=0&amp;noExitBtn=1&amp;noSaveBtn=1"></div>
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
