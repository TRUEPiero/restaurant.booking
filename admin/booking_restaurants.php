<?php
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Restaurant\Booking\RestaurantService;
use Restaurant\Booking\StaffAccess;

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
IncludeModuleLangFile(__FILE__);
if (!$USER->IsAdmin() || $APPLICATION->GetGroupRight('restaurant.booking') <= 'D'
    || !Loader::includeModule('restaurant.booking')) {
    $APPLICATION->AuthForm(GetMessage('ACCESS_DENIED'));
    return;
}

$listUrl = 'booking_restaurants.php?lang=' . LANGUAGE_ID;
$settingsUrl = 'settings.php?mid=restaurant.booking&lang=' . LANGUAGE_ID . '&restaurant_id=';
$editing = isset($_GET['ID']);
$id = (int)($_GET['ID'] ?? 0);
$data = ['ACTIVE' => 'N', 'NAME' => '', 'ADDRESS' => '',
    'TIMEZONE' => Option::get('main', 'default_time_zone', '') ?: date_default_timezone_get()];
$error = '';
if ($editing) {
    $existing = $id ? (RestaurantService::list()[$id] ?? null) : null;
    if ($id && !$existing) {
        LocalRedirect($listUrl);
    }
    $data = $existing ?: $data;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $data = array_intersect_key($_POST, $data) + ['ACTIVE' => 'N'] + $data;
        try {
            if (!check_bitrix_sessid()) {
                throw new InvalidArgumentException(GetMessage('RB_EXPIRED'));
            }
            $saved = RestaurantService::save($id, $_POST);
            LocalRedirect($listUrl . (isset($_POST['apply']) ? '&ID=' . $saved : ''));
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        } catch (Throwable $exception) {
            $error = GetMessage('RB_SAVE_ERROR');
        }
    }
} else {
    $list = new CAdminList('booking_restaurants');
    $headers = [];
    foreach (['ID', 'NAME', 'ADDRESS', 'TIMEZONE', 'ACTIVE', 'SETTINGS'] as $field) {
        $headers[] = ['id' => $field, 'content' => GetMessage('RB_' . $field), 'default' => true];
    }
    $list->AddHeaders($headers);
    foreach (RestaurantService::list() as $rowId => $values) {
        $editUrl = $listUrl . '&ID=' . $rowId;
        $row = $list->AddRow($rowId, $values, $editUrl);
        $row->AddViewField('NAME', '<a href="' . htmlspecialcharsbx($editUrl) . '">' . htmlspecialcharsbx($values['NAME']) . '</a>');
        $row->AddViewField('ADDRESS', htmlspecialcharsbx($values['ADDRESS']));
        $row->AddViewField('ACTIVE', GetMessage($values['ACTIVE'] === 'Y' ? 'MAIN_YES' : 'MAIN_NO'));
        $row->AddViewField('SETTINGS', '<a href="' . htmlspecialcharsbx($settingsUrl . $rowId) . '">' . GetMessage('RB_SETTINGS') . '</a>');
    }
    $list->AddAdminContextMenu([['TEXT' => GetMessage('RB_NEW'), 'LINK' => $listUrl . '&ID=0', 'ICON' => 'btn_new']]);
    $list->CheckListMode();
}

$APPLICATION->SetTitle(GetMessage($editing ? 'RB_CARD' : 'RB_LIST'));
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';
if (!$editing) {
    $list->DisplayList();
} else {
    if ($error !== '') {
        CAdminMessage::ShowMessage(htmlspecialcharsbx($error));
    }
    $tabs = new CAdminTabControl('restaurantCard', [
        ['DIV' => 'restaurant', 'TAB' => GetMessage('RB_CARD'), 'TITLE' => GetMessage('RB_CARD')],
        ['DIV' => 'staff', 'TAB' => GetMessage('RB_STAFF'), 'TITLE' => GetMessage('RB_STAFF_TITLE')],
    ]);
    ?>
    <form method="post" action="<?= htmlspecialcharsbx($listUrl . '&ID=' . $id) ?>">
        <?= bitrix_sessid_post() ?>
        <?php $tabs->Begin(); $tabs->BeginNextTab(); ?>
        <?php foreach (['NAME', 'ADDRESS'] as $field): ?>
            <tr><td><?= GetMessage('RB_' . $field) ?></td>
                <td><input type="text" name="<?= $field ?>" size="50" value="<?= htmlspecialcharsbx((string)$data[$field]) ?>"></td></tr>
        <?php endforeach; ?>
        <tr><td><?= GetMessage('RB_TIMEZONE') ?></td><td>
            <select name="TIMEZONE">
                <?php foreach (DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC) as $zone): ?>
                    <option <?= $zone === $data['TIMEZONE'] ? 'selected' : '' ?>><?= htmlspecialcharsbx($zone) ?></option>
                <?php endforeach; ?>
            </select>
        </td></tr>
        <tr><td><?= GetMessage('RB_ACTIVE') ?></td>
            <td><input type="checkbox" name="ACTIVE" value="Y" <?= $data['ACTIVE'] === 'Y' ? 'checked' : '' ?>></td></tr>
        <?php if ($id): ?>
            <?php if ($existing['ACTIVE'] === 'Y' && $data['ACTIVE'] === 'N'): ?>
                <tr><td><?= GetMessage('RB_DISABLE') ?></td><td><input type="checkbox" name="CONFIRM_DISABLE" value="Y"></td></tr>
            <?php endif; ?>
            <tr><td></td><td><a href="<?= htmlspecialcharsbx($settingsUrl . $id) ?>"><?= GetMessage('RB_SETTINGS') ?></a></td></tr>
        <?php endif; ?>
        <?php
        $tabs->BeginNextTab();
        $roles = $id ? StaffAccess::assignments($id) : [];
        foreach (StaffAccess::groups() as $group => $name):
            ?>
            <tr>
                <td><?= htmlspecialcharsbx($name) ?> [<?= (int)$group ?>]</td>
                <td>
                    <input type="hidden" name="staff[<?= (int)$group ?>][group]" value="<?= (int)$group ?>">
                    <select name="staff[<?= (int)$group ?>][role]">
                        <option value=""><?= GetMessage('RB_STAFF_NONE') ?></option>
                        <?php foreach (array_keys(StaffAccess::ROLES) as $role): ?>
                            <option value="<?= $role ?>" <?= ($roles[$group] ?? '') === $role ? 'selected' : '' ?>>
                                <?= GetMessage('RB_STAFF_' . strtoupper($role)) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php $tabs->Buttons(['back_url' => $listUrl]); $tabs->End(); ?>
    </form>
    <?php
}
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
