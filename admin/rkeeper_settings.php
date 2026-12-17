<?php

use Restaurant\Booking\RKeeperService;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true || !$USER->IsAdmin()) {
    return;
}

$rk = RKeeperService::settings($restaurantId);
$rkClock = \Restaurant\Booking\RestaurantService::now($restaurantId);
?>
<section class="rb-crm">
    <table class="adm-detail-content-table edit-table rb-crm-fields"><tbody>
    <tr class="heading"><td colspan="2"><?= GetMessage('RK_TITLE') ?></td></tr>
    <tr><td><?= GetMessage('RK_OBJECT_ID') ?>:</td><td>
        <input type="hidden" name="RK[version]" value="<?= htmlspecialcharsbx($rk['version'] ?? '') ?>">
        <input type="number" min="1" name="RK[object]" value="<?= htmlspecialcharsbx((string)($rk['object'] ?? '')) ?>">
    </td></tr>
    <tr><td><?= GetMessage('RK_TOKEN') ?>:</td><td>
        <input type="password" name="RK[token]" autocomplete="new-password" maxlength="2048">
        <div><?= GetMessage($rk ? 'RK_KEEP' : 'RK_START') ?></div>
    </td></tr>
    <?php if ($rk): ?>
        <tr><td><?= GetMessage('RB_INTEGRATION') ?>:</td><td>
            <label><input type="checkbox" name="RK[enabled]" value="Y" <?= $rk['enabled'] ? 'checked' : '' ?>> <?= GetMessage('RB_ENABLED') ?></label>
        </td></tr>
        <tr><td><?= GetMessage('RK_ORDERS') ?>:</td><td>
            <select name="RK[mode]">
                <?php foreach (RKeeperService::MODES as $mode): ?>
                    <option value="<?= $mode ?>" <?= $rk['mode'] === $mode ? 'selected' : '' ?>><?= GetMessage('RK_' . strtoupper($mode)) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if (isset($rk['at'])): ?>
                <div><?= GetMessage('RK_LAST') ?> <?= $rkClock->setTimestamp($rk['at'])->format('d.m.Y H:i') ?></div>
            <?php endif; ?>
            <?php if (isset($rk['error'])): ?>
                <div role="alert"><?= htmlspecialcharsbx(GetMessage($rk['error'])) ?></div>
            <?php endif; ?>
        </td></tr>
        <?php if (!empty($rk['history'])): ?>
            <tr><td></td><td><details>
                <summary><?= GetMessage('RK_HISTORY') ?></summary>
                <?php foreach (array_reverse($rk['history']) as $entry): ?>
                    <div><?= $rkClock->setTimestamp($entry['time'])->format('d.m.Y H:i:s') ?> · <?= htmlspecialcharsbx(GetMessage($entry['result'])) ?></div>
                <?php endforeach; ?>
            </details></td></tr>
        <?php endif; ?>
        <tr><td></td><td><details>
            <summary><?= GetMessage('RK_TABLES') ?></summary>
            <?php foreach (RKeeperService::tables($restaurantId) as $tableId => $name): ?>
                <p><label><?= htmlspecialcharsbx($name) ?> (#<?= (int)$tableId ?>)
                    <select name="RK[map][<?= (int)$tableId ?>]">
                        <option value=""><?= GetMessage('RK_NONE') ?></option>
                        <?php foreach ($rk['catalog'] as $code => $label): ?>
                            <option value="<?= (int)$code ?>" <?= ($rk['map'][$tableId] ?? null) === (int)$code ? 'selected' : '' ?>>
                                <?= htmlspecialcharsbx($label) ?> (#<?= (int)$code ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label></p>
            <?php endforeach; ?>
        </details></td></tr>
        <tr><td></td><td>
            <label><input type="checkbox" name="RK[refresh]" value="Y"> <?= GetMessage('RK_REFRESH') ?></label><br>
            <label><input type="checkbox" name="RK[forget]" value="Y"> <?= GetMessage('RK_FORGET') ?></label>
        </td></tr>
    <?php endif; ?>
    <tr><td></td><td><?= GetMessage('RK_PENDING') ?></td></tr>
    </tbody></table>
</section>
