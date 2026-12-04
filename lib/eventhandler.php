<?php

namespace Restaurant\Booking;

class EventHandler
{
    public static function onProlog()
    {
        global $APPLICATION;

        if (!defined('ADMIN_SECTION') || ADMIN_SECTION !== true) {
            return;
        }

        $APPLICATION->SetAdditionalCSS(
            '/local/modules/restaurant.booking/include/themes/.default/booking.css'
        );
        $APPLICATION->AddHeadScript('/local/js/restaurant.booking/admin/booking-menu.js');
    }

    public static function onBuildGlobalMenu(
        &$aGlobalMenu,
        &$aModuleMenu
    ) {
        global $APPLICATION, $USER;

        if (!$USER->IsAdmin() || $APPLICATION->GetGroupRight('restaurant.booking') <= 'D') {
            return;
        }

        $aGlobalMenu['global_menu_booking'] = [
            'menu_id' => 'booking',
            'text' => 'Booking',
            'title' => 'Управление бронированием',
            'sort' => 300,
            'items_id' => 'global_menu_booking',
            'help' => 'booking',
            'url' => 'booking_dashboard.php?lang=' . LANGUAGE_ID,
        ];

        $aModuleMenu[] = [
            'parent_menu' => 'global_menu_booking',
            'section' => 'restaurant_booking',
            'sort' => 5,
            'text' => 'Обзор',
            'title' => 'Обзор бронирований',
            'url' => 'booking_dashboard.php?lang=' . LANGUAGE_ID,
            'icon' => 'iblock_menu_icon_iblocks',
            'more_url' => ['booking_workspace_api.php'],
        ];

        $aModuleMenu[] = [
            'parent_menu' => 'global_menu_booking',
            'section' => 'restaurant_booking',
            'sort' => 10,
            'text' => 'Залы',
            'title' => 'Управление залами',
            'url' => 'booking_hall_list.php?lang=' . LANGUAGE_ID,
            'icon' => 'iblock_menu_icon_iblocks',
            'more_url' => [
                'booking_hall_edit.php',
            ],
            'page_icon' => 'iblock_page_icon_types',
        ];

        $aModuleMenu[] = [
            'parent_menu' => 'global_menu_booking',
            'section' => 'restaurant_booking',
            'sort' => 20,
            'text' => 'Столы',
            'title' => 'Управление столиками',
            'url' => 'booking_table_list.php?lang=' . LANGUAGE_ID,
            'icon' => 'iblock_menu_icon_iblocks',
            'more_url' => [
                'booking_table_edit.php',
            ],
            'page_icon' => 'iblock_page_icon_elements',
        ];

        $aModuleMenu[] = [
            'parent_menu' => 'global_menu_booking',
            'section' => 'restaurant_booking',
            'sort' => 30,
            'text' => 'Брони',
            'title' => 'Управление бронированиями',
            'url' => 'booking_reservation_board.php?lang=' . LANGUAGE_ID,
            'icon' => 'iblock_menu_icon_iblocks',
            'more_url' => [
                'booking_reservation_edit.php',
                'booking_reservation_list.php',
            ],
            'page_icon' => 'iblock_page_icon_sections',
        ];
    }
}
