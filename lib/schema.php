<?php
namespace Restaurant\Booking;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;

class SchemaMigrator
{
    public static function upgrade()
    {
        $version = Option::get('restaurant.booking', 'schema_version', '0');
        if ($version === '4') {
            return;
        }
        $connection = Application::getConnection();
        if (!$connection->isTableExists('booking_hall') || !$connection->isTableExists('booking_table')) {
            return;
        }
        if ($version === '0') {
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
        $connection->queryExecute('ALTER TABLE booking_hall MODIFY MAP mediumtext');
        Option::set('restaurant.booking', 'schema_version', '2');
        $fields = array_change_key_case($connection->getTableFields('booking_reservation'), CASE_UPPER);
        foreach ([
            'CONTACT_NAME' => 'varchar(255) NULL',
            'CONTACT_PHONE' => 'varchar(50) NULL',
            'GUEST_COUNT' => 'int NULL',
        ] as $name => $definition) {
            if (!isset($fields[$name])) {
                $connection->queryExecute("ALTER TABLE booking_reservation ADD {$name} {$definition}");
            }
        }
        $connection->queryExecute('ALTER TABLE booking_reservation MODIFY USER_ID int NULL');
        $connection->queryExecute('ALTER TABLE booking_reservation MODIFY HALL_ID int NULL');
        Option::set('restaurant.booking', 'schema_version', '3');
        if (!$connection->isTableExists('booking_table_closure')) {
            $connection->queryExecute('CREATE TABLE booking_table_closure (ID int NOT NULL AUTO_INCREMENT, TABLE_ID int NOT NULL, START_AT datetime NOT NULL, END_AT datetime NOT NULL, REASON text, PRIMARY KEY (ID), INDEX ix_booking_closure_table_start (TABLE_ID, START_AT), INDEX ix_booking_closure_end (END_AT)) ENGINE=InnoDB');
        }
        Option::set('restaurant.booking', 'schema_version', '4');
    }
}
