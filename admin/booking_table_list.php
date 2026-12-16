<?php
use Restaurant\Booking\StaffAccess;
require_once $_SERVER["DOCUMENT_ROOT"] . "/bitrix/modules/main/include/prolog_admin_before.php"; // первый общий пролог

// подключим языковой файл
IncludeModuleLangFile(__FILE__);
CModule::IncludeModule("restaurant.booking");
use Restaurant\Booking\Repo\TableRepositoryTable;

$access = StaffAccess::current();
$restaurants = $access->restaurants(StaffAccess::MANAGER);
if (!$restaurants) {
    $APPLICATION->AuthForm(GetMessage('ACCESS_DENIED'));
    return;
}
$canEdit = $canDelete = $access->has(StaffAccess::DIRECTOR);

global $APPLICATION, $USER, $USER_FIELD_MANAGER;
$sTableID = 'booking_table'; // ID таблицы
$oSort = new CAdminSorting($sTableID, "ID", "desc"); // объект сортировки
$lAdmin = new CAdminList($sTableID, $oSort); // основной объект списка
$APPLICATION->SetTitle(GetMessage('RB_TABLES'));
$arFilter = ['@HALL.RESTAURANT_ID' => array_keys($restaurants)];
$arSelect = [];
$arSelect = [
    'ID',
    // 'HALL',
    'NAME',
    'CODE',
    'ACTIVE',
    'HALL_OWNER' => 'HALL.RESTAURANT_ID',
    'HALL_NAME' => 'HALL.NAME'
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
    "find_hall",
);

$lAdmin->InitFilter($FilterArr);

// если все значения фильтра корректны, обработаем его
if (CheckFilter()) {
    ($find_id == "") ?: $arFilter['ID'] = $find_id;
    ($find_code == "") ?: $arFilter['CODE'] = "%" . $find_code . "%";

    ($find_name == "") ?: $arFilter['NAME'] = "%" . $find_name . "%";
    ($find_hall == "") ?: $arFilter['HALL_ID'] = $find_hall;

}



// ******************************************************************** //
//                ОБРАБОТКА ДЕЙСТВИЙ НАД ЭЛЕМЕНТАМИ СПИСКА              //
// ******************************************************************** //

// сохранение отредактированных элементов
if ($lAdmin->EditAction()) {
    $access->requireBatch(false, array_keys($FIELDS));
    // пройдем по списку переданных элементов
    foreach ($FIELDS as $ID => $arFields) {
        if (!$lAdmin->IsUpdated($ID)) {
            continue;
        }

        // сохраним изменения каждого элемента
        $ID = IntVal($ID);
        if (($rsData = TableRepositoryTable::getById($ID)) && ($arData = $rsData->Fetch())) {
            foreach ($arFields as $key => $value) {
                $arData[$key] = $value;
            }

            // $arData['TYPE'] = intval($arData['TYPE']);
            // $arData['STATUS'] = intval($arData['STATUS']);
            // $arData['TRIAL_START'] = $arData['TRIAL_START'] ? new DateTime($arData['TRIAL_START']) : NULL;
            // $arData['SHOWROOM_START'] = $arData['SHOWROOM_START'] ? new DateTime($arData['SHOWROOM_START']) : NULL;
            // $arData['SHOWROOM_START'] = $arData['SHOWROOM_START'] ? new DateTime($arData['SHOWROOM_START']) : NULL;

            $result = \Restaurant\Booking\PlacementService::change(false, $ID, $arFields);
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
        $rsData = TableRepositoryTable::getList([
            'select' => ['ID'],
            'filter' => $arFilter,
        ]);

        while ($arRes = $rsData->Fetch()) {
            $arID[] = $arRes['ID'];
        }
    }

    // Обработка одиночных и групповых действий
    $access->requireBatch(false, $arID);
    foreach (array_unique($arID) as $ID) {
        $ID = (int)$ID;

        if ($ID <= 0) {
            continue;
        }

        switch ($_REQUEST['action']) {
            case "delete":
                @set_time_limit(0);

                $result = \Restaurant\Booking\PlacementService::change(false, $ID, null);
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

function headtags($row)
{
    global $arHeaders;
    foreach ($row as $key => $value) {
        //if($key !== 'PRICE_GUI_ADD')
        if (in_array($key, ['HALL_NAME', 'HALL_OWNER'], true)) continue;

        $arHeaders[] = array(
            'id' => $key,
            'content' => $key,
            'sort' => $key,
            'default' => true,
        );

        $arHeaders[] = array(
            'id' => "HALL",
            'content' => 'HALL',
            'sort' => false,
            'default' => true,
        );
    }
}

if ($by && $order) {
    $sorting = true;
}

$rsData = TableRepositoryTable::getList(['order' => $sorting ? [$by => $order] : [], 'select' => $arSelect, 'filter' => $arFilter]);
if ($row = $rsData->fetch()) {
    headtags($row);
}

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
// $lAdmin->AddHeaders($arHeaders);
$lAdmin->AddHeaders([
    ['id' => 'ID', 'content' => 'ID', 'sort' => 'ID', 'default' => true],
    ['id' => 'CODE', 'content' => GetMessage('RB_CODE'), 'default' => true],
    ['id' => 'NAME', 'content' => GetMessage('RB_NAME'), 'default' => true],
    ['id' => 'ACTIVE', 'content' => GetMessage('RB_ACTIVE'), 'default' => true],
    ['id' => 'HALL', 'content' => GetMessage('RB_HALL'), 'default' => true],
]);

// Тело

while ($arRes = $rsData->NavNext(true, "f_")):
    $prefix = count($restaurants) > 1 ? ($restaurants[$arRes['HALL_OWNER']]['LABEL'] ?? '') . ' / ' : '';
    $row = $lAdmin->AddRow($f_ID, $arRes);
    $editable = $access->allows(StaffAccess::DIRECTOR, (int)$arRes['HALL_OWNER']);
    if ($editable) {
        $row->AddInputField('NAME', array("size" => 20));
        $row->AddCheckField("ACTIVE");
    }

    if ($editable) {
        $row->AddViewField('HALL', '<a href="/bitrix/admin/booking_hall_list.php?PAGEN_1=&SIZEN_1=20&lang=' . LANGUAGE_ID . '&set_filter=Y&adm_filter_applied=0&find_id=' . (int)$arRes['HALL_ID'] . '">' . htmlspecialcharsbx($prefix . $arRes['HALL_NAME']) . '</a>');
    } else {
        $row->AddViewField('HALL', htmlspecialcharsbx($prefix . $arRes['HALL_NAME']));
    }

    // сформируем контекстное меню
    $arActions = array();

    // редактирование элемента
    $arActions[] = array(
        "ICON" => "edit",
        "DEFAULT" => true,
        "TEXT" => GetMessage($editable ? 'RB_EDIT_TABLE' : 'RB_RESTRICTIONS'),
        "ACTION" => $lAdmin->ActionRedirect("booking_table_edit.php?ID=" . $f_ID)
    );

    // удаление элемента
    if ($editable) {
        $arActions[] = array(
            "ICON" => "delete",
            "TEXT" => GetMessage('RB_DELETE_TABLE'),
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
if ($canDelete) {
$lAdmin->AddGroupActionTable(array(
    "delete" => GetMessage("MAIN_ADMIN_LIST_DELETE"),
));
}

//добавление элемента
$menu = array();
if ($canEdit)
{
	$menu[] = array(
		'TEXT'	=> GetMessage('TABLE_ADMIN_ROWS_ADD_NEW_BUTTON'),
		'TITLE'	=> GetMessage('TABLE_ADMIN_ROWS_ADD_NEW_BUTTON'),
		'LINK'	=> 'booking_table_edit.php?lang='.LANGUAGE_ID,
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
    "table_filter",
    array(
        "ID",
        GetMessage('RB_CODE'),
        GetMessage('RB_NAME'),
        GetMessage('RB_HALL'),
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

    <tr>
        <td><?= htmlspecialcharsbx(GetMessage('RB_HALL')) ?>:</td>
        <td>
            <input type="text" name="find_hall" size="47" value="<? echo htmlspecialchars($find_hall) ?>">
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
