<?php

use Bitrix\Main\Loader;
use Restaurant\Booking\BookingSettings;
use Restaurant\Booking\AvailabilityService;
use Restaurant\Booking\CrmSettings;
use Restaurant\Booking\Iiko\Settings as IikoSettings;
use Restaurant\Booking\CrmClient;
use Restaurant\Booking\CrmCatalog;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}
IncludeModuleLangFile(__FILE__);

if (!$USER->IsAdmin() || !Loader::includeModule('restaurant.booking')) {
    $APPLICATION->AuthForm(GetMessage('RB_ACCESS_DENIED'));
    return;
}
$APPLICATION->SetAdditionalCSS('/local/css/restaurant.booking/admin/options.css');

$tabs = [
    ['DIV' => 'main', 'TAB' => GetMessage('RB_SETTINGS'), 'TITLE' => GetMessage('RB_MODULE_SETTINGS')],
    ['DIV' => 'integrations', 'TAB' => GetMessage('RB_INTEGRATIONS'), 'TITLE' => GetMessage('RB_INTEGRATIONS')],
];
$tabControl = new CAdminTabControl('bookingSettings', $tabs);
$settings = BookingSettings::get();
$savedSettings = $settings;
$message = null;
$settingsSaved = false;
$affectedIds = [];
$crmSettings = CrmSettings::get();
$crmCatalog = null;
$crmError = '';
$prepareIiko = static function (): array {
    if (!isset($_POST['IIKO'])) {
        return [];
    }
    try {
        if (!isset($_POST['IIKO_COMPLETE'])) {
            throw new \RuntimeException('IIKO_INCOMPLETE_INPUT');
        }
        return IikoSettings::prepare($_POST['IIKO']);
    } catch (\InvalidArgumentException $error) {
        throw new \InvalidArgumentException(GetMessage('RB_IIKO_INVALID_POLICY'));
    } catch (\Throwable $error) {
        throw new \InvalidArgumentException(GetMessage('RB_IIKO_ERROR'));
    }
};
$crmWebhook = (string)($_POST['CRM_WEBHOOK'] ?? CrmSettings::webhook());

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['CRM_SAVE'])) {
    try {
        if (!check_bitrix_sessid()) {
            throw new \RuntimeException(GetMessage('RB_SESSION_EXPIRED'));
        }
        $crmSettings = [
            'ENABLED' => isset($_POST['CRM_ENABLED']) ? 'Y' : 'N',
            'MODE' => (string)($_POST['CRM_MODE'] ?? ''),
            'RESPONSIBLE_ID' => (int)($_POST['CRM_RESPONSIBLE_ID'] ?? 0),
            'CATEGORY_ID' => (int)($_POST['CRM_CATEGORY_ID'] ?? 0),
            'STAGE_ID' => (string)($_POST['CRM_STAGE_ID'] ?? ''),
            'FIELD_MAP' => $_POST['CRM_FIELD_MAP'] ?? null,
            'LEAD_FIELD_MAP' => $_POST['CRM_LEAD_FIELD_MAP'] ?? null,
        ];
        $iikoChanges = $prepareIiko();
        $writeCrm = CrmSettings::prepareSave($crmSettings, trim($crmWebhook));
        $locks = $iikoChanges ? \Restaurant\Booking\AvailabilityLocks::catalog() : null;
        try {
            IikoSettings::save($iikoChanges, $writeCrm);
        } finally {
            if ($locks) {
                $locks->release();
            }
        }
        $crmSettings = CrmSettings::get();
        $crmWebhook = CrmSettings::webhook();
        $settingsSaved = true;
        $message = new CAdminMessage(['MESSAGE' => GetMessage('RB_INTEGRATION_SAVED'), 'TYPE' => 'OK']);
    } catch (\Throwable $error) {
        $crmError = $error instanceof \InvalidArgumentException ? $error->getMessage() : GetMessage('RB_INTEGRATION_ERROR');
        $message = new CAdminMessage(['MESSAGE' => $crmError, 'TYPE' => 'ERROR']);
    }
}

if ($crmCatalog === null && $crmWebhook !== '') {
    try {
        $crmCatalog = (new CrmCatalog(new CrmClient($crmWebhook)))->get();
    } catch (\Throwable $error) {
        $crmError = GetMessage('RB_CATALOG_ERROR');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['save']) || isset($_POST['apply']))
    && !isset($_POST['CRM_SAVE'])) {
    try {
        if (!check_bitrix_sessid()) {
            throw new \RuntimeException(GetMessage('RB_SESSION_EXPIRED'));
        }

        $iikoChanges = $prepareIiko();
        $settings = BookingSettings::validate([
            'ALL_DAY' => isset($_POST['ALL_DAY']) ? 'Y' : 'N',
            'OPEN_TIME' => $_POST['OPEN_TIME'] ?? null,
            'CLOSE_TIME' => $_POST['CLOSE_TIME'] ?? null,
            'NOTIFY_MANAGER' => isset($_POST['NOTIFY_MANAGER']) ? 'Y' : 'N',
            'CAPACITY_MODE' => $_POST['CAPACITY_MODE'] ?? BookingSettings::CAPACITY_WARN,
            'COMBINE_HALLS' => isset($_POST['COMBINE_HALLS']) ? 'Y' : 'N',
            'MANAGER_EMAILS' => $_POST['MANAGER_EMAILS'] ?? '',
            'CLOSED_WEEKDAYS' => $_POST['CLOSED_WEEKDAYS'] ?? [],
            'DATE_EXCEPTIONS' => $_POST['DATE_EXCEPTIONS'] ?? [],
        ]);
        try {
            $locks = \Restaurant\Booking\AvailabilityLocks::catalog();
        } catch (\Restaurant\Booking\BookingConflictException $error) {
            throw new \RuntimeException(GetMessage('RB_SETTINGS_BUSY'));
        }
        try {
            $calendarKeys = ['ALL_DAY', 'OPEN_TIME', 'CLOSE_TIME', 'CLOSED_WEEKDAYS', 'DATE_EXCEPTIONS'];
            $calendarChanged = false;
            foreach ($calendarKeys as $key) {
                if ($settings[$key] !== $savedSettings[$key]) {
                    $calendarChanged = true;
                    break;
                }
            }
            $affectedIds = $calendarChanged ? AvailabilityService::affectedBySettings($settings) : [];
            if ($affectedIds && ($_POST['confirm_availability'] ?? '') !== 'Y') {
                $message = new CAdminMessage([
                    'MESSAGE' => GetMessage('RB_SCHEDULE_WARNING', ['#COUNT#' => count($affectedIds)]),
                    'DETAILS' => implode(', ', array_map(static function ($id) {
                        return '<a href="booking_reservation_board.php?search=' . $id . '">#' . $id . '</a>';
                    }, $affectedIds)),
                    'HTML' => true,
                    'TYPE' => 'ERROR',
                ]);
            } else {
                IikoSettings::save($iikoChanges, static function () use ($settings) {
                    BookingSettings::save($settings);
                });
                $settingsSaved = true;
                $message = new CAdminMessage(['MESSAGE' => GetMessage('RB_SETTINGS_SAVED'), 'TYPE' => 'OK']);
            }
        } finally {
            $locks->release();
        }
    } catch (\InvalidArgumentException $error) {
        $message = new CAdminMessage([
            'MESSAGE' => GetMessage('RB_CHECK_SETTINGS'),
            'DETAILS' => $error->getMessage(),
            'TYPE' => 'ERROR',
        ]);
    } catch (\RuntimeException $error) {
        $message = new CAdminMessage([
            'MESSAGE' => GetMessage('RB_SETTINGS_SAVE_ERROR'),
            'DETAILS' => $error->getMessage(),
            'TYPE' => 'ERROR',
        ]);
    }
}

if (isset($_POST['IIKO_HOOK'], $_POST['IIKO_COMPLETE']) && is_array($_POST['IIKO_HOOK'])
    && $_SERVER['REQUEST_METHOD'] === 'POST' && check_bitrix_sessid() && !empty($settingsSaved)) {
    foreach ($_POST['IIKO_HOOK'] as $id => $action) {
        if (!is_int($id) || !in_array($action, ['install', 'restore', 'sync'], true)) {
            continue;
        }
        try {
            if ($action === 'sync') {
                \Restaurant\Booking\Iiko\Workload::schedule($id);
                continue;
            }
            \Restaurant\Booking\Iiko\Subscription::apply($id, $action === 'restore');
        } catch (\Throwable $error) {
            $message = new CAdminMessage(['MESSAGE' => GetMessage($action === 'sync' ? 'RB_IIKO_SYNC_ERROR' : 'RB_IIKO_HOOK_ERROR'), 'TYPE' => 'ERROR']);
            break;
        }
    }
}

if ($message) {
    echo $message->Show();
}

function ShowParamsHTMLByArray($arParams)
{
	foreach($arParams as $Option)
	{
		__AdmSettingsDrawRow("restaurant.booking", $Option);
	}
}

$arAllOptions = array(
	"main" => Array(
        GetMessage('RB_HOURS_SECTION'),
        Array("ALL_DAY", GetMessage('RB_ALL_DAY'), $settings['ALL_DAY'], Array("checkbox", "Y")),
        Array("OPEN_TIME", GetMessage('RB_OPEN_TIME'), $settings['OPEN_TIME'], Array("text", 5)),
        Array("CLOSE_TIME", GetMessage('RB_CLOSE_TIME'), $settings['CLOSE_TIME'], Array("text", 5)),
        GetMessage('RB_HALL_MAPS'),
        ['CAPACITY_MODE', GetMessage('RB_CAPACITY_MODE'), $settings['CAPACITY_MODE'], ['selectbox', [
            BookingSettings::CAPACITY_WARN => GetMessage('RB_CAPACITY_WARN'),
            BookingSettings::CAPACITY_STRICT => GetMessage('RB_CAPACITY_STRICT'),
            BookingSettings::CAPACITY_OFF => GetMessage('RB_CAPACITY_OFF'),
        ]]],
        Array("COMBINE_HALLS", GetMessage('RB_COMBINE_HALLS'), $settings['COMBINE_HALLS'], Array("checkbox", "Y")),

		// Array("server_name", GetMessage("MAIN_OPTION_SERVERNAME"), $SERVER_NAME, Array("text", 30)),
		// Array("error_reporting", GetMessage("MAIN_ERROR_REPORTING"), E_COMPILE_ERROR|E_ERROR|E_CORE_ERROR|E_PARSE, Array("selectbox", Array(E_COMPILE_ERROR|E_ERROR|E_CORE_ERROR|E_PARSE=>GetMessage("MAIN_OPTION_ERROR1"), E_ALL^E_NOTICE=>GetMessage("MAIN_OPTION_ERROR2"), 0=>GetMessage("MAIN_OPTION_ERROR3")))),
		// Array("use_hot_keys", GetMessage("main_options_use_hot_keys"), "Y", Array("checkbox", "Y")),
		// Array("smile_gallery_id", GetMessage("MAIN_OPTIONS_SMILE_GALLERY_ID"), 0, Array("selectbox", $arSmileGallery)),

		// GetMessage("MAIN_OPTIONS_COOKIES"),
		// Array("cookie_name", GetMessage("MAIN_PREFIX"), "BITRIX_SM", Array("text", 30)),
		// Array("ALLOW_SPREAD_COOKIE", GetMessage("MAIN_OPTION_ALLOW_SPREAD_COOKIE1"), "Y", Array("checkbox", "Y")),
		// Array("use_secure_password_cookies", GetMessage("MAIN_OPTION_USE_SECURE_PASSWORD_COOKIE1"), "N", Array("checkbox", "Y")),
		// Array("auth_multisite", GetMessage("MAIN_OPTION_AUTH_TO_ALL_DOM1"), "N", Array("checkbox", "Y")),

		// GetMessage("MAIN_OPTIONS_IMAGE_EDITOR"),
		// Array("imageeditor_proxy_enabled", GetMessage("MAIN_OPTION_IMAGE_EDITOR_PROXY_ENABLED"), "N", array("selectbox", [
		// 	"N" => GetMessage("MAIN_OPTION_IMAGE_EDITOR_PROXY_ENABLED_NO"),
		// 	"Y" => GetMessage("MAIN_OPTION_IMAGE_EDITOR_PROXY_ENABLED_YES_FOR_ALL"),
		// 	"YWL" => GetMessage("MAIN_OPTION_IMAGE_EDITOR_PROXY_ENABLED_YES_FROM_WHITE_LIST"),
		// ])),
	),
	"notifications" => [
        GetMessage('RB_NOTIFICATIONS'),
        ["NOTIFY_MANAGER", GetMessage('RB_NOTIFY_MANAGER'), $settings['NOTIFY_MANAGER'], ["checkbox", "Y"]],
    ],
    "availability" => [GetMessage('RB_AVAILABILITY')],
	"integrations" => array(),
);
$emailValues = $_POST['MANAGER_EMAILS'] ?? $settings['MANAGER_EMAILS'];
$emailRows = is_array($emailValues)
    ? array_values(array_filter($emailValues, 'is_string'))
    : preg_split('/[,;\r\n]+/', $emailValues);
$emailRows = array_pad($emailRows, max(5, count($emailRows)), '');
?>

<form method="post" action="<?= htmlspecialcharsbx($APPLICATION->GetCurPage()) ?>?mid=restaurant.booking&amp;lang=<?= LANGUAGE_ID ?>">
    <?= bitrix_sessid_post() ?>
    <?php
    $tabControl->Begin();
    $tabControl->BeginNextTab(); 

    ShowParamsHTMLByArray($arAllOptions['main'])
    ?>
    <?php ShowParamsHTMLByArray($arAllOptions['notifications']); ?>
    <tr>
        <td><?= GetMessage('RB_EMAIL_ADDRESSES') ?>:</td>
        <td>
            <div id="booking-manager-emails">
                <?php foreach ($emailRows as $email): ?>
                    <div><input type="email" name="MANAGER_EMAILS[]" size="40" value="<?= htmlspecialcharsbx($email) ?>" aria-label="<?= htmlspecialcharsbx(GetMessage('RB_MANAGER_EMAIL')) ?>"></div>
                <?php endforeach; ?>
            </div>
            <input type="button" id="booking-add-manager-email" value="<?= htmlspecialcharsbx(GetMessage('RB_ADD')) ?>">
        </td>
    </tr>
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
    <?php $tabControl->BeginNextTab(); ?>
    <tr class="heading"><td colspan="2"><?= GetMessage('RB_BITRIX24') ?></td></tr>
    <tr><td><?= GetMessage('RB_INTEGRATION') ?>:</td><td><label><input type="checkbox" name="CRM_ENABLED" value="Y" <?= $crmSettings['ENABLED'] === 'Y' ? 'checked' : '' ?>> <?= GetMessage('RB_ENABLED') ?></label></td></tr>
    <tr><td><?= GetMessage('RB_WEBHOOK') ?>:</td><td>
        <input type="url" name="CRM_WEBHOOK" id="booking-crm-webhook" size="55" autocomplete="off" value="<?= htmlspecialcharsbx($crmWebhook) ?>" placeholder="https://portal.bitrix24.ru/rest/1/token/">
        <div id="booking-crm-connection"><?= $crmWebhook !== '' ? GetMessage('RB_WEBHOOK_SET') : GetMessage('RB_WEBHOOK_HINT') ?></div>
    </td></tr>
    <tr><td><?= GetMessage('RB_MODE') ?>:</td><td><select name="CRM_MODE" id="booking-crm-mode">
        <?php foreach ([CrmSettings::MODE_CONTACT_DEAL => GetMessage('RB_CONTACT_DEAL'), CrmSettings::MODE_DEAL => GetMessage('RB_DEAL'), CrmSettings::MODE_LEAD => GetMessage('RB_LEAD')] as $value => $label): ?>
            <option value="<?= $value ?>" <?= $crmSettings['MODE'] === $value ? 'selected' : '' ?> <?= $value === CrmSettings::MODE_LEAD && $crmCatalog && $crmCatalog['mode'] !== 1 ? 'disabled' : '' ?>><?= $label ?></option>
        <?php endforeach; ?>
    </select></td></tr>
    <tr><td><?= GetMessage('RB_RESPONSIBLE') ?>:</td><td><select name="CRM_RESPONSIBLE_ID" id="booking-crm-responsible">
        <option value="0"><?= GetMessage('RB_SELECT_EMPLOYEE') ?></option>
        <?php foreach ($crmCatalog['users'] ?? [] as $employee): ?>
            <?php $employeeName = trim(($employee['NAME'] ?? '') . ' ' . ($employee['LAST_NAME'] ?? ''))
                ?: ($employee['LOGIN'] ?? $employee['EMAIL'] ?? '#' . (int)$employee['ID']); ?>
            <option value="<?= (int)$employee['ID'] ?>" <?= (int)$crmSettings['RESPONSIBLE_ID'] === (int)$employee['ID'] ? 'selected' : '' ?>><?= htmlspecialcharsbx($employeeName) ?></option>
        <?php endforeach; ?>
    </select></td></tr>
    <tr class="booking-crm-deal"><td><?= GetMessage('RB_PIPELINE') ?>:</td><td><select name="CRM_CATEGORY_ID" id="booking-crm-category">
        <?php foreach ($crmCatalog['categories'] ?? [] as $category): ?>
            <option value="<?= (int)$category['id'] ?>" <?= (int)$crmSettings['CATEGORY_ID'] === (int)$category['id'] ? 'selected' : '' ?>><?= htmlspecialcharsbx($category['name']) ?></option>
        <?php endforeach; ?>
    </select></td></tr>
    <tr><td><?= GetMessage('RB_STAGE') ?>:</td><td><select name="CRM_STAGE_ID" id="booking-crm-stage">
        <?php foreach ($crmCatalog['stages'] ?? [] as $categoryId => $stages): ?>
            <?php foreach ($stages as $stage): ?>
                <option data-category="<?= (int)$categoryId ?>" data-mode="deal" value="<?= htmlspecialcharsbx($stage['STATUS_ID']) ?>" <?= $crmSettings['MODE'] !== CrmSettings::MODE_LEAD && (int)$crmSettings['CATEGORY_ID'] === (int)$categoryId && $crmSettings['STAGE_ID'] === $stage['STATUS_ID'] ? 'selected' : '' ?>><?= htmlspecialcharsbx($stage['NAME']) ?></option>
            <?php endforeach; ?>
        <?php endforeach; ?>
        <?php foreach ($crmCatalog['leadStages'] ?? [] as $stage): ?>
            <option data-mode="lead" value="<?= htmlspecialcharsbx($stage['STATUS_ID']) ?>" <?= $crmSettings['MODE'] === CrmSettings::MODE_LEAD && $crmSettings['STAGE_ID'] === $stage['STATUS_ID'] ? 'selected' : '' ?>><?= htmlspecialcharsbx($stage['NAME']) ?></option>
        <?php endforeach; ?>
    </select></td></tr>
    <?php foreach (['deal' => ['class' => 'booking-crm-deal', 'title' => GetMessage('RB_DEAL_FIELDS'), 'name' => 'CRM_FIELD_MAP', 'key' => 'FIELD_MAP'],
        'lead' => ['class' => 'booking-crm-lead', 'title' => GetMessage('RB_LEAD_FIELDS'), 'name' => 'CRM_LEAD_FIELD_MAP', 'key' => 'LEAD_FIELD_MAP']] as $entity => $group): ?>
        <tr class="<?= $group['class'] ?> booking-crm-subheading"><td></td><td>
            <div class="booking-crm-subheading__title"><?= $group['title'] ?></div>
            <div class="booking-crm-subheading__description"><?= GetMessage('RB_EMPTY_FIELD_HINT') ?></div>
        </td></tr>
        <?php foreach (['VISIT_AT' => GetMessage('RB_VISIT_AT'), 'VISIT_END_AT' => GetMessage('RB_VISIT_END_AT'), 'GUEST_COUNT' => GetMessage('RB_GUEST_COUNT'), 'HALL' => GetMessage('RB_HALL'), 'TABLES' => GetMessage('RB_TABLES'), 'COMMENT' => GetMessage('RB_COMMENT'), 'STATUS' => GetMessage('RB_RESERVATION_STATUS')] as $property => $label): ?>
            <?php $selectedField = (string)($crmSettings[$group['key']][$property] ?? ''); ?>
            <tr class="<?= $group['class'] ?>"><td><?= $label ?>:</td><td>
                <select name="<?= $group['name'] ?>[<?= $property ?>]" data-crm-property="<?= $property ?>" data-crm-entity="<?= $entity ?>" data-allowed-types="<?= implode(',', CrmSettings::FIELD_TYPES[$property]) ?>">
                    <option value=""><?= GetMessage('RB_SKIP_FIELD') ?></option>
                    <?php foreach ($crmCatalog[$entity . 'Fields'] ?? [] as $field): ?>
                        <?php if (in_array($field['type'], CrmSettings::FIELD_TYPES[$property], true)): ?>
                            <option value="<?= htmlspecialcharsbx($field['code']) ?>" <?= $selectedField === $field['code'] ? 'selected' : '' ?>><?= htmlspecialcharsbx($field['name']) ?> (<?= htmlspecialcharsbx($field['code']) ?>)</option>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
            </td></tr>
        <?php endforeach; ?>
        <tr class="<?= $group['class'] ?>"><td></td><td><?= GetMessage('RB_COMMENT_HINT', ['#ENTITY#' => $entity === 'lead' ? GetMessage('RB_LEAD_GENITIVE') : GetMessage('RB_DEAL_GENITIVE')]) ?></td></tr>
    <?php endforeach; ?>
    <?php if ($crmError !== ''): ?><tr><td></td><td><?= htmlspecialcharsbx($crmError) ?></td></tr><?php endif; ?>
    <?php require __DIR__ . '/include/iiko-options.php'; ?>
    <?php $tabControl->Buttons(['disabled' => false]); ?>
    <?php $tabControl->End(); ?>
</form>
<script>
const bookingMessages = <?= \Bitrix\Main\Web\Json::encode([
    'managerEmail' => GetMessage('RB_MANAGER_EMAIL'),
    'closed' => GetMessage('RB_CLOSED'),
    'regularHours' => GetMessage('RB_REGULAR_HOURS'),
    'allDay' => GetMessage('RB_ALL_DAY'),
    'specialHours' => GetMessage('RB_SPECIAL_HOURS'),
    'delete' => GetMessage('RB_DELETE'),
    'webhookHint' => GetMessage('RB_WEBHOOK_HINT'),
    'loadingCatalog' => GetMessage('RB_LOADING_CATALOG'),
    'catalogFailed' => GetMessage('RB_CATALOG_FAILED'),
    'selectEmployee' => GetMessage('RB_SELECT_EMPLOYEE'),
    'skipField' => GetMessage('RB_SKIP_FIELD'),
    'catalogLoaded' => GetMessage('RB_CATALOG_LOADED'),
]) ?>;
const t = key => bookingMessages[key] || key;
document.getElementById('booking-add-manager-email').addEventListener('click', function () {
    const row = document.createElement('div');
    const input = document.createElement('input');
    input.type = 'email';
    input.name = 'MANAGER_EMAILS[]';
    input.size = 40;
    input.setAttribute('aria-label', t('managerEmail'));
    row.appendChild(input);
    document.getElementById('booking-manager-emails').appendChild(row);
    input.focus();
});
const exceptionList = document.getElementById('booking-date-exceptions');
document.getElementById('booking-add-exception').addEventListener('click', function () {
    const index = Date.now();
    const row = document.createElement('div');
    row.className = 'booking-exception-row';
    row.innerHTML = `<input type="date" name="DATE_EXCEPTIONS[${index}][DATE]" required>
        <select name="DATE_EXCEPTIONS[${index}][MODE]"><option value="closed">${t('closed')}</option>
        <option value="regular">${t('regularHours')}</option><option value="all_day">${t('allDay')}</option>
        <option value="hours">${t('specialHours')}</option></select>
        <input type="time" name="DATE_EXCEPTIONS[${index}][OPEN_TIME]">
        <input type="time" name="DATE_EXCEPTIONS[${index}][CLOSE_TIME]">
        <button type="button" class="booking-remove-exception">${t('delete')}</button>`;
    exceptionList.appendChild(row);
});
exceptionList.addEventListener('click', function (event) {
    if (event.target.classList.contains('booking-remove-exception')) {
        event.target.closest('.booking-exception-row').remove();
    }
});
const crmMode = document.getElementById('booking-crm-mode');
const crmCategory = document.getElementById('booking-crm-category');
const crmStage = document.getElementById('booking-crm-stage');
const crmResponsible = document.getElementById('booking-crm-responsible');
const crmWebhook = document.getElementById('booking-crm-webhook');
const crmConnection = document.getElementById('booking-crm-connection');
let loadedWebhook = <?= $crmCatalog !== null ? 'crmWebhook.value' : "''" ?>;
function updateCrmStages() {
    const isLead = crmMode.value === 'lead';
    document.querySelectorAll('.booking-crm-deal').forEach(row => row.style.display = isLead ? 'none' : '');
    document.querySelectorAll('.booking-crm-lead').forEach(row => row.style.display = isLead ? '' : 'none');
    Array.from(crmStage.options).forEach(option => {
        option.hidden = option.dataset.mode !== (isLead ? 'lead' : 'deal')
            || (!isLead && option.dataset.category !== crmCategory.value);
        option.disabled = option.hidden;
    });
    if (!crmStage.selectedOptions[0] || crmStage.selectedOptions[0].disabled) {
        const first = Array.from(crmStage.options).find(option => !option.disabled);
        if (first) first.selected = true;
    }
}
async function loadCrmCatalog() {
    const webhook = crmWebhook.value.trim();
    if (!webhook) {
        loadedWebhook = '';
        crmConnection.textContent = t('webhookHint');
        return;
    }
    crmConnection.textContent = t('loadingCatalog');
    const form = new FormData();
    form.append('sessid', '<?= bitrix_sessid() ?>');
    form.append('webhook', webhook);
    try {
        const response = await fetch('/bitrix/admin/booking_crm_catalog.php?lang=<?= LANGUAGE_ID ?>', {
            method: 'POST', credentials: 'same-origin', body: form
        });
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error || t('catalogFailed'));
        if (crmWebhook.value.trim() !== webhook) return;
        const catalog = result.data;
        const responsibleId = crmResponsible.value;
        const categoryId = crmCategory.value;
        const stageId = crmStage.value;
        crmResponsible.replaceChildren(new Option(t('selectEmployee'), '0'));
        catalog.users.forEach(employee => {
            const name = [employee.NAME, employee.LAST_NAME].filter(Boolean).join(' ')
                || employee.LOGIN || employee.EMAIL || '#' + employee.ID;
            crmResponsible.add(new Option(name, String(employee.ID)));
        });
        crmResponsible.value = responsibleId;
        crmCategory.replaceChildren();
        catalog.categories.forEach(category => crmCategory.add(new Option(category.name, String(category.id))));
        crmCategory.value = categoryId;
        if (crmCategory.selectedIndex < 0 && crmCategory.options.length) crmCategory.selectedIndex = 0;
        crmStage.replaceChildren();
        Object.entries(catalog.stages).forEach(([id, stages]) => stages.forEach(stage => {
            const option = new Option(stage.NAME, stage.STATUS_ID);
            option.dataset.mode = 'deal';
            option.dataset.category = id;
            crmStage.add(option);
        }));
        catalog.leadStages.forEach(stage => {
            const option = new Option(stage.NAME, stage.STATUS_ID);
            option.dataset.mode = 'lead';
            crmStage.add(option);
        });
        crmStage.value = stageId;
        document.querySelectorAll('[data-crm-property]').forEach(select => {
            const selectedField = select.value;
            const allowed = select.dataset.allowedTypes.split(',');
            select.replaceChildren(new Option(t('skipField'), ''));
            const fields = select.dataset.crmEntity === 'lead' ? catalog.leadFields : catalog.dealFields;
            Object.values(fields || {}).forEach(field => {
                if (allowed.includes(field.type)) {
                    select.add(new Option(field.name + ' (' + field.code + ')', field.code));
                }
            });
            select.value = selectedField;
            if (select.selectedIndex < 0) select.value = '';
        });
        const leadOption = crmMode.querySelector('option[value="lead"]');
        leadOption.disabled = catalog.mode !== 1;
        if (leadOption.disabled && crmMode.value === 'lead') crmMode.value = 'contact_deal';
        updateCrmStages();
        loadedWebhook = webhook;
        crmConnection.textContent = t('catalogLoaded');
    } catch (error) {
        loadedWebhook = '';
        crmConnection.textContent = error.message;
    }
}
crmMode.addEventListener('change', updateCrmStages);
crmCategory.addEventListener('change', updateCrmStages);
crmWebhook.addEventListener('change', loadCrmCatalog);
updateCrmStages();
crmMode.closest('form').addEventListener('submit', function (event) {
    if (!event.submitter || !['save', 'apply'].includes(event.submitter.name)
        || crmMode.offsetParent === null) return;
    if (document.querySelector('[name="CRM_ENABLED"]').checked
        && crmWebhook.value.trim() !== loadedWebhook) {
        event.preventDefault();
        loadCrmCatalog();
        return;
    }
    const marker = document.createElement('input');
    marker.type = 'hidden';
    marker.name = 'CRM_SAVE';
    marker.value = 'Y';
    this.appendChild(marker);
});
</script>
