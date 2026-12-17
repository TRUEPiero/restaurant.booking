<?php

namespace Restaurant\Booking;

use Bitrix\Main\Localization\Loc;

class EventHandler
{
    public static function onProlog()
    {
        global $APPLICATION;

        if (!defined('ADMIN_SECTION') || ADMIN_SECTION !== true) {
            return;
        }

        $APPLICATION->SetAdditionalCSS(
            getLocalPath('modules/truepiero.booking/include/themes/.default/booking.css')
        );
    }

    public static function onBuildGlobalMenu(
        &$aGlobalMenu,
        &$aModuleMenu
    ) {
        global $APPLICATION, $USER;
        Loc::loadMessages(__FILE__);

        $access = StaffAccess::current();
        if (!$access->has(StaffAccess::HOSTESS)) {
            return;
        }

        $aGlobalMenu['global_menu_booking'] = [
            'menu_id' => 'booking',
            'text' => 'Booking',
            'title' => Loc::getMessage('RB_MENU_MENU_TITLE'),
            'sort' => 300,
            'items_id' => 'global_menu_booking',
            'help' => 'booking',
        ];

        $aModuleMenu[] = [
            'parent_menu' => 'global_menu_booking',
            'section' => 'restaurant_booking',
            'sort' => 1,
            'text' => Loc::getMessage('RB_MENU_WORKSPACE'),
            'url' => 'booking_hostess.php?lang=' . LANGUAGE_ID,
            'icon' => 'iblock_menu_icon_iblocks',
        ];

        if ($access->has(StaffAccess::DIRECTOR)) {
            $aModuleMenu[] = [
                'parent_menu' => 'global_menu_booking',
                'section' => 'restaurant_booking',
                'sort' => 25,
                'text' => Loc::getMessage('RB_MENU_SCHEDULE'),
                'url' => 'booking_hall_list.php?schedule=Y&lang=' . LANGUAGE_ID,
                'icon' => 'iblock_menu_icon_iblocks',
            ];
            $aModuleMenu[] = [
                'parent_menu' => 'global_menu_booking',
                'section' => 'restaurant_booking',
                'sort' => 10,
                'text' => Loc::getMessage('RB_MENU_HALLS'),
                'title' => Loc::getMessage('RB_MENU_HALLS_TITLE'),
                'url' => 'booking_hall_list.php?lang=' . LANGUAGE_ID . '&schedule=',
                'icon' => 'iblock_menu_icon_iblocks',
                'more_url' => [
                    'booking_hall_edit.php',
                ],
                'page_icon' => 'iblock_page_icon_types',
            ];
        }

        if ($access->has(StaffAccess::MANAGER)) {
            $aModuleMenu[] = [
                'parent_menu' => 'global_menu_booking',
                'section' => 'restaurant_booking',
                'sort' => 20,
                'text' => Loc::getMessage('RB_MENU_TABLES'),
                'title' => Loc::getMessage('RB_MENU_TABLES_TITLE'),
                'url' => 'booking_table_list.php?lang=' . LANGUAGE_ID,
                'icon' => 'iblock_menu_icon_iblocks',
                'more_url' => [
                    'booking_table_edit.php',
                ],
                'page_icon' => 'iblock_page_icon_elements',
            ];
        }

        if ($access->has(StaffAccess::ADMIN)) {
            $aModuleMenu[] = [
                'parent_menu' => 'global_menu_booking',
                'section' => 'restaurant_booking',
                'sort' => 30,
                'text' => Loc::getMessage('RB_MENU_RESTAURANTS'),
                'title' => Loc::getMessage('RB_MENU_RESTAURANTS'),
                'url' => 'booking_restaurants.php?lang=' . LANGUAGE_ID,
                'icon' => 'iblock_menu_icon_iblocks',
            ];
        }

        if ($access->has(StaffAccess::MANAGER)) {
            $aModuleMenu[] = [
                'parent_menu' => 'global_menu_booking',
                'section' => 'restaurant_booking',
                'sort' => 5,
                'text' => Loc::getMessage('RB_MENU_RESERVATIONS'),
                'title' => Loc::getMessage('RB_MENU_RESERVATIONS_TITLE'),
                'url' => 'booking_reservation_board.php?lang=' . LANGUAGE_ID,
                'icon' => 'iblock_menu_icon_iblocks',
                'more_url' => [
                    'booking_reservation_edit.php',
                    'booking_reservation_list.php',
                    'booking_dashboard.php',
                    'booking_workspace_api.php',
                ],
                'page_icon' => 'iblock_page_icon_sections',
            ];
        }
    }
}
