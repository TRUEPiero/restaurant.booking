<?php
namespace Restaurant\Booking;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

class SchemaMigrator
{
    public static function upgrade()
    {
        $version = Option::get('restaurant.booking', 'schema_version', '0');
        if ($version === '11') {
            if (Option::get('restaurant.booking', 'crm_agent_interval', '') !== '15') {
                self::ensureAgent();
                Option::set('restaurant.booking', 'crm_agent_interval', '15');
            }
            return;
        }
        $connection = Application::getConnection();
        if ($version === '10') {
            self::addCrmRevision($connection);
            Option::set('restaurant.booking', 'schema_version', '11');
            self::ensureAgent();
            return;
        }
        if ($version === '9') {
            self::addWaitlistPreferredTable($connection);
            self::addCrmRevision($connection);
            Option::set('restaurant.booking', 'schema_version', '11');
            if (Option::get('restaurant.booking', 'crm_agent_interval', '') !== '15') {
                self::ensureAgent();
                Option::set('restaurant.booking', 'crm_agent_interval', '15');
            }
            return;
        }
        if ($version === '8') {
            self::addWaitlist($connection);
            self::addWaitlistPreferredTable($connection);
            self::addCrmRevision($connection);
            Option::set('restaurant.booking', 'schema_version', '11');
            self::ensureAgent();
            return;
        }
        if ($version === '7') {
            self::addReservationSource($connection);
            self::addWaitlist($connection);
            self::addWaitlistPreferredTable($connection);
            self::addCrmRevision($connection);
            Option::set('restaurant.booking', 'schema_version', '11');
            return;
        }
        if ($version === '6') {
            self::addReservationSource($connection);
            self::addWaitlist($connection);
            self::addWaitlistPreferredTable($connection);
            self::addCrmRevision($connection);
            Option::set('restaurant.booking', 'schema_version', '11');
            return;
        }
        if ($version === '5') {
            self::addCrmFieldMap($connection);
            self::addReservationSource($connection);
            self::addWaitlist($connection);
            self::addWaitlistPreferredTable($connection);
            self::addCrmRevision($connection);
            Option::set('restaurant.booking', 'schema_version', '11');
            return;
        }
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
        if (!$connection->isTableExists('booking_crm_sync')) {
            $connection->queryExecute("CREATE TABLE booking_crm_sync (ID int NOT NULL AUTO_INCREMENT, RESERVATION_ID int NOT NULL, PROVIDER varchar(30) NOT NULL DEFAULT 'bitrix24', PORTAL_ID varchar(64) NOT NULL, PORTAL_HOST varchar(253) NOT NULL, MODE varchar(20) NOT NULL, RESPONSIBLE_ID int NOT NULL, CATEGORY_ID int NOT NULL DEFAULT 0, STAGE_ID varchar(100) NOT NULL, FIELD_MAP text NULL, STATUS varchar(20) NOT NULL, ATTEMPTS int NOT NULL DEFAULT 0, REQUESTED_VERSION int NOT NULL DEFAULT 1, SENT_VERSION int NOT NULL DEFAULT 0, NEXT_ATTEMPT_AT datetime NULL, CLAIMED_AT datetime NULL, ERROR_CODE varchar(100) NULL, CONTACT_ID int NULL, DEAL_ID int NULL, LEAD_ID int NULL, PRIMARY KEY (ID), UNIQUE KEY ux_booking_crm_sync_provider (RESERVATION_ID, PROVIDER), INDEX ix_booking_crm_sync_queue (STATUS, NEXT_ATTEMPT_AT)) ENGINE=InnoDB");
        }
        self::ensureAgent();
        Option::set('restaurant.booking', 'schema_version', '5');
        self::addCrmFieldMap($connection);
        self::addReservationSource($connection);
        self::addWaitlist($connection);
        self::addWaitlistPreferredTable($connection);
        self::addCrmRevision($connection);
        Option::set('restaurant.booking', 'schema_version', '11');
    }

    private static function addCrmRevision($connection): void
    {
        if (!$connection->isTableExists('booking_crm_sync')) {
            return;
        }
        $fields = array_change_key_case($connection->getTableFields('booking_crm_sync'), CASE_UPPER);
        if (!isset($fields['PROVIDER'])) {
            $connection->queryExecute("ALTER TABLE booking_crm_sync ADD PROVIDER varchar(30) NOT NULL DEFAULT 'bitrix24'");
            $connection->queryExecute('ALTER TABLE booking_crm_sync DROP INDEX ux_booking_crm_sync_reservation, ADD UNIQUE KEY ux_booking_crm_sync_provider (RESERVATION_ID, PROVIDER)');
        }
        if (!isset($fields['REQUESTED_VERSION'])) {
            $connection->queryExecute('ALTER TABLE booking_crm_sync ADD REQUESTED_VERSION int NOT NULL DEFAULT 1');
        }
        if (!isset($fields['SENT_VERSION'])) {
            $connection->queryExecute('ALTER TABLE booking_crm_sync ADD SENT_VERSION int NOT NULL DEFAULT 0');
            $connection->queryExecute("UPDATE booking_crm_sync SET SENT_VERSION = 1 WHERE STATUS = 'sent'");
        }
    }

    private static function addWaitlist($connection): void
    {
        if (!$connection->isTableExists('booking_waitlist')) {
            $connection->queryExecute("CREATE TABLE booking_waitlist (ID int NOT NULL AUTO_INCREMENT, REQUESTED_AT datetime NOT NULL, END_AT datetime NOT NULL, GUEST_COUNT int NOT NULL, CONTACT_NAME varchar(255) NULL, CONTACT_PHONE varchar(50) NULL, COMMENT_TEXT text NULL, HALL_ID int NULL, TABLE_ID int NULL, STATUS varchar(20) NOT NULL DEFAULT 'waiting', RESERVATION_ID int NULL, CREATED_AT datetime NOT NULL, PRIMARY KEY (ID), INDEX ix_booking_waitlist_queue (STATUS, REQUESTED_AT, CREATED_AT, ID), INDEX ix_booking_waitlist_table (TABLE_ID), UNIQUE KEY ux_booking_waitlist_reservation (RESERVATION_ID)) ENGINE=InnoDB");
        }
    }

    private static function addWaitlistPreferredTable($connection): void
    {
        $fields = array_change_key_case($connection->getTableFields('booking_waitlist'), CASE_UPPER);
        if (!isset($fields['HALL_ID'])) {
            $connection->queryExecute('ALTER TABLE booking_waitlist ADD HALL_ID int NULL');
        }
        if (!isset($fields['TABLE_ID'])) {
            $connection->queryExecute('ALTER TABLE booking_waitlist ADD TABLE_ID int NULL, ADD INDEX ix_booking_waitlist_table (TABLE_ID)');
        }
    }

    private static function addReservationSource($connection): void
    {
        $fields = array_change_key_case($connection->getTableFields('booking_reservation'), CASE_UPPER);
        if (!isset($fields['SOURCE'])) {
            $connection->queryExecute("ALTER TABLE booking_reservation ADD SOURCE varchar(20) NOT NULL DEFAULT 'public'");
        }
    }

    private static function addCrmFieldMap($connection): void
    {
        if (!$connection->isTableExists('booking_crm_sync')) {
            return;
        }
        $fields = array_change_key_case($connection->getTableFields('booking_crm_sync'), CASE_UPPER);
        if (!isset($fields['FIELD_MAP'])) {
            $connection->queryExecute('ALTER TABLE booking_crm_sync ADD FIELD_MAP text NULL');
        }
    }

    public static function ensureAgent(): void
    {
        $name = '\\Restaurant\\Booking\\CrmSyncService::runAgent();';
        $existing = \CAgent::GetList([], ['MODULE_ID' => 'restaurant.booking', 'NAME' => $name])->Fetch();
        if (!$existing) {
            if (!\CAgent::AddAgent($name, 'restaurant.booking', 'N', 15, '', 'Y')) {
                throw new \RuntimeException(Loc::getMessage('RB_SCHEMA_AGENT_REGISTER_FAILED'));
            }
        } elseif ((int)$existing['AGENT_INTERVAL'] !== 15) {
            $next = \ConvertTimeStamp(time() + 15, 'FULL');
            if (!\CAgent::Update((int)$existing['ID'], ['AGENT_INTERVAL' => 15, 'NEXT_EXEC' => $next])) {
                throw new \RuntimeException(Loc::getMessage('RB_SCHEMA_AGENT_UPDATE_FAILED'));
            }
        }
    }
}
