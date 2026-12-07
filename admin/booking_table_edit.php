<?php

use Bitrix\Main\Loader;
use Bitrix\Main\Application;
use Restaurant\Booking\AvailabilityService;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\TableRepositoryTable;
use Restaurant\Booking\Repo\TableClosureRepositoryTable;

require_once $_SERVER['DOCUMENT_ROOT']
    . '/bitrix/modules/main/include/prolog_admin_before.php';

IncludeModuleLangFile(__FILE__);

if (!$USER->IsAdmin() || !Loader::includeModule('restaurant.booking')) {
    $APPLICATION->AuthForm('Доступ запрещён');
}

$ID = (int)($_REQUEST['ID'] ?? 0);
$message = null;
$bVarsFromForm = false;
$closureWarningIds = [];
$closureInput = ['START_AT' => '', 'END_AT' => '', 'REASON' => ''];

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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ID > 0
    && in_array($_POST['action'] ?? '', ['add_closure', 'delete_closure'], true)) {
    try {
        if (!check_bitrix_sessid()) {
            throw new \RuntimeException('Сессия истекла. Обновите страницу.');
        }
        $connection = Application::getConnection();
        if (!$connection->lock(AvailabilityService::LOCK_NAME, 5)) {
            throw new \RuntimeException('Доступность сейчас изменяется. Повторите попытку.');
        }
        try {
            if ($_POST['action'] === 'delete_closure') {
                $closureId = (int)($_POST['CLOSURE_ID'] ?? 0);
                $closure = TableClosureRepositoryTable::getList([
                    'select' => ['ID'], 'filter' => ['=ID' => $closureId, '=TABLE_ID' => $ID], 'limit' => 1,
                ])->fetch();
                if (!$closure) {
                    throw new \InvalidArgumentException('Период закрытия не найден.');
                }
                $result = TableClosureRepositoryTable::delete($closureId);
                if (!$result->isSuccess()) {
                    throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
                }
            } else {
                $closureInput = [
                    'START_AT' => (string)($_POST['START_AT'] ?? ''),
                    'END_AT' => (string)($_POST['END_AT'] ?? ''),
                    'REASON' => trim((string)($_POST['REASON'] ?? '')),
                ];
                $start = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $closureInput['START_AT']);
                $end = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $closureInput['END_AT']);
                if (!$start || !$end || $start->format('Y-m-d\TH:i') !== $closureInput['START_AT']
                    || $end->format('Y-m-d\TH:i') !== $closureInput['END_AT']
                    || $end <= $start || $end <= new \DateTimeImmutable()) {
                    throw new \InvalidArgumentException('Укажите корректные даты и время закрытия.');
                }
                foreach (AvailabilityService::affectedReservations($start, $end, $ID) as $reservation) {
                    $closureWarningIds[] = (int)$reservation['ID'];
                }
                if (!$closureWarningIds || ($_POST['confirm_closure'] ?? '') === 'Y') {
                    AvailabilityService::addClosure($ID, $start, $end, $closureInput['REASON']);
                    LocalRedirect('booking_table_edit.php?ID=' . $ID . '&lang=' . LANGUAGE_ID . '&closure_saved=Y');
                }
            }
        } finally {
            $connection->unlock(AvailabilityService::LOCK_NAME);
        }
    } catch (\Throwable $error) {
        $message = new CAdminMessage(['MESSAGE' => 'Не удалось изменить закрытие стола.',
            'DETAILS' => $error->getMessage(), 'TYPE' => 'ERROR']);
    }
}

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === ''
    && check_bitrix_sessid()
) {
    $arFields = [
        'CODE' => trim($_POST['CODE'] ?? ''),
        'NAME' => trim($_POST['NAME'] ?? ''),
        'HALL_ID' => trim($_POST['HALL_ID'] ?? ''),
        'MAP' => $_POST['MAP'] ?? '',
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
if (($_GET['closure_saved'] ?? '') === 'Y') {
    CAdminMessage::ShowMessage(['MESSAGE' => 'Период закрытия сохранён.', 'TYPE' => 'OK']);
}
if ($closureWarningIds) {
    echo (new CAdminMessage(['MESSAGE' => 'Закрытие затронет ' . count($closureWarningIds) . ' действующих броней.',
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

<?php if ($ID > 0): ?>
    <h3>Временное закрытие стола</h3>
    <form method="post" action="<?= htmlspecialcharsbx($APPLICATION->GetCurPage()) ?>">
        <?= bitrix_sessid_post() ?>
        <input type="hidden" name="ID" value="<?= $ID ?>">
        <input type="hidden" name="action" value="add_closure">
        <label>С <input type="datetime-local" name="START_AT" value="<?= htmlspecialcharsbx($closureInput['START_AT']) ?>" required></label>
        <label>По <input type="datetime-local" name="END_AT" value="<?= htmlspecialcharsbx($closureInput['END_AT']) ?>" required></label>
        <label>Причина (только для администратора) <input type="text" name="REASON" maxlength="1000" size="50" value="<?= htmlspecialcharsbx($closureInput['REASON']) ?>"></label>
        <?php if ($closureWarningIds): ?>
            <label><input type="checkbox" name="confirm_closure" value="Y" required> Сохранить закрытие, оставив существующие брони без изменений</label>
        <?php endif; ?>
        <button type="submit">Добавить период</button>
    </form>
    <?php $closureRows = TableClosureRepositoryTable::getList([
        'select' => ['ID', 'START_AT', 'END_AT', 'REASON'],
        'filter' => ['=TABLE_ID' => $ID], 'order' => ['START_AT' => 'ASC'],
    ]); ?>
    <table class="adm-list-table"><thead><tr><th>С</th><th>По</th><th>Причина</th><th></th></tr></thead><tbody>
        <?php while ($closure = $closureRows->fetch()): ?>
            <tr>
                <td><?= htmlspecialcharsbx($closure['START_AT']->format('d.m.Y H:i')) ?></td>
                <td><?= htmlspecialcharsbx($closure['END_AT']->format('d.m.Y H:i')) ?></td>
                <td><?= htmlspecialcharsbx($closure['REASON']) ?></td>
                <td><form method="post" action="<?= htmlspecialcharsbx($APPLICATION->GetCurPage()) ?>">
                    <?= bitrix_sessid_post() ?><input type="hidden" name="ID" value="<?= $ID ?>">
                    <input type="hidden" name="action" value="delete_closure">
                    <input type="hidden" name="CLOSURE_ID" value="<?= (int)$closure['ID'] ?>">
                    <button type="submit">Удалить</button>
                </form></td>
            </tr>
        <?php endwhile; ?>
    </tbody></table>
<?php endif; ?>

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
