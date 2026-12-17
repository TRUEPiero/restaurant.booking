<?php

namespace Bitrix\Main {
    class FileTable
    {
        public static array $owners = [7 => 'truepiero.booking', 8 => 'foreign'];
        public static function getList(array $params)
        {
            $ids = array_keys(self::$owners, $params['filter']['=MODULE_ID'], true);
            return new class($ids) {
                public function __construct(private array $ids) {}
                public function fetch() { return $this->ids ? ['ID' => array_shift($this->ids)] : false; }
            };
        }
        public static function getCount(array $filter)
        {
            return count(array_keys(self::$owners, $filter['=MODULE_ID'], true));
        }
    }

    class Application
    {
        public static function getConnection() { return $GLOBALS['DB']; }
    }

    class Loader
    {
        public static function registerAutoLoadClasses($module, $classes)
        {
            assert($module === 'truepiero.booking');
            spl_autoload_register(static function ($class) use ($classes) {
                if (isset($classes[$class])) {
                    require dirname(__DIR__) . '/' . $classes[$class];
                }
            });
        }

        public static function includeModule($module) { return true; }
    }
}

namespace Bitrix\Main\Config {
    class Option
    {
        public static array $values = [];
        public static function getForModule($module) { return self::$values; }
        public static function set($module, $key, $value) { self::$values[$key] = $value; }
        public static function delete($module) { self::$values = []; }
        public static function get($module, $key, $default)
        {
            if (isset(self::$values[$key])) {
                return self::$values[$key];
            }
            return ['schema_version' => '20', 'schema_checked' => '20', 'crm_agent_interval' => '15'][$key] ?? $default;
        }
    }
}

namespace Bitrix\Main\Localization {
    class Loc
    {
        public static $keys = [];

        public static function loadMessages($path)
        {
            if (!str_contains($path, 'integrations')) {
                return;
            }
            $root = dirname(__DIR__);
            $suffix = substr($path, strlen($root));
            foreach (['ru', 'en'] as $lang) {
                $MESS = [];
                require $root . '/lang/' . $lang . $suffix;
                assert($MESS && !in_array('', $MESS, true));
                self::$keys[$lang] = array_merge(self::$keys[$lang] ?? [], array_keys($MESS));
            }
        }
    }
}

namespace Bitrix\Main\Type {
    class DateTime extends \DateTime
    {
        public static function createFromTimestamp(int|float $timestamp): static
        {
            return new static('@' . $timestamp);
        }
    }
}

namespace Bitrix\Main\Entity {
    class DataManager
    {
        public static function getCount() { return count(\Restaurant\Booking\HallService::$halls); }

        public static function getList(array $query)
        {
            if (in_array(static::getTableName(), ['booking_hall', 'booking_restaurant', 'booking_amo_storage'], true)) {
                return new static();
            }
            assert(static::getTableName() === 'booking_integration_log');
            assert(isset($query['filter']['<=CREATED_AT']));
            return new static();
        }

        public function fetchAll() { return []; }
        public function fetch() { return false; }
    }
}

namespace Bitrix\Main\Web {
    class Json
    {
        public static function encode($data, $flags) { return json_encode($data, $flags); }
    }
}

namespace Restaurant\Booking {
    class HallService
    {
        public static array $halls = [];

        public static function save($id, $fields, $map)
        {
            assert($fields['RESTAURANT_ID'] === 1 && json_decode($map, true));
            self::$halls[] = $fields['CODE'];
        }
    }

    class ManagerNotificationService
    {
        public static function ensureMailTemplate() {}
    }
}

namespace {
    use Bitrix\Main\Localization\Loc;
    use Restaurant\Booking\CrmSyncService;

    if (PHP_SAPI !== 'cli') {
        exit;
    }

    class CModule {}
    class CFile
    {
        public static function Delete($id) { unset(\Bitrix\Main\FileTable::$owners[$id]); }
    }
    function check_bitrix_sessid() { return $GLOBALS['validSession']; }
    function IsModuleInstalled($id) { return isset($GLOBALS['installed'][$id]); }
    function RegisterModule($id) { $GLOBALS['installed'][$id] = true; }
    function UnRegisterModule($id) { unset($GLOBALS['installed'][$id]); }
    function IncludeModuleLangFile($file) {}
    function GetMessage($key) { return $key; }
    function RegisterModuleDependences(...$args) {}
    function UnRegisterModuleDependences(...$args) {}

    class CAgent
    {
        public static $registered = [];

        public static function GetList($order, $filter)
        {
            return new self();
        }

        public function Fetch()
        {
            return self::$registered ? ['ID' => 1, 'AGENT_INTERVAL' => 15] : false;
        }

        public static function AddAgent($name, $module, $periodic, $interval)
        {
            self::$registered[] = [$name, $module];
            return 1;
        }

        public static function RemoveAgent($name, $module)
        {
            assert(self::$registered === [[$name, $module]]);
            self::$registered = [];
        }
    }

    require dirname(__DIR__) . '/include.php';
    require dirname(__DIR__) . '/install/index.php';
    foreach (['Bitrix24FieldMapper', 'CrmSyncService', 'CrmClient', 'CrmSettings', 'CrmCatalog', 'ReservationSyncService'] as $name) {
        assert(class_exists('Restaurant\\Booking\\' . $name));
    }
    sort(Loc::$keys['ru']);
    sort(Loc::$keys['en']);
    assert(Loc::$keys['ru'] === Loc::$keys['en']);
    $module = new truepiero_booking();
    $module->InstallEvents();
    $seed = new ReflectionMethod($module, 'installStarterHall');
    $seed->setAccessible(true);
    $seed->invoke($module);
    $seed->invoke($module);
    assert(Restaurant\Booking\HallService::$halls === ['sample-main-hall', 'sample-garden-hall']);
    $agent = CrmSyncService::runAgent();
    assert($agent === '\\Restaurant\\Booking\\CrmSyncService::runAgent();');
    assert(CAgent::$registered === [[$agent, 'truepiero.booking']]);
    Restaurant\Booking\SchemaMigrator::ensureAgent();
    assert(count(CAgent::$registered) === 1);
    $module->UnInstallEvents();
    assert(!CAgent::$registered);
    require __DIR__ . '/installcycle.php';
    echo "OK\n";
}
