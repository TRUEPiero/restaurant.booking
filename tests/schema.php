<?php

namespace Bitrix\Main\Config {
    class Option
    {
        public static array $values = ['crm_agent_interval' => '15'];

        public static function get($module, $key, $default)
        {
            return self::$values[$key] ?? $default;
        }

        public static function set($module, $key, $value)
        {
            self::$values[$key] = $value;
        }
    }
}

namespace Bitrix\Main\Localization {
    class Loc
    {
        public static function loadMessages($path) {}
        public static function getMessage($key) { return $key; }
    }
}

namespace Restaurant\Booking\Repo {
    class RestaurantTable
    {
        public const PRIMARY_ID = 1;
        public static array $rows = [];
        public static function getById($id) { return new self(); }
        public function fetch() { return self::$rows[0] ?? false; }
        public static function add($fields) { self::$rows[] = $fields; return new self(); }
        public function isSuccess() { return true; }
        public function getId() { return count(self::$rows); }
    }

    class FeatureTable
    {
        public static array $rows = [];
        public static function getList($params) { return new self(); }
        public function fetchAll() { return self::$rows; }
        public static function add($fields) { self::$rows[] = $fields; return new self(); }
        public function isSuccess() { return true; }
    }
}

namespace Bitrix\Main {
    use Bitrix\Main\Config\Option;
    use Restaurant\Booking\SchemaMigrator;

    if (PHP_SAPI !== 'cli') {
        exit;
    }
    require dirname(__DIR__) . '/lib/schema.php';

    class Application
    {
        public static SchemaConnection $connection;
        public static function getConnection() { return self::$connection; }
    }

    class SchemaConnection
    {
        public array $fields = [];
        public array $writes = [];
        public bool $locked = false;
        public bool $providerIndex = true;
        public bool $interrupt = false;
        public bool $migrateRestaurants = false;
        public array $indexes = [];
        public function getAffectedRowsCount() { return 0; }
        public ?string $committedVersion = null;

        public function lock($name, $timeout) { return !$this->locked && ($this->locked = true); }
        public function unlock($name) { $this->locked = false; }
        public function query($sql) { return $this; }
        public function fetch() { return ['VALUE' => $this->committedVersion ?? Option::$values['schema_version']]; }
        public function clearCaches($table) {}
        public function isTableExists($table) { return isset($this->fields[$table]); }
        public function getTableFields($table) { return $this->fields[$table]; }

        public function getIndexName($table, $columns, $strict)
        {
            if ($this->migrateRestaurants && $columns[0] === 'RESTAURANT_ID') {
                return $this->indexes[$table] ?? null;
            }
            if ($table === 'booking_crm_sync' && !$this->providerIndex) {
                return count($columns) === 1 ? 'ux_booking_crm_sync_reservation' : null;
            }
            return 'index';
        }

        public function queryExecute($sql)
        {
            $this->writes[] = $sql;
            if (preg_match('/CREATE TABLE (\w+) \((.+)\) ENGINE/', $sql, $match)) {
                preg_match_all('/(?:^|, )([A-Z_]+) (?:varchar|char|mediumtext|text|datetime|int)/', $match[2], $names);
                $this->fields[$match[1]] = array_fill_keys($names[1], true);
            } elseif (str_contains($sql, 'ADD UNIQUE KEY ux_booking_crm_sync_provider')) {
                if ($this->interrupt) {
                    throw new \RuntimeException('interrupt');
                }
                $this->providerIndex = true;
            } elseif (preg_match('/ALTER TABLE (\w+) MODIFY RESTAURANT_ID/', $sql, $match)) {
                $this->indexes[$match[1]] = true;
            } elseif (preg_match('/ALTER TABLE (\w+) ADD (\w+)/', $sql, $match)) {
                assert(!isset($this->fields[$match[1]][$match[2]]));
                $this->fields[$match[1]][$match[2]] = true;
            }
        }
    }

    $db = Application::$connection = new SchemaConnection();
    $install = file_get_contents(dirname(__DIR__) . '/install/db/mysql/install.sql');
    foreach (explode(';', $install) as $sql) {
        $db->queryExecute(trim($sql));
    }
    $expected = $db->fields;
    Option::$values['schema_version'] = '16';
    $db->writes = [];
    SchemaMigrator::upgrade();
    assert(!$db->writes && !$db->locked);

    unset($db->fields['booking_staff_role']);
    Option::$values['schema_version'] = '18';
    SchemaMigrator::upgrade();
    assert($db->fields == $expected);
    $started = Option::$values['analytics_since'];
    $db->migrateRestaurants = true;
    unset($db->fields['booking_restaurant']);
    foreach (['booking_hall', 'booking_reservation', 'booking_waitlist', 'booking_feature'] as $table) {
        unset($db->fields[$table]['RESTAURANT_ID']);
    }
    Option::$values['schema_version'] = '17';
    Option::$values['booking_settings'] = 'legacy';
    SchemaMigrator::upgrade();
    assert(count($db->indexes) === 4 && $db->fields == $expected);
    assert(Option::$values['booking_settings_1'] === 'legacy');
    Option::$values['booking_settings_1'] = 'changed';
    Option::$values['schema_version'] = '17';
    SchemaMigrator::upgrade();
    assert(Option::$values['booking_settings_1'] === 'changed');
    unset($db->fields['booking_rkeeper']);
    Option::$values['schema_version'] = '20';
    SchemaMigrator::upgrade();
    assert($db->fields == $expected);
    unset($db->fields['booking_amo_storage'], $db->fields['booking_crm_sync']['DELIVERY_PROGRESS']);
    Option::$values['schema_version'] = Option::$values['schema_checked'] = '19';
    SchemaMigrator::upgrade();
    assert($db->fields == $expected);
    assert(count(\Restaurant\Booking\Repo\RestaurantTable::$rows) === 1);
    unset($db->fields['booking_reservation']['COMPLETED_AT']);
    Option::$values['schema_version'] = '16';
    SchemaMigrator::upgrade();
    assert($db->fields == $expected && Option::$values['analytics_since'] === $started);

    $db->fields = array_intersect_key($expected, array_flip(['booking_hall', 'booking_table']));
    unset($db->fields['booking_table']['CAPACITY'], $db->fields['booking_table']['JOIN_IDS']);
    Option::$values['schema_version'] = '0';
    SchemaMigrator::upgrade();
    assert($db->fields == $expected && Option::$values['schema_version'] === '21');
    foreach (['14', '15'] as $previous) {
        unset($db->fields['booking_feature'], $db->fields['booking_hall_media']);
        Option::$values['schema_version'] = Option::$values['schema_checked'] = $previous;
        SchemaMigrator::upgrade();
        assert($db->fields == $expected && Option::$values['schema_version'] === '21');
    }
    assert(count(\Restaurant\Booking\Repo\FeatureTable::$rows) === 6);
    $db->writes = [];
    SchemaMigrator::upgrade();
    assert(!$db->writes);

    Option::$values['schema_version'] = '10';
    unset($db->fields['booking_crm_sync']['PROVIDER'], $db->fields['booking_crm_sync']['SOURCE_REVISION']);
    $db->providerIndex = false;
    $db->interrupt = true;
    try {
        SchemaMigrator::upgrade();
        assert(false);
    } catch (\RuntimeException $error) {
        assert($error->getMessage() === 'interrupt');
    }
    assert(!$db->locked && Option::$values['schema_version'] === '10');
    $db->interrupt = false;
    SchemaMigrator::upgrade();
    assert($db->providerIndex && $db->fields == $expected);

    // Второй процесс прочитал старую версию до завершения первого.
    Option::$values['schema_version'] = '10';
    $db->committedVersion = '21';
    $db->writes = [];
    SchemaMigrator::upgrade();
    assert(!$db->writes && !$db->locked);
    Option::$values['schema_version'] = '99';
    SchemaMigrator::upgrade();
    assert(Option::$values['schema_version'] === '99');
    assert(count(\Restaurant\Booking\Repo\FeatureTable::$rows) === 6);
    echo "OK\n";
}
