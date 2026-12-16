<?php
namespace {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}
namespace Bitrix\Main {
    class Application {
        public static function getConnection() { return new self(); }
        public function isTableExists($name) { return $GLOBALS['installed']; }
    }
    class GroupTable {
        public static function getList($params) { return new self(); }
        public function fetchAll() { return [['ID' => 3, 'NAME' => 'A'], ['ID' => 4, 'NAME' => 'B']]; }
    }
}
namespace Restaurant\Booking\Repo {
    class StaffRoleTable {
        public static array $rows = [];
        public static function getTableName() { return 'booking_staff_role'; }
        public static function getList($params) {
            $result = new self();
            $result->filter = $params['filter'];
            return $result;
        }
        private array $filter;
        public function fetchAll() {
            return array_filter(self::$rows, fn($row) => isset($this->filter['@GROUP_ID'])
                ? in_array($row['GROUP_ID'], $this->filter['@GROUP_ID'])
                : $row['RESTAURANT_ID'] === $this->filter['=RESTAURANT_ID']);
        }
        public static function add($fields) { self::$rows[] = $fields; return new self(); }
        public static function delete($key) {
            self::$rows = array_filter(self::$rows, fn($row) => array_intersect_assoc($row, $key) != $key);
            return new self();
        }
        public function isSuccess() { return true; }
    }
}
namespace {
    use Restaurant\Booking\StaffAccess as Access;
    require __DIR__ . '/../lib/services/staffaccess.php';
    class CUser {
        public bool $admin = true;
        public array $active = [2, 3, 4];
        public string $right = 'R';
        public function IsAdmin() { return $this->admin; }
        public function IsAuthorized() { return true; }
        public function GetID() { return 7; }
        public function GetGroupRight($module, $groups) { return $this->right; }
        public static function GetUserGroupEx($id) { return new ArrayIteratorRows($GLOBALS['USER']->active); }
    }
    class ArrayIteratorRows {
        public function __construct(private array $groups) {}
        public function Fetch() { return $this->groups ? ['GROUP_ID' => array_shift($this->groups)] : false; }
    }
    $installed = true;
    $USER = $APPLICATION = new CUser();
    assert(Access::current()->allows(Access::ADMIN, 2));
    $rows = [['group' => '3', 'role' => 'hostess'], ['group' => '4', 'role' => 'director']];
    Access::replace(1, $rows);
    Access::replace(2, [['group' => '3', 'role' => 'manager'], ['group' => '4', 'role' => '']]);
    foreach ([$rows[0], ['group' => '2', 'role' => 'director'], ['group' => '4', 'role' => 'admin']] as $invalid) {
        try {
            Access::replace(1, [$rows[0], $invalid]);
            assert(false);
        } catch (RuntimeException $error) {
            assert(Access::assignments(1)[4] === 'director');
        }
    }
    $USER->admin = false;
    assert(Access::current()->allows(Access::DIRECTOR, 1));
    assert(!Access::current()->allows(Access::DIRECTOR, 2));
    assert(Access::current()->allows(Access::MANAGER, 2));
    assert(!Access::current()->allows(Access::HOSTESS, 3));
    assert(!Access::current()->has(Access::ADMIN));
    assert(Access::requiredRole('unknown') === null);
    assert(Access::requiredRole('crm_retry') === Access::ADMIN);
    foreach ([1, 2, 3] as $restaurant) {
        assert(!Access::current()->allows(Access::requiredRole('crm_retry'), $restaurant));
    }
    $USER->active = [2, 3];
    assert(!Access::current()->allows(Access::MANAGER, 1));
    assert(Access::current()->allows(Access::HOSTESS, 1));
    assert(!Access::current()->allows(Access::requiredRole('crm_retry'), 1));
    $USER->right = 'D';
    assert(!Access::current()->has(Access::HOSTESS));
    $USER->right = 'R';
    $installed = false;
    assert(!Access::current()->has(Access::HOSTESS));
    $USER->admin = true;
    Access::replace(1, [['group' => '3', 'role' => ''], ['group' => '4', 'role' => '']]);
    assert(Access::assignments(1) === []);
    echo "OK\n";
}
