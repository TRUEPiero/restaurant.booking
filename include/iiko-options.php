<?php

use Restaurant\Booking\Iiko\Settings as IikoSettings;
use Restaurant\Booking\Iiko\Vault;
use Restaurant\Booking\Iiko\Policy;
use Restaurant\Booking\Iiko\Mapping;
use Restaurant\Booking\Iiko\Subscription;
use Bitrix\Main\Config\Option;
use Restaurant\Booking\Iiko\ReserveRequest;
use Bitrix\Main\Web\Json;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true || !$USER->IsAdmin()) {
    return;
}
?>
<tr class="heading"><td colspan="2"><?= GetMessage('RB_IIKO_TITLE') ?></td></tr>
<?php if (!Vault::ready()): ?>
    <tr><td></td><td><?= GetMessage('RB_IIKO_KEY') ?></td></tr>
    <?php return; ?>
<?php endif; ?>
<tr><td></td><td><?= GetMessage('RB_IIKO_HINT') ?></td></tr>
<?php
$defaults = Policy::effective(IikoSettings::defaults());
$drawRules = static function (string $prefix, array $values, bool $inherit) use ($defaults): void {
    $labels = [];
    foreach (Policy::FIELDS as $operation => $fields) {
        foreach ($fields as $field) {
            $label = GetMessage('RB_IIKO_' . strtoupper($operation)) . ' · ' . GetMessage('RB_IIKO_FIELD_' . strtoupper($field));
            $required = ReserveRequest::REQUIRED[$operation] ?? ['durationInMinutes', 'tableIds', 'estimatedStartTime', 'guestsCount'];
            if (in_array($field, $required, true)) {
                $label .= ' (' . GetMessage('RB_IIKO_REQUIRED') . ')';
            }
            $labels[$operation . '_' . $field] = $label;
        }
    }
    $labelFor = static fn($value) => ctype_digit($value) ? $value : GetMessage('RB_IIKO_' . strtoupper($value));
    ?>
    <details>
        <summary><?= GetMessage($inherit ? 'RB_IIKO_OVERRIDES' : 'RB_IIKO_DEFAULTS') ?></summary>
        <p><?= GetMessage('RB_IIKO_UNSUPPORTED') ?></p>
        <table class="adm-detail-content-table edit-table">
            <?php foreach (Policy::options() as $key => $choices): ?>
                <tr>
                    <td class="adm-detail-content-cell-l"><?= $labels[$key] ?? GetMessage('RB_IIKO_' . strtoupper($key)) ?></td>
                    <td class="adm-detail-content-cell-r">
                        <select name="<?= $prefix ?>[<?= $key ?>]">
                            <?php if ($inherit): ?>
                                <option value=""><?= GetMessage('RB_IIKO_INHERIT') ?> (<?= $labelFor($defaults[$key]) ?>)</option>
                            <?php endif; ?>
                            <?php foreach ($choices as $choice): ?>
                                <option value="<?= $choice ?>" <?= ($values[$key] ?? '') === $choice ? 'selected' : '' ?>><?= $labelFor($choice) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
    </details>
    <?php
};
?>
<tr><td colspan="2"><?php $drawRules('IIKO[defaults]', $defaults, false); ?></td></tr>
<?php
$owners = IikoSettings::organizations();
$halls = $owners ? Mapping::local() : [];
$bindings = $owners ? Mapping::bindings() : [];
$profiles = IikoSettings::profiles();
$profiles[0] = ['NAME' => '', 'REVISION' => 0, 'ACTIVE' => 'N'];
foreach ($profiles as $profileId => $profile):
    $prefix = 'IIKO[' . (int)$profileId . ']';
    $names = IikoSettings::names($profileId);
    foreach ($owners as $uuid => $owner) {
        if ((int)$owner['PROFILE_ID'] === $profileId && !isset($names[$uuid])) {
            $names[$uuid] = GetMessage('RB_IIKO_INACTIVE') . ' ' . $uuid;
        }
    }
    ?>
    <tr>
        <td><?= GetMessage($profileId ? 'RB_IIKO_PROFILE' : 'RB_IIKO_NEW') ?>:</td>
        <td>
            <input type="hidden" name="<?= $prefix ?>[revision]" value="<?= (int)$profile['REVISION'] ?>">
            <input type="text" name="<?= $prefix ?>[name]" size="42" maxlength="100" value="<?= htmlspecialcharsbx($profile['NAME']) ?>">
            <label><input type="checkbox" name="<?= $prefix ?>[enabled]" value="Y" <?= $profile['ACTIVE'] === 'Y' ? 'checked' : '' ?>> <?= GetMessage('RB_ENABLED') ?></label>
        </td>
    </tr>
    <?php foreach (IikoSettings::CREDENTIALS as $field): ?>
        <tr>
            <td><label for="rb-<?= $profileId ?>-<?= $field ?>"><?= GetMessage('RB_IIKO_' . strtoupper($field)) ?>:</label></td>
            <td><input type="password" id="rb-<?= $profileId ?>-<?= $field ?>" name="<?= $prefix ?>[<?= $field ?>]"
                autocomplete="new-password" size="52" placeholder="<?= $profileId ? htmlspecialcharsbx(GetMessage('RB_IIKO_KEPT')) : '' ?>"></td>
        </tr>
    <?php endforeach; ?>
    <?php if ($profileId): ?>
        <tr><td></td><td><label><input type="checkbox" name="<?= $prefix ?>[refresh]" value="Y"> <?= GetMessage('RB_IIKO_REFRESH') ?></label></td></tr>
    <?php endif; ?>
    <?php foreach ($names as $uuid => $name):
        $owner = $owners[$uuid] ?? null;
        if ($owner && (int)$owner['PROFILE_ID'] !== $profileId) {
            continue;
        }
        $orgPrefix = $prefix . '[organizations][' . htmlspecialcharsbx($uuid) . ']';
        ?>
        <tr>
            <td><label><input type="checkbox" name="<?= $orgPrefix ?>[enabled]" value="Y" <?= ($owner['ACTIVE'] ?? '') === 'Y' ? 'checked' : '' ?>> <?= htmlspecialcharsbx($name) ?></label></td>
            <td><label><?= GetMessage('RB_IIKO_ZONE') ?>
                <input type="text" list="rb-iiko-zones" name="<?= $orgPrefix ?>[zone]" value="<?= htmlspecialcharsbx($owner['TIMEZONE'] ?? date_default_timezone_get()) ?>">
            </label></td>
        </tr>
        <?php if ($owner): ?>
            <?php $sections = Json::decode(Option::get('restaurant.booking', 'iiko_sections_' . $owner['ID'], '{}')); ?>
            <tr><td></td><td>
                <p><?= GetMessage('RB_IIKO_LAST_SYNC') ?> <?= htmlspecialcharsbx(!empty($owner['LAST_SYNC'])
                    ? $owner['LAST_SYNC']->format('d.m.Y H:i') : GetMessage('RB_IIKO_NEVER')) ?></p>
                <p><?= GetMessage('RB_IIKO_HOOK_URL') ?> <?= htmlspecialcharsbx(Subscription::url((int)$owner['ID']) ?: GetMessage('RB_IIKO_HOST')) ?></p>
                <?php if ((int)Option::get('restaurant.booking', 'iiko_retry_' . $owner['ID'], '0')): ?>
                    <p><?= GetMessage('RB_IIKO_SYNC_FAILED') ?></p>
                <?php endif; ?>
                <label><?= GetMessage('RB_IIKO_CONTROL') ?>
                    <select name="IIKO_HOOK[<?= (int)$owner['ID'] ?>]">
                        <option value=""><?= GetMessage('RB_IIKO_KEEP') ?></option>
                        <option value="sync"><?= GetMessage('RB_IIKO_SYNC_NOW') ?></option>
                        <option value="install"><?= GetMessage('RB_IIKO_SUBSCRIBE') ?></option>
                        <option value="restore"><?= GetMessage('RB_IIKO_RESTORE') ?></option>
                    </select>
                </label><br>
                <label><input type="checkbox" name="<?= $orgPrefix ?>[load]" value="Y"> <?= GetMessage('RB_IIKO_LOAD_MAP') ?></label>
                <?php if ($sections): ?>
                    <details>
                        <summary><?= GetMessage('RB_IIKO_MAPPING') ?></summary>
                        <?php foreach ($halls as $hallId => $hall):
                            $bound = $bindings[$hallId] ?? null;
                            if ($bound && (int)$bound['ORGANIZATION_ID'] !== (int)$owner['ID']) {
                                continue;
                            }
                            $mapPrefix = $orgPrefix . '[map][' . (int)$hallId . ']';
                            $selected = $bound['SECTION_UUID'] ?? '';
                            ?>
                            <p><label><?= htmlspecialcharsbx($hall['NAME']) ?>
                                <select name="<?= $mapPrefix ?>[section]">
                                    <option value=""><?= GetMessage('RB_IIKO_UNLINKED') ?></option>
                                    <?php foreach ($sections as $sectionId => $section): ?>
                                        <option value="<?= htmlspecialcharsbx($sectionId) ?>" <?= $sectionId === $selected ? 'selected' : '' ?>><?= htmlspecialcharsbx($section['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label></p>
                            <?php foreach ($hall['tables'] ?? [] as $tableId => $tableName):
                                $tableUuid = $bound['tables'][$tableId] ?? '';
                                ?>
                                <p><label><?= htmlspecialcharsbx($tableName) ?>
                                    <select name="<?= $mapPrefix ?>[tables][<?= (int)$tableId ?>]">
                                        <option value=""><?= GetMessage('RB_IIKO_UNLINKED') ?></option>
                                        <?php foreach ($sections as $sectionId => $section): ?>
                                            <optgroup label="<?= htmlspecialcharsbx($section['name']) ?>">
                                                <?php foreach ($section['tables'] as $external => $label): ?>
                                                    <option value="<?= htmlspecialcharsbx($external) ?>" <?= $tableUuid === $external ? 'selected' : '' ?>><?= htmlspecialcharsbx($label) ?></option>
                                                <?php endforeach; ?>
                                            </optgroup>
                                        <?php endforeach; ?>
                                    </select>
                                </label></p>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                        <label><input type="checkbox" name="<?= $orgPrefix ?>[confirm]" value="Y"> <?= GetMessage('RB_IIKO_CONFIRM_MAP') ?></label>
                    </details>
                <?php endif; ?>
            </td></tr>
            <tr><td></td><td><?php $drawRules($orgPrefix . '[rules]', Json::decode($owner['RULES']), true); ?></td></tr>
        <?php endif; ?>
    <?php endforeach; ?>
<?php endforeach; ?>
<tr><td colspan="2">
    <datalist id="rb-iiko-zones">
        <?php foreach (DateTimeZone::listIdentifiers() as $zone): ?>
            <option value="<?= htmlspecialcharsbx($zone) ?>"></option>
        <?php endforeach; ?>
    </datalist>
    <input type="hidden" name="IIKO_COMPLETE" value="Y">
</td></tr>
