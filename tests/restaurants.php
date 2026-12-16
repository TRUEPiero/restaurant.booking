<?php
namespace Bitrix\Main\Web;

use Bitrix\Main\Entity\DataManager as Fixture;
use Restaurant\Booking\BookingSettings;
use Restaurant\Booking\ReservationService;
use Restaurant\Booking\RestaurantService;
use Restaurant\Booking\WaitlistService;
use Restaurant\Booking\Repo\RestaurantTable;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\WaitlistRepositoryTable;
use Restaurant\Booking\AdminReservationReadService as Admin;

if (PHP_SAPI !== 'cli') {
    exit;
}
define('RB_TEST_MAIL', true);
define('SITE_ID', 's1');
require __DIR__ . '/availabilityfixtures.php';

class Json
{
    public static function encode($data) { return json_encode($data); }
    public static function decode($data) { return json_decode($data, true); }
}

Fixture::$records[RestaurantTable::class] = [
    ['ID' => 1, 'NAME' => 'A', 'ADDRESS' => '1', 'TIMEZONE' => 'UTC', 'ACTIVE' => 'Y'],
    ['ID' => 2, 'NAME' => 'A', 'ADDRESS' => '2', 'TIMEZONE' => 'Asia/Yekaterinburg', 'ACTIVE' => 'Y'],
];
Fixture::$records[HallRepositoryTable::class] = [
    ['ID' => 1, 'NAME' => 'B', 'RESTAURANT_ID' => 1, 'ACTIVE' => 'Y'],
    ['ID' => 2, 'NAME' => 'B', 'RESTAURANT_ID' => 2, 'ACTIVE' => 'Y'],
];
assert(RestaurantService::now(2)->getOffset() - RestaurantService::now(1)->getOffset() === 18000);
assert(count(array_unique(array_column(Admin::halls(), 'name'))) === 2);
assert(array_column(Admin::halls(2), 'id') === [2]);
$night = ['ALL_DAY' => 'N', 'OPEN_TIME' => '18:00', 'CLOSE_TIME' => '02:00',
    'CAPACITY_MODE' => BookingSettings::CAPACITY_STRICT] + BookingSettings::get();
BookingSettings::save($night, 2);
BookingSettings::save(BookingSettings::get(), 1);
assert(BookingSettings::get(2)['CAPACITY_MODE'] === BookingSettings::CAPACITY_STRICT);
assert(BookingSettings::get()['CAPACITY_MODE'] === BookingSettings::CAPACITY_WARN);
$start = new \DateTimeImmutable('2090-05-01 23:00');
assert(BookingSettings::isOpenInterval($start, $start->modify('+3 hours'), BookingSettings::get(2)));
assert(!BookingSettings::isOpenInterval($start, $start->modify('+4 hours'), BookingSettings::get(2)));
assert(BookingSettings::isOpenInterval($start, $start->modify('+4 hours'), BookingSettings::get(1)));
ReservationService::validateHall(2, 2);
try {
    ReservationService::validateHall(2, 1);
    assert(false);
} catch (\Restaurant\Booking\BookingValidationException $error) {
    assert($error->reason() === 'HALL_UNAVAILABLE');
}
WaitlistService::create('2090-05-01T23:00', 2, '', '', '', 0, 0, 2);
assert(Fixture::$records[WaitlistRepositoryTable::class][0]['RESTAURANT_ID'] === 2);
Fixture::$records[RestaurantTable::class][1]['ACTIVE'] = 'N';
assert(array_keys(RestaurantService::list(true)) === [1]);
try {
    WaitlistService::create('2090-05-01T23:00', 2, '', '', '', 0, 0, 2);
    assert(false);
} catch (\InvalidArgumentException $expected) {
    assert(count(Fixture::$records[WaitlistRepositoryTable::class]) === 1);
}
$night['DATE_EXCEPTIONS'] = [['DATE' => '2090-05-01', 'MODE' => 'closed']];
BookingSettings::save($night, 2);
assert(!BookingSettings::isOpenInterval($start, $start->modify('+1 hour'), BookingSettings::get(2)));

require __DIR__ . '/../lib/services/managernotification.php';
Fixture::$records[\Restaurant\Booking\Repo\ReservationRepositoryTable::class] = [[
    'ID' => 17, 'RESTAURANT_ID' => 2, 'HALL_ID' => null, 'START_AT' => $start,
    'END_AT' => $start->modify('+2 hours'), 'CONTACT_NAME' => '', 'CONTACT_PHONE' => '',
    'COMMENT_TEXT' => '', 'GUEST_COUNT' => 2,
]];
\Restaurant\Booking\ManagerNotificationService::notifyCreated(17);
assert(!\Bitrix\Main\Mail\Event::$messages);
\Bitrix\Main\Config\Option::$values['booking_settings_2'] = json_encode([
    'NOTIFY_MANAGER' => 'Y', 'MANAGER_EMAILS' => 'owner@example.test',
] + $night);
\Restaurant\Booking\ManagerNotificationService::notifyCreated(17);
assert(\Bitrix\Main\Mail\Event::$messages[0]['EMAIL_TO'] === 'owner@example.test');
assert(\Bitrix\Main\Mail\Event::$messages[0]['RESTAURANT'] === 'A · 2');

namespace Bitrix\Main\Mail;

class Event
{
    public static array $messages = [];
    public static function send(array $fields): self
    {
        self::$messages[] = $fields['C_FIELDS'];
        return new self();
    }

    public function isSuccess(): bool { return true; }
}

