<?php

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Entity\DataManager as Fixture;
use Restaurant\Booking\AvailabilityLocks;
use Restaurant\Booking\BookingConflictException;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\ReservationRepositoryTable;

if (PHP_SAPI !== 'cli' || (int)ini_get('zend.assertions') !== 1) {
    exit(1);
}
require __DIR__ . '/availabilityfixtures.php';

$token = $argv[1] ?? bin2hex(random_bytes(12));
if (!preg_match('/^[a-f0-9]{24}$/D', $token)) {
    exit(1);
}
$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'booking-locks-' . $token;
Option::$parallel = true;
Fixture::$records[HallRepositoryTable::class] = [['ID' => 1], ['ID' => 2]];
Fixture::$records[ReservationRepositoryTable::class] = [['ID' => 11, 'HALL_ID' => 1], ['ID' => 22, 'HALL_ID' => 2]];

// Неблокирующая попытка позволяет проверить конкуренцию без ожидания по таймеру.
Application::$connection = new class($dir) {
    private array $files = [];

    public function __construct(private string $dir) {}

    public function lock(string $name, int $timeout): bool
    {
        $file = fopen($this->dir . DIRECTORY_SEPARATOR . $name, 'c+');
        if (!flock($file, LOCK_EX | LOCK_NB)) {
            fclose($file);
            return false;
        }
        $this->files[$name] = $file;
        return true;
    }

    public function unlock(string $name): void
    {
        fclose($this->files[$name]);
        unset($this->files[$name]);
    }
};

if (isset($argv[1])) {
    while ($line = fgets(STDIN)) {
        [$hall, $visit, $request] = json_decode($line, true);
        try {
            $locks = $hall === null ? AvailabilityLocks::catalog() : AvailabilityLocks::acquire($hall, $visit, $request);
            $locks->release();
            echo "ok\n";
        } catch (BookingConflictException $error) {
            echo "busy\n";
        }
    }
    exit;
}

if (!mkdir($dir, 0700)) {
    exit(1);
}
$worker = proc_open([PHP_BINARY, '-d', 'zend.assertions=1', __FILE__, $token],
    [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
$probe = static function (?int $hall, int $visit = 0, int $request = 0) use ($pipes): string {
    fwrite($pipes[0], json_encode([$hall, $visit, $request]) . "\n");
    return trim(fgets($pipes[1]));
};
try {
    $locks = AvailabilityLocks::acquire(1, 0, 7);
    assert($probe(1) === 'busy');
    assert($probe(2) === 'ok');
    assert($probe(2, 0, 7) === 'busy');
    assert($probe(null) === 'busy');
    $locks->release();

    $locks = AvailabilityLocks::acquire(2, 11);
    assert($probe(1, 22) === 'busy');
    $locks->release();
    assert($probe(1, 22) === 'ok');

    $locks = AvailabilityLocks::catalog();
    assert($probe(0) === 'busy' && $probe(2) === 'busy');
    $locks->release();
    assert($probe(null) === 'ok');
} finally {
    fclose($pipes[0]);
    fclose($pipes[1]);
    $exitCode = proc_close($worker);
    foreach (glob($dir . DIRECTORY_SEPARATOR . 'restaurant_booking_*') as $file) {
        unlink($file);
    }
    rmdir($dir);
}
assert($exitCode === 0);
echo "OK\n";
