<?php

namespace {
    if (PHP_SAPI !== 'cli') {
        exit;
    }

    function AddMessage2Log($message, $module)
    {
        $GLOBALS['logs'][] = $message;
    }

    class CrmRows
    {
        private $rows;

        public function __construct(array $rows)
        {
            $this->rows = $rows;
        }

        public function fetch()
        {
            return array_shift($this->rows);
        }

        public function isSuccess() { return true; }
        public function getId() { return 1; }
    }
}

namespace Bitrix\Main {
    class Application
    {
        public static $locked = false;

        public static function getConnection() { return new self(); }
        public function lock($name, $timeout) { return !self::$locked; }
        public function unlock($name) {}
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

namespace Bitrix\Main\Config {
    class Option
    {
        public static $settings = [];
        public static $cursor = 0;
        public static array $iiko = [];

        public static function set($module, $key, $value)
        {
            if (str_starts_with($key, 'iiko_')) {
                self::$iiko[$key] = $value;
                return;
            }
            if ($key === 'crm_recovery_cursor') {
                self::$cursor = (int)$value;
                return;
            }
            assert($key === 'crm_integration');
            self::$settings = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        }

        public static function get($module, $key, $default)
        {
            if (str_starts_with($key, 'iiko_')) {
                return self::$iiko[$key] ?? $default;
            }
            if ($key === 'crm_recovery_cursor') {
                return self::$cursor;
            }
            return $key === 'crm_integration' ? json_encode(self::$settings) : 'https://test.invalid/';
        }
    }
}

namespace Bitrix\Main\Web {
    class Json
    {
        public static function encode($data) { return json_encode($data); }
        public static function decode($data) { return json_decode($data, true, 512, JSON_THROW_ON_ERROR); }
    }
}

namespace Bitrix\Main\Localization {
    class Loc
    {
        private static $messages = [];

        public static function loadMessages($path)
        {
            $root = dirname(__DIR__);
            $file = $root . '/lang/' . LANGUAGE_ID . substr($path, strlen($root));
            if (is_file($file)) {
                require $file;
                self::$messages += $MESS;
            }
        }

        public static function getMessage($key, $values = [])
        {
            assert(isset(self::$messages[$key]), $key);
            return strtr(self::$messages[$key], $values);
        }
    }
}

namespace Restaurant\Booking\Repo {
    class IntegrationLogTable
    {
        public static array $rows = [];
        public static bool $fail = false;

        public static function add($fields)
        {
            if (self::$fail) {
                throw new \RuntimeException('private data');
            }
            $id = count(self::$rows) + 1;
            self::$rows[$id] = ['ID' => $id] + $fields;
            return new \CrmRows([]);
        }

        public static function getList($query)
        {
            $filter = $query['filter'];
            $rows = array_filter(self::$rows, static function ($row) use ($filter) {
                if (isset($filter['<=CREATED_AT'])) {
                    return $row['CREATED_AT'] <= $filter['<=CREATED_AT'];
                }
                return $row['RESERVATION_ID'] === $filter['=RESERVATION_ID']
                    && $row['CREATED_AT'] > $filter['>CREATED_AT'];
            });
            return new \CrmRows($rows);
        }

        public static function delete($id)
        {
            unset(self::$rows[$id]);
            return new \CrmRows([]);
        }
    }

    class CrmSyncRepositoryTable
    {
        public const PROVIDER_BITRIX24 = 'bitrix24';
        public const STATUS_SENT = 'sent';
        public const STATUS_PENDING = 'pending';
        public const STATUS_SENDING = 'sending';
        public const STATUS_ERROR = 'error';
        public static $task = [];

        public static function getList($params)
        {
            return new \CrmRows(self::$task ? [self::$task] : []);
        }

        public static function getById($id) { return self::getList([]); }

        public static function add($fields)
        {
            self::$task = $fields + [
                'ID' => 1, 'CONTACT_ID' => null, 'LEAD_ID' => null, 'DEAL_ID' => null, 'ERROR_CODE' => null,
            ];
            return new \CrmRows([]);
        }

        public static function update($id, $fields)
        {
            self::$task = $fields + self::$task;
            return new \CrmRows([]);
        }
    }

    class IikoLinkTable
    {
        public static array $row = [];
        public static function getList($query) { return new \CrmRows(self::$row ? [self::$row] : []); }
        public static function add($fields)
        {
            assert(!self::$row);
            self::$row = $fields + ['ID' => 1, 'COMMAND_ID' => null, 'LEASE_UNTIL' => null];
            return new \CrmRows([]);
        }
        public static function update($id, $fields)
        {
            self::$row = $fields + self::$row;
            return new \CrmRows([]);
        }
    }

    class ReservationRepositoryTable
    {
        public const SOURCE_IIKO = 'iiko';
        public const STATUS_NEW = 1;
        public const STATUS_CANCELED = 2;
        public const STATUS_APPROVED = 3;
        public const STATUS_SUCCESS = 4;
        public const STATUS_FAILED = 5;
        public static $row;
        public static function getList($query)
        {
            return new \CrmRows(!empty(self::$row['SYNC_REVISION']) && self::$row['ID'] > ($query['filter']['>ID'] ?? 0)
                ? [self::$row] : []);
        }
        public static function getById($id) { return new \CrmRows([self::$row]); }
    }

    class HallRepositoryTable
    {
        public static function getById($id) { return new \CrmRows([['NAME' => 'A']]); }
    }

    class ReservationTableRepositoryTable
    {
        public static function getList($params)
        {
            return new \CrmRows(ReservationRepositoryTable::$row['HALL_ID'] ? [['TABLE_NAME' => 'T']] : []);
        }
    }
}

namespace Restaurant\Booking {
    function register_shutdown_function($callback)
    {
        $GLOBALS['dispatch'][] = $callback;
    }

    class ReservationService
    {
        public static function getStatuses() { return [1 => 'S1', 2 => 'S2']; }
    }

    class CrmClient
    {
        public static $calls = [];
        public static $fail = '';
        public static $found = [];

        public function call($method, $params)
        {
            self::$calls[] = [$method, $params];
            if (self::$fail === $method) {
                throw new \RuntimeException('CRM_TIMEOUT');
            }
            if (str_ends_with($method, '.list')) {
                return ['result' => self::$found];
            }
            return ['result' => str_ends_with($method, '.add') ? 42 : true];
        }
    }
}
