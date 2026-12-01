<?php if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) die();

use Restaurant\Booking\HallService;
use Bitrix\Main\UserTable;
use Restaurant\Booking\BookingSettings;
use Bitrix\Main\Localization\Loc;

class TableBookingComponent extends CBitrixComponent {
    public function executeComponent() {

        Loc::loadMessages(__FILE__);

        if (!\Bitrix\Main\Loader::includeModule('restaurant.booking')) {
            ShowError(GetMessage('RB_MODULE_UNAVAILABLE'));
            return;
        }
        $this->arResult['HALLS'] = array_values(array_filter(HallService::getWithTables(), function ($hall) {
            return $hall['ACTIVE'] === 'Y';
        }));
        $this->arResult['BOOKING_SETTINGS'] = BookingSettings::get();
        $this->arResult['USER_NAME'] = '';
        $this->arResult['USER_PHONE'] = '';
        if ($GLOBALS['USER']->IsAuthorized()) {
            $user = UserTable::getList([
                'select' => ['NAME', 'LAST_NAME', 'LOGIN', 'PERSONAL_PHONE'],
                'filter' => ['=ID' => (int)$GLOBALS['USER']->GetID()],
                'limit' => 1,
            ])->fetch();
            if ($user) {
                $name = trim($user['NAME'] . ' ' . $user['LAST_NAME']);
                $this->arResult['USER_NAME'] = $name !== '' ? $name : $user['LOGIN'];
                $this->arResult['USER_PHONE'] = (string)$user['PERSONAL_PHONE'];
            }
        }
        $this->IncludeComponentTemplate();
    }

}
?>
