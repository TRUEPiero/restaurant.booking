<?php
namespace Restaurant\Booking;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

class SchemaMigrator
{
    private const VERSION = 15;
    private const MODULE = 'restaurant.booking';
    private const LOCK = 'restaurant_booking_schema';

    public static function upgrade(): void
    {
        $version = (int)Option::get(self::MODULE, 'schema_version', '0');
        if ($version > self::VERSION) {
            return;
        }
        if ($version === self::VERSION && Option::get(self::MODULE, 'schema_checked', '') === (string)$version) {
            self::ensureAgentInterval();
            return;
        }

        $connection = Application::getConnection();
        if (!$connection->lock(self::LOCK, 10)) {
            throw new \RuntimeException(Loc::getMessage('RB_SCHEMA_BUSY'));
        }
        try {
            if (!$connection->isTableExists('booking_hall') || !$connection->isTableExists('booking_table')) {
                return;
            }
            // После ожидания блокировки кеш Option текущего процесса может содержать старую версию.
            $row = $connection->query(
                "SELECT VALUE FROM b_option WHERE MODULE_ID = 'restaurant.booking' AND NAME = 'schema_version'"
            )->fetch();
            $version = (int)($row['VALUE'] ?? 0);
            if ($version > self::VERSION) {
                return;
            }
            for ($step = $version + 1; $step <= self::VERSION; $step++) {
                self::applyStep($connection, $step);
                self::verifyStep($connection, $step);
                Option::set(self::MODULE, 'schema_version', (string)$step);
            }
            if ($version === self::VERSION) {
                self::verifyStep($connection, $version);
            }
            self::ensureAgentInterval();
            Option::set(self::MODULE, 'schema_checked', (string)self::VERSION);
        } finally {
            $connection->unlock(self::LOCK);
        }
    }

    private static function ensureAgentInterval(): void
    {
        if (Option::get(self::MODULE, 'crm_agent_interval', '') !== '15') {
            self::ensureAgent();
            Option::set(self::MODULE, 'crm_agent_interval', '15');
        }
    }

    private static function applyStep($connection, int $step): void
    {
        switch ($step) {
            case 1:
                self::addReservations($connection);
                break;
            case 2:
                $connection->queryExecute('ALTER TABLE booking_hall MODIFY MAP mediumtext');
                break;
            case 3:
                self::addGuestFields($connection);
                break;
            case 4:
                self::addClosures($connection);
                break;
            case 5:
                self::addCrm($connection);
                break;
            case 6:
                self::addCrmFieldMap($connection);
                break;
            case 7:
            case 8:
                self::addReservationSource($connection);
                break;
            case 9:
                self::addWaitlist($connection);
                break;
            case 10:
                self::addWaitlistPreferredTable($connection);
                break;
            case 11:
                self::addCrmRevision($connection);
                break;
            case 12:
                self::addDeliveryFields($connection);
                break;
            case 13:
                $fields = array_change_key_case($connection->getTableFields('booking_table'), CASE_UPPER);
                if (!isset($fields['JOIN_IDS'])) {
                    $connection->queryExecute('ALTER TABLE booking_table ADD JOIN_IDS text NULL');
                }
                break;
            case 14:
                if (!$connection->isTableExists('booking_integration_log')) {
                    $connection->queryExecute('CREATE TABLE booking_integration_log (ID int NOT NULL AUTO_INCREMENT, RESERVATION_ID int NOT NULL, CREATED_AT datetime NOT NULL, PROVIDER varchar(30) NOT NULL, OPERATION varchar(16) NOT NULL, REVISION int NOT NULL, ATTEMPT int NOT NULL, OUTCOME varchar(16) NOT NULL, ERROR_CODE varchar(64) NULL, PRIMARY KEY (ID), INDEX ix_booking_log_visit (RESERVATION_ID, CREATED_AT), INDEX ix_booking_log_date (CREATED_AT)) ENGINE=InnoDB');
                }
                break;
            case 15:
                self::addIikoTables($connection);
                break;
            default:
                throw new \LogicException('UNKNOWN_SCHEMA_STEP');
        }
    }

    private static function verifyStep($connection, int $step): void
    {
        $checks = [
            1 => ['booking_table' => ['CAPACITY'], 'booking_reservation' => ['ID', 'START_AT', 'END_AT'],
                'booking_reservation_table' => ['RESERVATION_ID', 'TABLE_ID']],
            2 => ['booking_hall' => ['MAP']],
            3 => ['booking_reservation' => ['CONTACT_NAME', 'CONTACT_PHONE', 'GUEST_COUNT']],
            4 => ['booking_table_closure' => ['TABLE_ID', 'START_AT', 'END_AT']],
            5 => ['booking_crm_sync' => ['RESERVATION_ID', 'MODE', 'STATUS']],
            6 => ['booking_crm_sync' => ['FIELD_MAP']],
            8 => ['booking_reservation' => ['SOURCE']],
            9 => ['booking_waitlist' => ['ID', 'REQUESTED_AT']],
            10 => ['booking_waitlist' => ['HALL_ID', 'TABLE_ID']],
            11 => ['booking_crm_sync' => ['PROVIDER', 'REQUESTED_VERSION', 'SENT_VERSION']],
            12 => ['booking_reservation' => ['SYNC_REVISION', 'SYNC_ROUTES'], 'booking_crm_sync' => ['SOURCE_REVISION']],
            13 => ['booking_table' => ['JOIN_IDS']],
            14 => ['booking_integration_log' => ['ID', 'RESERVATION_ID', 'CREATED_AT', 'PROVIDER', 'OPERATION', 'REVISION', 'ATTEMPT', 'OUTCOME', 'ERROR_CODE']],
            15 => [
                'booking_iiko_profile' => ['ID', 'NAME', 'API_HOST', 'SECRET_REF', 'REVISION', 'ACTIVE'],
                'booking_iiko_organization' => ['ID', 'PROFILE_ID', 'API_HOST', 'EXTERNAL_ID', 'TIMEZONE', 'RULES', 'REVISION', 'ACTIVE', 'CURSOR_DATA', 'LAST_SYNC'],
                'booking_iiko_hall' => ['ID', 'ORGANIZATION_ID', 'GROUP_UUID', 'SECTION_UUID', 'HALL_ID', 'ACTIVE'],
                'booking_iiko_table' => ['ID', 'ORGANIZATION_ID', 'HALL_BINDING_ID', 'TABLE_ID', 'TABLE_UUID', 'ACTIVE'],
                'booking_iiko_link' => ['ID', 'ORGANIZATION_ID', 'RESERVATION_ID', 'EXTERNAL_ID', 'STATE', 'RECEIVED_REVISION', 'SENT_REVISION', 'TARGET_REVISION', 'COMMAND_ID', 'OPERATION', 'ATTEMPTS', 'LEASE_UNTIL', 'NEXT_RUN', 'SNAPSHOT'],
                'booking_iiko_event' => ['ID', 'ORGANIZATION_ID', 'EVENT_HASH', 'STATE', 'PAYLOAD', 'CREATED_AT', 'EXPIRES_AT', 'LEASE_UNTIL'],
                'booking_iiko_interval' => ['ID', 'ORGANIZATION_ID', 'EXTERNAL_ID', 'TABLE_ID', 'START_AT', 'END_AT', 'GENERATION'],
            ],
        ];
        foreach ($checks as $version => $tables) {
            if ($version > $step) {
                continue;
            }
            foreach ($tables as $table => $required) {
                $connection->clearCaches($table);
                if (!$connection->isTableExists($table)
                    || array_diff($required, array_keys(array_change_key_case($connection->getTableFields($table), CASE_UPPER)))) {
                    throw new \RuntimeException(Loc::getMessage('RB_SCHEMA_INCOMPLETE'));
                }
            }
        }
        if ($step >= 15) {
            $indexes = [
                ['booking_iiko_organization', ['API_HOST', 'EXTERNAL_ID']],
                ['booking_iiko_organization', ['PROFILE_ID', 'ACTIVE']],
                ['booking_iiko_hall', ['HALL_ID']],
                ['booking_iiko_hall', ['ORGANIZATION_ID', 'GROUP_UUID', 'SECTION_UUID']],
                ['booking_iiko_table', ['TABLE_ID']],
                ['booking_iiko_table', ['ORGANIZATION_ID', 'TABLE_UUID']],
                ['booking_iiko_table', ['HALL_BINDING_ID', 'ACTIVE']],
                ['booking_iiko_link', ['ORGANIZATION_ID', 'EXTERNAL_ID']],
                ['booking_iiko_link', ['RESERVATION_ID']],
                ['booking_iiko_link', ['STATE', 'NEXT_RUN']],
                ['booking_iiko_link', ['ORGANIZATION_ID', 'COMMAND_ID']],
                ['booking_iiko_event', ['ORGANIZATION_ID', 'EVENT_HASH']],
                ['booking_iiko_event', ['STATE', 'CREATED_AT']],
                ['booking_iiko_event', ['EXPIRES_AT']],
                ['booking_iiko_interval', ['ORGANIZATION_ID', 'EXTERNAL_ID', 'TABLE_ID']],
                ['booking_iiko_interval', ['TABLE_ID', 'START_AT', 'END_AT']],
                ['booking_iiko_interval', ['ORGANIZATION_ID', 'GENERATION']],
            ];
            foreach ($indexes as [$table, $columns]) {
                if (!$connection->getIndexName($table, $columns, true)) {
                    throw new \RuntimeException(Loc::getMessage('RB_SCHEMA_INCOMPLETE'));
                }
            }
        }
        if ($step >= 14 && (!$connection->getIndexName('booking_integration_log', ['CREATED_AT'], true)
            || !$connection->getIndexName('booking_integration_log', ['RESERVATION_ID', 'CREATED_AT'], true))) {
            throw new \RuntimeException(Loc::getMessage('RB_SCHEMA_INCOMPLETE'));
        }
        if ($step >= 11 && !$connection->getIndexName('booking_crm_sync', ['RESERVATION_ID', 'PROVIDER'], true)) {
            throw new \RuntimeException(Loc::getMessage('RB_SCHEMA_INCOMPLETE'));
        }
    }

    private static function addIikoTables($connection): void
    {
        $definitions = [
            'booking_iiko_profile' => 'CREATE TABLE booking_iiko_profile (ID int NOT NULL AUTO_INCREMENT, NAME varchar(100) NOT NULL, API_HOST varchar(90) NOT NULL, SECRET_REF varchar(64) NOT NULL, REVISION int NOT NULL, ACTIVE char(1) NOT NULL, PRIMARY KEY (ID)) ENGINE=InnoDB',
            'booking_iiko_organization' => 'CREATE TABLE booking_iiko_organization (ID int NOT NULL AUTO_INCREMENT, PROFILE_ID int NOT NULL, API_HOST varchar(90) NOT NULL, EXTERNAL_ID varchar(36) NOT NULL, TIMEZONE varchar(64) NOT NULL, RULES text NOT NULL, REVISION int NOT NULL, ACTIVE char(1) NOT NULL, CURSOR_DATA text NULL, LAST_SYNC datetime NULL, PRIMARY KEY (ID), UNIQUE KEY ix_iiko_organization_0 (API_HOST, EXTERNAL_ID), INDEX ix_iiko_organization_1 (PROFILE_ID, ACTIVE)) ENGINE=InnoDB',
            'booking_iiko_hall' => 'CREATE TABLE booking_iiko_hall (ID int NOT NULL AUTO_INCREMENT, ORGANIZATION_ID int NOT NULL, GROUP_UUID varchar(36) NOT NULL, SECTION_UUID varchar(36) NOT NULL, HALL_ID int NOT NULL, ACTIVE char(1) NOT NULL, PRIMARY KEY (ID), UNIQUE KEY ix_iiko_hall_0 (HALL_ID), UNIQUE KEY ix_iiko_hall_1 (ORGANIZATION_ID, GROUP_UUID, SECTION_UUID)) ENGINE=InnoDB',
            'booking_iiko_table' => 'CREATE TABLE booking_iiko_table (ID int NOT NULL AUTO_INCREMENT, ORGANIZATION_ID int NOT NULL, HALL_BINDING_ID int NOT NULL, TABLE_ID int NOT NULL, TABLE_UUID varchar(36) NOT NULL, ACTIVE char(1) NOT NULL, PRIMARY KEY (ID), UNIQUE KEY ix_iiko_table_0 (TABLE_ID), UNIQUE KEY ix_iiko_table_1 (ORGANIZATION_ID, TABLE_UUID), INDEX ix_iiko_table_2 (HALL_BINDING_ID, ACTIVE)) ENGINE=InnoDB',
            'booking_iiko_link' => 'CREATE TABLE booking_iiko_link (ID int NOT NULL AUTO_INCREMENT, ORGANIZATION_ID int NOT NULL, RESERVATION_ID int NULL, EXTERNAL_ID varchar(36) NULL, STATE varchar(32) NOT NULL, RECEIVED_REVISION varchar(40) NULL, SENT_REVISION int NOT NULL, TARGET_REVISION int NOT NULL, COMMAND_ID varchar(36) NULL, OPERATION varchar(40) NULL, ATTEMPTS int NOT NULL, LEASE_UNTIL datetime NULL, NEXT_RUN datetime NULL, SNAPSHOT text NULL, PRIMARY KEY (ID), UNIQUE KEY ix_iiko_link_0 (ORGANIZATION_ID, EXTERNAL_ID), UNIQUE KEY ix_iiko_link_1 (RESERVATION_ID), INDEX ix_iiko_link_2 (STATE, NEXT_RUN), INDEX ix_iiko_link_3 (ORGANIZATION_ID, COMMAND_ID)) ENGINE=InnoDB',
            'booking_iiko_event' => 'CREATE TABLE booking_iiko_event (ID int NOT NULL AUTO_INCREMENT, ORGANIZATION_ID int NOT NULL, EVENT_HASH char(64) NOT NULL, STATE varchar(24) NOT NULL, PAYLOAD mediumtext NULL, CREATED_AT datetime NOT NULL, EXPIRES_AT datetime NOT NULL, LEASE_UNTIL datetime NULL, PRIMARY KEY (ID), UNIQUE KEY ix_iiko_event_0 (ORGANIZATION_ID, EVENT_HASH), INDEX ix_iiko_event_1 (STATE, CREATED_AT), INDEX ix_iiko_event_2 (EXPIRES_AT)) ENGINE=InnoDB',
            'booking_iiko_interval' => 'CREATE TABLE booking_iiko_interval (ID int NOT NULL AUTO_INCREMENT, ORGANIZATION_ID int NOT NULL, EXTERNAL_ID varchar(36) NOT NULL, TABLE_ID int NOT NULL, START_AT datetime NOT NULL, END_AT datetime NOT NULL, GENERATION varchar(36) NOT NULL, PRIMARY KEY (ID), UNIQUE KEY ix_iiko_interval_0 (ORGANIZATION_ID, EXTERNAL_ID, TABLE_ID), INDEX ix_iiko_interval_1 (TABLE_ID, START_AT, END_AT), INDEX ix_iiko_interval_2 (ORGANIZATION_ID, GENERATION)) ENGINE=InnoDB',
        ];
        foreach ($definitions as $table => $definition) {
            if (!$connection->isTableExists($table)) {
                $connection->queryExecute($definition);
            }
        }
    }

    private static function addReservations($connection): void
    {
        $connection->queryExecute('ALTER TABLE booking_hall MODIFY CODE varchar(50)');
        $connection->queryExecute('ALTER TABLE booking_table MODIFY CODE varchar(50)');
        $fields = array_change_key_case($connection->getTableFields('booking_table'), CASE_UPPER);
        if (!isset($fields['CAPACITY'])) {
            $connection->queryExecute('ALTER TABLE booking_table ADD CAPACITY int NOT NULL DEFAULT 1');
        }
        if (!$connection->getIndexName('booking_table', ['HALL_ID'], true)) {
            $connection->queryExecute('ALTER TABLE booking_table ADD INDEX ix_booking_table_hall (HALL_ID)');
        }
        if (!$connection->isTableExists('booking_reservation')) {
            $connection->queryExecute("CREATE TABLE booking_reservation (ID int NOT NULL AUTO_INCREMENT, USER_ID int NOT NULL, HALL_ID int NOT NULL, START_AT datetime NOT NULL, END_AT datetime NOT NULL, STATUS varchar(20) NOT NULL DEFAULT 'new', COMMENT_TEXT text, CREATED_AT datetime NOT NULL, PRIMARY KEY (ID), INDEX ix_booking_reservation_interval (START_AT, END_AT), INDEX ix_booking_reservation_user (USER_ID)) ENGINE=InnoDB");
        }
        if (!$connection->isTableExists('booking_reservation_table')) {
            $connection->queryExecute("CREATE TABLE booking_reservation_table (RESERVATION_ID int NOT NULL, TABLE_ID int NOT NULL, PRIMARY KEY (RESERVATION_ID, TABLE_ID), INDEX ix_booking_reservation_table_table (TABLE_ID)) ENGINE=InnoDB");
        }
    }

    private static function addGuestFields($connection): void
    {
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
    }

    private static function addClosures($connection): void
    {
        if (!$connection->isTableExists('booking_table_closure')) {
            $connection->queryExecute('CREATE TABLE booking_table_closure (ID int NOT NULL AUTO_INCREMENT, TABLE_ID int NOT NULL, START_AT datetime NOT NULL, END_AT datetime NOT NULL, REASON text, PRIMARY KEY (ID), INDEX ix_booking_closure_table_start (TABLE_ID, START_AT), INDEX ix_booking_closure_end (END_AT)) ENGINE=InnoDB');
        }
    }

    private static function addCrm($connection): void
    {
        if (!$connection->isTableExists('booking_crm_sync')) {
            $connection->queryExecute("CREATE TABLE booking_crm_sync (ID int NOT NULL AUTO_INCREMENT, RESERVATION_ID int NOT NULL, PROVIDER varchar(30) NOT NULL DEFAULT 'bitrix24', PORTAL_ID varchar(64) NOT NULL, PORTAL_HOST varchar(253) NOT NULL, MODE varchar(20) NOT NULL, RESPONSIBLE_ID int NOT NULL, CATEGORY_ID int NOT NULL DEFAULT 0, STAGE_ID varchar(100) NOT NULL, FIELD_MAP text NULL, STATUS varchar(20) NOT NULL, ATTEMPTS int NOT NULL DEFAULT 0, REQUESTED_VERSION int NOT NULL DEFAULT 1, SENT_VERSION int NOT NULL DEFAULT 0, NEXT_ATTEMPT_AT datetime NULL, CLAIMED_AT datetime NULL, ERROR_CODE varchar(100) NULL, CONTACT_ID int NULL, DEAL_ID int NULL, LEAD_ID int NULL, PRIMARY KEY (ID), UNIQUE KEY ux_booking_crm_sync_provider (RESERVATION_ID, PROVIDER), INDEX ix_booking_crm_sync_queue (STATUS, NEXT_ATTEMPT_AT)) ENGINE=InnoDB");
        }
    }

    private static function addDeliveryFields($connection): void
    {
        $columns = [
            'booking_reservation' => ['SYNC_REVISION' => 'int NOT NULL DEFAULT 0', 'SYNC_ROUTES' => 'text NULL'],
            'booking_crm_sync' => ['SOURCE_REVISION' => 'int NOT NULL DEFAULT 0'],
        ];
        foreach ($columns as $table => $definitions) {
            $fields = array_change_key_case($connection->getTableFields($table), CASE_UPPER);
            foreach ($definitions as $name => $definition) {
                if (!isset($fields[$name])) {
                    $connection->queryExecute("ALTER TABLE {$table} ADD {$name} {$definition}");
                }
            }
        }
    }

    private static function addCrmRevision($connection): void
    {
        if (!$connection->isTableExists('booking_crm_sync')) {
            return;
        }
        $fields = array_change_key_case($connection->getTableFields('booking_crm_sync'), CASE_UPPER);
        if (!isset($fields['PROVIDER'])) {
            $connection->queryExecute("ALTER TABLE booking_crm_sync ADD PROVIDER varchar(30) NOT NULL DEFAULT 'bitrix24'");
        }
        if (!$connection->getIndexName('booking_crm_sync', ['RESERVATION_ID', 'PROVIDER'], true)) {
            $oldIndex = $connection->getIndexName('booking_crm_sync', ['RESERVATION_ID'], true);
            $drop = $oldIndex === 'ux_booking_crm_sync_reservation' ? 'DROP INDEX ux_booking_crm_sync_reservation, ' : '';
            $connection->queryExecute('ALTER TABLE booking_crm_sync ' . $drop
                . 'ADD UNIQUE KEY ux_booking_crm_sync_provider (RESERVATION_ID, PROVIDER)');
        }
        if (!isset($fields['REQUESTED_VERSION'])) {
            $connection->queryExecute('ALTER TABLE booking_crm_sync ADD REQUESTED_VERSION int NOT NULL DEFAULT 1');
        }
        if (!isset($fields['SENT_VERSION'])) {
            $connection->queryExecute('ALTER TABLE booking_crm_sync ADD SENT_VERSION int NOT NULL DEFAULT 0');
        }
        $connection->queryExecute("UPDATE booking_crm_sync SET SENT_VERSION = 1 WHERE STATUS = 'sent' AND SENT_VERSION = 0");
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
