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

namespace {
    class CFile
    {
        public static array $deleted = [];
        public static array $images = [];
        public static bool $reject = false;
        public static function CheckImageFile($file, $bytes, $width, $height)
        {
            assert($bytes === 5242880 && $width === $height);
            assert($file['type'] === 'image/png' && $file['size'] === filesize($file['tmp_name']));
            assert(preg_match('/^[a-f0-9]{24}\.png$/D', $file['name']));
            return self::$reject;
        }
        public static function SaveFile($file, $directory)
        {
            assert($directory === 'truepiero.booking' && $file['MODULE_ID'] === $directory);
            assert(!isset($file['full_path']));
            self::$images[] = $file['name'];
            return count(self::$images);
        }
        public static function Delete($id) { self::$deleted[] = $id; }
    }
}

namespace Restaurant\Booking\Repo {
    class HallMediaTable
    {
        public static function getList($query)
        {
            if (isset($query['filter']['@FILE_ID'])) {
                return new self();
            }
            assert($query['filter']['=HALL_ID'] === 1 && $query['filter']['=KIND'] === 'art');
            return new self();
        }
        public function fetchAll() { return [['FILE_ID' => 42]]; }
    }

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
    require dirname(__DIR__) . '/lib/services/hallmedia.php';
    function is_uploaded_file($path) { return $path === $GLOBALS['uploadPath']; }

    $uploadPath = tempnam(sys_get_temp_dir(), 'rb-img-');
    try {
        $png = file_get_contents(dirname(__DIR__) . '/include/images/booking_icon.png');
        file_put_contents($uploadPath, $png);
        $upload = ['tmp_name' => $uploadPath, 'name' => 'client.php', 'type' => 'text/plain',
            'size' => 1, 'full_path' => 'client.php', 'error' => UPLOAD_ERR_OK];
        assert(HallMedia::saveImage($upload, true) === 1);
        assert(HallMedia::saveImage($upload) === 2);
        assert(\CFile::$images[0] !== \CFile::$images[1]);
        $reject = static function (array $file, string $message) {
            clearstatcache();
            try {
                HallMedia::saveImage($file, true);
                throw new \LogicException('Unexpected upload');
            } catch (\DomainException $error) {
                assert($error->getMessage() === $message);
            }
            assert(count(\CFile::$images) === 2);
        };
        $reject(['tmp_name' => __FILE__] + $upload, 'RB_HALL_SERVICE_BACKGROUND_UPLOAD_FAILED');
        \CFile::$reject = true;
        $reject($upload, 'RB_HALL_SERVICE_BACKGROUND_INVALID');
        \CFile::$reject = false;
        file_put_contents($uploadPath, substr_replace($png, pack('N', 5001), 16, 4));
        $reject($upload, 'RB_HALL_SERVICE_BACKGROUND_INVALID');
        file_put_contents($uploadPath, str_repeat('a', 64));
        $reject($upload, 'RB_HALL_SERVICE_BACKGROUND_TYPE');
        file_put_contents($uploadPath, str_repeat('a', 5242881));
        $reject($upload, 'RB_HALL_SERVICE_BACKGROUND_UPLOAD_FAILED');
    } finally {
        unlink($uploadPath);
    }
    HallMedia::release([42, 43, 43]);
    assert(\CFile::$deleted === [43]);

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
    $map['children'][0]['children'][0]['attrs'] += ['groupId' => 'set', 'locked' => true, 'artId' => 77];
    try {
        HallService::save(1, $fields, json_encode($map));
        assert(false);
    } catch (\DomainException $error) {
        assert($error->getMessage() === 'RB_HALL_SERVICE_TABLE_HALL_MISMATCH');
    }
    $map['children'][0]['children'][0]['attrs']['artId'] = 42;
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
