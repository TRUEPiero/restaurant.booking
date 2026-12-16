<?php

use Restaurant\Booking\AmoConnection;
use Restaurant\Booking\AmoSettings;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true || !$USER->IsAdmin()) {
    return;
}

$amo = AmoSettings::get($restaurantId);
$catalog = [];
try {
    if ($amo['PORTAL_ID'] && !$amo['REVOKED']) {
        $catalog = AmoSettings::catalog($restaurantId, $amo);
    }
} catch (\Throwable $error) {
    $amoIssue = AmoConnection::messageKey($error);
}
?>
<tr id="rb-amo-header" class="heading"><td colspan="2"><?= GetMessage('RB_AMO') ?></td></tr>
<?php if ($amo['PORTAL_ID']): ?>
<tr><td><?= GetMessage('RB_INTEGRATION') ?>:</td><td>
    <input type="hidden" name="AMO[VERSION]" value="<?= htmlspecialcharsbx($amo['VERSION']) ?>">
    <label><input type="checkbox" name="AMO[ENABLED]" value="Y" <?= $amo['ENABLED'] === 'Y' ? 'checked' : '' ?>>
        <?= GetMessage('RB_ENABLED') ?></label>
</td></tr>
<?php endif; ?>
<tr class="rb-crm-connection"><td><?= GetMessage('RB_AMO_ACCOUNT') ?>:</td><td>
    <strong><?= $amo['HOST'] ? htmlspecialcharsbx($amo['HOST']) : GetMessage('RB_AMO_OFFLINE') ?></strong>
    <button type="submit" form="rb-amo-start" class="adm-btn">
        <?= GetMessage($amo['HOST'] ? 'RB_AMO_RECONNECT' : 'RB_AMO_CONNECT') ?>
    </button>
    <span role="status" id="rb-amo-feedback">
        <?php if ($amo['REVOKED']): ?><?= GetMessage('RB_AMO_REVOKED') ?><?php endif; ?>
        <?php if (isset($amoIssue)): ?><?= GetMessage($amoIssue) ?><?php endif; ?>
        <?php if ($catalog && $amo['ENABLED'] !== 'Y'): ?><?= GetMessage('RB_AMO_PAUSED') ?><?php endif; ?>
    </span>
</td></tr>
<?php if (!$amo['PORTAL_ID']) { return; } ?>
<?php if ($catalog):
    $lists = [
        'MODE' => ['contact_deal' => GetMessage('RB_CONTACT_DEAL'), 'deal' => GetMessage('RB_DEAL')],
        'RESPONSIBLE_ID' => $catalog['RESPONSIBLE_ID'], 'CATEGORY_ID' => $catalog['CATEGORY_ID'],
    ];
    foreach ($lists as $key => $values): ?>
        <tr><td><?= GetMessage('RB_AMO_' . $key) ?>:</td><td>
            <?= SelectBoxFromArray('AMO[' . $key . ']', [
                'REFERENCE_ID' => array_keys($values), 'REFERENCE' => array_map('htmlspecialcharsbx', array_values($values)),
            ], $amo[$key] ?? '', '—') ?>
        </td></tr>
    <?php endforeach; ?>
    <tr><td><?= GetMessage('RB_AMO_STAGE_ID') ?>:</td><td>
        <select name="AMO[STAGE_ID]"><option value="">—</option>
            <?php foreach ($catalog['STAGE_ID'] as $pipeline => $stages): ?>
                <?php foreach ($stages as $stage => $title): ?>
                    <option data-pipeline="<?= (int)$pipeline ?>" value="<?= (int)$stage ?>"
                        <?= ($amo['CATEGORY_ID'] ?? null) == $pipeline && ($amo['STAGE_ID'] ?? null) == $stage ? 'selected' : '' ?>>
                        <?= htmlspecialcharsbx($title) ?>
                    </option>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </select>
    </td></tr>
    <tr><td colspan="2"><details><summary><?= GetMessage('RB_DEAL_FIELDS') ?></summary>
    <p><?= GetMessage('RB_EMPTY_FIELD_HINT') ?></p>
    <table class="adm-detail-content-table edit-table rb-crm-fields">
    <?php
    $fieldLabels = [
        'START_AT' => 'RB_VISIT_AT',
        'END_AT' => 'RB_VISIT_END_AT',
        'GUEST_COUNT' => 'RB_GUEST_COUNT',
        'HALL' => 'RB_HALL',
        'TABLES' => 'RB_TABLES',
        'COMMENT' => 'RB_COMMENT',
        'STATUS' => 'RB_RESERVATION_STATUS',
        'RESTAURANT' => 'RB_AMO_RESTAURANT',
    ];
    foreach ($fieldLabels as $key => $message):
        $values = [];
        foreach (AmoSettings::TYPES[$key] as $type) {
            $values += $catalog['fields'][$type] ?? [];
        }
        ?>
        <tr><td><?= GetMessage($message) ?>:</td><td>
            <?= SelectBoxFromArray('AMO[FIELD_MAP][' . $key . ']', [
                'REFERENCE_ID' => array_keys($values), 'REFERENCE' => array_map('htmlspecialcharsbx', array_values($values)),
            ], $amo['FIELD_MAP'][$key] ?? '', GetMessage('RB_SKIP_FIELD')) ?>
        </td></tr>
    <?php endforeach; ?>
    </table></details></td></tr>
<?php endif; ?>
<tr><td colspan="2" class="rb-crm-disconnect"><label>
    <input type="checkbox" name="AMO[DISCONNECT]" value="Y"> <?= GetMessage('RB_AMO_DISCONNECT') ?>
</label></td></tr>
