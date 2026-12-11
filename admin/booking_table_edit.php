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
if ($ID > 0) {
    $aTabs[] = [
        'DIV' => 'edit2',
        'TAB' => 'Ограничения',
        'TITLE' => 'Временное закрытие стола',
    ];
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
    && (isset($_POST['closure_action']) || isset($_POST['closure_delete_id']))) {
    try {
        if (!check_bitrix_sessid()) {
            throw new \RuntimeException('Сессия истекла. Обновите страницу.');
        }
        $connection = Application::getConnection();
        if (!$connection->lock(AvailabilityService::LOCK_NAME, 5)) {
            throw new \RuntimeException('Доступность сейчас изменяется. Повторите попытку.');
        }
        try {
            if (isset($_POST['closure_delete_id'])) {
                $closureId = (int)$_POST['closure_delete_id'];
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
                LocalRedirect('booking_table_edit.php?ID=' . $ID . '&lang=' . LANGUAGE_ID
                    . '&closure_deleted=Y&' . $tabControl->ActiveTabParam());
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
                    LocalRedirect('booking_table_edit.php?ID=' . $ID . '&lang=' . LANGUAGE_ID
                        . '&closure_saved=Y&' . $tabControl->ActiveTabParam());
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
    && !isset($_POST['closure_action'])
    && !isset($_POST['closure_delete_id'])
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
$APPLICATION->SetAdditionalCSS('/local/css/restaurant.booking/admin/table-edit.css?v='
    . filemtime(__DIR__ . '/../include/css/admin/table-edit.css'));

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
if (($_GET['closure_deleted'] ?? '') === 'Y') {
    CAdminMessage::ShowMessage(['MESSAGE' => 'Период закрытия удалён.', 'TYPE' => 'OK']);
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

    <?php if ($ID > 0): ?>
        <?php $tabControl->BeginNextTab(); ?>
        <tr><td colspan="2"><h3 class="booking-closure-heading">Добавить период закрытия</h3></td></tr>
        <tr>
            <td width="40%">С:</td>
            <td width="60%"><input type="datetime-local" name="START_AT" value="<?= htmlspecialcharsbx($closureInput['START_AT']) ?>"></td>
        </tr>
        <tr>
            <td>По:</td>
            <td><input type="datetime-local" name="END_AT" value="<?= htmlspecialcharsbx($closureInput['END_AT']) ?>"></td>
        </tr>
        <tr>
            <td>Причина (только для администратора):</td>
            <td><input type="text" name="REASON" maxlength="1000" size="50" value="<?= htmlspecialcharsbx($closureInput['REASON']) ?>"></td>
        </tr>
        <?php if ($closureWarningIds): ?>
            <tr><td>Подтверждение:</td><td><label><input type="checkbox" name="confirm_closure" value="Y"> Сохранить закрытие, оставив существующие брони без изменений</label></td></tr>
        <?php endif; ?>
        <tr><td></td><td><button type="submit" name="closure_action" value="add">Добавить период</button></td></tr>
        <?php $closureRows = TableClosureRepositoryTable::getList([
            'select' => ['ID', 'START_AT', 'END_AT', 'REASON'],
            'filter' => ['=TABLE_ID' => $ID], 'order' => ['START_AT' => 'ASC'],
        ]); ?>
        <tr><td colspan="2">
            <h3 class="booking-closure-heading">Добавленные периоды</h3>
            <div class="booking-closure-list-wrap">
                <table class="booking-closure-list">
                    <thead><tr><th>С</th><th>По</th><th>Причина</th><th><span class="booking-closure-sr-only">Действия</span></th></tr></thead>
                    <tbody>
                        <?php $hasClosures = false; ?>
                        <?php while ($closure = $closureRows->fetch()): ?>
                            <?php $hasClosures = true; ?>
                            <tr>
                                <td><?= htmlspecialcharsbx($closure['START_AT']->format('d.m.Y H:i')) ?></td>
                                <td><?= htmlspecialcharsbx($closure['END_AT']->format('d.m.Y H:i')) ?></td>
                                <td><?= htmlspecialcharsbx($closure['REASON'] ?: '—') ?></td>
                                <td><button class="adm-btn" type="submit" name="closure_delete_id" value="<?= (int)$closure['ID'] ?>">Удалить</button></td>
                            </tr>
                        <?php endwhile; ?>
                        <?php if (!$hasClosures): ?>
                            <tr><td colspan="4" class="booking-closure-empty">Периодов закрытия пока нет.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </td></tr>
    <?php endif; ?>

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
