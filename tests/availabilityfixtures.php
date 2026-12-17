<?php

// Изолированные заменители Bitrix для запуска без базы данных.
namespace Bitrix\Main;

use Bitrix\Main\Entity\DataManager;
use Restaurant\Booking\AvailabilityService;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Reservation;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable as Link;

if (PHP_SAPI !== 'cli') {
    exit;
}

class Application
{
    public static $connection;
    public static function getConnection() { return self::$connection ?? new class {
        public function lock($key, $timeout): bool { return true; }
        public function unlock($key): void {}
    }; }
}

// Каждый процесс открывает собственный дескриптор общего файла тестовых связей.
class TestConnection
{
    private $file;
    private $original;
    public $locks = [];

    public function __construct(string $path)
    {
        $this->file = fopen($path, 'r+');
    }

    public function lock($name, $timeout): bool
    {
        if ($name === AvailabilityService::LOCK_NAME && !flock($this->file, LOCK_EX)) {
            return false;
        }
        $this->locks[] = $name;
        return true;
    }

    public function unlock($name): void
    {
        assert(array_pop($this->locks) === $name);
        if ($name === AvailabilityService::LOCK_NAME) {
            flock($this->file, LOCK_UN);
        }
    }

    public function startTransaction(): void
    {
        assert($this->locks === [AvailabilityService::LOCK_NAME, 'restaurant_booking_hall_1']);
        rewind($this->file);
        $ids = json_decode(stream_get_contents($this->file), true) ?? [];
        foreach ($ids as $id) {
            DataManager::$records[Link::class][] = [
                'RESERVATION_ID' => 99, 'TABLE_ID' => $id,
                'RESERVATION.HALL_ID' => 1, 'RESERVATION.STATUS' => Reservation::STATUS_NEW,
                'RESERVATION.START_AT' => new \DateTimeImmutable('2090-05-01 19:03'),
                'RESERVATION.END_AT' => new \DateTimeImmutable('2090-05-01 21:03'),
            ];
        }
        $this->original = DataManager::$records;
    }

    public function commitTransaction(): void
    {
        $links = DataManager::$records[Link::class];
        $new = array_slice($links, count($this->original[Link::class]));
        rewind($this->file);
        fwrite($this->file, json_encode(array_column($new, 'TABLE_ID')));
        fflush($this->file);
    }

    public function rollbackTransaction(): void
    {
        DataManager::$records = $this->original;
    }
}

namespace Bitrix\Main\Localization;

class Loc
{
    public static function loadMessages($path) {}
    public static $messages;

    public static function getMessage($key)
    {
        return self::$messages === null ? $key : (self::$messages[$key] ?? null);
    }
}

namespace Bitrix\Main\Web;

if (!class_exists(Json::class)) {
    class Json
    {
        public static function decode($json) { return json_decode($json, true, 512, JSON_THROW_ON_ERROR); }
    }
}

namespace Bitrix\Main\Config;

class Option
{
    public static array $values = [];
    public static function set($module, $key, $value) { self::$values[$key] = $value; }
    public static bool $parallel = false;
    public static function get($module, $key, $default) { return $key === 'parallel_hall_locks' && self::$parallel ? 'Y' : (self::$values[$key] ?? $default); }
}

namespace Bitrix\Main\Type;

class DateTime extends \DateTimeImmutable
{
    public static function createFromTimestamp($timestamp): self
    {
        return (new self())->setTimestamp($timestamp);
    }
}

namespace Bitrix\Main\Entity;

class ReferenceField {}
class ExpressionField {}

class DataManager
{
    public static $queries = [];
    public static $records = [];

    public static function add(array $fields)
    {
        self::$records[static::class][] = $fields;
        return new class {
            public function isSuccess() { return true; }
            public function getId() { return 99; }
        };
    }

    public static function update($id, array $fields)
    {
        foreach (self::$records[static::class] as &$row) {
            if ($row['ID'] === $id) {
                $row = $fields + $row;
                return new class { public function isSuccess() { return true; } };
            }
        }
        throw new \LogicException('Unknown fixture ID');
    }

    public static function delete(array $primary)
    {
        foreach (self::$records[static::class] as $index => $row) {
            if (!array_diff_assoc($primary, $row)) {
                unset(self::$records[static::class][$index]);
                return new class { public function isSuccess() { return true; } };
            }
        }
        throw new \LogicException('Unknown fixture link');
    }

    public static function getById($id)
    {
        return static::getList(['filter' => ['=ID' => $id]]);
    }

    public static function getCount(array $filter): int
    {
        return count(static::getList(['filter' => $filter, 'select' => []])->fetchAll());
    }

    public static function getList(array $query)
    {
        self::$queries[] = static::class;
        $rows = self::$records[static::class] ?? [];
        if (static::getTableName() === 'booking_restaurant' && !isset(self::$records[static::class])) {
            $rows = [['ID' => 1, 'NAME' => 'A', 'ADDRESS' => '', 'TIMEZONE' => date_default_timezone_get(), 'ACTIVE' => 'Y']];
        }
        foreach ($rows as &$record) {
            $record['RESTAURANT_ID'] ??= 1;
        }
        unset($record);
        foreach ($query['filter'] ?? [] as $condition => $expected) {
            if (is_int($condition) && isset($expected['@HALL_ID'])) {
                $rows = array_filter($rows, static fn($row) =>
                    $row['HALL_ID'] === null || in_array($row['HALL_ID'], $expected['@HALL_ID'], true)
                );
                continue;
            }
            preg_match('/^([!=<>@]+)(.+)$/', $condition, $parts);
            [, $operator, $key] = $parts;
            $rows = array_filter($rows, static function ($row) use ($operator, $key, $expected) {
                $value = $row[$key] ?? null;
                return match ($operator) {
                    '=' => $value === $expected,
                    '!=' => $value !== $expected,
                    '@' => in_array($value, $expected, true),
                    '<' => $value < $expected,
                    '<=' => $value <= $expected,
                    '>=' => $value >= $expected,
                    '>' => $value > $expected,
                };
            });
        }
        if (in_array('NEXT_START', $query['select'] ?? [], true)) {
            $byTable = [];
            foreach ($rows as $record) {
                $id = $record['TABLE_ID'];
                $start = $record['RESERVATION.START_AT'];
                $byTable[$id] = ['TABLE_ID' => $id, 'NEXT_START' => min($start, $byTable[$id]['NEXT_START'] ?? $start)];
            }
            $rows = $byTable;
        }
        if (isset($query['limit'])) {
            $rows = array_slice($rows, $query['offset'] ?? 0, $query['limit']);
        }
        foreach ($rows as &$row) {
            foreach ($query['select'] ?? [] as $alias => $field) {
                if (is_string($alias)) {
                    $row[$alias] = $row[$field] ?? null;
                }
            }
        }
        return new Rows(array_values($rows));
    }
}

class Rows
{
    private $rows;

    public function __construct(array $rows) { $this->rows = $rows; }
    public function fetch() { return array_shift($this->rows); }
    public function fetchAll(): array { return $this->rows; }
}

namespace Restaurant\Booking;

class ReservationSyncService
{
    public static function deliveryFields(array $reservation = []): array { return []; }
    public static $calls = [];
    public static function reservationChanged($id) { self::$calls[] = $id; }
}

if (!defined('RB_TEST_MAIL')) {
    class ManagerNotificationService
    {
        public static $calls = [];
        public static function notifyCreated($id) { self::$calls[] = $id; }
    }
}

class CrmSyncService
{
    public static $calls = [];
    public static function summaries($ids)
    {
        self::$calls[] = $ids;
        return [];
    }
}

require_once __DIR__ . '/../lib/services/hostessupdates.php';
require_once __DIR__ . '/../lib/bookingfailure.php';
require_once __DIR__ . '/../lib/settings.php';
require_once __DIR__ . '/../lib/services/restaurant.php';
foreach (['restaurant', 'hall', 'table', 'reservation', 'reservationtable', 'tableclosure', 'waitlist'] as $repository) {
    require_once __DIR__ . '/../lib/repositories/' . $repository . '.php';
}
foreach (['availabilitylocks', 'reservationinterval', 'reservationavailability', 'bookingstatistics', 'hostessworkspace', 'reservationread', 'reservationstatus', 'reservationvalidator', 'reservationinput', 'reservation', 'availability', 'adminreservationread', 'waitlist'] as $service) {
    require_once __DIR__ . '/../lib/services/' . $service . '.php';
}
