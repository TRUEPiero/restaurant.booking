<?php if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) die();

CModule::IncludeModule("restaurant.booking");

use Restaurant\Booking\HallService;

class TableBookingComponent extends CBitrixComponent {
    public function executeComponent() {

        if (!\Bitrix\Main\Loader::includeModule('restaurant.booking')) {
            ShowError('Модуль бронирования недоступен.');
            return;
        }
        $this->arResult['HALLS'] = array_values(array_filter(HallService::getWithTables(), function ($hall) {
            return $hall['ACTIVE'] === 'Y';
        }));
        $this->arResult['AUTHORIZED'] = $GLOBALS['USER']->IsAuthorized();
        $this->arResult['LOGIN_URL'] = '/auth/?backurl=' . urlencode($GLOBALS['APPLICATION']->GetCurPageParam());
        $this->IncludeComponentTemplate();
    }

}
?>
