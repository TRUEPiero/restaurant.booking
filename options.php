<?php

use Bitrix\Main\Loader;
use Restaurant\Booking\BookingSettings;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

if (!$USER->IsAdmin() || !Loader::includeModule('restaurant.booking')) {
    $APPLICATION->AuthForm('Доступ запрещён');
}

$tabs = [
    ['DIV' => 'booking', 'TAB' => 'Бронирование', 'TITLE' => 'Правила бронирования'],
    ['DIV' => 'integrations', 'TAB' => 'Интеграции', 'TITLE' => 'Интеграции'],
];
$tabControl = new CAdminTabControl('bookingSettings', $tabs);
$settings = BookingSettings::get();
$message = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['save']) || isset($_POST['apply']))) {
    try {
        if (!check_bitrix_sessid()) {
            throw new \RuntimeException('Сессия истекла. Обновите страницу.');
        }

        $settings = BookingSettings::validate([
            'ALL_DAY' => isset($_POST['ALL_DAY']) ? 'Y' : 'N',
            'OPEN_TIME' => $_POST['OPEN_TIME'] ?? null,
            'CLOSE_TIME' => $_POST['CLOSE_TIME'] ?? null,
            'TIME_STEP' => $_POST['TIME_STEP'] ?? null,
        ]);
        BookingSettings::save($settings);
        $message = new CAdminMessage(['MESSAGE' => 'Настройки сохранены.', 'TYPE' => 'OK']);
    } catch (\InvalidArgumentException $error) {
        $message = new CAdminMessage([
            'MESSAGE' => 'Проверьте настройки.',
            'DETAILS' => $error->getMessage(),
            'TYPE' => 'ERROR',
        ]);
    } catch (\RuntimeException $error) {
        $message = new CAdminMessage([
            'MESSAGE' => 'Не удалось сохранить настройки.',
            'DETAILS' => $error->getMessage(),
            'TYPE' => 'ERROR',
        ]);
    }
}

if ($message) {
    echo $message->Show();
}
?>
<form method="post" action="<?= htmlspecialcharsbx($APPLICATION->GetCurPage()) ?>?mid=restaurant.booking&amp;lang=<?= LANGUAGE_ID ?>">
    <?= bitrix_sessid_post() ?>
    <?php $tabControl->Begin(); ?>
    <?php $tabControl->BeginNextTab(); ?>
    <tr>
        <td width="40%">Круглосуточно:</td>
        <td width="60%"><input type="checkbox" name="ALL_DAY" value="Y" <?= $settings['ALL_DAY'] === 'Y' ? 'checked' : '' ?>></td>
    </tr>
    <tr>
        <td>Время работы с:</td>
        <td><input type="time" name="OPEN_TIME" value="<?= htmlspecialcharsbx($settings['OPEN_TIME']) ?>"></td>
    </tr>
    <tr>
        <td>Время работы по:</td>
        <td><input type="time" name="CLOSE_TIME" value="<?= htmlspecialcharsbx($settings['CLOSE_TIME']) ?>"></td>
    </tr>
    <tr>
        <td>Шаг времени начала:</td>
        <td>
            <select name="TIME_STEP">
                <?php foreach (BookingSettings::getTimeSteps() as $step): ?>
                    <option value="<?= $step ?>" <?= $settings['TIME_STEP'] === $step ? 'selected' : '' ?>><?= $step ?> мин.</option>
                <?php endforeach; ?>
            </select>
        </td>
    </tr>
    <?php $tabControl->BeginNextTab(); ?>
    <tr><td colspan="2">Доступных интеграций пока нет.</td></tr>
    <?php $tabControl->Buttons(['disabled' => false]); ?>
    <?php $tabControl->End(); ?>
</form>
