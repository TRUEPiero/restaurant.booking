<?php

use Bitrix\Main\Entity\DataManager as Fixture;
use Restaurant\Booking\Repo\TableRepositoryTable;
use Restaurant\Booking\Repo\TableClosureRepositoryTable;
use Restaurant\Booking\Repo\ReservationRepositoryTable;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable;
use Bitrix\Main\Localization\Loc;
use Restaurant\Booking\PublicBookingError;
use Restaurant\Booking\BookingConflictException;
use Restaurant\Booking\BookingFailure;
use Restaurant\Booking\BookingValidationException;
use Restaurant\Booking\ReservationService;
use Restaurant\Booking\BookingSettings;
use Restaurant\Booking\WaitlistService;

if (PHP_SAPI !== 'cli') {
    exit;
}
if ((int)ini_get('zend.assertions') !== 1) {
    throw new LogicException('php -d zend.assertions=1 -d assert.exception=1 tests/bookingerrors.php');
}

require __DIR__ . '/availabilityfixtures.php';
require __DIR__ . '/../lib/publicbookingerror.php';

$validation = new BookingValidationException(BookingFailure::INVALID_PHONE, null);
assert($validation instanceof InvalidArgumentException && $validation->getMessage() === '');
$conflict = new BookingConflictException(BookingFailure::TABLE_CLOSED, 'admin');
assert($conflict instanceof DomainException && $conflict->getMessage() === 'admin');
assert($conflict->reason() === 'TABLE_CLOSED');

function expectReason(string $expected, callable $operation): void
{
    try {
        $operation();
    } catch (BookingFailure $error) {
        assert($error->reason() === $expected);
        return;
    }
    throw new LogicException($expected);
}

$time = '2090-05-01T19:00';
$start = new DateTimeImmutable($time);
$end = $start->modify('+2 hours');
expectReason('START_REQUIRED', fn() => ReservationService::parseStart(''));
expectReason('START_IN_PAST', fn() => ReservationService::parseStart('2000-01-01T12:00'));
expectReason('INVALID_DURATION', fn() => ReservationService::visitInterval($start, 35));
expectReason('INVALID_PHONE', fn() => ReservationService::create(0, 0, [], $time, 120, 'Test', '1', 2, ''));

\Bitrix\Main\Application::$connection = new class {
    public function lock($name, $timeout): bool { return false; }
};
expectReason('BOOKING_BUSY', fn() => ReservationService::createManual('phone', 1, [1], $time, 120, '', '', 2, ''));
\Bitrix\Main\Application::$connection = null;

$hours = ['ALL_DAY' => 'N', 'OPEN_TIME' => '09:00', 'CLOSE_TIME' => '20:00'];
expectReason('INVALID_TIME_STEP', fn() => BookingSettings::validateInterval($start->modify('+3 minutes'), $end, $hours));
expectReason('OUTSIDE_WORKING_HOURS', fn() => BookingSettings::validateInterval($start, $end, $hours));

Fixture::$records[TableRepositoryTable::class] = [
    ['ID' => 1, 'HALL_ID' => 1, 'ACTIVE' => 'Y', 'CAPACITY' => 4],
];
$wait = fn(int $guests) => WaitlistService::createPublic(1, 1, $time, $guests, 'Test', '1234567890', '');
expectReason('CONTACT_REQUIRED', fn() => WaitlistService::createPublic(1, 1, $time, 2, '', '', ''));
expectReason('WAITLIST_CAPACITY_MISMATCH', fn() => $wait(5));
expectReason('WAITLIST_TABLE_FREE', fn() => $wait(2));
Fixture::$records[ReservationTableRepositoryTable::class] = [[
    'TABLE_ID' => 1, 'RESERVATION.HALL_ID' => 1, 'RESERVATION.STATUS' => ReservationRepositoryTable::STATUS_NEW,
    'RESERVATION.START_AT' => $start, 'RESERVATION.END_AT' => $end,
]];
Fixture::$records[TableClosureRepositoryTable::class] = [
    ['TABLE_ID' => 1, 'START_AT' => $start, 'END_AT' => $end],
];
expectReason('TABLE_CLOSED', fn() => $wait(2));

// Публичный контракт фиксируем независимо от реализации обработчика.
$cases = [
    'START_REQUIRED' => [400, 'RB_AJAX_START_REQUIRED'],
    'START_IN_PAST' => [400, 'RB_AJAX_START_FUTURE'],
    'DURATION_REQUIRED' => [400, 'RB_AJAX_DURATION_REQUIRED'],
    'INVALID_DURATION' => [400, 'RB_AJAX_DURATION_INVALID'],
    'TABLES_INVALID' => [400, 'RB_AJAX_TABLES_INVALID'],
    'TABLES_DUPLICATE' => [400, 'RB_AJAX_TABLES_DUPLICATE'],
    'HALL_UNAVAILABLE' => [400, 'RB_AJAX_HALL_UNAVAILABLE'],
    'TABLE_UNAVAILABLE' => [400, 'RB_AJAX_TABLE_UNAVAILABLE'],
    'HALL_REQUIRED' => [400, 'RB_AJAX_HALL_REQUIRED'],
    'CONTACT_REQUIRED' => [400, 'RB_AJAX_CONTACT_REQUIRED'],
    'NAME_INVALID' => [400, 'RB_AJAX_NAME_INVALID'],
    'INVALID_PHONE' => [400, 'RB_AJAX_PHONE_INVALID'],
    'GUESTS_REQUIRED' => [400, 'RB_AJAX_GUESTS_INVALID'],
    'COMMENT_INVALID' => [400, 'RB_AJAX_COMMENT_INVALID'],
    'COMMENT_TOO_LONG' => [400, 'RB_AJAX_COMMENT_LONG'],
    'BOOKING_BUSY' => [409, 'RB_AJAX_RETRY'],
    'TABLE_OCCUPIED' => [409, 'RB_AJAX_CONFLICT'],
    'TABLE_CLOSED' => [409, 'RB_AJAX_TABLE_CLOSED'],
    'OUTSIDE_WORKING_HOURS' => [400, 'RB_AJAX_WORKING_HOURS'],
    'WAITLIST_CAPACITY_MISMATCH' => [400, 'RB_AJAX_TABLE_UNAVAILABLE'],
    'WAITLIST_TABLE_FREE' => [409, 'RB_AJAX_WAITLIST_FREE'],
    'CONTACT_TOO_LONG' => [400, 'RB_AJAX_COMMENT_LONG'],
    'INVALID_REQUEST' => [400, 'RB_AJAX_INVALID_REQUEST'],
    'UNKNOWN_ACTION' => [400, 'RB_AJAX_UNKNOWN_ACTION'],
    'INVALID_TIME_STEP' => [400, 'RB_AJAX_TIME_STEP'],
];

foreach (['ru', 'en'] as $language) {
    require __DIR__ . '/../install/components/table.booking/lang/' . $language . '/ajax.php';
    Loc::$messages = $MESS;
    foreach ($cases as $reason => [$status, $key]) {
        assert(!empty($MESS[$key]));
        $error = $status === 409
            ? new BookingConflictException($reason, 'same')
            : new BookingValidationException($reason, 'same');
        assert(PublicBookingError::status($error) === $status);
        assert(PublicBookingError::message($error) === $MESS[$key]);
    }
    foreach ([null, 'same', 'changed'] as $translation) {
        Loc::$messages['RB_RESERVATION_ERROR_START_FUTURE'] = $translation;
        Loc::$messages['RB_WAIT_NAME_INVALID'] = $translation;
        try {
            ReservationService::parseStart('2000-01-01T12:00');
            assert(false);
        } catch (BookingFailure $error) {
            assert($error->reason() === 'START_IN_PAST');
            assert(PublicBookingError::message($error) === $MESS['RB_AJAX_START_FUTURE']);
        }
    }
    unset(Loc::$messages['RB_AJAX_START_FUTURE']);
    $generic = $MESS['RB_AJAX_GENERIC'];
    assert(PublicBookingError::message($error) === $generic);
    assert(PublicBookingError::message(new BookingValidationException('UNKNOWN', 'internal')) === $generic);
    $technical = new RuntimeException('internal');
    assert(PublicBookingError::status($technical) === 500);
    assert(PublicBookingError::message($technical) === $generic);
}
echo "OK\n";
