<?

use Bitrix\Main\Config\Option;
use Bitrix\Main\Context;

if ($USER->IsAdmin() && CModule::IncludeModule('restaurant.booking')):

    $request = Context::getCurrent()->getRequest();

    // if ($request->getRequestMethod() == 'POST' && !empty($request->getPost('apply')) && check_bitrix_sessid()) {
    //     Option::set("restaurant.booking", "TEST_OPTION1", $request->getPost("TestOption1"));
    //     Option::set("restaurant.booking", "TEST_OPTION2", $request->getPost("TestOption2"));
    // }

    $arTabs = [
        [
            'DIV' => 'MainSettings',
            'TAB' => 'Основные',
            'TITLE' => 'Основные настройки'

        ],
    ];

    $tabControl = new CAdminTabControl('tabControl', $arTabs);
    $tabControl->Begin();
    ?>

    <form method="post" name="webhooks"
        action="<? echo $APPLICATION->GetCurPage() ?>?mid=<?= urlencode($mid) ?>&lang=<? echo LANGUAGE_ID ?>">
        <?= bitrix_sessid_post(); ?>

        <? $tabControl->BeginNextTab(); ?>
        <tr>

            <td valign="middle" width="40%" class="adm-detail-content-cell-l">
                опция 1
            </td>

            <td valign="middle" width="60%" class="adm-detail-content-cell-r">
                <? $arOptionVariants = [1, 2, 3] ?>

                <select name="TestOption1">
                    <? foreach ($arOptionVariants as $option): ?>
                        <option <?= ($option == Option::get("restaurant.booking", "TEST_OPTION1")) ? "selected" : "" ?>
                            value="<?= $option ?>"><?= $option ?></option>
                    <? endforeach; ?>
                </select>
            </td>
        </tr>
        <? $tabControl->BeginNextTab(); ?>
        <tr>
            <td valign="middle" width="40%" class="adm-detail-content-cell-l">
                опция 2
            </td>
            <td valign="middle" width="60%" class="adm-detail-content-cell-r">
                <input value="<?= Option::get("restaurant.booking", "TEST_OPTION2") ?>" type="text" name="TestOption2"
                    style="width: 50px;">
            </td>

        </tr>
        <? $tabControl->Buttons();
        bitrix_sessid_post();
        ?>
        <input type="submit" name="apply" value="<?= GetMessage('MAIN_SAVE') ?>"
            title="<?= GetMessage('MAIN_OPT_SAVE_TITLE') ?>" class="adm-btn-save">
        <? $tabControl->End(); ?>
    </form>
<? endif;