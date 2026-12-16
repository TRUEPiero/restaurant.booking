<?php

use Bitrix\Main\Loader;
use Restaurant\Booking\Repo\ReservationRepositoryTable;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\TableRepositoryTable;
use Restaurant\Booking\ReservationService;
use Restaurant\Booking\CrmSyncService;


require_once $_SERVER['DOCUMENT_ROOT']
    . '/bitrix/modules/main/include/prolog_admin_before.php';

IncludeModuleLangFile(__FILE__);

if (!$USER->IsAdmin() || !Loader::includeModule('restaurant.booking')) {
    $APPLICATION->AuthForm(GetMessage('RB_ACCESS_DENIED'));
}

$ID = (int)($_REQUEST['ID'] ?? 0);
$message = null;

// Вкладки
$aTabs = [
    [
        'DIV' => 'edit1',
        'TAB' => GetMessage('RB_MAIN'),
        'ICON' => 'main_user_edit',
        'TITLE' => GetMessage('RB_RESERVATION_DETAILS'),
    ],
];

$tabControl = new CAdminTabControl('tabControl', $aTabs);


// ******************************************************************** //
//                       ПОЛУЧЕНИЕ БРОНИ                                //
// ******************************************************************** //

$data = $ID > 0
    ? ReservationRepositoryTable::getById($ID)->fetch()
    : null;

if (!$data) {
    LocalRedirect(
        'booking_reservation_list.php?lang=' . LANGUAGE_ID
    );
}

$statuses = ReservationService::getStatuses();

$currentStatus = (int)$data['STATUS'];

$allowed = ReservationService::getAllowedTransitions(
    $currentStatus
);


// ******************************************************************** //
//                          СОХРАНЕНИЕ                                  //
// ******************************************************************** //

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && (isset($_POST['save']) || isset($_POST['apply']) || isset($_POST['assign']) || isset($_POST['crm_retry']))
) {
    try {
        if (!check_bitrix_sessid()) {
            throw new \RuntimeException(GetMessage('RB_SESSION_EXPIRED'));
        }

        if (isset($_POST['crm_retry'])) {
            if ($_POST['crm_retry'] === 'amocrm') {
                \Restaurant\Booking\AmoSync::reconcile($ID, (int)$data['RESTAURANT_ID'], (string)($_POST['resolution'] ?? ''));
            } elseif (in_array($_POST['crm_retry'], ['Y', 'bitrix24'], true)) {
                CrmSyncService::retry($ID);
            } else {
                throw new \InvalidArgumentException(GetMessage('RB_CRM_ERROR'));
            }
        } elseif (isset($_POST['assign'])) {
            ReservationService::assignTables(
                $ID,
                $_POST['ASSIGN_HALL_ID'] ?? 0,
                $_POST['ASSIGN_TABLE_IDS'] ?? []
            );
        } else {
            $status = (int)($_POST['STATUS'] ?? $currentStatus);
            if (!array_key_exists($status, $statuses)) {
                throw new \RuntimeException(GetMessage('RB_UNKNOWN_STATUS'));
            }
            if ($status !== $currentStatus) {
                ReservationService::changeStatus($ID, $status);
            }
        }

        if (isset($_POST['apply']) || isset($_POST['assign']) || isset($_POST['crm_retry'])) {
            LocalRedirect(
                'booking_reservation_edit.php?ID=' . $ID
                . '&mess=ok&lang=' . LANGUAGE_ID
                . '&' . $tabControl->ActiveTabParam()
            );
        } else {
            LocalRedirect(
                'booking_reservation_list.php?lang=' . LANGUAGE_ID
            );
        }

    } catch (\Throwable $e) {
        $message = new CAdminMessage([
            'MESSAGE' => GetMessage('RB_SAVE_ERROR'),
            'DETAILS' => $e->getMessage(),
            'TYPE' => 'ERROR',
        ]);
    }
}


// ******************************************************************** //
//                       ПОДГОТОВКА ДАННЫХ                              //
// ******************************************************************** //

// Зал
$hall = $data['HALL_ID']
    ? HallRepositoryTable::getById((int)$data['HALL_ID'])->fetch()
    : null;


// Столики
$tableIds = [];
$tableNames = [];

$links = ReservationTableRepositoryTable::getList([
    'select' => ['TABLE_ID'],
    'filter' => [
        '=RESERVATION_ID' => $ID,
    ],
]);

while ($link = $links->fetch()) {
    $tableIds[] = (int)$link['TABLE_ID'];
}

if (!empty($tableIds)) {
    $tables = TableRepositoryTable::getList([
        'select' => ['ID', 'NAME'],
        'filter' => [
            '@ID' => $tableIds,
        ],
    ]);

    while ($table = $tables->fetch()) {
        $tableNames[$table['ID']] = $table['NAME'];
    }
}


// Пользователь
$userRow = $data['USER_ID'] ? CUser::GetByID((int)$data['USER_ID'])->Fetch() : null;

$userName = $userRow
    ? $userRow['LOGIN'] . ' ('
        . trim($userRow['NAME'] . ' ' . $userRow['LAST_NAME'])
        . ')'
    : GetMessage('RB_GUEST');
$contactName = $data['CONTACT_NAME']
    ?: ($userRow ? trim($userRow['NAME'] . ' ' . $userRow['LAST_NAME']) ?: $userRow['LOGIN'] : '');
$contactPhone = $data['CONTACT_PHONE'] ?: ($userRow['PERSONAL_PHONE'] ?? '');

$activeHalls = [];
$hallRows = HallRepositoryTable::getList([
    'select' => ['ID', 'NAME'],
    'filter' => ['=ACTIVE' => 'Y'],
    'order' => ['NAME' => 'ASC'],
]);
while ($activeHall = $hallRows->fetch()) {
    $activeHalls[(int)$activeHall['ID']] = $activeHall;
}
$tablesByHall = [];
if ($activeHalls) {
    $tableRows = TableRepositoryTable::getList([
        'select' => ['ID', 'NAME', 'HALL_ID', 'CAPACITY'],
        'filter' => ['=ACTIVE' => 'Y', '@HALL_ID' => array_keys($activeHalls)],
        'order' => ['NAME' => 'ASC'],
    ]);
    while ($table = $tableRows->fetch()) {
        $tablesByHall[(int)$table['HALL_ID']][] = $table;
    }
}
$assignmentHallId = (int)($_POST['ASSIGN_HALL_ID'] ?? $data['HALL_ID'] ?? 0);
$assignmentTableIds = array_map('intval', (array)($_POST['ASSIGN_TABLE_IDS'] ?? []));
$canAssign = !$tableIds && in_array($currentStatus, [
    ReservationRepositoryTable::STATUS_NEW,
    ReservationRepositoryTable::STATUS_APPROVED,
], true);
$crm = CrmSyncService::summaries([$ID])[$ID] ?? ['status' => 'not_required', 'error' => '', 'links' => []];
IncludeModuleLangFile(__DIR__ . '/booking_reservation_board.php');
$recipients = ['bitrix24' => $crm];
$amo = \Restaurant\Booking\AmoSync::summaries([$ID]);
if (isset($amo[$ID])) {
    $recipients['amocrm'] = $amo[$ID];
}
$crmLabels = [
    'not_required' => GetMessage('RB_CRM_NOT_REQUIRED'), 'pending' => GetMessage('RB_CRM_PENDING'),
    'sending' => GetMessage('RB_CRM_SENDING'), 'sent' => GetMessage('RB_CRM_SENT'),
    'error' => GetMessage('RB_CRM_ERROR'),
];


// Доступные статусы
$filter_status_names = [];
$filter_status_ids = [];

$availableStatuses = array_unique(
    array_merge([$currentStatus], $allowed)
);

foreach ($availableStatuses as $status) {
    $filter_status_ids[] = $status;
    $filter_status_names[] = $statuses[$status]
        ?? GetMessage('RB_UNKNOWN_STATUS');
}


// ******************************************************************** //
//                           ЗАГОЛОВОК                                  //
// ******************************************************************** //

$APPLICATION->SetTitle(GetMessage('RB_EDIT_RESERVATION') . ' #' . $ID);

$APPLICATION->SetAdditionalCSS('/local/css/restaurant.booking/admin/workspace.css');
require $_SERVER['DOCUMENT_ROOT']
    . '/bitrix/modules/main/include/prolog_admin_after.php';


// ******************************************************************** //
//                         КОНТЕКСТНОЕ МЕНЮ                             //
// ******************************************************************** //

$aMenu = [
    [
        'TEXT' => GetMessage('RB_RESERVATIONS'),
        'TITLE' => GetMessage('RB_RESERVATIONS'),
        'LINK' => 'booking_reservation_list.php?lang=' . LANGUAGE_ID,
        'ICON' => 'btn_list',
    ],
];

$context = new CAdminContextMenu($aMenu);
$context->Show();


// ******************************************************************** //
//                            СООБЩЕНИЯ                                //
// ******************************************************************** //

if (($_REQUEST['mess'] ?? '') === 'ok') {
    CAdminMessage::ShowMessage([
        'MESSAGE' => GetMessage('RB_SAVED'),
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
    class="rb-booking-edit"
>

    <?= bitrix_sessid_post() ?>

    <input type="hidden" name="ID" value="<?= $ID ?>">
    <input type="hidden" name="lang" value="<?= LANGUAGE_ID ?>">

    <?php $tabControl->Begin(); ?>

    <!-- ************************************************************ -->
    <!--                    ВКЛАДКА: ОСНОВНОЕ                        -->
    <!-- ************************************************************ -->

    <?php $tabControl->BeginNextTab(); ?>

    <tr>
        <td width="40%">ID:</td>
        <td width="60%"><?= $ID ?></td>
    </tr>

    <tr>
        <td><?= GetMessage('RB_USER') ?>:</td>
        <td>
            <?php if ($userRow): ?>
            <a href="/bitrix/admin/user_edit.php?lang=<?= LANGUAGE_ID ?>&ID=<?= (int)$data['USER_ID'] ?>">
                <?= htmlspecialcharsbx($userName) ?>
            </a>
            <?php else: ?>
                <?= GetMessage('RB_GUEST') ?>
            <?php endif; ?>
        </td>
    </tr>

    <tr><td><?= GetMessage('RB_GUEST_NAME') ?>:</td><td><?= htmlspecialcharsbx($contactName ?: GetMessage('RB_NOT_SPECIFIED')) ?></td></tr>
    <tr><td><?= GetMessage('RB_PHONE') ?>:</td><td><?= htmlspecialcharsbx($contactPhone ?: GetMessage('RB_NOT_SPECIFIED')) ?></td></tr>
    <tr><td><?= GetMessage('RB_GUEST_COUNT') ?>:</td><td><?= htmlspecialcharsbx($data['GUEST_COUNT'] ?: GetMessage('RB_NOT_SPECIFIED')) ?></td></tr>

    <tr>
        <td><?= GetMessage('RB_HALL') ?>:</td>
        <td>
            <?php if ($hall): ?>
            <a href="booking_hall_edit.php?lang=<?= LANGUAGE_ID ?>&ID=<?= (int)$data['HALL_ID'] ?>">
                <?= htmlspecialcharsbx($hall['NAME']) ?>
            </a>
            <?php else: ?>
                <?= GetMessage('RB_NOT_SELECTED') ?>
            <?php endif; ?>
        </td>
    </tr>

    <tr>
        <td><?= GetMessage('RB_TABLES') ?>:</td>
        <td>
            <?php if (empty($tableIds)): ?>

                <?= GetMessage('RB_NOT_SPECIFIED_PLURAL') ?>

            <?php else: ?>

                <?php foreach ($tableIds as $tableId): ?>

                    <div>
                        <a href="booking_table_edit.php?lang=<?= LANGUAGE_ID ?>&ID=<?= $tableId ?>">
                            <?= htmlspecialcharsbx(
                                $tableNames[$tableId] ?? '#' . $tableId
                            ) ?>
                        </a>
                    </div>

                <?php endforeach; ?>

            <?php endif; ?>
        </td>
    </tr>

    <?php if ($canAssign && $activeHalls): ?>
    <tr>
        <td><?= GetMessage('RB_ASSIGN_PLACE') ?>:</td>
        <td>
            <select name="ASSIGN_HALL_ID" id="assignment-hall">
                <option value="0"><?= GetMessage('RB_SELECT_HALL') ?></option>
                <?php foreach ($activeHalls as $hallId => $activeHall): ?>
                    <option value="<?= $hallId ?>" <?= $assignmentHallId === $hallId ? 'selected' : '' ?>>
                        <?= htmlspecialcharsbx($activeHall['NAME']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <?php foreach ($activeHalls as $hallId => $activeHall): ?>
                <div class="assignment-tables" data-hall-id="<?= $hallId ?>">
                    <?php foreach ($tablesByHall[$hallId] ?? [] as $table): ?>
                        <label>
                            <input type="checkbox" name="ASSIGN_TABLE_IDS[]" value="<?= (int)$table['ID'] ?>"
                                <?= in_array((int)$table['ID'], $assignmentTableIds, true) ? 'checked' : '' ?>>
                            <?= htmlspecialcharsbx($table['NAME']) ?> · <?= (int)$table['CAPACITY'] ?> <?= GetMessage('RB_SEATS') ?>
                        </label><br>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
            <button type="submit" name="assign" value="Y"><?= GetMessage('RB_ASSIGN_TABLES') ?></button>
        </td>
    </tr>
    <?php endif; ?>

    <tr>
        <td><?= GetMessage('RB_START_AT') ?>:</td>
        <td>
            <?= htmlspecialcharsbx((string)$data['START_AT']) ?>
        </td>
    </tr>

    <tr>
        <td><?= GetMessage('RB_END_AT') ?>:</td>
        <td>
            <?= htmlspecialcharsbx((string)$data['END_AT']) ?>
        </td>
    </tr>

    <tr>
        <td><?= GetMessage('RB_CREATED_AT') ?>:</td>
        <td>
            <?= htmlspecialcharsbx((string)$data['CREATED_AT']) ?>
        </td>
    </tr>

    <tr>
        <td><?= GetMessage('RB_COMMENT') ?>:</td>
        <td>
            <?= nl2br(
                htmlspecialcharsbx($data['COMMENT_TEXT'] ?? '')
            ) ?>
        </td>
    </tr>

    <?php foreach ($recipients as $provider => $crm): ?>
    <tr><td><?= GetMessage('RB_LOG_' . strtoupper($provider)) ?>:</td><td>
        <?= htmlspecialcharsbx($crmLabels[$crm['status']] ?? $crm['status']) ?>
        <?php if ($crm['error'] !== ''): ?> · <?= htmlspecialcharsbx(GetMessage('RB_' . $crm['error']) ?: $crm['error']) ?><?php endif; ?>
        <?php foreach ($crm['links'] as $type => $url): ?>
            <div><a href="<?= htmlspecialcharsbx($url) ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialcharsbx(ucfirst($type)) ?> <span class="rb-direction rb-direction-diagonal" aria-hidden="true"></span></a></div>
        <?php endforeach; ?>
        <?php if (!empty($crm['multiple'])): ?><?= GetMessage('RB_AMO_MULTIPLE') ?><?php endif; ?>
        <?php if ($crm['status'] === 'error'): ?>
            <?php if (!empty($crm['pending'])): ?>
                <label><?= GetMessage('RB_AMO_' . strtoupper($crm['pending'])) ?> · <?= GetMessage('RB_AMO_VERIFY') ?>
                    <input type="text" name="resolution">
                </label>
            <?php endif; ?>
            <button type="submit" name="crm_retry" value="<?= $provider ?>"><?= GetMessage('RB_CRM_RETRY') ?></button>
        <?php endif; ?>
    </td></tr>
    <?php endforeach; ?>

    <tr>
        <td><?= GetMessage('RB_STATUS') ?>:</td>
        <td>

            <?php if (!empty($allowed)): ?>

                <?php

                $arr = [
                    'reference' => $filter_status_names,
                    'reference_id' => $filter_status_ids,
                ];

                echo SelectBoxFromArray(
                    'STATUS',
                    $arr,
                    $currentStatus
                );

                ?>

            <?php else: ?>

                <?= htmlspecialcharsbx(
                    $statuses[$currentStatus] ?? GetMessage('RB_UNKNOWN_STATUS')
                ) ?>

            <?php endif; ?>

        </td>
    </tr>


    <!-- ************************************************************ -->
    <!--                          КНОПКИ                             -->
    <!-- ************************************************************ -->

    <?php

    $tabControl->Buttons([
        'disabled' => false,
        'back_url' => 'booking_reservation_list.php?lang=' . LANGUAGE_ID,
    ]);

    $tabControl->End();

    ?>

</form>

<script>
    const assignmentHall = document.getElementById('assignment-hall');
    if (assignmentHall) {
        const updateAssignmentTables = () => {
            document.querySelectorAll('.assignment-tables').forEach(group => {
                const visible = group.dataset.hallId === assignmentHall.value;
                group.hidden = !visible;
                if (!visible) {
                    group.querySelectorAll('input').forEach(input => { input.checked = false; });
                }
            });
        };
        assignmentHall.addEventListener('change', updateAssignmentTables);
        updateAssignmentTables();
    }
</script>

<?php

$tabControl->ShowWarnings('post_form', $message);

require $_SERVER['DOCUMENT_ROOT']
    . '/bitrix/modules/main/include/epilog_admin.php';
