<?php

use Bitrix\Main\Loader;
use Bitrix\Main\Application;
use Restaurant\Booking\BookingSettings;
use Restaurant\Booking\AvailabilityService;
use Restaurant\Booking\CrmSettings;
use Restaurant\Booking\CrmClient;
use Restaurant\Booking\CrmCatalog;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

if (!$USER->IsAdmin() || !Loader::includeModule('restaurant.booking')) {
    $APPLICATION->AuthForm('Доступ запрещён');
}
$APPLICATION->SetAdditionalCSS('/local/css/restaurant.booking/admin/options.css');

$tabs = [
    ['DIV' => 'main', 'TAB' => 'Настройки', 'TITLE' => 'Настройки модуля'],
    ['DIV' => 'integrations', 'TAB' => 'Интеграции', 'TITLE' => 'Интеграции'],
];
$tabControl = new CAdminTabControl('bookingSettings', $tabs);
$settings = BookingSettings::get();
$savedSettings = $settings;
$message = null;
$affectedIds = [];
$crmSettings = CrmSettings::get();
$crmCatalog = null;
$crmError = '';
$crmWebhook = (string)($_POST['CRM_WEBHOOK'] ?? CrmSettings::webhook());

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['CRM_SAVE'])) {
    try {
        if (!check_bitrix_sessid()) {
            throw new \RuntimeException('Сессия истекла. Обновите страницу.');
        }
        $crmSettings = [
            'ENABLED' => isset($_POST['CRM_ENABLED']) ? 'Y' : 'N',
            'MODE' => (string)($_POST['CRM_MODE'] ?? ''),
            'RESPONSIBLE_ID' => (int)($_POST['CRM_RESPONSIBLE_ID'] ?? 0),
            'CATEGORY_ID' => (int)($_POST['CRM_CATEGORY_ID'] ?? 0),
            'STAGE_ID' => (string)($_POST['CRM_STAGE_ID'] ?? ''),
            'FIELD_MAP' => $_POST['CRM_FIELD_MAP'] ?? [],
            'LEAD_FIELD_MAP' => $_POST['CRM_LEAD_FIELD_MAP'] ?? [],
        ];
        CrmSettings::save($crmSettings, trim($crmWebhook));
        $crmSettings = CrmSettings::get();
        $crmWebhook = CrmSettings::webhook();
        $message = new CAdminMessage(['MESSAGE' => 'Настройки интеграции сохранены.', 'TYPE' => 'OK']);
    } catch (\Throwable $error) {
        $crmError = $error instanceof \InvalidArgumentException ? $error->getMessage() : 'Не удалось проверить подключение или сохранить настройки. Проверьте вебхук и права в портале.';
        $message = new CAdminMessage(['MESSAGE' => $crmError, 'TYPE' => 'ERROR']);
    }
}

if ($crmCatalog === null && $crmWebhook !== '') {
    try {
        $crmCatalog = (new CrmCatalog(new CrmClient($crmWebhook)))->get();
    } catch (\Throwable $error) {
        $crmError = 'Не удалось получить справочники портала. Проверьте подключение.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['save']) || isset($_POST['apply']))
    && !isset($_POST['CRM_SAVE'])) {
    try {
        if (!check_bitrix_sessid()) {
            throw new \RuntimeException('Сессия истекла. Обновите страницу.');
        }

        $settings = BookingSettings::validate([
            'ALL_DAY' => isset($_POST['ALL_DAY']) ? 'Y' : 'N',
            'OPEN_TIME' => $_POST['OPEN_TIME'] ?? null,
            'CLOSE_TIME' => $_POST['CLOSE_TIME'] ?? null,
            'NOTIFY_MANAGER' => isset($_POST['NOTIFY_MANAGER']) ? 'Y' : 'N',
            'COMBINE_HALLS' => isset($_POST['COMBINE_HALLS']) ? 'Y' : 'N',
            'MANAGER_EMAILS' => $_POST['MANAGER_EMAILS'] ?? '',
            'CLOSED_WEEKDAYS' => $_POST['CLOSED_WEEKDAYS'] ?? [],
            'DATE_EXCEPTIONS' => $_POST['DATE_EXCEPTIONS'] ?? [],
        ]);
        $connection = Application::getConnection();
        if (!$connection->lock(AvailabilityService::LOCK_NAME, 5)) {
            throw new \RuntimeException('Настройки сейчас изменяются. Повторите попытку.');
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
                    'MESSAGE' => 'Новый график затронет ' . count($affectedIds) . ' действующих броней.',
                    'DETAILS' => implode(', ', array_map(static function ($id) {
                        return '<a href="booking_reservation_board.php?search=' . $id . '">#' . $id . '</a>';
                    }, $affectedIds)),
                    'HTML' => true,
                    'TYPE' => 'ERROR',
                ]);
            } else {
                BookingSettings::save($settings);
                $message = new CAdminMessage(['MESSAGE' => 'Настройки сохранены.', 'TYPE' => 'OK']);
            }
        } finally {
            $connection->unlock(AvailabilityService::LOCK_NAME);
        }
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

function ShowParamsHTMLByArray($arParams)
{
	foreach($arParams as $Option)
	{
		__AdmSettingsDrawRow("restaurant.booking", $Option);
	}
}

$arAllOptions = array(
	"main" => Array(
        "Время работы и брони",
		Array("ALL_DAY", "Круглосуточно", $settings['ALL_DAY'], Array("checkbox", "Y")),
		Array("OPEN_TIME", "Время работы с", $settings['OPEN_TIME'], Array("text", 5)),
		Array("CLOSE_TIME", "Время работы по", $settings['CLOSE_TIME'], Array("text", 5)),
        "Карты залов",
        Array("COMBINE_HALLS", "Объединять связанные залы", $settings['COMBINE_HALLS'], Array("checkbox", "Y")),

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
        "Уведомления",
        ["NOTIFY_MANAGER", "Уведомлять менеджера", $settings['NOTIFY_MANAGER'], ["checkbox", "Y"]],
    ],
	"availability" => ['Доступность'],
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
        <td>Адреса электронной почты:</td>
        <td>
            <div id="booking-manager-emails">
                <?php foreach ($emailRows as $email): ?>
                    <div><input type="email" name="MANAGER_EMAILS[]" size="40" value="<?= htmlspecialcharsbx($email) ?>" aria-label="Адрес менеджера"></div>
                <?php endforeach; ?>
            </div>
            <input type="button" id="booking-add-manager-email" value="Добавить">
        </td>
    </tr>
    <tr class="heading"><td colspan="2">Доступность</td></tr>
    <tr>
        <td>Выходные дни:</td>
        <td>
            <?php foreach (['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'] as $index => $label): ?>
                <label><input type="checkbox" name="CLOSED_WEEKDAYS[]" value="<?= $index + 1 ?>"
                    <?= in_array($index + 1, $settings['CLOSED_WEEKDAYS'], true) ? 'checked' : '' ?>> <?= $label ?></label>
            <?php endforeach; ?>
        </td>
    </tr>
    <tr>
        <td>Исключения из графика:</td>
        <td>
            <div id="booking-date-exceptions">
                <?php foreach ($settings['DATE_EXCEPTIONS'] as $index => $exception): ?>
                    <div class="booking-exception-row">
                        <input type="date" name="DATE_EXCEPTIONS[<?= $index ?>][DATE]" value="<?= htmlspecialcharsbx($exception['DATE']) ?>" required>
                        <select name="DATE_EXCEPTIONS[<?= $index ?>][MODE]">
                            <?php foreach (['closed' => 'Закрыто', 'regular' => 'Обычные часы', 'all_day' => 'Круглосуточно', 'hours' => 'Особые часы'] as $mode => $label): ?>
                                <option value="<?= $mode ?>" <?= $exception['MODE'] === $mode ? 'selected' : '' ?>><?= $label ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="time" name="DATE_EXCEPTIONS[<?= $index ?>][OPEN_TIME]" value="<?= htmlspecialcharsbx($exception['OPEN_TIME']) ?>">
                        <input type="time" name="DATE_EXCEPTIONS[<?= $index ?>][CLOSE_TIME]" value="<?= htmlspecialcharsbx($exception['CLOSE_TIME']) ?>">
                        <button type="button" class="booking-remove-exception">Удалить</button>
                    </div>
                <?php endforeach; ?>
            </div>
            <button type="button" id="booking-add-exception">Добавить дату</button>
        </td>
    </tr>
    <?php if ($affectedIds): ?>
        <tr><td>Подтверждение:</td><td><label><input type="checkbox" name="confirm_availability" value="Y" required> Сохранить график, оставив существующие брони без изменений</label></td></tr>
    <?php endif; ?>
    <?php $tabControl->BeginNextTab(); ?>
    <tr class="heading"><td colspan="2">Битрикс24</td></tr>
    <tr><td>Интеграция:</td><td><label><input type="checkbox" name="CRM_ENABLED" value="Y" <?= $crmSettings['ENABLED'] === 'Y' ? 'checked' : '' ?>> Включена</label></td></tr>
    <tr><td>Входящий вебхук:</td><td>
        <input type="url" name="CRM_WEBHOOK" id="booking-crm-webhook" size="55" autocomplete="off" value="<?= htmlspecialcharsbx($crmWebhook) ?>" placeholder="https://portal.bitrix24.ru/rest/1/token/">
        <div id="booking-crm-connection"><?= $crmWebhook !== '' ? 'Вебхук указан.' : 'Укажите вебхук, чтобы загрузить сотрудников и стадии.' ?></div>
    </td></tr>
    <tr><td>Режим:</td><td><select name="CRM_MODE" id="booking-crm-mode">
        <?php foreach ([CrmSettings::MODE_CONTACT_DEAL => 'Контакт + сделка', CrmSettings::MODE_DEAL => 'Сделка', CrmSettings::MODE_LEAD => 'Лид'] as $value => $label): ?>
            <option value="<?= $value ?>" <?= $crmSettings['MODE'] === $value ? 'selected' : '' ?> <?= $value === CrmSettings::MODE_LEAD && $crmCatalog && $crmCatalog['mode'] !== 1 ? 'disabled' : '' ?>><?= $label ?></option>
        <?php endforeach; ?>
    </select></td></tr>
    <tr><td>Ответственный:</td><td><select name="CRM_RESPONSIBLE_ID" id="booking-crm-responsible">
        <option value="0">Выберите сотрудника</option>
        <?php foreach ($crmCatalog['users'] ?? [] as $employee): ?>
            <?php $employeeName = trim(($employee['NAME'] ?? '') . ' ' . ($employee['LAST_NAME'] ?? ''))
                ?: ($employee['LOGIN'] ?? $employee['EMAIL'] ?? '#' . (int)$employee['ID']); ?>
            <option value="<?= (int)$employee['ID'] ?>" <?= (int)$crmSettings['RESPONSIBLE_ID'] === (int)$employee['ID'] ? 'selected' : '' ?>><?= htmlspecialcharsbx($employeeName) ?></option>
        <?php endforeach; ?>
    </select></td></tr>
    <tr class="booking-crm-deal"><td>Воронка:</td><td><select name="CRM_CATEGORY_ID" id="booking-crm-category">
        <?php foreach ($crmCatalog['categories'] ?? [] as $category): ?>
            <option value="<?= (int)$category['id'] ?>" <?= (int)$crmSettings['CATEGORY_ID'] === (int)$category['id'] ? 'selected' : '' ?>><?= htmlspecialcharsbx($category['name']) ?></option>
        <?php endforeach; ?>
    </select></td></tr>
    <tr><td>Стадия:</td><td><select name="CRM_STAGE_ID" id="booking-crm-stage">
        <?php foreach ($crmCatalog['stages'] ?? [] as $categoryId => $stages): ?>
            <?php foreach ($stages as $stage): ?>
                <option data-category="<?= (int)$categoryId ?>" data-mode="deal" value="<?= htmlspecialcharsbx($stage['STATUS_ID']) ?>" <?= $crmSettings['MODE'] !== CrmSettings::MODE_LEAD && (int)$crmSettings['CATEGORY_ID'] === (int)$categoryId && $crmSettings['STAGE_ID'] === $stage['STATUS_ID'] ? 'selected' : '' ?>><?= htmlspecialcharsbx($stage['NAME']) ?></option>
            <?php endforeach; ?>
        <?php endforeach; ?>
        <?php foreach ($crmCatalog['leadStages'] ?? [] as $stage): ?>
            <option data-mode="lead" value="<?= htmlspecialcharsbx($stage['STATUS_ID']) ?>" <?= $crmSettings['MODE'] === CrmSettings::MODE_LEAD && $crmSettings['STAGE_ID'] === $stage['STATUS_ID'] ? 'selected' : '' ?>><?= htmlspecialcharsbx($stage['NAME']) ?></option>
        <?php endforeach; ?>
    </select></td></tr>
    <?php foreach (['deal' => ['class' => 'booking-crm-deal', 'title' => 'Поля сделки для данных брони', 'name' => 'CRM_FIELD_MAP', 'key' => 'FIELD_MAP'],
        'lead' => ['class' => 'booking-crm-lead', 'title' => 'Поля лида для данных брони', 'name' => 'CRM_LEAD_FIELD_MAP', 'key' => 'LEAD_FIELD_MAP']] as $entity => $group): ?>
        <tr class="<?= $group['class'] ?> booking-crm-subheading"><td></td><td>
            <div class="booking-crm-subheading__title"><?= $group['title'] ?></div>
            <div class="booking-crm-subheading__description">Пустое поле не заполняется.</div>
        </td></tr>
        <?php foreach (['VISIT_AT' => 'Дата и время визита', 'VISIT_END_AT' => 'Окончание визита', 'GUEST_COUNT' => 'Количество гостей', 'HALL' => 'Зал', 'TABLES' => 'Столы', 'COMMENT' => 'Комментарий', 'STATUS' => 'Статус брони'] as $property => $label): ?>
            <?php $selectedField = (string)($crmSettings[$group['key']][$property] ?? ''); ?>
            <tr class="<?= $group['class'] ?>"><td><?= $label ?>:</td><td>
                <select name="<?= $group['name'] ?>[<?= $property ?>]" data-crm-property="<?= $property ?>" data-crm-entity="<?= $entity ?>" data-allowed-types="<?= implode(',', CrmSettings::FIELD_TYPES[$property]) ?>">
                    <option value="">Не передавать в отдельное поле</option>
                    <?php foreach ($crmCatalog[$entity . 'Fields'] ?? [] as $field): ?>
                        <?php if (in_array($field['type'], CrmSettings::FIELD_TYPES[$property], true)): ?>
                            <option value="<?= htmlspecialcharsbx($field['code']) ?>" <?= $selectedField === $field['code'] ? 'selected' : '' ?>><?= htmlspecialcharsbx($field['name']) ?> (<?= htmlspecialcharsbx($field['code']) ?>)</option>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
            </td></tr>
        <?php endforeach; ?>
        <tr class="<?= $group['class'] ?>"><td></td><td>Комментарий гостя также записывается в стандартный комментарий <?= $entity === 'lead' ? 'лида' : 'сделки' ?>.</td></tr>
    <?php endforeach; ?>
    <?php if ($crmError !== ''): ?><tr><td></td><td><?= htmlspecialcharsbx($crmError) ?></td></tr><?php endif; ?>
    <?php $tabControl->Buttons(['disabled' => false]); ?>
    <?php $tabControl->End(); ?>
</form>
<script>
document.getElementById('booking-add-manager-email').addEventListener('click', function () {
    const row = document.createElement('div');
    const input = document.createElement('input');
    input.type = 'email';
    input.name = 'MANAGER_EMAILS[]';
    input.size = 40;
    input.setAttribute('aria-label', 'Адрес менеджера');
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
        <select name="DATE_EXCEPTIONS[${index}][MODE]"><option value="closed">Закрыто</option>
        <option value="regular">Обычные часы</option><option value="all_day">Круглосуточно</option>
        <option value="hours">Особые часы</option></select>
        <input type="time" name="DATE_EXCEPTIONS[${index}][OPEN_TIME]">
        <input type="time" name="DATE_EXCEPTIONS[${index}][CLOSE_TIME]">
        <button type="button" class="booking-remove-exception">Удалить</button>`;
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
        crmConnection.textContent = 'Укажите вебхук, чтобы загрузить сотрудников и стадии.';
        return;
    }
    crmConnection.textContent = 'Загружаем сотрудников и стадии…';
    const form = new FormData();
    form.append('sessid', '<?= bitrix_sessid() ?>');
    form.append('webhook', webhook);
    try {
        const response = await fetch('/bitrix/admin/booking_crm_catalog.php?lang=<?= LANGUAGE_ID ?>', {
            method: 'POST', credentials: 'same-origin', body: form
        });
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error || 'Не удалось получить справочники.');
        if (crmWebhook.value.trim() !== webhook) return;
        const catalog = result.data;
        const responsibleId = crmResponsible.value;
        const categoryId = crmCategory.value;
        const stageId = crmStage.value;
        crmResponsible.replaceChildren(new Option('Выберите сотрудника', '0'));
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
            select.replaceChildren(new Option('Не передавать в отдельное поле', ''));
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
        crmConnection.textContent = 'Справочники загружены. Выберите ответственного и стадию.';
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
