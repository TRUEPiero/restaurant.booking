<?php
use Restaurant\Booking\StaffAccess;

use Bitrix\Main\Loader;
use Restaurant\Booking\AvailabilityService;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\TableRepositoryTable;
use Restaurant\Booking\Repo\TableClosureRepositoryTable;

require_once $_SERVER['DOCUMENT_ROOT']
    . '/bitrix/modules/main/include/prolog_admin_before.php';

IncludeModuleLangFile(__FILE__);

$access = Loader::includeModule('restaurant.booking') ? StaffAccess::current() : null;
if (!$access || !$access->has(StaffAccess::MANAGER)) {
    $APPLICATION->AuthForm(GetMessage('RB_ACCESS_DENIED'));
    return;
}

$ID = (int)($_REQUEST['ID'] ?? 0);
$restaurants = $access->restaurants(StaffAccess::MANAGER);
$tableOwner = $ID > 0 ? TableRepositoryTable::getList([
    'select' => ['OWNER' => 'HALL.RESTAURANT_ID'], 'filter' => ['=ID' => $ID],
])->fetch() : null;
$owner = (int)($tableOwner['OWNER'] ?? 0);
$canEditTable = $ID ? $access->allows(StaffAccess::DIRECTOR, $owner) : $access->has(StaffAccess::DIRECTOR);
$closureRequest = isset($_POST['closure_action']) || isset($_POST['closure_delete_id']);
if (($ID && !isset($restaurants[$owner])) || (!$canEditTable && (!$ID || isset($_GET['profile'])
    || ($_SERVER['REQUEST_METHOD'] === 'POST' && (!$closureRequest || !empty($_POST['action'])))))) {
    $APPLICATION->AuthForm(GetMessage('RB_ACCESS_DENIED'));
    return;
}
if ($ID > 0 && isset($_GET['profile'])) {
    require __DIR__ . '/table_profile.php';
    exit;
}
if ($canEditTable && $_SERVER['REQUEST_METHOD'] === 'POST' && !$closureRequest && empty($_POST['action'])) {
    $target = HallRepositoryTable::getById((int)($_POST['HALL_ID'] ?? 0))->fetch();
    if (!$target || ($ID && (int)$target['RESTAURANT_ID'] !== $owner) || !$access->allows(StaffAccess::DIRECTOR, (int)$target['RESTAURANT_ID'])) {
        $APPLICATION->AuthForm(GetMessage('RB_ACCESS_DENIED'));
        return;
    }
}
$message = null;
$bVarsFromForm = false;
$closureWarningIds = [];
$closureInput = ['START_AT' => '', 'END_AT' => '', 'REASON' => ''];

// Вкладки
$aTabs = [
    [
        'DIV' => 'edit1',
        'TAB' => GetMessage('RB_MAIN'),
        'ICON' => 'main_user_edit',
        'TITLE' => GetMessage('RB_TABLE_DETAILS'),
    ],
];
if ($ID > 0) {
    $aTabs[] = [
        'DIV' => 'edit2',
        'TAB' => GetMessage('RB_RESTRICTIONS'),
        'TITLE' => GetMessage('RB_TABLE_CLOSURE'),
    ];
    $aTabs[] = ['DIV' => 'profile', 'TAB' => GetMessage('RB_PROFILE'), 'TITLE' => GetMessage('RB_PROFILE')];
}

if (!$canEditTable) {
    $aTabs = [$aTabs[1]];
}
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
    $result = \Restaurant\Booking\PlacementService::change(false, $ID, null);

    if ($result->isSuccess()) {
        LocalRedirect(
            'booking_table_list.php?lang=' . LANGUAGE_ID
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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ID > 0
    && (isset($_POST['closure_action']) || isset($_POST['closure_delete_id']))) {
    try {
        if (!check_bitrix_sessid()) {
            throw new \RuntimeException(GetMessage('RB_SESSION_EXPIRED'));
        }
        if (isset($_POST['closure_delete_id'])) {
            try {
                $locks = \Restaurant\Booking\AvailabilityLocks::catalog();
            } catch (\Restaurant\Booking\BookingConflictException $error) {
                throw new \RuntimeException(GetMessage('RB_AVAILABILITY_CHANGED'));
            }
            try {
                $closureId = (int)$_POST['closure_delete_id'];
                $closure = TableClosureRepositoryTable::getList([
                    'select' => ['ID'], 'filter' => ['=ID' => $closureId, '=TABLE_ID' => $ID], 'limit' => 1,
                ])->fetch();
                if (!$closure) {
                    throw new \InvalidArgumentException(GetMessage('RB_CLOSURE_NOT_FOUND'));
                }
                $result = TableClosureRepositoryTable::delete($closureId);
                if (!$result->isSuccess()) {
                    throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
                }
                \Restaurant\Booking\HostessUpdates::changed($owner);
                LocalRedirect('booking_table_edit.php?ID=' . $ID . '&lang=' . LANGUAGE_ID
                    . '&closure_deleted=Y&' . $tabControl->ActiveTabParam());
            } finally {
                $locks->release();
            }
        } else {
            $closureInput = [
                'START_AT' => (string)($_POST['START_AT'] ?? ''),
                'END_AT' => (string)($_POST['END_AT'] ?? ''),
                'REASON' => trim((string)($_POST['REASON'] ?? '')),
            ];
            $confirmedIds = ($_POST['confirm_closure'] ?? '') === 'Y'
                ? (array)($_POST['closure_warning_ids'] ?? []) : null;
            $outcome = AvailabilityService::createTableClosure(
                $ID, $closureInput['START_AT'], $closureInput['END_AT'], $closureInput['REASON'], $confirmedIds
            );
            $closureWarningIds = $outcome['affectedIds'];
            if ($outcome['id']) {
                LocalRedirect('booking_table_edit.php?ID=' . $ID . '&lang=' . LANGUAGE_ID
                    . '&closure_saved=Y&' . $tabControl->ActiveTabParam());
            }
        }
    } catch (\Throwable $error) {
        $message = new CAdminMessage(['MESSAGE' => GetMessage('RB_CLOSURE_CHANGE_FAILED'),
            'DETAILS' => $error->getMessage(), 'TYPE' => 'ERROR']);
    }
}

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === ''
    && !isset($_POST['closure_action'])
    && !isset($_POST['closure_delete_id'])
    && check_bitrix_sessid()
) {
    $arFields = [
        'CODE' => trim($_POST['CODE'] ?? ''),
        'NAME' => trim($_POST['NAME'] ?? ''),
        'HALL_ID' => trim($_POST['HALL_ID'] ?? ''),
        'JOIN_IDS' => (array)($_POST['JOIN_IDS'] ?? []),
        'ACTIVE' => ($_POST['ACTIVE'] ?? 'N') === 'Y' ? 'Y' : 'N',
    ];

    try {
        if ($ID > 0) {
            // Обновление
            $result = \Restaurant\Booking\PlacementService::change(false, $ID, $arFields, (string)($_POST['placement_confirmation'] ?? ''));
        } else {
            // Добавление
            $result = \Restaurant\Booking\PlacementService::change(false, $ID, $arFields);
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
                'MESSAGE' => GetMessage('RB_SAVE_ERROR'),
                'DETAILS' => implode('; ', $result->getErrorMessages()),
                'TYPE' => 'ERROR',
            ]);

            $bVarsFromForm = true;
        }

    } catch (\Throwable $e) {
        $message = new CAdminMessage([
            'MESSAGE' => GetMessage('RB_SAVE_ERROR'),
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

$restaurants = $access->restaurants(StaffAccess::DIRECTOR);
$halls = HallRepositoryTable::getList([
    'select' => ['ID', 'NAME', 'RESTAURANT_ID'],
    'filter' => $owner ? ['=RESTAURANT_ID' => $owner] : ['@RESTAURANT_ID' => array_keys($restaurants)],
]);
while($row = $halls->fetch()){
    $prefix = count($restaurants) > 1 ? $restaurants[$row['RESTAURANT_ID']]['LABEL'] . ' / ' : '';
    $filter_hall_names[] = $prefix . $row['NAME'];
    $filter_hall_ids[] = $row['ID'];
}


// ******************************************************************** //
//                           ЗАГОЛОВОК                                  //
// ******************************************************************** //

$APPLICATION->SetTitle(
    $ID > 0
        ? GetMessage('RB_EDIT_TABLE') . ' #' . $ID
        : GetMessage('RB_ADD_TABLE')
);
$APPLICATION->SetAdditionalCSS('/local/css/restaurant.booking/admin/table-edit.css?v='
    . filemtime(__DIR__ . '/../include/css/admin/table-edit.css'));

require $_SERVER['DOCUMENT_ROOT']
    . '/bitrix/modules/main/include/prolog_admin_after.php';


// ******************************************************************** //
//                         КОНТЕКСТНОЕ МЕНЮ                             //
// ******************************************************************** //

$aMenu = [
    [
        'TEXT' => GetMessage('RB_TABLES'),
        'TITLE' => GetMessage('RB_TABLES'),
        'LINK' => 'booking_table_list.php?lang=' . LANGUAGE_ID,
        'ICON' => 'btn_list',
    ],
];

if ($ID > 0 && $canEditTable) {
    $aMenu[] = ['SEPARATOR' => 'Y'];

    $aMenu[] = [
        'TEXT' => GetMessage('RB_ADD_TABLE'),
        'TITLE' => GetMessage('RB_ADD_TABLE'),
        'LINK' => 'booking_table_edit.php?lang=' . LANGUAGE_ID,
        'ICON' => 'btn_new',
    ];

    $aMenu[] = [
        'TEXT' => GetMessage('RB_DELETE_TABLE'),
        'TITLE' => GetMessage('RB_DELETE_TABLE'),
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
        'MESSAGE' => GetMessage('RB_TABLE_SAVED'),
        'TYPE' => 'OK',
    ]);
}

if ($message) {
    echo $message->Show();
}
if (($_GET['closure_saved'] ?? '') === 'Y') {
    CAdminMessage::ShowMessage(['MESSAGE' => GetMessage('RB_CLOSURE_SAVED'), 'TYPE' => 'OK']);
}
if (($_GET['closure_deleted'] ?? '') === 'Y') {
    CAdminMessage::ShowMessage(['MESSAGE' => GetMessage('RB_CLOSURE_DELETED'), 'TYPE' => 'OK']);
}
if ($closureWarningIds) {
    echo (new CAdminMessage(['MESSAGE' => GetMessage('RB_CLOSURE_WARNING', ['#COUNT#' => count($closureWarningIds)]),
        'DETAILS' => implode(', ', array_map(static function ($id) {
            return '<a href="booking_reservation_board.php?search=' . $id . '">#' . $id . '</a>';
        }, $closureWarningIds)), 'HTML' => true, 'TYPE' => 'ERROR']))->Show();
}

?>

<form
    method="POST"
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

    <?php if ($canEditTable): ?>
    <?php $tabControl->BeginNextTab(); ?>

    <?php if ($ID > 0): ?>
        <tr>
            <td width="40%">ID:</td>
            <td width="60%"><?= $ID ?></td>
        </tr>
    <?php endif; ?>

    <tr>
        <td width="40%"><?= GetMessage('RB_ACTIVE') ?>:</td>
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
        <td><?= GetMessage('RB_CODE') ?>:</td>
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
        <td><?= GetMessage('RB_NAME') ?>:</td>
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
        <td><?= GetMessage('RB_HALL') ?>:</td>
        <td>
        <?php
        $arr = array(
            "reference" => $filter_hall_names,
            "reference_id" => $filter_hall_ids
        );
        echo SelectBoxFromArray("HALL_ID", $arr, (int)($data['HALL_ID'] ?? 0));
        ?>
        </td>
    </tr>

    <?php if ($ID > 0): ?>
        <tr>
            <td><?= htmlspecialcharsbx(GetMessage('RB_JOIN_TABLES')) ?>:</td>
            <td>
                <?php
                $joined = is_array($data['JOIN_IDS'] ?? null) ? array_map('intval', $data['JOIN_IDS'])
                    : (json_decode($data['JOIN_IDS'] ?? '[]', true) ?: []);
                $partners = TableRepositoryTable::getList([
                    'select' => ['ID', 'NAME'],
                    'filter' => ['=HALL_ID' => (int)$data['HALL_ID'], '!=ID' => $ID],
                    'order' => ['ID' => 'ASC'],
                ]);
                while ($partner = $partners->fetch()): ?>
                    <label><input type="checkbox" name="JOIN_IDS[]" value="<?= (int)$partner['ID'] ?>"
                        <?= in_array((int)$partner['ID'], $joined, true) ? 'checked' : '' ?>>
                        <?= htmlspecialcharsbx($partner['NAME']) ?> (#<?= (int)$partner['ID'] ?>)</label><br>
                <?php endwhile ?>
            </td>
        </tr>
    <?php endif; ?>
    <?php endif; ?>
    <?php if ($ID > 0): ?>
        <?php $tabControl->BeginNextTab(); ?>
        <tr><td colspan="2"><h3 class="booking-closure-heading"><?= GetMessage('RB_ADD_CLOSURE') ?></h3></td></tr>
        <tr>
            <td width="40%"><?= GetMessage('RB_FROM') ?>:</td>
            <td width="60%"><input type="datetime-local" name="START_AT" value="<?= htmlspecialcharsbx($closureInput['START_AT']) ?>"></td>
        </tr>
        <tr>
            <td><?= GetMessage('RB_TO') ?>:</td>
            <td><input type="datetime-local" name="END_AT" value="<?= htmlspecialcharsbx($closureInput['END_AT']) ?>"></td>
        </tr>
        <tr>
            <td><?= GetMessage('RB_REASON') ?>:</td>
            <td><input type="text" name="REASON" maxlength="1000" size="50" value="<?= htmlspecialcharsbx($closureInput['REASON']) ?>"></td>
        </tr>
        <?php if ($closureWarningIds): ?>
            <tr><td><?= GetMessage('RB_CONFIRMATION') ?>:</td><td><label><input type="checkbox" name="confirm_closure" value="Y"> <?= GetMessage('RB_KEEP_RESERVATIONS') ?></label></td></tr>
            <?php foreach ($closureWarningIds as $warningId): ?>
                <input type="hidden" name="closure_warning_ids[]" value="<?= (int)$warningId ?>">
            <?php endforeach; ?>
        <?php endif; ?>
        <tr><td></td><td><button type="submit" name="closure_action" value="add"><?= GetMessage('RB_ADD_PERIOD') ?></button></td></tr>
        <?php $closureRows = TableClosureRepositoryTable::getList([
            'select' => ['ID', 'START_AT', 'END_AT', 'REASON'],
            'filter' => ['=TABLE_ID' => $ID], 'order' => ['START_AT' => 'ASC'],
        ]); ?>
        <tr><td colspan="2">
            <h3 class="booking-closure-heading"><?= GetMessage('RB_ADDED_PERIODS') ?></h3>
            <div class="booking-closure-list-wrap">
                <table class="booking-closure-list">
                    <thead><tr><th><?= GetMessage('RB_FROM') ?></th><th><?= GetMessage('RB_TO') ?></th><th><?= GetMessage('RB_REASON_SHORT') ?></th><th><span class="booking-closure-sr-only"><?= GetMessage('RB_ACTIONS') ?></span></th></tr></thead>
                    <tbody>
                        <?php $hasClosures = false; ?>
                        <?php while ($closure = $closureRows->fetch()): ?>
                            <?php $hasClosures = true; ?>
                            <tr>
                                <td><?= htmlspecialcharsbx($closure['START_AT']->format('d.m.Y H:i')) ?></td>
                                <td><?= htmlspecialcharsbx($closure['END_AT']->format('d.m.Y H:i')) ?></td>
                                <td><?= htmlspecialcharsbx($closure['REASON'] ?: '—') ?></td>
                                <td><button class="adm-btn" type="submit" name="closure_delete_id" value="<?= (int)$closure['ID'] ?>"><?= GetMessage('RB_DELETE') ?></button></td>
                            </tr>
                        <?php endwhile; ?>
                        <?php if (!$hasClosures): ?>
                            <tr><td colspan="4" class="booking-closure-empty"><?= GetMessage('RB_NO_CLOSURES') ?></td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </td></tr>
        <?php if ($canEditTable): ?>
        <?php $tabControl->BeginNextTab(); ?>
        <tr><td colspan="2">
            <iframe loading="lazy" width="100%" height="550" frameborder="0" title="<?= htmlspecialcharsbx(GetMessage('RB_PROFILE')) ?>"
                src="booking_table_edit.php?profile=Y&amp;ID=<?= $ID ?>&amp;lang=<?= LANGUAGE_ID ?>"></iframe>
        </td></tr>
        <?php endif; ?>
    <?php endif; ?>

    <!-- ************************************************************ -->
    <!--                          КНОПКИ                             -->
    <!-- ************************************************************ -->

    <?php

    $tabControl->Buttons([
        'disabled' => !$canEditTable,
        'back_url' => 'booking_table_list.php?lang=' . LANGUAGE_ID,
    ]);

    $tabControl->End();

    ?>

</form>

<script>
    function deleteHall() {
        if (!confirm(<?= \Bitrix\Main\Web\Json::encode(GetMessage('RB_DELETE_CONFIRM')) ?>)) {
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
