<?php
namespace Restaurant\Booking;

use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\TableRepositoryTable;

class HallService {
    public static function getWithTables() {
        $result = [];
        $res = HallRepositoryTable::getList(array('order' => array('ID' => 'ASC')));

        while($arItem = $res->fetch()) {
            $arItem['TABLES'] = array();
            $tables = TableRepositoryTable::getList(array(
                'filter' => array('=HALL_ID' => (int)$arItem['ID']),
                'order' => array('ID' => 'ASC'),
            ));
            while ($table = $tables->fetch()) {
                $arItem['TABLES'][] = $table;
            }
            $arItem['MAP_OBJECTS'] = [];
            $arItem['HAS_CUSTOM_MAP'] = false;
            if (!empty($arItem['MAP']) && substr((string)$arItem['MAP'], 0, 1) === '{') {
                try {
                    $document = HallMapService::forHall($arItem, $arItem['TABLES']);
                    $arItem['MAP_OBJECTS'] = $document['objects'];
                    $arItem['HAS_CUSTOM_MAP'] = true;
                } catch (\InvalidArgumentException $error) {
                    // A damaged map cannot break the existing booking screen.
                }
            }
            unset($arItem['MAP']);
            $result[] = $arItem;
        }

        return $result;
    }
}
?>
