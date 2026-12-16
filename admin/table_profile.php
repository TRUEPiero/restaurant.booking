<?php
use Restaurant\Booking\TableProfile;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true || empty($canEditTable)) {
    exit;
}
$APPLICATION->RestartBuffer();
$error = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!check_bitrix_sessid()) {
            throw new \DomainException('SESSION_EXPIRED');
        }
        TableProfile::save($ID, $_POST, $_FILES['photo'] ?? []);
        LocalRedirect('booking_table_edit.php?profile=Y&ID=' . $ID . '&lang=' . LANGUAGE_ID . '&saved=Y');
    } catch (\Throwable $exception) {
        $error = true;
    }
}
$data = TableProfile::read($ID);
$assigned = array_column($data['links'], 'FEATURE_ID');
$zones = array_column($data['zones'], 'NAME', 'ID');
$urls = \Restaurant\Booking\HallMedia::urls(array_column($data['media'], 'FILE_ID'));
?>
<!doctype html>
<html lang="<?= LANGUAGE_ID ?>">
<head>
    <meta charset="<?= LANG_CHARSET ?>">
    <link rel="stylesheet" href="/local/css/restaurant.booking/admin/map-editor.css?v=<?= filemtime(__DIR__ . '/../include/css/admin/map-editor.css') ?>">
    <title><?= GetMessage('RB_PROFILE') ?></title>
</head>
<body class="rb-profile">
<form method="post" enctype="multipart/form-data">
    <?= bitrix_sessid_post() ?>
    <input type="hidden" name="stamp" value="<?= TableProfile::stamp($data) ?>">
    <strong><?= htmlspecialcharsbx($data['table']['NAME']) ?></strong>
    <?php if ($error || isset($_GET['saved'])): ?>
        <p role="status"><?= GetMessage($error ? 'RB_PROFILE_ERROR' : 'RB_PROFILE_SAVED') ?></p>
    <?php endif ?>
    <table>
        <thead><tr><th><?= GetMessage('RB_ASSIGNED') ?></th><th>RU</th><th>EN</th><th><?= GetMessage('RB_GLOBAL') ?></th><th aria-label="<?= GetMessage('RB_DELETE_FEATURE') ?>"></th></tr></thead>
        <tbody>
        <?php foreach ($data['features'] as $feature):
            $key = (int)$feature['ID']; ?>
            <tr>
                <td><input type="checkbox" name="assigned[<?= $key ?>]" <?= in_array($key, $assigned) ? 'checked' : '' ?>></td>
                <?php foreach (['ru', 'en'] as $language): ?>
                    <td><input name="feature[<?= $key ?>][<?= $language ?>]" maxlength="255"
                        value="<?= htmlspecialcharsbx($feature['NAME_' . strtoupper($language)]) ?>"></td>
                <?php endforeach ?>
                <td><input type="checkbox" name="active[<?= $key ?>]" <?= $feature['ACTIVE'] === 'Y' ? 'checked' : '' ?>></td>
                <td>
                    <?php if (TableProfile::isCustomFeature($feature['CODE'])): ?>
                        <label class="rb-delete-feature" title="<?= GetMessage('RB_DELETE_FEATURE') ?>">
                            <input type="checkbox" name="removeFeature[<?= $key ?>]" value="Y"
                                aria-label="<?= GetMessage('RB_DELETE_FEATURE') ?> — <?= htmlspecialcharsbx($feature['NAME_RU']) ?>">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                <path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7m4-7v7"/>
                            </svg>
                        </label>
                    <?php endif ?>
                </td>
            </tr>
        <?php endforeach ?>
        <tr><td>+</td><td><input name="new[ru]" maxlength="255"></td><td><input name="new[en]" maxlength="255"></td>
            <td colspan="2"><?= GetMessage('RB_ADD_FEATURE') ?></td></tr>
        </tbody>
    </table>
    <div class="rb-zones">
    <label><?= GetMessage('RB_ZONE') ?>
        <select name="zone">
            <option value="0">—</option>
            <?php foreach ($zones as $key => $name): ?>
                <option value="<?= (int)$key ?>" <?= $key == ($data['profile']['ZONE_ID'] ?? 0) ? 'selected' : '' ?>><?= htmlspecialcharsbx($name) ?></option>
            <?php endforeach ?>
        </select>
    </label>
    <label><?= GetMessage('RB_NEW_ZONE') ?> <input name="newZone" maxlength="255"></label>
    </div>
    <?php foreach ($data['media'] as $photo):
        $key = (int)$photo['ID']; ?>
        <div>
            <img width="64" src="<?= htmlspecialcharsbx($urls[$photo['FILE_ID']] ?? '') ?>" alt="">
            <?= htmlspecialcharsbx($zones[$photo['ZONE_ID']] ?? GetMessage('RB_PHOTO_TABLE')) ?>
            <label><?= GetMessage('RB_SORT_PHOTO') ?> <input type="number" name="sort[<?= $key ?>]" value="<?= (int)$photo['SORT'] ?>"></label>
            <label><input type="checkbox" name="remove[<?= $key ?>]"> <?= GetMessage('RB_REMOVE_PHOTO') ?></label>
        </div>
    <?php endforeach ?>
    <div>
        <select name="target">
            <option value="table"><?= GetMessage('RB_PHOTO_TABLE') ?></option>
            <option value="zone"><?= GetMessage('RB_PHOTO_ZONE') ?></option>
        </select>
        <input type="file" name="photo" accept="image/png,image/jpeg,image/webp">
    </div>
    <footer>
        <span role="alert"><?= GetMessage('RB_DELETE_FEATURE_NOTICE') ?></span>
        <button type="submit"><?= GetMessage('RB_SAVE_PROFILE') ?></button>
    </footer>
</form>
</body>
</html>
