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
            $result[] = $arItem;
        }

        return $result;
    }
}
?>
