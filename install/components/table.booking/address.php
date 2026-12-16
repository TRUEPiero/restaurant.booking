<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true || count($arResult['RESTAURANTS']) < 2) {
    return;
}
?>
<label class="booking-field">
    <span><?= htmlspecialcharsbx($arResult['ADDRESS_LABEL']) ?></span>
    <select name="<?= htmlspecialcharsbx($arResult['ADDRESS_KEY']) ?>" onchange="const url = new URL(location.href); url.searchParams.set(this.name, this.value); location.assign(url.href)">
        <?php if (!$arResult['RESTAURANT_ID']): ?>
            <option value="" disabled selected>—</option>
        <?php endif; ?>
        <?php foreach ($arResult['RESTAURANTS'] as $id => $label): ?>
            <option value="<?= (int)$id ?>"<?= (int)$id === $arResult['RESTAURANT_ID'] ? ' selected' : '' ?>><?= htmlspecialcharsbx($label) ?></option>
        <?php endforeach; ?>
    </select>
</label>
