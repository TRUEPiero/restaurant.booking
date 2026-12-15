<?php

namespace Bitrix\Main {
    class Loader
    {
        public static function registerAutoLoadClasses($module, $classes)
        {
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
        public static function get($module, $key, $default)
        {
            return ['schema_version' => '17', 'schema_checked' => '17', 'crm_agent_interval' => '15'][$key] ?? $default;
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
        public static function getList(array $query)
        {
            assert(static::getTableName() === 'booking_integration_log');
            assert(isset($query['filter']['<=CREATED_AT']));
            return new static();
        }

        public function fetch() { return false; }
    }
}

namespace Restaurant\Booking {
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
    $module = new restaurant_booking();
    $module->InstallEvents();
    $agent = CrmSyncService::runAgent();
    assert(CAgent::$registered === [[$agent, 'restaurant.booking']]);
    Restaurant\Booking\SchemaMigrator::ensureAgent();
    assert(count(CAgent::$registered) === 1);
    $module->UnInstallEvents();
    assert(!CAgent::$registered);
    echo "OK\n";
}
