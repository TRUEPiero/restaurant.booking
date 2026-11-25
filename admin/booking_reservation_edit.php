<?php

use Bitrix\Main\Loader;
use Restaurant\Booking\Repo\ReservationRepositoryTable;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\TableRepositoryTable;
use Restaurant\Booking\ReservationService;


require_once $_SERVER['DOCUMENT_ROOT']
    . '/bitrix/modules/main/include/prolog_admin_before.php';

IncludeModuleLangFile(__FILE__);

if (!$USER->IsAdmin() || !Loader::includeModule('restaurant.booking')) {
    $APPLICATION->AuthForm('Доступ запрещён');
}

$ID = (int)($_REQUEST['ID'] ?? 0);
$message = null;

// Вкладки
$aTabs = [
    [
        'DIV' => 'edit1',
        'TAB' => 'Основное',
        'ICON' => 'main_user_edit',
        'TITLE' => 'Параметры бронирования',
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
    && (isset($_POST['save']) || isset($_POST['apply']))
) {
    try {
        if (!check_bitrix_sessid()) {
            throw new \RuntimeException('Сессия истекла');
        }

        $status = (int)($_POST['STATUS'] ?? 0);

        if (!array_key_exists($status, $statuses)) {
            throw new \RuntimeException('Неизвестный статус');
        }

        if ($status !== $currentStatus) {

            if (!in_array($status, $allowed, true)) {
                throw new \RuntimeException(
                    'Недопустимый переход статуса'
                );
            }

            $result = ReservationRepositoryTable::update(
                $ID,
                [
                    'STATUS' => $status,
                ]
            );

            if (!$result->isSuccess()) {
                throw new \RuntimeException(
                    implode('; ', $result->getErrorMessages())
                );
            }
        }

        if (isset($_POST['apply'])) {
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
            'MESSAGE' => 'Ошибка сохранения',
            'DETAILS' => $e->getMessage(),
            'TYPE' => 'ERROR',
        ]);
    }
}


// ******************************************************************** //
//                       ПОДГОТОВКА ДАННЫХ                              //
// ******************************************************************** //

// Зал
$hall = HallRepositoryTable::getById(
    $data['HALL_ID']
)->fetch();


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
$userRow = CUser::GetByID($data['USER_ID'])->Fetch();

$userName = $userRow
    ? $userRow['LOGIN'] . ' ('
        . trim($userRow['NAME'] . ' ' . $userRow['LAST_NAME'])
        . ')'
    : '#' . $data['USER_ID'];


// Доступные статусы
$filter_status_names = [];
$filter_status_ids = [];

$availableStatuses = array_unique(
    array_merge([$currentStatus], $allowed)
);

foreach ($availableStatuses as $status) {
    $filter_status_ids[] = $status;
    $filter_status_names[] = $statuses[$status]
        ?? 'Неизвестный статус';
}


// ******************************************************************** //
//                           ЗАГОЛОВОК                                  //
// ******************************************************************** //

$APPLICATION->SetTitle('Редактирование брони #' . $ID);

require $_SERVER['DOCUMENT_ROOT']
    . '/bitrix/modules/main/include/prolog_admin_after.php';


// ******************************************************************** //
//                         КОНТЕКСТНОЕ МЕНЮ                             //
// ******************************************************************** //

$aMenu = [
    [
        'TEXT' => 'Список броней',
        'TITLE' => 'Список броней',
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
        'MESSAGE' => 'Бронь успешно сохранена',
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
        <td>Пользователь:</td>
        <td>
            <a href="/bitrix/admin/user_edit.php?lang=<?= LANGUAGE_ID ?>&ID=<?= (int)$data['USER_ID'] ?>">
                <?= htmlspecialcharsbx($userName) ?>
            </a>
        </td>
    </tr>

    <tr>
        <td>Зал:</td>
        <td>
            <a href="booking_hall_edit.php?lang=<?= LANGUAGE_ID ?>&ID=<?= (int)$data['HALL_ID'] ?>">
                <?= htmlspecialcharsbx(
                    $hall['NAME'] ?? '#' . $data['HALL_ID']
                ) ?>
            </a>
        </td>
    </tr>

    <tr>
        <td>Столики:</td>
        <td>
            <?php if (empty($tableIds)): ?>

                Не указаны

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

    <tr>
        <td>Начало бронирования:</td>
        <td>
            <?= htmlspecialcharsbx((string)$data['START_AT']) ?>
        </td>
    </tr>

    <tr>
        <td>Окончание бронирования:</td>
        <td>
            <?= htmlspecialcharsbx((string)$data['END_AT']) ?>
        </td>
    </tr>

    <tr>
        <td>Дата создания:</td>
        <td>
            <?= htmlspecialcharsbx((string)$data['CREATED_AT']) ?>
        </td>
    </tr>

    <tr>
        <td>Комментарий:</td>
        <td>
            <?= nl2br(
                htmlspecialcharsbx($data['COMMENT_TEXT'] ?? '')
            ) ?>
        </td>
    </tr>

    <tr>
        <td>Статус:</td>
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
                    $statuses[$currentStatus] ?? 'Неизвестный статус'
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

<?php

$tabControl->ShowWarnings('post_form', $message);

require $_SERVER['DOCUMENT_ROOT']
    . '/bitrix/modules/main/include/epilog_admin.php';