<?php if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) die();

use Restaurant\Booking\HallService;
use Restaurant\Booking\RestaurantService;
use Restaurant\Booking\HallGroupService;
use Bitrix\Main\UserTable;
use Restaurant\Booking\BookingSettings;
use Bitrix\Main\Localization\Loc;

class TableBookingComponent extends CBitrixComponent {
    private static int $instances = 0;

    public function executeComponent() {

        Loc::loadMessages(__FILE__);

        if (!\Bitrix\Main\Loader::includeModule('restaurant.booking')) {
            ShowError(GetMessage('RB_MODULE_UNAVAILABLE'));
            return;
        }
        $configured = array_key_exists('RESTAURANT_IDS', $this->arParams)
            ? (array)$this->arParams['RESTAURANT_IDS'] : [1];
        $allowed = array_intersect_key(RestaurantService::list(true), array_flip(array_filter(
            $configured, static fn($id) => is_scalar($id) && ctype_digit((string)$id)
        )));
        if (!$allowed) {
            ShowError(GetMessage('RB_NO_RESTAURANTS'));
            return;
        }
        $instance = ++self::$instances;
        $key = 'rb_address_' . $instance;
        $requested = \Bitrix\Main\Context::getCurrent()->getRequest()->getQuery($key);
        if (count($allowed) > 1 && (!is_string($requested) || !isset($allowed[$requested]))) {
            $arResult = [
                'ADDRESS_KEY' => $key,
                'ADDRESS_LABEL' => GetMessage('RB_ADDRESS_LABEL'),
                'RESTAURANTS' => array_column($allowed, 'LABEL', 'ID'),
                'RESTAURANT_ID' => 0,
            ];
            require __DIR__ . '/address.php';
            return;
        }
        $id = is_string($requested) && isset($allowed[$requested]) ? (int)$requested : array_key_first($allowed);
        $this->arResult['INSTANCE'] = $instance;
        $this->arResult['ADDRESS_KEY'] = $key;
        $this->arResult['RESTAURANTS'] = array_column($allowed, 'LABEL', 'ID');
        $this->arResult['RESTAURANT_ID'] = $id;
        $this->arResult['ADDRESS_LABEL'] = GetMessage('RB_ADDRESS_LABEL');
        $this->arResult['OFFSET'] = (int)(RestaurantService::now($id)->getOffset() / 60);
        $this->arResult['CONTEXT'] = (new \Bitrix\Main\Security\Sign\Signer())->sign(
            implode(',', array_keys($allowed)), 'restaurant.booking.address'
        );
        $this->arResult['HALLS'] = array_values(array_filter(HallService::getWithTables($id), function ($hall) {
            return $hall['ACTIVE'] === 'Y';
        }));
        \Restaurant\Booking\TableProfile::attach($this->arResult['HALLS']);
        $settings = BookingSettings::get($id);
        $combineOption = $this->arParams['COMBINE_HALLS'] ?? 'INHERIT';
        if (in_array($combineOption, [false, 0, '0', '', 'N'], true)) {
            $combineHalls = 'N';
        } elseif (in_array($combineOption, [true, 1, '1', 'Y'], true)) {
            $combineHalls = 'Y';
        } else {
            $combineHalls = $settings['COMBINE_HALLS'];
        }
        $this->arResult['COMBINE_HALLS'] = $combineHalls;
        if ($combineHalls === 'Y') {
            $this->arResult['HALLS'] = HallGroupService::groups($this->arResult['HALLS']);
        }
        foreach ($this->arResult['HALLS'] as &$hall) {
            if (strpos((string)$hall['MAP'], '"artId"') !== false) {
                $map = json_decode($hall['MAP'], true);
                if ($map) {
                    \Restaurant\Booking\HallMedia::decorate($map);
                    $hall['MAP'] = \Bitrix\Main\Web\Json::encode($map);
                }
            }
        }
        unset($hall);
        $this->arResult['BOOKING_SETTINGS'] = [
            'CAPACITY_MODE' => $settings['CAPACITY_MODE'],
            'ALL_DAY' => $settings['ALL_DAY'],
            'OPEN_TIME' => $settings['OPEN_TIME'],
            'CLOSE_TIME' => $settings['CLOSE_TIME'],
            'TIME_STEP' => $settings['TIME_STEP'],
            'CLOSED_WEEKDAYS' => $settings['CLOSED_WEEKDAYS'],
            'DATE_EXCEPTIONS' => $settings['DATE_EXCEPTIONS'],
        ];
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
