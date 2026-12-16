<?php

use Restaurant\Booking\CrmSyncService;
use Restaurant\Booking\ReservationValidator;
use Bitrix\Main\Entity\DataManager as Fixture;
use Restaurant\Booking\AdminReservationReadService as Admin;
use Restaurant\Booking\ReservationService;
use Restaurant\Booking\Repo\HallRepositoryTable as Hall;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Reservation;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable as Link;
use Restaurant\Booking\Repo\TableClosureRepositoryTable as ClosureTable;
use Restaurant\Booking\Repo\TableRepositoryTable as DiningTable;

if (PHP_SAPI !== 'cli') {
    exit;
}
if ((int)ini_get('zend.assertions') !== 1) {
    throw new LogicException('php -d zend.assertions=1 -d assert.exception=1 tests/reservationservices.php');
}
require __DIR__ . '/availabilityfixtures.php';
date_default_timezone_set('Asia/Yekaterinburg');

assert(ReservationService::parseVisitInterval('2090-05-01T23:10', '2090-05-02T00:10')[1]->format('H:i') === '00:10');
assert(ReservationService::DEFAULT_DURATION_MINUTES === 120);
assert(ReservationService::MAX_TABLES === 50);

assert(ReservationValidator::validateManualContact('', '', '2') === ['', '', 2]);
assert(ReservationValidator::comment('  text  ') === 'text');
assert(ReservationValidator::normalizeTableIds(['3', '1']) === [1, 3]);
$values = [
    'userId' => 17, 'hallId' => 1, 'tableIds' => ['3', '1'], 'name' => 'A', 'phone' => '12345678901',
    'guestCount' => '2', 'startValue' => '2090-05-01T19:00', 'durationMinutes' => 60,
    'source' => 'walk_in', 'comment' => ' text ',
];
$input = Restaurant\Booking\ReservationInput::fromPublic($values);
assert($input->source === Reservation::SOURCE_PUBLIC && $input->initialStatus() === Reservation::STATUS_NEW);
assert($input->tableIds === [1, 3] && $input->comment === 'text' && $input->visit->getDurationMinutes() === 60);
$manual = Restaurant\Booking\ReservationInput::fromManager(['phone' => '', 'tableIds' => []] + $values, 'phone');
assert($manual->userId === 0 && $manual->phone === '' && $manual->visit->getDurationMinutes() === 120);

$transitions = [
    Reservation::STATUS_NEW => [Reservation::STATUS_APPROVED, Reservation::STATUS_CANCELED,
        Reservation::STATUS_ARRIVED, Reservation::STATUS_FAILED],
    Reservation::STATUS_CANCELED => [],
    Reservation::STATUS_APPROVED => [Reservation::STATUS_ARRIVED, Reservation::STATUS_CANCELED,
        Reservation::STATUS_SUCCESS, Reservation::STATUS_FAILED],
    Reservation::STATUS_SUCCESS => [],
    Reservation::STATUS_FAILED => [],
    Reservation::STATUS_ARRIVED => [Reservation::STATUS_SUCCESS],
];
assert(array_keys(ReservationService::getStatuses()) === array_keys($transitions));
foreach ($transitions + [-1 => []] as $status => $allowed) {
    assert(ReservationService::getAllowedTransitions($status) === $allowed);
}
try {
    ReservationService::create(0, 0, [1, 1], '', 0, '', '', 0, '');
    assert(false);
} catch (InvalidArgumentException $error) {
    assert($error->reason() === 'TABLES_DUPLICATE');
}

function queryCount(callable $read): int
{
    Fixture::$queries = [];
    $read();
    return count(Fixture::$queries);
}

foreach ([
    fn() => Admin::listing(['sort' => 'bad']),
    fn() => Admin::detail(1),
    fn() => Admin::occupancy('invalid'),
    fn() => Admin::dashboard(8),
] as $invalid) {
    try {
        $invalid();
        assert(false);
    } catch (InvalidArgumentException $error) {
        assert(str_starts_with($error->getMessage(), 'RB_ADMIN_READ_'));
    }
}

assert(Admin::listing([]) === ['items' => [], 'total' => 0, 'page' => 1, 'pageSize' => 25]);
assert(Admin::halls() === []);
assert(Admin::workspace(null, '2090-05-01T19:04')['items'] === []);
assert(Admin::occupancy('2090-05-01T19:04')['halls'] === []);
assert(Admin::dashboard(7)['metrics']['total'] === 0);

$start = new DateTimeImmutable('2090-05-01 19:03:30');
$end = $start->modify('+2 hours');
Fixture::$records[Hall::class] = [['ID' => 1, 'NAME' => 'A', 'ACTIVE' => 'Y']];
foreach ([1, 2, 3, 4] as $id) {
    Fixture::$records[DiningTable::class][] = [
        'ID' => $id, 'HALL_ID' => 1, 'ACTIVE' => 'Y', 'NAME' => (string)$id, 'CAPACITY' => 4, 'CODE' => 'T' . $id,
    ];
}
$booking = [
    'ID' => 7, 'HALL_ID' => 1, 'STATUS' => Reservation::STATUS_NEW, 'USER_ID' => 0,
    'CONTACT_PHONE' => '', 'CONTACT_NAME' => '', 'SOURCE' => 'phone', 'GUEST_COUNT' => 2,
    'START_AT' => $start, 'END_AT' => $end, 'CREATED_AT' => $start, 'COMMENT_TEXT' => '',
    'ASSIGNMENT.TABLE_ID' => 1,
];
Fixture::$records[Reservation::class] = [$booking, ['ID' => 8, 'ASSIGNMENT.TABLE_ID' => null] + $booking];
foreach ([1, 2] as $id) {
    Fixture::$records[Link::class][] = [
        'TABLE_ID' => $id, 'RESERVATION_ID' => 7, 'RESERVATION.HALL_ID' => 1,
        'RESERVATION.STATUS' => Reservation::STATUS_NEW,
        'RESERVATION.START_AT' => $start, 'RESERVATION.END_AT' => $end,
    ];
}
Fixture::$records[ClosureTable::class] = [['TABLE_ID' => 3, 'START_AT' => $start, 'END_AT' => $end]];


assert(Admin::halls() === [['restaurantId' => 1, 'id' => 1, 'name' => 'A']]);
$list = Admin::listing([]);
assert(array_column($list['items'], 'id') === [7, 8]);
assert($list['items'][0] === Admin::detail(7));
assert(array_slice(CrmSyncService::$calls, -2) === [[7, 8], [7]]);
assert(array_column(Admin::availableTables(7, 1, true), 'id') === [1, 2, 4]);
assert(array_column(Admin::manualAvailableTables(1, '2090-05-01T19:04', 120, 'phone'), 'id') === [4]);
assert(Admin::occupancy('2090-05-01T19:04')['halls'][0]['busy'] === 2);
CrmSyncService::$calls = [];
$workspace = Admin::workspace(1, '2090-05-01T19:04');
assert(CrmSyncService::$calls === []);
assert(array_column($workspace['tables'], 'state') === ['busy', 'busy', 'closed', 'free']);
assert(count($workspace['timeline']['openSlots']) === 144);
assert(Admin::workspace(1, '2090-04-30T23:50')['tables'][0]['nextStart'] === $start->format('Y-m-d H:i'));
assert(Admin::workspace(1, '2090-05-01T19:03')['tables'][0]['state'] === 'free');
assert(Admin::workspace(1, '2090-05-01T21:03')['tables'][0]['state'] === 'busy');

$reads = [
    fn() => Admin::listing([]),
    fn() => Admin::detail(7),
    fn() => Admin::workspace(1, '2090-05-01T19:04'),
    fn() => Admin::occupancy('2090-05-01T19:04'),
    fn() => Admin::manualAvailableTables(1, '2090-05-01T19:04', 120, 'phone'),
    fn() => Admin::availableTables(7, 1, true),
    fn() => Admin::halls(),
    fn() => Admin::dashboard(7),
];
$counts = array_map('queryCount', $reads);
// Один дополнительный агрегат для ближайших визитов всех столов.
foreach ([3, 2, 10, 6, 5, 6, 2, 2] as $index => $limit) {
    assert($counts[$index] <= $limit);
}
for ($id = 9; $id <= 35; $id++) {
    Fixture::$records[Reservation::class][] = ['ID' => $id] + $booking;
}
assert(array_map('queryCount', $reads) === $counts);
assert(count(Admin::listing(['page' => 2])['items']) === 4);
assert(count(Admin::workspace(1, '2090-05-01T19:04')['items']) === 29);

$overnight = ['ID' => 80, 'START_AT' => $start->modify('-1 day'), 'END_AT' => $start] + $booking;
Fixture::$records[Reservation::class] = [$overnight];
assert(count(Admin::workspace(1, '2090-05-01T10:00')['items']) === 1);
assert(Admin::workspace(1, '2090-05-02T10:00')['items'] === []);

Fixture::$records[Reservation::class] = [];
foreach ([Reservation::STATUS_SUCCESS, Reservation::STATUS_CANCELED, Reservation::STATUS_NEW] as $i => $status) {
    Fixture::$records[Reservation::class][] = [
        'ID' => 20 + $i, 'STATUS' => $status, 'START_AT' => new DateTimeImmutable('today'),
    ] + $booking;
}
foreach ([7, 30] as $days) {
    $stats = Admin::dashboard($days);
    assert(count($stats['series']) === $days);
    assert($stats['metrics'] === ['total' => 3, 'guests' => 4, 'new' => 1, 'unassigned' => 1, 'canceled' => 1]);
}
echo "OK\n";
