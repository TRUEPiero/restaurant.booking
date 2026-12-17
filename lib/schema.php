<?php
namespace Restaurant\Booking;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

class SchemaMigrator
{
    private const VERSION = 21;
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
                // Шаг 15 зарезервирован за iiko. Не записываем его как выполненный на чистой установке.
                if ($step === 15) {
                    continue;
                }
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
            case 16:
                self::addHallEditor($connection);
                break;
            case 17:
                $fields = array_change_key_case($connection->getTableFields('booking_reservation'), CASE_UPPER);
                foreach (['ARRIVED_AT', 'COMPLETED_AT'] as $field) {
                    if (!isset($fields[$field])) {
                        $connection->queryExecute("ALTER TABLE booking_reservation ADD $field datetime NULL");
                    }
                }
                if (!Option::get(self::MODULE, 'analytics_since', '')) {
                    Option::set(self::MODULE, 'analytics_since', (string)time());
                }
                break;
            case 21:
                if (!$connection->isTableExists('booking_rkeeper')) {
                    foreach (file(__DIR__ . '/../install/db/mysql/install.sql', FILE_IGNORE_NEW_LINES) as $sql) {
                        if (str_starts_with($sql, 'CREATE TABLE booking_rkeeper ')) {
                            $connection->queryExecute(rtrim($sql, ';'));
                            break;
                        }
                    }
                }
                break;
            case 20:
                $components = ($_SERVER['DOCUMENT_ROOT'] ?? '') . '/local/components/restaurant/table.booking';
                if (is_dir($components)) {
                    $source = __DIR__ . '/../install/components/table.booking/amo.php';
                    if (!is_file($components . '/amo.php') && !copy($source, $components . '/amo.php')) {
                        throw new \RuntimeException('AMO_INSTALL_ERROR');
                    }
                }
                if (!$connection->isTableExists('booking_amo_storage')) {
                    foreach (file(__DIR__ . '/../install/db/mysql/install.sql', FILE_IGNORE_NEW_LINES) as $sql) {
                        if (str_starts_with($sql, 'CREATE TABLE booking_amo_storage ')) {
                            $connection->queryExecute(rtrim($sql, ';'));
                            break;
                        }
                    }
                }
                $fields = array_change_key_case($connection->getTableFields('booking_crm_sync'), CASE_UPPER);
                if (!isset($fields['DELIVERY_PROGRESS'])) {
                    $connection->queryExecute('ALTER TABLE booking_crm_sync ADD DELIVERY_PROGRESS text NULL');
                }
                break;
            case 19:
                if (!$connection->isTableExists('booking_staff_role')) {
                    foreach (file(__DIR__ . '/../install/db/mysql/install.sql', FILE_IGNORE_NEW_LINES) as $sql) {
                        if (str_starts_with($sql, 'CREATE TABLE booking_staff_role ')) {
                            $connection->queryExecute(rtrim($sql, ';'));
                            break;
                        }
                    }
                }
                break;
            case 18:
                self::addRestaurants($connection);
                break;
            default:
                throw new \LogicException('UNKNOWN_SCHEMA_STEP');
        }
    }

    private static function addHallEditor($connection): void
    {
        $statements = file(__DIR__ . '/../install/db/mysql/install.sql', FILE_IGNORE_NEW_LINES);
        foreach ($statements as $statement) {
            if (preg_match('/^CREATE TABLE (booking_(?:feature|table_feature|zone|table_profile|hall_media|hall_version)) /', $statement, $match)
                && !$connection->isTableExists($match[1])) {
                $connection->queryExecute(rtrim($statement, ';'));
            }
        }

    }

    private static function addRestaurants($connection): void
    {
        if (!$connection->isTableExists('booking_restaurant')) {
            foreach (file(__DIR__ . '/../install/db/mysql/install.sql', FILE_IGNORE_NEW_LINES) as $sql) {
                if (str_starts_with($sql, 'CREATE TABLE booking_restaurant ')) {
                    $connection->queryExecute(rtrim($sql, ';'));
                    break;
                }
            }
        }
        $id = Repo\RestaurantTable::PRIMARY_ID;
        if (!Repo\RestaurantTable::getById($id)->fetch()) {
            $result = Repo\RestaurantTable::add([
                'ID' => $id,
                'NAME' => Loc::getMessage('RB_RESTAURANT_PRIMARY'),
                'TIMEZONE' => Option::get('main', 'default_time_zone', '') ?: date_default_timezone_get(),
                'ACTIVE' => 'Y',
            ]);
            if (!$result->isSuccess() || (int)$result->getId() !== $id) {
                throw new \RuntimeException(Loc::getMessage('RB_SCHEMA_INCOMPLETE'));
            }
        }

        foreach (['booking_settings', 'crm_integration', 'crm_webhook'] as $name) {
            $key = $name . '_' . $id;
            $current = Option::get(self::MODULE, $name, '');
            if ($current !== '' && Option::get(self::MODULE, $key, '') === '') {
                Option::set(self::MODULE, $key, $current);
            }
        }

        $indexes = [
            'booking_hall' => ['ix_hall_restaurant', []],
            'booking_reservation' => ['ix_reservation_restaurant', ['START_AT', 'END_AT']],
            'booking_waitlist' => ['ix_waitlist_restaurant', ['STATUS', 'REQUESTED_AT']],
            'booking_feature' => ['ux_feature_restaurant', ['CODE']],
        ];
        foreach ($indexes as $table => [$name, $suffix]) {
            $fields = array_change_key_case($connection->getTableFields($table), CASE_UPPER);
            if (!isset($fields['RESTAURANT_ID'])) {
                $connection->queryExecute("ALTER TABLE $table ADD RESTAURANT_ID int NULL");
            }
            $columns = array_merge(['RESTAURANT_ID'], $suffix);
            if (!$connection->getIndexName($table, $columns, true)) {
                // Один пакет обновляется целиком, повтор после прерывания затрагивает только оставшиеся строки.
                do {
                    $connection->queryExecute("UPDATE $table SET RESTAURANT_ID = $id WHERE RESTAURANT_ID IS NULL LIMIT 1000");
                } while ($connection->getAffectedRowsCount() > 0);
                $unique = $table === 'booking_feature' ? 'UNIQUE ' : '';
                $list = implode(', ', $columns);
                $connection->queryExecute("ALTER TABLE $table MODIFY RESTAURANT_ID int NOT NULL, ADD {$unique}INDEX $name ($list)");
                $connection->clearCaches($table);
            }
        }
        if ($connection->getIndexName('booking_feature', ['CODE'], true) === 'ux_feature') {
            $connection->queryExecute('ALTER TABLE booking_feature DROP INDEX ux_feature');
        }
        self::seedFeatures($id);
    }

    public static function seedFeatures(int $restaurantId): void
    {
        $existing = Repo\FeatureTable::getList([
            'select' => ['CODE'], 'filter' => ['=RESTAURANT_ID' => $restaurantId],
        ])->fetchAll();
        $codes = ['WINDOW', 'SOFA', 'SOCKET', 'QUIET', 'PETS', 'ACCESSIBLE'];
        foreach (array_diff($codes, array_column($existing, 'CODE')) as $code) {
            $key = 'RB_FEATURE_' . $code;
            $result = Repo\FeatureTable::add([
                'RESTAURANT_ID' => $restaurantId,
                'CODE' => $code,
                'NAME_RU' => Loc::getMessage($key, null, 'ru'),
                'NAME_EN' => Loc::getMessage($key, null, 'en'),
                'ACTIVE' => 'Y',
            ]);
            if (!$result->isSuccess()) {
                throw new \RuntimeException(Loc::getMessage('RB_SCHEMA_INCOMPLETE'));
            }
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
            17 => ['booking_reservation' => ['ARRIVED_AT', 'COMPLETED_AT']],
            21 => ['booking_rkeeper' => ['CODE', 'PAYLOAD', 'SNAPSHOT']],
            20 => ['booking_amo_storage' => ['CODE', 'PAYLOAD', 'EXPIRES'], 'booking_crm_sync' => ['DELIVERY_PROGRESS']],
            19 => ['booking_staff_role' => ['RESTAURANT_ID', 'GROUP_ID', 'ROLE']],
            18 => [
                'booking_restaurant' => ['ID', 'NAME', 'ADDRESS', 'TIMEZONE', 'ACTIVE'],
                'booking_hall' => ['RESTAURANT_ID'],
                'booking_feature' => ['RESTAURANT_ID'],
                'booking_reservation' => ['RESTAURANT_ID'],
                'booking_waitlist' => ['RESTAURANT_ID'],
            ],
            16 => [
                'booking_feature' => ['ID', 'CODE', 'NAME_RU', 'NAME_EN', 'ACTIVE'],
                'booking_table_feature' => ['ID', 'TABLE_ID', 'FEATURE_ID'],
                'booking_zone' => ['ID', 'HALL_ID', 'NAME'],
                'booking_table_profile' => ['ID', 'TABLE_ID', 'ZONE_ID'],
                'booking_hall_media' => ['ID', 'HALL_ID', 'TABLE_ID', 'ZONE_ID', 'FILE_ID', 'SORT', 'KIND', 'CREATED_AT'],
                'booking_hall_version' => ['ID', 'HALL_ID', 'NAME', 'AUTHOR_ID', 'CREATED_AT', 'MAP'],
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
        if ($step >= 14 && (!$connection->getIndexName('booking_integration_log', ['CREATED_AT'], true)
            || !$connection->getIndexName('booking_integration_log', ['RESERVATION_ID', 'CREATED_AT'], true))) {
            throw new \RuntimeException(Loc::getMessage('RB_SCHEMA_INCOMPLETE'));
        }
        if ($step >= 11 && !$connection->getIndexName('booking_crm_sync', ['RESERVATION_ID', 'PROVIDER'], true)) {
            throw new \RuntimeException(Loc::getMessage('RB_SCHEMA_INCOMPLETE'));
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
