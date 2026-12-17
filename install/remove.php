<?php
global $USER, $APPLICATION;
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true || !$USER->IsAdmin()) {
    return;
}
?>
<form method="post" action="<?= htmlspecialcharsbx($APPLICATION->GetCurPage()) ?>">
    <?= bitrix_sessid_post() ?>
    <input type="hidden" name="lang" value="<?= htmlspecialcharsbx(LANGUAGE_ID) ?>">
    <input type="hidden" name="id" value="truepiero.booking">
    <input type="hidden" name="uninstall" value="Y">
    <input type="hidden" name="step" value="2">
    <input type="hidden" name="rb_confirm" value="Y">
    <p><?= htmlspecialcharsbx(GetMessage('RB_REMOVE_HINT')) ?></p>
    <label><input type="checkbox" name="rb_purge" value="Y"> <?= htmlspecialcharsbx(GetMessage('RB_REMOVE_DATA')) ?></label>
    <p><input type="submit" value="<?= htmlspecialcharsbx(GetMessage('RB_REMOVE_TITLE')) ?>"></p>
</form>
