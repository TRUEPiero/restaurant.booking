<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    exit;
}
?>
    <tr class="heading"><td colspan="2"><?= GetMessage('RB_AVAILABILITY') ?></td></tr>
    <tr>
        <td><?= GetMessage('RB_DAYS_OFF') ?>:</td>
        <td>
            <?php foreach ([GetMessage('RB_MON'), GetMessage('RB_TUE'), GetMessage('RB_WED'), GetMessage('RB_THU'), GetMessage('RB_FRI'), GetMessage('RB_SAT'), GetMessage('RB_SUN')] as $index => $label): ?>
                <label><input type="checkbox" name="CLOSED_WEEKDAYS[]" value="<?= $index + 1 ?>"
                    <?= in_array($index + 1, $settings['CLOSED_WEEKDAYS'], true) ? 'checked' : '' ?>> <?= $label ?></label>
            <?php endforeach; ?>
        </td>
    </tr>
    <tr>
        <td><?= GetMessage('RB_EXCEPTIONS') ?>:</td>
        <td>
            <div id="booking-date-exceptions">
                <?php foreach ($settings['DATE_EXCEPTIONS'] as $index => $exception): ?>
                    <div class="booking-exception-row">
                        <input type="date" name="DATE_EXCEPTIONS[<?= $index ?>][DATE]" value="<?= htmlspecialcharsbx($exception['DATE']) ?>" required>
                        <select name="DATE_EXCEPTIONS[<?= $index ?>][MODE]">
                            <?php foreach (['closed' => GetMessage('RB_CLOSED'), 'regular' => GetMessage('RB_REGULAR_HOURS'), 'all_day' => GetMessage('RB_ALL_DAY'), 'hours' => GetMessage('RB_SPECIAL_HOURS')] as $mode => $label): ?>
                                <option value="<?= $mode ?>" <?= $exception['MODE'] === $mode ? 'selected' : '' ?>><?= $label ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="time" name="DATE_EXCEPTIONS[<?= $index ?>][OPEN_TIME]" value="<?= htmlspecialcharsbx($exception['OPEN_TIME']) ?>">
                        <input type="time" name="DATE_EXCEPTIONS[<?= $index ?>][CLOSE_TIME]" value="<?= htmlspecialcharsbx($exception['CLOSE_TIME']) ?>">
                        <button type="button" class="booking-remove-exception"><?= GetMessage('RB_DELETE') ?></button>
                    </div>
                <?php endforeach; ?>
            </div>
            <button type="button" id="booking-add-exception"><?= GetMessage('RB_ADD_DATE') ?></button>
        </td>
    </tr>
    <?php if ($affectedIds): ?>
        <tr><td><?= GetMessage('RB_CONFIRMATION') ?>:</td><td><label><input type="checkbox" name="confirm_availability" value="Y" required> <?= GetMessage('RB_KEEP_RESERVATIONS') ?></label></td></tr>
    <?php endif; ?>
