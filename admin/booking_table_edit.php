<?php

use Bitrix\Main\Loader;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\TableRepositoryTable;

require_once $_SERVER['DOCUMENT_ROOT']
    . '/bitrix/modules/main/include/prolog_admin_before.php';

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
        'TITLE' => 'Основные параметры стола',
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
    $result = TableRepositoryTable::delete($ID);

    if ($result->isSuccess()) {
        LocalRedirect(
            'booking_table_list.php?lang=' . LANGUAGE_ID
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
        'HALL_ID' => trim($_POST['HALL_ID'] ?? ''),
        'CAPACITY' => min(100, max(1, (int)($_POST['CAPACITY'] ?? 1))),
        'ACTIVE' => ($_POST['ACTIVE'] ?? 'N') === 'Y' ? 'Y' : 'N',
    ];

    try {
        if ($ID > 0) {
            // Обновление
            $result = TableRepositoryTable::update($ID, $arFields);
        } else {
            // Добавление
            $result = TableRepositoryTable::add($arFields);
        }

        if ($result->isSuccess()) {

            if ($ID === 0) {
                $ID = (int)$result->getId();
            }

            if (!empty($_POST['apply'])) {
                LocalRedirect(
                    'booking_table_edit.php?ID=' . $ID
                    . '&mess=ok&lang=' . LANGUAGE_ID
                    . '&' . $tabControl->ActiveTabParam()
                );
            } else {
                LocalRedirect(
                    'booking_table_list.php?lang=' . LANGUAGE_ID
                );
            }

        } else {
            $message = new CAdminMessage([
                'MESSAGE' => 'Ошибка сохранения',
                'DETAILS' => implode('; ', $result->getErrorMessages()),
                'TYPE' => 'ERROR',
            ]);

            $bVarsFromForm = true;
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
    'CAPACITY' => 2,
    'ACTIVE' => 'Y',
];

if ($ID > 0) {
    $row = TableRepositoryTable::getById($ID)->fetch();

    if ($row) {
        $data = array_merge($data, $row);
    } else {
        LocalRedirect(
            'booking_table_list.php?lang=' . LANGUAGE_ID
        );
    }
}

if ($bVarsFromForm) {
    $data = array_merge($data, $arFields);
}

$filter_hall_names = [];
$filter_hall_ids = [];

$halls = HallRepositoryTable::getList(['select'=> ['ID','NAME']]);
while($row = $halls->fetch()){
    $filter_hall_names[] = $row['NAME'];
    $filter_hall_ids[] = $row['ID'];
}


// ******************************************************************** //
//                           ЗАГОЛОВОК                                  //
// ******************************************************************** //

$APPLICATION->SetTitle(
    $ID > 0
        ? 'Редактирование стола #' . $ID
        : 'Добавление стола'
);

require $_SERVER['DOCUMENT_ROOT']
    . '/bitrix/modules/main/include/prolog_admin_after.php';


// ******************************************************************** //
//                         КОНТЕКСТНОЕ МЕНЮ                             //
// ******************************************************************** //

$aMenu = [
    [
        'TEXT' => 'Список столов',
        'TITLE' => 'Список столов',
        'LINK' => 'booking_table_list.php?lang=' . LANGUAGE_ID,
        'ICON' => 'btn_list',
    ],
];

if ($ID > 0) {
    $aMenu[] = ['SEPARATOR' => 'Y'];

    $aMenu[] = [
        'TEXT' => 'Добавить стол',
        'TITLE' => 'Добавить стол',
        'LINK' => 'booking_table_edit.php?lang=' . LANGUAGE_ID,
        'ICON' => 'btn_new',
    ];

    $aMenu[] = [
        'TEXT' => 'Удалить стол',
        'TITLE' => 'Удалить стол',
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
        'MESSAGE' => 'стол успешно сохранён',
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

    <tr>
        <td>Количество мест:</td>
        <td><input type="number" name="CAPACITY" min="1" max="100" value="<?= (int)$data['CAPACITY'] ?>"></td>
    </tr>

    <tr>
        <td>Зал:</td>
        <td>
        <?
        $arr = array(
            "reference" => $filter_hall_names,
            "reference_id" => $filter_hall_ids
        );
        echo SelectBoxFromArray("HALL_ID", $arr, $str_TARIFF_ID);
        ?>
        </td>
    </tr>

    <!-- ************************************************************ -->
    <!--                          КНОПКИ                             -->
    <!-- ************************************************************ -->

    <?php

    $tabControl->Buttons([
        'disabled' => false,
        'back_url' => 'booking_table_list.php?lang=' . LANGUAGE_ID,
    ]);

    $tabControl->End();

    ?>

</form>

<script>
    function deleteHall() {
        if (!confirm('Вы действительно хотите удалить стол?')) {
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
