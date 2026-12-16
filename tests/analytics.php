<?php
use Bitrix\Main\Entity\DataManager as Fixture;
use Restaurant\Booking\AnalyticsPeriod;
use Restaurant\Booking\BookingAnalytics;
use Restaurant\Booking\ReservationService;
use Restaurant\Booking\ReservationSyncService;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Visit;
use Restaurant\Booking\Repo\WaitlistRepositoryTable as Queue;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable as Assignment;
use Restaurant\Booking\Repo\HallRepositoryTable as Hall;

if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/availabilityfixtures.php';
require __DIR__ . '/../lib/services/placement.php';
foreach (['analyticsperiod', 'analyticsmetrics', 'bookinganalytics'] as $name) {
    require __DIR__ . '/../lib/services/' . $name . '.php';
}
date_default_timezone_set('Asia/Yekaterinburg');
$zone = new DateTimeZone(date_default_timezone_get());
$period = new AnalyticsPeriod('2024-03-01', '2024-03-07', $zone);
assert($period->previous()->describe()['from'] === '2024-02-23');
$service = new BookingAnalytics();
$params = ['from' => '2024-01-01', 'to' => '2024-01-14', 'compare' => 'previous'];
foreach ([['from' => '2024-02-31'], ['hall' => 999], ['mode' => 'invalid'], ['to' => '2023-12-01']] as $invalid) {
    try {
        $service->report($invalid + $params);
        assert(false);
    } catch (InvalidArgumentException $expected) {
        assert($expected->getMessage() !== '');
    }
}
Fixture::$records[Hall::class] = [['ID' => 1, 'NAME' => '=1+2']];
$make = static function ($id, $start, $status = Visit::STATUS_SUCCESS) {
    $time = new DateTimeImmutable($start);
    return [
        'ID' => $id, 'HALL_ID' => 1, 'STATUS' => $status, 'START_AT' => $time,
        'END_AT' => $time->modify('+60 minutes'), 'GUEST_COUNT' => 2,
        'ARRIVED_AT' => null, 'COMPLETED_AT' => null, 'USER_ID' => null, 'CONTACT_PHONE' => '',
    ];
};
$rows = [
    ['CONTACT_PHONE' => '8 (999) 100-00-00', 'HALL_ID' => 2] + $make(1, '2023-12-01'),
    ['CONTACT_PHONE' => '+79991000000'] + $make(2, '2024-01-01 19:30'),
    ['GUEST_COUNT' => 6, 'END_AT' => new DateTimeImmutable('2024-01-02 20:00'),
        'ARRIVED_AT' => new DateTimeImmutable('2024-01-02 18:05'),
        'COMPLETED_AT' => new DateTimeImmutable('2024-01-02 19:25')] + $make(3, '2024-01-02 18:00'),
];
Fixture::$records[Visit::class] = $rows;
Fixture::$records[Assignment::class] = [
    ['RESERVATION_ID' => 2, 'TABLE_ID' => 1], ['RESERVATION_ID' => 2, 'TABLE_ID' => 2],
];
for ($i = 0; $i < 4; $i++) {
    Fixture::$records[Queue::class][] = ['CREATED_AT' => new DateTimeImmutable('2024-01-02'),
        'STATUS' => $i ? Queue::STATUS_WAITING : Queue::STATUS_BOOKED, 'RESERVATION_ID' => $i ? null : 3];
}
Fixture::$records[Visit::class][0]['RESTAURANT_ID'] = 2;
$restricted = (new BookingAnalytics(0, [1]))->report($params);
$restrictedMetrics = array_column($restricted['metrics'], 'values', 'key');
assert($restrictedMetrics['RETURNING'][0] === 0.0);
assert($restrictedMetrics['PARTY'][0] === 4.0);
Fixture::$records[Visit::class] = $rows;
$report = $service->report($params);
$metrics = array_column($report['metrics'], 'values', 'key');
assert($metrics['DURATION'][0] === 90.0 && $metrics['PARTY'][0] === 4.0);
assert($metrics['RETURNING'][0] === 1.0 && $metrics['CONVERSION'][0] === 25.0);
assert($metrics['VISITS'][3] === null && $metrics['FAIL_RATE'][1] === null);
assert($report['periods'][0]['heat'][0][19] === 30.0 && count($report['tables']) === 2);
assert($report['ranking'][0]['values'][0] === 2 && !str_contains(json_encode($report), '9991000000'));
$actual = $service->report(['mode' => 'actual'] + $params);
assert(array_column($actual['metrics'], 'values', 'key')['DURATION'][0] === 80.0);
$stats = new Restaurant\Booking\AnalyticsMetrics(new AnalyticsPeriod('2024-01-01', '2024-01-14', $zone), false, 0, time());
$stats->visit(strtotime('2023-12-31 23:40'), strtotime('2024-01-01 00:30'), 2, 1, [1]);
$stats->visit(strtotime('2024-01-01 00:20'), strtotime('2024-01-01 00:30'), 2, 1, [1]);
assert($stats->result()['heat'][0][0] === 15.0);
for ($i = 4; $i <= 11; $i++) {
    $status = $i <= 5 ? Visit::STATUS_CANCELED : ($i === 6 ? Visit::STATUS_FAILED : Visit::STATUS_SUCCESS);
    Fixture::$records[Visit::class][] = ['USER_ID' => $i >= 10 ? 7 : null] + $make($i, "2024-01-$i", $status);
}
$more = array_column($service->report(['hall' => 1] + $params, false)['metrics'], 'values', 'key');
assert($more['RETURNING'][0] === 2.0 && $more['FAIL_RATE'][0] === 10.0 && $more['CANCEL_RATE'][0] === 20.0);

Fixture::$records[Visit::class] = [$make(12, '2024-01-10', Visit::STATUS_NEW), $make(13, '2024-01-10', Visit::STATUS_APPROVED)];
Bitrix\Main\Application::$connection = new class {
    public function lock($name, $timeout): bool { return false; }
};
try {
    ReservationService::changeStatus(12, Visit::STATUS_ARRIVED);
    assert(false);
} catch (Restaurant\Booking\BookingConflictException $expected) {
    assert(Fixture::$records[Visit::class][0]['ARRIVED_AT'] === null);
    assert(!ReservationSyncService::$calls);
} finally {
    Bitrix\Main\Application::$connection = null;
}
ReservationService::changeStatus(12, Visit::STATUS_ARRIVED);
$arrived = Fixture::$records[Visit::class][0]['ARRIVED_AT'];
try {
    ReservationService::changeStatus(12, Visit::STATUS_ARRIVED);
    assert(false);
} catch (Restaurant\Booking\BookingConflictException $expected) {
    assert(Fixture::$records[Visit::class][0]['ARRIVED_AT'] === $arrived);
}
ReservationService::changeStatus(12, Visit::STATUS_SUCCESS);
ReservationService::changeStatus(13, Visit::STATUS_SUCCESS);
assert(Fixture::$records[Visit::class][1]['ARRIVED_AT'] === null);
assert($arrived && Fixture::$records[Visit::class][0]['COMPLETED_AT']);
assert(ReservationSyncService::$calls === [12, 12, 13]);
assert(Fixture::$records[Visit::class][0]['START_AT']->format('Y-m-d') === '2024-01-10');

$file = tempnam(sys_get_temp_dir(), 'analytics-lock-');
try {
    Fixture::$records[Hall::class][0]['ACTIVE'] = 'Y';
    Fixture::$records[Restaurant\Booking\Repo\TableRepositoryTable::class] = [
        ['ID' => 4, 'HALL_ID' => 1, 'ACTIVE' => 'Y', 'NAME' => '4', 'CODE' => 't4', 'CAPACITY' => 4],
    ];
    Fixture::$records[Assignment::class] = [];
    $before = Fixture::$records;
    Bitrix\Main\Application::$connection = new class($file) extends Bitrix\Main\TestConnection {
        public function commitTransaction(): void { throw new RuntimeException('commit'); }
    };
    try {
        ReservationService::createManual('walk_in', 1, [4], '', 60, '', '', 2, '');
        assert(false);
    } catch (RuntimeException $error) {
        assert($error->getMessage() === 'commit' && $before === Fixture::$records);
        assert(ReservationSyncService::$calls === [12, 12, 13]);
    }
    Bitrix\Main\Application::$connection = new Bitrix\Main\TestConnection($file);
    ReservationService::createManual('walk_in', 1, [4], '', 60, '', '', 2, '');
    $walkIn = Fixture::$records[Visit::class][2];
    assert($walkIn['STATUS'] === Visit::STATUS_ARRIVED && $walkIn['ARRIVED_AT']);
    assert(ReservationSyncService::$calls === [12, 12, 13, 99]);
} finally {
    Bitrix\Main\Application::$connection = null;
    unlink($file);
}

require __DIR__ . '/../lib/services/analyticsworkbook.php';
$workbook = new Restaurant\Booking\AnalyticsWorkbook();
$keys = [];
foreach (['ru', 'en'] as $lang) {
    $MESS = [];
    require __DIR__ . "/../lang/$lang/lib/services/bookinganalytics.php";
    $messages = [];
    foreach ($MESS as $key => $value) {
        $messages[substr($key, strlen('RB_ANALYTICS_'))] = $value;
    }
    assert(!$keys || $keys === array_keys($messages));
    $keys = array_keys($messages);
    if (!class_exists(ZipArchive::class) || !class_exists(XMLWriter::class)) {
        try {
            $workbook->build($report, $messages);
            assert(false);
        } catch (RuntimeException $error) {
            assert($error->getMessage() === 'XLSX_UNAVAILABLE');
        }
        continue;
    }
    $empty = $service->report(['from' => '2021-01-01', 'to' => '2021-01-02']);
    foreach (['sample' => $report, 'empty' => $empty] as $kind => $data) {
        $path = tempnam(sys_get_temp_dir(), 'analytics-test-');
        try {
            file_put_contents($path, $workbook->build($data, $messages));
            $zip = new ZipArchive();
            assert($zip->open($path) === true);
            $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
            assert($kind === 'empty' || str_contains($sheet, '<v>90</v>'));
            assert(!str_contains($sheet, '9991000000'));
            $ranks = $zip->getFromName('xl/worksheets/sheet3.xml');
            assert(str_contains($ranks, '<t>=1+2</t>') && !str_contains($ranks, '<f>'));
            $zip->close();
            if (getenv('RB_EXCEL_TEST_DIR')) {
                copy($path, getenv('RB_EXCEL_TEST_DIR') . "/$lang-$kind.xlsx");
            }
        } finally {
            unlink($path);
        }
    }
}

Fixture::$queries = [];
Fixture::$records[Visit::class] = [];
Fixture::$records[Assignment::class] = [];
for ($id = 1; $id <= 5000; $id++) {
    Fixture::$records[Visit::class][] = $make($id, '2024-01-03 15:00');
    Fixture::$records[Assignment::class][] = ['RESERVATION_ID' => $id, 'TABLE_ID' => 1 + $id % 10];
}
$started = microtime(true);
$bulk = $service->report(['compare' => 'none'] + $params, false);
assert($bulk['metrics'][0]['values'][0] === 5000.0);
assert(count(Fixture::$queries) < 100);
if (getenv('RB_ANALYTICS_PROFILE')) {
    printf("%d queries, %.2f MB peak, %.2f s\n", count(Fixture::$queries), memory_get_peak_usage(true) / 1048576, microtime(true) - $started);
}
Fixture::$records[Restaurant\Booking\Repo\RestaurantTable::class] = [
    ['ID' => 1, 'NAME' => 'A', 'ADDRESS' => '1', 'TIMEZONE' => 'UTC'],
    ['ID' => 2, 'NAME' => 'A', 'ADDRESS' => '2', 'TIMEZONE' => 'Asia/Yekaterinburg'],
];
Fixture::$records[Hall::class] = [
    ['ID' => 1, 'NAME' => 'B', 'RESTAURANT_ID' => 1],
    ['ID' => 2, 'NAME' => 'B', 'RESTAURANT_ID' => 2],
];
Fixture::$records[Visit::class] = [
    ['RESTAURANT_ID' => 1, 'USER_ID' => 3] + $make(1, '2024-01-02'),
    ['RESTAURANT_ID' => 2, 'USER_ID' => 3, 'GUEST_COUNT' => 8, 'HALL_ID' => 2] + $make(2, '2024-01-03'),
];
Fixture::$records[Queue::class] = [];
Fixture::$records[Assignment::class] = [];
foreach ([0 => 5, 1 => 2, 2 => 8] as $owner => $size) {
    $data = (new BookingAnalytics($owner))->report($params, false);
    $values = array_column($data['metrics'], 'values', 'key');
    assert($values['PARTY'][0] === (float)$size);
    assert($values['RETURNING'][0] === ($owner ? 0.0 : 1.0));
    assert(count(array_unique(array_column($data['ranking'], 'name'))) === ($owner ? 1 : 2));
}
