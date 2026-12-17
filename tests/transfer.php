<?php

require dirname(__DIR__) . '/tools/transfer.php';

$db = new class {
    public bool $locked = false;
    public bool $conflict = true;
    public bool $failWrite = true;
    public array $moved = [];
    public array $columns = [];
    public string $version = '20';
    public function startTransaction() { assert(!$this->moved); }
    public function rollbackTransaction() { $this->moved = []; }
    public function commitTransaction() { assert(count($this->moved) === 7); }
    public function getTableFields($name) { return $this->columns[$name]; }
    public function queryExecute($sql)
    {
        assert($this->locked && str_starts_with($sql, 'UPDATE b_'));
        if ($this->failWrite && count($this->moved) === 3) {
            throw new RuntimeException('INTERRUPTED');
        }
        $this->moved[explode(' ', $sql)[1]] = true;
    }
    public function lock($name, $seconds) { return $this->locked = true; }
    public function unlock($name) { $this->locked = false; }
    public function isTableExists($name) { return $name !== 'booking_rkeeper' || isset($this->columns[$name]); }
    public function query($sql)
    {
        assert(str_starts_with($sql, 'SELECT '));
        preg_match('/FROM (b_\w+)/', $sql, $match);
        $rows = [['MID' => isset($this->moved[$match[1] ?? '']) ? 'truepiero.booking' : 'restaurant.booking', 'CNT' => 1]];
        if (str_starts_with($sql, 'SELECT VALUE')) {
            $rows = [['VALUE' => $this->version]];
        } elseif (str_starts_with($sql, 'SELECT ENGINE')) {
            $rows = [['ENGINE' => 'InnoDB']];
        } elseif (str_starts_with($sql, 'SELECT CODE')) {
            $rows = [];
        }
        if (str_contains($sql, 'FROM b_option_site') && $this->conflict) {
            $rows[] = ['MID' => 'truepiero.booking', 'CNT' => 1];
        }
        return new class($rows) {
            public function __construct(private array $rows) {}
            public function fetch() { return array_shift($this->rows); }
        };
    }
};
$transfer = new BookingTransfer($db, __DIR__);
foreach ([true, false] as $apply) {
    try {
        $transfer->run($apply);
        throw new LogicException('Expected conflict');
    } catch (RuntimeException $error) {
        assert($error->getMessage() === 'TARGET_CONFLICT');
        assert(!$db->locked);
    }
}
foreach ([[0, 0], [1, 1], [1, 0], [0, 1]] as [$old, $new]) {
    try {
        $id = BookingTransfer::source(['b_module' => ['restaurant.booking' => $old, 'truepiero.booking' => $new]]);
        assert($old + $new === 1 && $id === ($old ? 'restaurant.booking' : 'truepiero.booking'));
    } catch (RuntimeException $error) {
        assert($old === $new && $error->getMessage() === 'REGISTRATION');
    }
}

$root = sys_get_temp_dir() . '/rb-transfer-' . bin2hex(random_bytes(6));
$new = $root . '/bitrix/modules/truepiero.booking';
$old = $root . '/local/modules/restaurant.booking';
$wrapper = $root . '/bitrix/admin/booking_hostess.php';
$db->conflict = false;
try {
    foreach (['install/admin', 'install/db/mysql', 'install/components/table.booking',
        'include/js', 'include/css', 'lib/integrations/amocrm'] as $directory) {
        mkdir($new . '/' . $directory, 0755, true);
    }
    mkdir($old . '/install/admin', 0755, true);
    mkdir(dirname($wrapper));
    foreach (['install/files.php', 'install/db/mysql/install.sql', 'lib/integrations/amocrm/connection.php'] as $file) {
        copy(dirname(__DIR__) . '/' . $file, $new . '/' . $file);
    }
    foreach (file($new . '/install/db/mysql/install.sql', FILE_SKIP_EMPTY_LINES) as $line) {
        preg_match_all('/\b[A-Z_]+\b/', $line, $fields);
        $db->columns[explode(' ', $line)[2]] = array_fill_keys($fields[0], true);
    }
    file_put_contents($wrapper, 'old');
    copy($wrapper, $old . '/install/admin/booking_hostess.php');
    file_put_contents($new . '/install/admin/booking_hostess.php', 'new');
    file_put_contents($new . '/include/js/tool.js', 'script');
    $transfer = new BookingTransfer($db, $root);
    assert($transfer->run(false)['status'] === 'preflight');
    foreach (['22', '21'] as $version) {
        $db->version = $version;
        try {
            $transfer->run(false);
            throw new LogicException('Expected unknown schema rejection');
        } catch (RuntimeException $error) {
            assert($error->getMessage() === 'SCHEMA_VERSION');
        }
    }
    $db->columns['booking_rkeeper'] = array_fill_keys(['CODE', 'PAYLOAD', 'SNAPSHOT'], true);
    assert($transfer->run(false)['status'] === 'preflight');
    assert(!$db->moved && file_get_contents($wrapper) === 'old');
    try {
        $transfer->run(true);
        throw new LogicException('Expected rollback');
    } catch (RuntimeException $error) {
        assert($error->getMessage() === 'INTERRUPTED');
        assert(!$db->moved && file_get_contents($wrapper) === 'old');
        assert(!is_file($root . '/local/js/truepiero.booking/tool.js'));
    }
    $db->failWrite = false;
    assert($transfer->run(true)['status'] === 'transferred-clear-cache-before-restart');
    assert(file_get_contents($wrapper) === 'new');
    assert($transfer->run(true)['status'] === 'already-transferred');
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
