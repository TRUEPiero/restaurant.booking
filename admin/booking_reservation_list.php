<?php
require_once $_SERVER["DOCUMENT_ROOT"] . "/bitrix/modules/main/include/prolog_admin_before.php"; // первый общий пролог

// подключим языковой файл
IncludeModuleLangFile(__FILE__);
CModule::IncludeModule("restaurant.booking");
use Restaurant\Booking\Repo\ReservationRepositoryTable;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable;
use Restaurant\Booking\ReservationTableService;


if (!$USER->IsAdmin()) {
    $APPLICATION->AuthForm(GetMessage("ACCESS_DENIED"));
}

$canEdit = false;
$canDelete = false;

if ($USER->isAdmin())
{
    $canEdit = $canDelete = true;
}

global $APPLICATION, $USER, $USER_FIELD_MANAGER;
$sTableID = 'booking_reservation'; // ID таблицы
$oSort = new CAdminSorting($sTableID, "ID", "desc"); // объект сортировки
$lAdmin = new CAdminList($sTableID, $oSort); // основной объект списка
$APPLICATION->SetTitle('Reservations');
$arFilter = [];
$arSelect = [
    'ID', 
    'USER_EMAIL' => 'USER.EMAIL',
    'START_AT',
    'END_AT',
    'STATUS',
    'COMMENT' => 'COMMENT_TEXT',
    'CREATED_AT',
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
    "find_name",
);

$lAdmin->InitFilter($FilterArr);

// если все значения фильтра корректны, обработаем его
if (CheckFilter()) {
    ($find_id == "") ?: $arFilter['ID'] = $find_id;
    ($find_name == "") ?: $arFilter['NAME'] = "%" . $find_name . "%";
}

function getReservationTables(int $reservationID) {
    // Получаем связи бронирований со столиками
    $tablesByReservation = [];

    $reservationTables = ReservationTableRepositoryTable::getList([
        'select' => [
            'TABLE_ID',
            'TABLE_NAME' => 'TABLE.NAME'
        ],
        'filter' => [
            'RESERVATION_ID' => $reservationID
        ]
    ]);

    while ($link = $reservationTables->fetch()) {
        $tablesByReservation[] = $link;
    }

    return $tablesByReservation;
}



// ******************************************************************** //
//                ОБРАБОТКА ДЕЙСТВИЙ НАД ЭЛЕМЕНТАМИ СПИСКА              //
// ******************************************************************** //

// сохранение отредактированных элементов
if ($lAdmin->EditAction() && $USER->IsAdmin()) {
    // пройдем по списку переданных элементов
    foreach ($FIELDS as $ID => $arFields) {
        if (!$lAdmin->IsUpdated($ID)) {
            continue;
        }

        // сохраним изменения каждого элемента
        $ID = IntVal($ID);
        if (($rsData = ReservationRepositoryTable::getById($ID)) && ($arData = $rsData->Fetch())) {
            foreach ($arFields as $key => $value) {
                $arData[$key] = $value;
            }

            // $arData['TYPE'] = intval($arData['TYPE']);
            // $arData['STATUS'] = intval($arData['STATUS']);
            // $arData['TRIAL_START'] = $arData['TRIAL_START'] ? new DateTime($arData['TRIAL_START']) : NULL;
            // $arData['SHOWROOM_START'] = $arData['SHOWROOM_START'] ? new DateTime($arData['SHOWROOM_START']) : NULL;
            // $arData['SHOWROOM_START'] = $arData['SHOWROOM_START'] ? new DateTime($arData['SHOWROOM_START']) : NULL;

            $result = ReservationRepositoryTable::Update($ID, $arData);
            if (!$result->isSuccess()) {
                AddMessage2Log(var_export($result->getErrorMessages()));
                $lAdmin->AddGroupError($result->getErrorMessages());
            }
        } else {
            $lAdmin->AddGroupError("Record with ID =" . $ID . " not found");
        }

    }
}

// обработка одиночных и групповых действий
if (($arID = $lAdmin->GroupAction()) && $USER->IsAdmin()) {
    // Если выбрано "Для всех элементов"
    if (($_REQUEST['action_target'] ?? '') === 'selected') {
        $rsData = ReservationRepositoryTable::getList([
            'select' => ['ID'],
            'filter' => $arFilter,
        ]);

        while ($arRes = $rsData->Fetch()) {
            $arID[] = $arRes['ID'];
        }
    }

    // Обработка одиночных и групповых действий
    foreach (array_unique($arID) as $ID) {
        $ID = (int)$ID;

        if ($ID <= 0) {
            continue;
        }

        switch ($_REQUEST['action']) {
            case "delete":
                @set_time_limit(0);

                ReservationTableService::deleteByReservationId($ID);
                $result = ReservationRepositoryTable::delete($ID);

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
        $arHeaders[] = array(
            'id' => $key,
            'content' => $key,
            'sort' => $key,
            'default' => true,
        );

        $arHeaders[] = [
            'id' => 'TABLES',
            'content' => 'TABLES',
            'sort' => false,
            'default' => true,
        ];
    }
}

if ($by && $order) {
    $sorting = true;
}

$rsData = ReservationRepositoryTable::getList(['order' => $sorting ? [$by => $order] : [], 'select' => $arSelect, 'filter' => $arFilter]);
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
$lAdmin->AddHeaders($arHeaders);

// Тело
while ($arRes = $rsData->NavNext(true, "f_")):
    $row = $lAdmin->AddRow($f_ID, $arRes);
    $tables = getReservationTables($f_ID);
    
    $links = '';
    foreach ($tables as $table) {
        $links .= '<a href="/bitrix/admin/booking_table_edit.php?lang=ru&ID=' . $table['TABLE_ID'] . '">' . $table['TABLE_NAME'] . '</a> ';
    }

    $row->AddViewField(
        'TABLES', 
        $links
    );
    
    // сформируем контекстное меню
    $arActions = array();

    // редактирование элемента
    $arActions[] = array(
        "ICON" => "edit",
        "DEFAULT" => true,
        "TEXT" => 'Edit reservation',
        "ACTION" => $lAdmin->ActionRedirect("booking_reservation_edit.php?ID=" . $f_ID)
    );

    // удаление элемента
    if ($POST_RIGHT >= "W") {
        $arActions[] = array(
            "ICON" => "delete",
            "TEXT" => "Delete Object",
            "ACTION" => "if(confirm('Delete?')) " . $lAdmin->ActionDoGroup($f_ID, "delete"),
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
    "reserves_filter",
    array(
        "ID",
        "NAME",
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
        <td>NAME:</td>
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
