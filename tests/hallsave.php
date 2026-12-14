<?php

namespace Bitrix\Main {
    class Application
    {
        private array $snapshot;

        public static function getConnection() { return new self(); }
        public function startTransaction() { $this->snapshot = \Restaurant\Booking\Repo\TableRepositoryTable::$rows; }
        public function commitTransaction() {}
        public function rollbackTransaction() { \Restaurant\Booking\Repo\TableRepositoryTable::$rows = $this->snapshot; }
    }
}

namespace Bitrix\Main\Localization {
    class Loc
    {
        public static function loadMessages($path) {}
        public static function getMessage($name) { return $name; }
    }
}

namespace Bitrix\Main\Web {
    class Json
    {
        public static function decode($source) { return json_decode($source, true, 512, JSON_THROW_ON_ERROR); }
        public static function encode($data) { return json_encode($data, JSON_THROW_ON_ERROR); }
    }
}

namespace Restaurant\Booking\Repo {
    class HallRepositoryTable
    {
        public static $map;
        public static $fail = false;
        public static function getById($id) { return new self(); }
        public function fetch() { return ['MAP' => self::$map, 'ACTIVE' => 'Y']; }
        public static function update($id, $fields)
        {
            if (self::$fail) {
                throw new \RuntimeException('rollback');
            }
            self::$map = $fields['MAP'];
            return new self();
        }
        public function isSuccess() { return true; }
    }

    class TableRepositoryTable
    {
        public static $rows = [1 => ['ID' => 1, 'CODE' => 'a', 'ACTIVE' => 'Y', 'NAME' => 'T', 'CAPACITY' => '4']];
        public static $writes = 0;
        private $results;

        public static function getList($query)
        {
            $result = new self();
            $result->results = array_values(self::$rows);
            return $result;
        }
        public function fetch() { return array_shift($this->results); }
        public static function update($id, $fields)
        {
            self::$writes++;
            self::$rows[$id] = $fields + self::$rows[$id];
            return new self();
        }
        public function isSuccess() { return true; }
    }
}

namespace Restaurant\Booking {
    use Restaurant\Booking\Repo\HallRepositoryTable as Hall;
    use Restaurant\Booking\Repo\TableRepositoryTable as Tables;

    if (PHP_SAPI !== 'cli') {
        exit;
    }
    require dirname(__DIR__) . '/lib/services/hall.php';

    class PlacementService
    {
        public static function locked($operation) { return $operation(); }
        public static function confirm($hall, $ids, $token) { assert(!$hall && !$ids); }
    }

    class HallMap extends \Bitrix\Main\Web\Json
    {
        public static function transitions($map) { return []; }
        public static function tables($map)
        {
            $tables = [];
            foreach ($map['children'][0]['children'] as $node) {
                $attrs = $node['attrs'];
                $tables[$attrs['uuid']] = ['ID' => $attrs['tableId'], 'NAME' => $attrs['name'], 'CAPACITY' => 4, 'ACTIVE' => 'Y'];
            }
            return $tables;
        }
    }

    $node = ['attrs' => ['uuid' => 'a', 'tableId' => 1, 'name' => 'T']];
    $map = ['children' => [['children' => [$node]]]];
    Hall::$map = json_encode($map);
    $fields = ['NAME' => 'Room', 'ACTIVE' => 'Y'];
    $map['attrs']['background'] = ['kind' => 'grid'];
    HallService::save(1, $fields, json_encode($map));
    assert(Tables::$writes === 0);
    $map['children'][0]['children'][0]['attrs']['name'] = 'T2';
    HallService::save(1, $fields, json_encode($map));
    assert(Tables::$writes === 1);
    Hall::$fail = true;
    $map['children'][0]['children'][0]['attrs']['name'] = 'T3';
    try {
        HallService::save(1, $fields, json_encode($map));
        assert(false);
    } catch (\RuntimeException $error) {
        assert($error->getMessage() === 'rollback' && Tables::$rows[1]['NAME'] === 'T2');
    }
    foreach ([1, 999] as $id) {
        $map['children'][0]['children'][1] = ['attrs' => ['uuid' => 'b', 'tableId' => $id, 'name' => 'B']];
        try {
            HallService::save(1, $fields, json_encode($map));
            assert(false);
        } catch (\DomainException $error) {
            assert($error->getMessage() === 'RB_HALL_SERVICE_TABLE_HALL_MISMATCH');
        }
    }
    echo "OK\n";
}
