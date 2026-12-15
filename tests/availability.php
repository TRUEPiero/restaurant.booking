<?php

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Restaurant\Booking\Repo\IikoIntervalTable as ExternalInterval;
use Bitrix\Main\TestConnection;
use Bitrix\Main\Entity\DataManager as Fixture;
use Restaurant\Booking\AdminReservationReadService as Admin;
use Restaurant\Booking\BookingSettings;
use Restaurant\Booking\ReservationService;
use Restaurant\Booking\ReservationSyncService;
use Restaurant\Booking\ManagerNotificationService;
use Restaurant\Booking\ReservationAvailabilityService;
use Restaurant\Booking\ReservationInterval;
use Restaurant\Booking\WaitlistService;
use Restaurant\Booking\Repo\HallRepositoryTable as Hall;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Reservation;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable as Link;
use Restaurant\Booking\Repo\TableClosureRepositoryTable as ClosureTable;
use Restaurant\Booking\Repo\TableRepositoryTable as DiningTable;

if (PHP_SAPI !== 'cli') {
    exit;
}
if ((int)ini_get('zend.assertions') !== 1) {
    throw new LogicException('php -d zend.assertions=1 -d assert.exception=1 tests/availability.php');
}
require __DIR__ . '/availabilityfixtures.php';
require __DIR__ . '/../lib/services/placement.php';
function bitrix_sessid(): string { return 'fixture'; }
date_default_timezone_set('Asia/Yekaterinburg');

$start = new DateTimeImmutable('2090-05-01 19:03');
$end = $start->modify('+2 hours');
$visit = ReservationInterval::fromDuration($start, 120);
assert($visit->getDurationMinutes() === 120 && $visit->getEnd() == $end);
assert($visit->contains($start) && !$visit->contains($end));
$adjacent = ReservationInterval::fromDuration($end, 30);
assert(!$visit->overlaps($adjacent) && !$adjacent->overlaps($visit));
$partial = ReservationInterval::fromDuration($end->modify('-1 second'), 30);
assert($visit->overlaps($partial) && $partial->overlaps($visit));
assert($visit->overlaps(ReservationInterval::fromDuration($start->modify('+5 minutes'), 10)));
foreach ([0, -1] as $minutes) {
    try {
        ReservationInterval::fromDuration($start, $minutes);
        assert(false);
    } catch (InvalidArgumentException $error) {
        assert($minutes <= 0);
    }
}

Fixture::$records[Hall::class] = [['ID' => 1, 'NAME' => 'A', 'ACTIVE' => 'Y']];
foreach ([1, 2, 3, 4] as $id) {
    Fixture::$records[DiningTable::class][] = [
        'ID' => $id, 'HALL_ID' => 1, 'ACTIVE' => 'Y', 'NAME' => (string)$id, 'CAPACITY' => 4,
    ];
}
$booking = [
    'ID' => 7, 'HALL_ID' => 1, 'STATUS' => Reservation::STATUS_NEW, 'USER_ID' => 0,
    'CONTACT_PHONE' => '', 'CONTACT_NAME' => '', 'SOURCE' => 'phone', 'GUEST_COUNT' => 2,
    'START_AT' => $start, 'END_AT' => $end, 'CREATED_AT' => $start, 'COMMENT_TEXT' => '',
    'ASSIGNMENT.TABLE_ID' => 1,
];
$validate = new ReflectionMethod(ReservationService::class, 'validateTables');
$validate->invoke(null, 1, [1], 6);
try {
    $validate->invoke(null, 1, [1], 6, true);
    assert(false);
} catch (DomainException $error) {
    assert($error->reason() === 'CAPACITY_MISMATCH');
}
Fixture::$records[DiningTable::class][0]['JOIN_IDS'] = '[2]';
$validate->invoke(null, 1, [2, 1], 6, true, 1);
try {
    $validate->invoke(null, 1, [1, 3], 6, true, 1);
    assert(false);
} catch (InvalidArgumentException $error) {
    assert($error->reason() === 'TABLE_UNAVAILABLE');
}
Fixture::$records[Reservation::class] = [$booking, ['ID' => 8, 'ASSIGNMENT.TABLE_ID' => null] + $booking];
foreach ([1, 2] as $id) {
    Fixture::$records[Link::class][] = [
        'TABLE_ID' => $id, 'RESERVATION_ID' => 7, 'RESERVATION.HALL_ID' => 1,
        'RESERVATION.STATUS' => Reservation::STATUS_NEW,
        'RESERVATION.START_AT' => $start, 'RESERVATION.END_AT' => $end,
    ];
}
Fixture::$records[ClosureTable::class] = [['TABLE_ID' => 3, 'START_AT' => $start, 'END_AT' => $end]];

foreach ([[1, []], [0, [1, 2]]] as [$hall, $ids]) {
    try {
        Restaurant\Booking\PlacementService::confirm($hall, $ids, '');
        assert(false);
    } catch (DomainException $error) {
        assert($error->getMessage() === 'RB_PLACEMENT_WARNING');
    }
    $token = Restaurant\Booking\PlacementService::confirmation();
    Restaurant\Booking\PlacementService::confirm($hall, $ids, $token);
    $source = $hall ? Reservation::class : Link::class;
    $field = $hall ? 'ID' : 'RESERVATION_ID';
    Fixture::$records[$source][] = [$field => 99] + Fixture::$records[$source][0];
    try {
        Restaurant\Booking\PlacementService::confirm($hall, $ids, $token);
        assert(false);
    } catch (DomainException $error) {
        assert(Restaurant\Booking\PlacementService::confirmation() !== $token);
    }
    array_pop(Fixture::$records[$source]);
}

assert(ReservationService::busyTableIds(1, $end) === []);
assert(ReservationService::busyTableIds(1, $start->modify('-30 minutes'), 30) === []);
assert(ReservationService::busyTableIds(1, $start->modify('-30 minutes'), 120) === [1, 2]);
assert(ReservationService::busyTableIds(1, $start->modify('+1 minute'), 30) === [1, 2]);
assert(ReservationService::busyTableIntervals(1, $start)[1] === [
    ['start_at' => '2090-05-01T19:03', 'end_at' => '2090-05-01T21:03'],
]);
$range = new ReservationInterval($start->setTime(0, 0), $start->modify('+2 days')->setTime(0, 0));
$service = new ReservationAvailabilityService($range);
Fixture::$queries = [];
$public = $service->hallAvailability(1, $visit);
assert($public['busy_table_ids'] === [1, 2] && $public['closed_table_ids'] === [3]);
assert((array)$public['closed_table_intervals'] === [3 => [
    ['start_at' => '2090-05-01T19:03', 'end_at' => '2090-05-01T21:03'],
]]);
assert(count(Fixture::$queries) === 3);
assert($service->hallAvailability(1, $adjacent)['busy_table_ids'] === []);
assert($service->hallAvailability(1, null)['closed_table_ids'] === []);
assert(json_encode($service->hallAvailability(2, null)['busy_table_intervals']) === '{}');
Fixture::$queries = [];
assert(Admin::manualAvailableTables(1, '2090-05-01T19:03', 120, 'phone') === [
    ['id' => 4, 'name' => '4', 'capacity' => 4],
]);
assert(count(Fixture::$queries) === 4);
assert(array_column(Admin::availableTables(7, 1, true), 'id') === [1, 2, 4]);
assert(array_column(Admin::availableTables(8, 1), 'id') === [4]);
$hall = Admin::occupancy('2090-05-01T19:03')['halls'][0];
assert([$hall['busy'], $hall['closed'], $hall['free'], $hall['unassigned']] === [2, 1, 1, 1]);
assert(Admin::occupancy('2090-05-01T21:03')['halls'][0]['free'] === 4);

$suggest = new ReflectionMethod(WaitlistService::class, 'suggestions');
$request = ['REQUESTED_AT' => $start, 'END_AT' => $end, 'HALL_ID' => 1, 'GUEST_COUNT' => 3];
Fixture::$queries = [];
assert($suggest->invoke(null, 1, [
    ['ID' => 9] + $request, ['ID' => 5, 'GUEST_COUNT' => 8] + $request, ['ID' => 4] + $request,
]) === [4 => [9, 4]]);
assert(count(Fixture::$queries) === 3);

Option::$external = true;
Fixture::$records[ExternalInterval::class] = [[
    'TABLE_ID' => 4, 'TABLE.HALL_ID' => 1, 'START_AT' => $start, 'END_AT' => $end,
]];
assert($service->hallAvailability(1, $visit)['busy_table_ids'] === [1, 2, 4]);
assert($service->hallAvailability(1, $adjacent)['busy_table_ids'] === []);
assert($service->hallAvailability(2, $visit)['busy_table_ids'] === []);
assert(Admin::manualAvailableTables(1, '2090-05-01T19:03', 120, 'phone') === []);
assert(array_column(Admin::availableTables(7, 1, true), 'id') === [1, 2]);
assert(Admin::occupancy('2090-05-01T19:03')['halls'][0]['busy'] === 3);
assert(Admin::occupancy('2090-05-01T21:03')['halls'][0]['free'] === 4);
assert($suggest->invoke(null, 1, [['ID' => 9] + $request]) === []);
assert(isset($service->blockedIntervals([4])[4]));
$workspace = new Restaurant\Booking\HostessWorkspaceService(new Restaurant\Booking\ReservationReadService());
$timeline = new ReflectionMethod($workspace, 'timeline');
$entries = $timeline->invoke($workspace, $start->setTime(0, 0), [], [4], true)['visits'];
assert(count($entries) === 1 && $entries[0]['external'] && $entries[0]['id'] === null);
assert($entries[0]['end'] === '2090-05-01T21:03');
try {
    $assertFree = new ReflectionMethod(ReservationService::class, 'assertTablesAvailable');
    $assertFree->invoke(null, $visit, 1, [4]);
    assert(false);
} catch (DomainException $error) {
    assert($error->reason() === 'TABLE_OCCUPIED');
}
Option::$external = false;

$night = ['ALL_DAY' => 'N', 'OPEN_TIME' => '18:00', 'CLOSE_TIME' => '02:00'];
$close = new DateTimeImmutable('2090-05-02 02:00');
assert(BookingSettings::isOpenInterval($start, $close, $night));
assert(!BookingSettings::isOpenInterval($start, $close->modify('+1 minute'), $night));
$night['CLOSED_WEEKDAYS'] = [(int)$close->format('N')];
assert(!BookingSettings::isOpenInterval($start, $close, $night));
$night['DATE_EXCEPTIONS'] = [['DATE' => '2090-05-02', 'MODE' => 'all_day']];
assert(BookingSettings::isOpenInterval($start, $close, $night));

$runId = $argv[1] ?? bin2hex(random_bytes(12));
if (!preg_match('/^[a-f0-9]{24}$/D', $runId)) {
    throw new InvalidArgumentException();
}
$file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'booking-' . $runId . '.json';
if (isset($argv[1])) {
    Application::$connection = new TestConnection($file);
    echo "ready\n";
    fgets(STDIN);
    Option::$external = true;
    try {
        ReservationService::createManual('phone', 1, [4], '2090-05-01T19:03', 120, '', '', 2, '');
        assert(false);
    } catch (DomainException $error) {
        assert($error->reason() === 'TABLE_OCCUPIED');
        assert(!ReservationSyncService::$calls && !ManagerNotificationService::$calls);
    }
    Option::$external = false;
    try {
        ReservationService::createManual('phone', 1, [4], '2090-05-01T19:03', 120, '', '', 2, '');
        assert(ReservationSyncService::$calls === [99] && ManagerNotificationService::$calls === [99]);
        echo "created\n";
    } catch (DomainException $error) {
        assert($error->reason() === 'TABLE_OCCUPIED');
        assert(!ReservationSyncService::$calls && !ManagerNotificationService::$calls);
        echo "occupied\n";
    }
    assert(Application::$connection->locks === []);
    exit;
}

fclose(fopen($file, 'x'));
try {
    Application::$connection = new TestConnection($file);
    $links = Fixture::$records[Link::class];
    assert(in_array(4, array_column(Admin::availableTables(7, 1, true), 'id'), true));
    Fixture::$records[ClosureTable::class][] = ['TABLE_ID' => 4, 'START_AT' => $start, 'END_AT' => $end];
    try {
        ReservationService::assignTables(7, 1, [4], true);
        assert(false);
    } catch (DomainException $error) {
        assert($error->reason() === 'TABLE_CLOSED');
    }
    assert(Fixture::$records[Link::class] === $links && Application::$connection->locks === []);
    Application::$connection = null;

    $workers = [];
    for ($i = 0; $i < 2; $i++) {
        $command = [PHP_BINARY, '-d', 'zend.assertions=1', '-d', 'assert.exception=1', __FILE__, $runId];
        $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
        assert(trim(fgets($pipes[1])) === 'ready');
        $workers[] = [$process, $pipes];
    }
    foreach ($workers as [$process, $pipes]) {
        fwrite($pipes[0], "start\n");
        fclose($pipes[0]);
    }
    $results = [];
    foreach ($workers as [$process, $pipes]) {
        $results[] = trim(stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        assert(proc_close($process) === 0);
    }
    sort($results);
    assert($results === ['created', 'occupied']);
    assert(json_decode(file_get_contents($file), true) === [4]);
} finally {
    Application::$connection = null;
    unlink($file);
}
\Bitrix\Main\Config\Option::$parallel = true;
$db = Application::$connection = new class {
    public array $keys = [];
    public string $blocked = '';
    public function lock($key, $timeout): bool
    {
        if ($key === $this->blocked) {
            return false;
        }
        assert(!in_array($key, $this->keys, true));
        $this->keys[] = $key;
        return true;
    }

    public function unlock($key): void
    {
        assert(in_array($key, $this->keys, true));
        $this->keys = array_values(array_diff($this->keys, [$key]));
    }
};
Fixture::$records[\Restaurant\Booking\Repo\HallRepositoryTable::class] = [['ID' => 3], ['ID' => 1]];
Fixture::$records[\Restaurant\Booking\Repo\ReservationRepositoryTable::class] = [['ID' => 9, 'HALL_ID' => 3]];
$keys = ['restaurant_booking_hall_1', 'restaurant_booking_hall_3'];
$locks = \Restaurant\Booking\AvailabilityLocks::acquire(1, 9);
assert($db->keys === [...$keys, 'restaurant_booking_reservation_9']);
assert($locks->elapsedMs() >= 0);
$locks->release();
$locks = \Restaurant\Booking\AvailabilityLocks::catalog();
assert($db->keys === [\Restaurant\Booking\AvailabilityService::LOCK_NAME, 'restaurant_booking_hall_0', ...$keys]);
$locks->release();
$db->blocked = 'restaurant_booking_waitlist_7';
try {
    \Restaurant\Booking\AvailabilityLocks::acquire(1, 0, 7);
    assert(false);
} catch (\Restaurant\Booking\BookingConflictException $error) {
    assert($db->keys === []);
}
echo "OK\n";
