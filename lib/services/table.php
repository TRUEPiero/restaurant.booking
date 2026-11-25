<?php
namespace Restaurant\Booking;

use Restaurant\Booking\Repo\TableRepositoryTable;

class TableService {
    public static function getByHall($hallId)
    {
        $tables = array();
        $rows = TableRepositoryTable::getList(array('filter' => array('=HALL_ID' => (int)$hallId), 'order' => array('ID' => 'ASC')));
        while ($row = $rows->fetch()) {
            $tables[] = $row;
        }
        return $tables;
    }
}
?>
