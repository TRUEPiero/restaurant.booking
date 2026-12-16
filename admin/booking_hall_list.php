<?php
use Restaurant\Booking\StaffAccess;
require_once $_SERVER["DOCUMENT_ROOT"] . "/bitrix/modules/main/include/prolog_admin_before.php"; // первый общий пролог

// подключим языковой файл
IncludeModuleLangFile(__FILE__);
CModule::IncludeModule("restaurant.booking");
use Bitrix\Main\Type\DateTime;
use Restaurant\Booking\Repo\HallRepositoryTable;

$access = StaffAccess::current();
$restaurants = $access->restaurants(StaffAccess::DIRECTOR);
if (!$restaurants) {
    $APPLICATION->AuthForm(GetMessage('ACCESS_DENIED'));
    return;
}
if (($_GET['schedule'] ?? '') === 'Y') {
    require __DIR__ . '/schedule.php';
    return;
}
$canEdit = $canDelete = $access->has(StaffAccess::DIRECTOR);

global $APPLICATION, $USER, $USER_FIELD_MANAGER;
$sTableID = 'booking_hall'; // ID таблицы
$oSort = new CAdminSorting($sTableID, "ID", "desc"); // объект сортировки
$lAdmin = new CAdminList($sTableID, $oSort); // основной объект списка
$APPLICATION->SetTitle(GetMessage('RB_HALLS'));
$arFilter = ['@RESTAURANT_ID' => array_keys($restaurants)];
$arSelect = [];
$arSelect = [
    'ID',
    'RESTAURANT_ID',
    'CODE',
    'NAME',
    'ACTIVE'
];


// ******************************************************************** //
//                           ФИЛЬТР                                     //
// ******************************************************************** //

function CheckFilter()
{
    global $FilterArr, $lAdmin;
    foreach ($FilterArr as $f) {
        global $$f;
    }

    return count($lAdmin->arFilterErrors) == 0;
}

$FilterArr = array(
    "find_id",
    "find_code",
    "find_name",
);

$lAdmin->InitFilter($FilterArr);

// если все значения фильтра корректны, обработаем его
if (CheckFilter()) {
    ($find_id == "") ?: $arFilter['ID'] = $find_id;
    ($find_code == "") ?: $arFilter['CODE'] = "%" . $find_code . "%";
    ($find_name == "") ?: $arFilter['NAME'] = "%" . $find_name . "%";
}



// ******************************************************************** //
//                ОБРАБОТКА ДЕЙСТВИЙ НАД ЭЛЕМЕНТАМИ СПИСКА              //
// ******************************************************************** //

// сохранение отредактированных элементов
if ($lAdmin->EditAction()) {
    $access->requireBatch(true, array_keys($FIELDS));
    // пройдем по списку переданных элементов
    foreach ($FIELDS as $ID => $arFields) {
        if (!$lAdmin->IsUpdated($ID)) {
            continue;
        }

        // сохраним изменения каждого элемента
        $ID = IntVal($ID);
        if (($rsData = HallRepositoryTable::getById($ID)) && ($arData = $rsData->Fetch())) {
            foreach ($arFields as $key => $value) {
                $arData[$key] = $value;
            }

            // $arData['TYPE'] = intval($arData['TYPE']);
            // $arData['STATUS'] = intval($arData['STATUS']);
            // $arData['TRIAL_START'] = $arData['TRIAL_START'] ? new DateTime($arData['TRIAL_START']) : NULL;
            // $arData['SHOWROOM_START'] = $arData['SHOWROOM_START'] ? new DateTime($arData['SHOWROOM_START']) : NULL;
            // $arData['SHOWROOM_START'] = $arData['SHOWROOM_START'] ? new DateTime($arData['SHOWROOM_START']) : NULL;

            $result = \Restaurant\Booking\PlacementService::change(true, $ID, $arFields);
            if (!$result->isSuccess()) {
                $lAdmin->AddGroupError(implode('; ', $result->getErrorMessages()), $ID);
            }
        } else {
            $lAdmin->AddGroupError(GetMessage('RB_RECORD_NOT_FOUND', ['#ID#' => $ID]));
        }

    }
}

// обработка одиночных и групповых действий
if (($arID = $lAdmin->GroupAction())) {
    // Если выбрано "Для всех элементов"
    if (($_REQUEST['action_target'] ?? '') === 'selected') {
        $arID = [];
        $rsData = HallRepositoryTable::getList([
            'select' => ['ID'],
            'filter' => $arFilter,
        ]);

        while ($arRes = $rsData->Fetch()) {
            $arID[] = $arRes['ID'];
        }
    }

    // Обработка одиночных и групповых действий
    $access->requireBatch(true, $arID);
    foreach (array_unique($arID) as $ID) {
        $ID = (int)$ID;

        if ($ID <= 0) {
            continue;
        }

        switch ($_REQUEST['action']) {
            case "delete":
                @set_time_limit(0);

                $result = \Restaurant\Booking\PlacementService::change(true, $ID, null);

                if (!$result->isSuccess()) {
                    $lAdmin->AddGroupError(
                        implode('; ', $result->getErrorMessages()),
                        $ID
                    );
                }

                break;
        }
    }

}

if ($by && $order) {
    $sorting = true;
}

$rsData = HallRepositoryTable::getList(['order' => $sorting ? [$by => $order] : [], 'select' => $arSelect, 'filter' => $arFilter]);

// преобразуем список в экземпляр класса CAdminResult
$rsData = new CAdminResult($rsData, $sTableID);

// аналогично CDBResult инициализируем постраничную навигацию.
$rsData->NavStart();

// отправим вывод переключателя страниц в основной объект $lAdmin
$lAdmin->NavText($rsData->GetNavPrint("nav"));

// ******************************************************************** //
//                ПОДГОТОВКА СПИСКА К ВЫВОДУ                            //
// ******************************************************************** //
// Заряжаем заголовки
$lAdmin->AddHeaders([
    ['id' => 'ID', 'content' => 'ID', 'sort' => 'ID', 'default' => true],
    ['id' => 'RESTAURANT_ID', 'content' => GetMessage('RB_ADDRESS'), 'default' => true],
    ['id' => 'CODE', 'content' => GetMessage('RB_CODE'), 'default' => true],
    ['id' => 'NAME', 'content' => GetMessage('RB_NAME'), 'default' => true],
    ['id' => 'ACTIVE', 'content' => GetMessage('RB_ACTIVE'), 'default' => true],
]);


// Тело

while ($arRes = $rsData->NavNext(true, "f_")):
    $row = $lAdmin->AddRow($f_ID, $arRes);
    $row->AddViewField('RESTAURANT_ID', htmlspecialcharsbx($restaurants[$f_RESTAURANT_ID]['LABEL'] ?? ''));
    $row->AddInputField('NAME', array("size" => 20));
    $row->AddCheckField("ACTIVE");

    $row->AddViewField('ID', $f_ID . ': ' . '<a href="/bitrix/admin/booking_table_list.php?PAGEN_1=&SIZEN_1=20&lang=' . LANGUAGE_ID . '&set_filter=Y&adm_filter_applied=0&find_hall=' . $f_ID . '">' . GetMessage('RB_TABLES') . '</a> |
    <a href="/bitrix/admin/booking_table_edit.php?lang=' . LANGUAGE_ID . '">' . GetMessage('RB_ADD_TABLE') . '</a>');

    // сформируем контекстное меню
    $arActions = array();

    // редактирование элемента
    $arActions[] = array(
        "ICON" => "edit",
        "DEFAULT" => true,
        "TEXT" => GetMessage('RB_EDIT_HALL'),
        "ACTION" => $lAdmin->ActionRedirect("booking_hall_edit.php?ID=" . $f_ID)
    );

    // удаление элемента
    if ($canDelete) {
        $arActions[] = array(
            "ICON" => "delete",
            "TEXT" => GetMessage('RB_DELETE_HALL'),
            "ACTION" => "if(confirm(" . json_encode(GetMessage('RB_CONFIRM_DELETE'), JSON_HEX_APOS | JSON_HEX_QUOT) . ")) " . $lAdmin->ActionDoGroup($f_ID, "delete"),
        );
    }

    // вставим разделитель
    $arActions[] = array("SEPARATOR" => true);

    // если последний элемент - разделитель, почистим мусор.
    if (is_set($arActions[count($arActions) - 1], "SEPARATOR")) {
        unset($arActions[count($arActions) - 1]);
    }

    $row->AddActions($arActions);

endwhile;

// резюме таблицы
$lAdmin->AddFooter(
    array(
        array("title" => GetMessage("MAIN_ADMIN_LIST_SELECTED"), "value" => $rsData->SelectedRowsCount()),
        array("counter" => true, "title" => GetMessage("MAIN_ADMIN_LIST_CHECKED"), "value" => "0"),
    )
);

// групповые действия
$lAdmin->AddGroupActionTable(array(
    "delete" => GetMessage("MAIN_ADMIN_LIST_DELETE"),
));

//добавление элемента
$menu = array();
if ($canEdit)
{
	$menu[] = array(
		'TEXT'	=> GetMessage('HALL_ADMIN_ROWS_ADD_NEW_BUTTON'),
		'TITLE'	=> GetMessage('HALL_ADMIN_ROWS_ADD_NEW_BUTTON'),
		'LINK'	=> 'booking_hall_edit.php?lang='.LANGUAGE_ID,
		'ICON'	=> 'btn_new'
	);
}
$lAdmin->AddAdminContextMenu($menu);

// ******************************************************************** //
//                ВЫВОД                                                 //
// ******************************************************************** //

// альтернативный вывод
$lAdmin->CheckListMode();


require $_SERVER["DOCUMENT_ROOT"] . "/bitrix/modules/main/include/prolog_admin_after.php";

// ******************************************************************** //
//                ВЫВОД ФИЛЬТРА                                         //
// ******************************************************************** //

// объект фильтра
$oFilter = new CAdminFilter(
    "hall_filter",
    array(
        "ID",
        GetMessage('RB_CODE'),
        GetMessage('RB_NAME')
    )
);

?>
<form name="find_form" method="get" action="<? echo $APPLICATION->GetCurPage(); ?>">
    <? $oFilter->Begin(); ?>
    <tr>
        <td>ID:</td>
        <td>
            <input type="text" name="find_id" size="47" value="<? echo htmlspecialchars($find_id) ?>">
        </td>
    </tr>

    <tr>
        <td><?= htmlspecialcharsbx(GetMessage('RB_CODE')) ?>:</td>
        <td>
            <input type="text" name="find_code" size="47" value="<? echo htmlspecialchars($find_code) ?>">
        </td>
    </tr>

    <tr>
        <td><?= htmlspecialcharsbx(GetMessage('RB_NAME')) ?>:</td>
        <td>
            <input type="text" name="find_name" size="47" value="<? echo htmlspecialchars($find_name) ?>">
        </td>
    </tr>

    <?
    $oFilter->Buttons(array("table_id" => $sTableID, "url" => $APPLICATION->GetCurPage(), "form" => "find_form"));
    $oFilter->End();
    ?>
</form>
<?

// таблица списка элементов
$lAdmin->DisplayList();

require $_SERVER["DOCUMENT_ROOT"] . "/bitrix/modules/main/include/epilog_admin.php"; ?>
