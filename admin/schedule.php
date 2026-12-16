<?php
use Restaurant\Booking\AvailabilityLocks;
use Restaurant\Booking\AvailabilityService;
use Restaurant\Booking\BookingSettings;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true || empty($restaurants)) {
    exit;
}
IncludeModuleLangFile(dirname(__DIR__) . '/options.php');
$restaurantId = (int)($_GET['restaurant_id'] ?? array_key_first($restaurants));
if (!isset($restaurants[$restaurantId])) {
    $APPLICATION->AuthForm(GetMessage('RB_ACCESS_DENIED'));
    return;
}
$url = 'booking_hall_list.php?schedule=Y&lang=' . LANGUAGE_ID . '&restaurant_id=';
$settings = BookingSettings::get($restaurantId);
$affectedIds = [];
$message = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!check_bitrix_sessid() || (int)($_POST['restaurant_id'] ?? 0) !== $restaurantId) {
            throw new InvalidArgumentException(GetMessage('RB_SESSION_EXPIRED'));
        }
        $locks = AvailabilityLocks::catalog();
        try {
            $saved = BookingSettings::get($restaurantId);
            $settings = BookingSettings::validate([
                'ALL_DAY' => isset($_POST['ALL_DAY']) ? 'Y' : 'N',
                'OPEN_TIME' => $_POST['OPEN_TIME'] ?? null,
                'CLOSE_TIME' => $_POST['CLOSE_TIME'] ?? null,
                'CLOSED_WEEKDAYS' => $_POST['CLOSED_WEEKDAYS'] ?? [],
                'DATE_EXCEPTIONS' => $_POST['DATE_EXCEPTIONS'] ?? [],
            ] + $saved);
            $affectedIds = $settings !== $saved ? AvailabilityService::affectedBySettings($settings, $restaurantId) : [];
            if ($affectedIds && ($_POST['confirm_availability'] ?? '') !== 'Y') {
                $message = new CAdminMessage([
                    'MESSAGE' => GetMessage('RB_SCHEDULE_WARNING', ['#COUNT#' => count($affectedIds)]),
                    'DETAILS' => implode(', ', array_map('intval', $affectedIds)),
                    'TYPE' => 'ERROR',
                ]);
            } else {
                BookingSettings::save($settings, $restaurantId);
                $affectedIds = [];
                $message = new CAdminMessage(['MESSAGE' => GetMessage('RB_SETTINGS_SAVED'), 'TYPE' => 'OK']);
            }
        } finally {
            $locks->release();
        }
    } catch (Throwable $error) {
        $message = new CAdminMessage([
            'MESSAGE' => $error instanceof InvalidArgumentException
                ? htmlspecialcharsbx($error->getMessage()) : GetMessage('RB_SETTINGS_SAVE_ERROR'),
            'TYPE' => 'ERROR',
        ]);
    }
}

$APPLICATION->SetTitle(GetMessage('RB_HOURS_SECTION'));
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';
if ($message) {
    echo $message->Show();
}
$tabs = new CAdminTabControl('bookingSchedule', [
    ['DIV' => 'hours', 'TAB' => GetMessage('RB_HOURS_SECTION'), 'TITLE' => htmlspecialcharsbx($restaurants[$restaurantId]['LABEL'])],
]);
?>
<form method="post" action="<?= htmlspecialcharsbx($url . $restaurantId) ?>">
    <?= bitrix_sessid_post() ?>
    <input type="hidden" name="restaurant_id" value="<?= $restaurantId ?>">
    <?php $tabs->Begin(); $tabs->BeginNextTab(); ?>
    <tr><td><?= GetMessage('RB_RESTAURANT_SELECT') ?></td><td>
        <select onchange="location.href=this.value">
            <?php foreach ($restaurants as $key => $row): ?>
                <option value="<?= htmlspecialcharsbx($url . $key) ?>" <?= $restaurantId === $key ? 'selected' : '' ?>>
                    <?= htmlspecialcharsbx($row['LABEL']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </td></tr>
    <tr><td><?= GetMessage('RB_ALL_DAY') ?></td>
        <td><input type="checkbox" name="ALL_DAY" value="Y" <?= $settings['ALL_DAY'] === 'Y' ? 'checked' : '' ?>></td></tr>
    <?php foreach (['OPEN_TIME', 'CLOSE_TIME'] as $field): ?>
        <tr><td><?= GetMessage('RB_' . $field) ?></td>
            <td><input type="time" name="<?= $field ?>" value="<?= htmlspecialcharsbx($settings[$field]) ?>"></td></tr>
    <?php endforeach; ?>
    <?php require __DIR__ . '/../include/schedule-fields.php'; ?>
    <?php $tabs->Buttons(['back_url' => 'booking_hall_list.php?lang=' . LANGUAGE_ID]); $tabs->End(); ?>
</form>
<script>
const bookingMessages = <?= \Bitrix\Main\Web\Json::encode([
    'closed' => GetMessage('RB_CLOSED'),
    'regularHours' => GetMessage('RB_REGULAR_HOURS'),
    'allDay' => GetMessage('RB_ALL_DAY'),
    'specialHours' => GetMessage('RB_SPECIAL_HOURS'),
    'delete' => GetMessage('RB_DELETE'),
]) ?>;
</script>
<script src="/local/js/restaurant.booking/admin/schedule.js"></script>
<?php
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
