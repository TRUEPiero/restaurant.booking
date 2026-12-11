<?php

use Bitrix\Main\Loader;
use Restaurant\Booking\Repo\ReservationRepositoryTable;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable;
use Restaurant\Booking\ReservationService;
use Restaurant\Booking\ReservationTableService;

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
IncludeModuleLangFile(__FILE__);

if (!$USER->IsAdmin() || !Loader::includeModule('restaurant.booking')) {
    $APPLICATION->AuthForm(GetMessage('RB_ACCESS_DENIED'));
}

$APPLICATION->SetTitle(GetMessage('RB_RESERVATIONS'));
$tableId = 'booking_reservation';
$sorting = new CAdminSorting($tableId, 'ID', 'desc');
$list = new CAdminList($tableId, $sorting);
$list->InitFilter(['find_id', 'find_name']);
$findId = (string)($find_id ?? '');
$findName = (string)($find_name ?? '');
$filter = [];
if ($findId !== '') {
    $filter['=ID'] = (int)$findId;
}
if ($findName !== '') {
    $filter['%CONTACT_NAME'] = trim($findName);
}

if (($actionIds = $list->GroupAction()) && check_bitrix_sessid()) {
    if (($_REQUEST['action_target'] ?? '') === 'selected') {
        $all = ReservationRepositoryTable::getList([
            'select' => ['ID'],
            'filter' => $filter,
        ]);
        while ($item = $all->fetch()) {
            $actionIds[] = $item['ID'];
        }
    }
    foreach (array_unique($actionIds) as $id) {
        if (($_REQUEST['action'] ?? '') !== 'delete' || (int)$id <= 0) {
            continue;
        }
        ReservationTableService::deleteByReservationId((int)$id);
        $deleteResult = ReservationRepositoryTable::delete((int)$id);
        if (!$deleteResult->isSuccess()) {
            $list->AddGroupError(implode('; ', $deleteResult->getErrorMessages()), (int)$id);
        }
    }
}

$list->AddHeaders([
    ['id' => 'ID', 'content' => 'ID', 'sort' => 'ID', 'default' => true],
    ['id' => 'CONTACT_NAME', 'content' => GetMessage('RB_NAME'), 'default' => true],
    ['id' => 'CONTACT_PHONE', 'content' => GetMessage('RB_PHONE'), 'default' => true],
    ['id' => 'GUEST_COUNT', 'content' => GetMessage('RB_GUESTS'), 'default' => true],
    ['id' => 'START_AT', 'content' => GetMessage('RB_START'), 'sort' => 'START_AT', 'default' => true],
    ['id' => 'END_AT', 'content' => GetMessage('RB_END'), 'default' => true],
    ['id' => 'HALL', 'content' => GetMessage('RB_HALL'), 'default' => true],
    ['id' => 'TABLES', 'content' => GetMessage('RB_TABLES'), 'default' => true],
    ['id' => 'USER', 'content' => GetMessage('RB_USER'), 'default' => true],
    ['id' => 'STATUS', 'content' => GetMessage('RB_STATUS'), 'default' => true],
]);

$orderField = in_array($by, ['ID', 'START_AT'], true) ? $by : 'ID';
$orderDirection = strtolower((string)$order) === 'asc' ? 'ASC' : 'DESC';
$rows = ReservationRepositoryTable::getList([
    'select' => [
        'ID', 'USER_ID', 'HALL_ID', 'CONTACT_NAME', 'CONTACT_PHONE', 'GUEST_COUNT',
        'START_AT', 'END_AT', 'STATUS',
        'USER_LOGIN' => 'USER.LOGIN',
        'USER_NAME' => 'USER.NAME',
        'USER_LAST_NAME' => 'USER.LAST_NAME',
        'USER_PHONE' => 'USER.PERSONAL_PHONE',
        'HALL_NAME' => 'HALL.NAME',
    ],
    'filter' => $filter,
    'order' => [$orderField => $orderDirection],
]);
$result = new CAdminResult($rows, $tableId);
$result->NavStart();
$list->NavText($result->GetNavPrint(GetMessage('RB_RESERVATIONS')));

$reservations = [];
while ($item = $result->NavNext(true)) {
    $reservations[] = $item;
}

$tablesByReservation = [];
if ($reservations) {
    $links = ReservationTableRepositoryTable::getList([
        'select' => ['RESERVATION_ID', 'TABLE_ID', 'TABLE_NAME' => 'TABLE.NAME'],
        'filter' => ['@RESERVATION_ID' => array_column($reservations, 'ID')],
        'order' => ['TABLE_ID' => 'ASC'],
    ]);
    while ($link = $links->fetch()) {
        $tablesByReservation[(int)$link['RESERVATION_ID']][] = $link;
    }
}

$statuses = ReservationService::getStatuses();
foreach ($reservations as $item) {
    $id = (int)$item['ID'];
    $row = $list->AddRow($id, $item);
    $profileName = trim((string)$item['USER_NAME'] . ' ' . (string)$item['USER_LAST_NAME']);
    $name = $item['CONTACT_NAME'] ?: ($profileName ?: $item['USER_LOGIN']);
    $phone = $item['CONTACT_PHONE'] ?: $item['USER_PHONE'];
    $row->AddViewField('CONTACT_NAME', htmlspecialcharsbx($name ?: GetMessage('RB_NOT_SPECIFIED')));
    $row->AddViewField('CONTACT_PHONE', htmlspecialcharsbx($phone ?: GetMessage('RB_NOT_SPECIFIED')));
    $row->AddViewField('GUEST_COUNT', htmlspecialcharsbx($item['GUEST_COUNT'] ?: GetMessage('RB_NOT_SPECIFIED')));
    $row->AddViewField('STATUS', htmlspecialcharsbx($statuses[(int)$item['STATUS']] ?? GetMessage('RB_UNKNOWN')));

    $hall = $item['HALL_ID']
        ? '<a href="booking_hall_edit.php?ID=' . (int)$item['HALL_ID'] . '&lang=' . LANGUAGE_ID . '">'
            . htmlspecialcharsbx($item['HALL_NAME'] ?: '#' . $item['HALL_ID']) . '</a>'
        : GetMessage('RB_NOT_SELECTED');
    $row->AddViewField('HALL', $hall);

    $user = $item['USER_ID']
        ? '<a href="/bitrix/admin/user_edit.php?ID=' . (int)$item['USER_ID'] . '&lang=' . LANGUAGE_ID . '">'
            . htmlspecialcharsbx($item['USER_LOGIN'] ?: '#' . $item['USER_ID']) . '</a>'
        : GetMessage('RB_GUEST');
    $row->AddViewField('USER', $user);

    $tableLinks = [];
    foreach ($tablesByReservation[$id] ?? [] as $table) {
        $tableLinks[] = '<a href="booking_table_edit.php?ID=' . (int)$table['TABLE_ID'] . '&lang=' . LANGUAGE_ID . '">'
            . htmlspecialcharsbx($table['TABLE_NAME'] ?: '#' . $table['TABLE_ID']) . '</a>';
    }
    $row->AddViewField('TABLES', $tableLinks ? implode(', ', $tableLinks) : GetMessage('RB_NO_PLACE'));
    $row->AddActions([
        [
            'ICON' => 'edit',
            'TEXT' => GetMessage('RB_OPEN'),
            'DEFAULT' => true,
            'ACTION' => $list->ActionRedirect('booking_reservation_edit.php?ID=' . $id . '&lang=' . LANGUAGE_ID),
        ],
        [
            'ICON' => 'delete',
            'TEXT' => GetMessage('RB_DELETE'),
            'ACTION' => 'if (confirm(' . \Bitrix\Main\Web\Json::encode(GetMessage('RB_DELETE_CONFIRM')) . ')) ' . $list->ActionDoGroup($id, 'delete'),
        ],
    ]);
}

$list->AddFooter([
    ['title' => GetMessage('MAIN_ADMIN_LIST_SELECTED'), 'value' => $result->SelectedRowsCount()],
    ['counter' => true, 'title' => GetMessage('MAIN_ADMIN_LIST_CHECKED'), 'value' => '0'],
]);
$list->AddGroupActionTable(['delete' => GetMessage('MAIN_ADMIN_LIST_DELETE')]);
$list->CheckListMode();

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';
?>
<form name="find_form" method="get" action="<?= htmlspecialcharsbx($APPLICATION->GetCurPage()) ?>">
    <?php $filterUi = new CAdminFilter('booking_reservation_filter', ['ID', GetMessage('RB_NAME')]); ?>
    <?php $filterUi->Begin(); ?>
    <tr><td>ID:</td><td><input type="text" name="find_id" value="<?= htmlspecialcharsbx($findId) ?>"></td></tr>
    <tr><td><?= GetMessage('RB_NAME') ?>:</td><td><input type="text" name="find_name" value="<?= htmlspecialcharsbx($findName) ?>"></td></tr>
    <?php $filterUi->Buttons(['table_id' => $tableId, 'url' => $APPLICATION->GetCurPage(), 'form' => 'find_form']); ?>
    <?php $filterUi->End(); ?>
</form>
<?php
$list->DisplayList();
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
