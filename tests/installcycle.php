<?php

use Restaurant\Booking\HallService;

if (PHP_SAPI !== 'cli') {
    exit;
}

$DB = new class {
    public array $tables = [];
    public int $failAfter = 3;
    public bool $locked = false;
    public function getType() { return 'mysql'; }
    public function lock($name, $seconds) { return $this->locked = true; }
    public function unlock($name) { $this->locked = false; }
    public function isTableExists($name) { return isset($this->tables[$name]); }
    public function queryExecute($sql)
    {
        assert($this->locked);
        [$command, , $name] = explode(' ', $sql);
        if ($command === 'CREATE') {
            if (count($this->tables) === $this->failAfter) {
                throw new RuntimeException('DDL failure');
            }
            assert(!isset($this->tables[$name]));
            $this->tables[$name] = true;
        } else {
            assert($command === 'DROP' && isset($this->tables[$name]));
            unset($this->tables[$name]);
        }
    }
    public function RunSQLBatch($file)
    {
        foreach (file($file, FILE_SKIP_EMPTY_LINES) as $statement) {
            $this->queryExecute(str_replace('IF EXISTS ', '', rtrim($statement, ";\r\n")));
        }
        return false;
    }
};
$APPLICATION = new class {
    public string $error = '';
    public function ThrowException($message) { $this->error = $message; }
};
$USER = new class {
    public bool $admin = false;
    public function IsAdmin() { return $this->admin; }
};
$root = sys_get_temp_dir() . '/rb-cycle-' . bin2hex(random_bytes(6));
mkdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;
$_SERVER['REQUEST_METHOD'] = 'POST';
$validSession = false;
$installed = [];
HallService::$halls = [];
try {
    assert(!$module->DoInstall());
    $USER->admin = true;
    assert(!$module->DoInstall());
    assert(!$DB->tables && !$installed);
    $validSession = true;
    $DB->tables['booking_hall'] = 'foreign';
    assert(!$module->DoInstall() && $APPLICATION->error === 'RB_INSTALL_CONFLICT');
    assert($DB->tables === ['booking_hall' => 'foreign']);
    $DB->tables = [];
    assert(!$module->DoInstall() && $APPLICATION->error === 'RB_INSTALL_FAILED');
    assert(!$DB->locked && !$DB->tables && !$installed);
    assert(!file_exists($root . '/bitrix/admin/booking_hostess.php'));
    $DB->failAfter = -1;
    assert($module->DoInstall());
    assert(count($DB->tables) === 17 && count(HallService::$halls) === 2);
    assert(!$module->DoInstall());
    $_POST = ['rb_confirm' => 'Y'];
    $validSession = false;
    assert(!$module->DoUninstall());
    $validSession = true;
    assert($module->DoUninstall());
    assert(!$installed && !CAgent::$registered && count($DB->tables) === 17);
    assert(count(\Bitrix\Main\FileTable::$owners) === 2);
    assert($module->DoInstall());
    assert(count(HallService::$halls) === 2 && count(CAgent::$registered) === 1);
    $_POST['rb_purge'] = 'Y';
    assert($module->DoUninstall());
    assert(!$installed && !$DB->tables && !$DB->locked && !CAgent::$registered);
    assert(\Bitrix\Main\FileTable::$owners === [8 => 'foreign']);
} finally {
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($root);
}
