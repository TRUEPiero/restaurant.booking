<?php
namespace Restaurant\Booking;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;

class SchemaMigrator
{
    public static function upgrade()
    {
        $version = (int)Option::get('restaurant.booking', 'schema_version', '0');
        if ($version >= 2) {
            return;
        }
        $connection = Application::getConnection();
        if (!$connection->isTableExists('booking_hall') || !$connection->isTableExists('booking_table')) {
            return;
        }
        if ($version < 1) {
            $connection->queryExecute('ALTER TABLE booking_hall MODIFY CODE varchar(50)');
            $connection->queryExecute('ALTER TABLE booking_table MODIFY CODE varchar(50)');
            $fields = array_change_key_case($connection->getTableFields('booking_table'), CASE_UPPER);
            foreach (array('CAPACITY' => 1, 'POS_X' => 50, 'POS_Y' => 50) as $name => $default) {
                if (!isset($fields[$name])) {
                    $connection->queryExecute("ALTER TABLE booking_table ADD {$name} int NOT NULL DEFAULT {$default}");
                }
            }
            if (!$connection->isTableExists('booking_reservation')) {
                $connection->queryExecute("CREATE TABLE booking_reservation (ID int NOT NULL AUTO_INCREMENT, USER_ID int NOT NULL, HALL_ID int NOT NULL, START_AT datetime NOT NULL, END_AT datetime NOT NULL, STATUS varchar(20) NOT NULL DEFAULT 'new', COMMENT_TEXT text, CREATED_AT datetime NOT NULL, PRIMARY KEY (ID), INDEX ix_booking_reservation_interval (START_AT, END_AT), INDEX ix_booking_reservation_user (USER_ID)) ENGINE=InnoDB");
            }
            if (!$connection->isTableExists('booking_reservation_table')) {
                $connection->queryExecute("CREATE TABLE booking_reservation_table (RESERVATION_ID int NOT NULL, TABLE_ID int NOT NULL, PRIMARY KEY (RESERVATION_ID, TABLE_ID), INDEX ix_booking_reservation_table_table (TABLE_ID)) ENGINE=InnoDB");
            }
            Option::set('restaurant.booking', 'schema_version', '1');
        }
        $hallFields = array_change_key_case($connection->getTableFields('booking_hall'), CASE_UPPER);
        if (!isset($hallFields['MAP_REV'])) {
            $connection->queryExecute('ALTER TABLE booking_hall ADD MAP_REV int NOT NULL DEFAULT 0');
        }
        $connection->queryExecute('ALTER TABLE booking_hall MODIFY MAP mediumtext');
        Option::set('restaurant.booking', 'schema_version', '2');
    }
}
