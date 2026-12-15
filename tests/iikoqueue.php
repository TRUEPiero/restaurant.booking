<?php

use Bitrix\Main\Config\Option;
use Restaurant\Booking\Iiko\Queue;
use Restaurant\Booking\Iiko\VisitImport;
use Restaurant\Booking\Iiko\Outbound;
use Restaurant\Booking\Iiko\Workload;
use Restaurant\Booking\Iiko\Webhook;
use Restaurant\Booking\Iiko\Subscription;
use Restaurant\Booking\Iiko\Policy;
use Restaurant\Booking\ReservationSyncService;
use Restaurant\Booking\Repo\IikoLinkTable as Link;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Visit;

define('LANGUAGE_ID', 'ru');
require __DIR__ . '/integrationfixtures.php';
require dirname(__DIR__) . '/lib/integrations/iiko/queue.php';
require dirname(__DIR__) . '/lib/integrations/bitrix24/settings.php';
require dirname(__DIR__) . '/lib/integrations/bitrix24/sync.php';
require dirname(__DIR__) . '/lib/integrations/reservationsync.php';

foreach (['confirmation', 'visitimport', 'policy', 'reserverequest', 'outbound', 'workload', 'webhook', 'subscription'] as $name) {
    require dirname(__DIR__) . '/lib/integrations/iiko/' . $name . '.php';
}

$visit = ['ID' => 7, 'HALL_ID' => 2, 'SOURCE' => 'public', 'STATUS' => 1];
Option::$settings = ['ENABLED' => 'N'];
Option::$iiko = [
    'iiko_outbound' => 'Y',
    'iiko_routes' => json_encode([2 => ['organization' => 3, 'profile' => 4, 'sources' => ['public'], 'statuses' => [1]]]),
];
assert(!ReservationSyncService::deliveryFields(['HALL_ID' => null] + $visit));
assert(!ReservationSyncService::deliveryFields(['SOURCE' => 'iiko'] + $visit));
$intent = ReservationSyncService::deliveryFields($visit);
assert(Queue::deliveryRoute(null, ['CONFIRMATION' => 'pos'] + $visit)['confirmation'] === 'pos');
assert(Queue::deliveryRoute(null, ['SOURCE' => 'waitlist'] + $visit) === null);
assert(json_decode($intent['SYNC_ROUTES'], true)['iiko']['organization'] === 3);
Visit::$row = $visit;
Queue::recover();
assert(!Link::$row);
Visit::$row = $intent + $visit;
Queue::recover();
assert(Link::$row['TARGET_REVISION'] === 1);
Queue::reservationChanged(7);
assert(Link::$row['TARGET_REVISION'] === 1);
Link::$row['COMMAND_ID'] = 'in-flight';
Visit::$row = ReservationSyncService::deliveryFields(Visit::$row) + Visit::$row;
Queue::reservationChanged(7);
assert(Link::$row['TARGET_REVISION'] === 2 && Link::$row['COMMAND_ID'] === 'in-flight');
Visit::$row = $intent + $visit;
Queue::reservationChanged(7);
assert(Link::$row['TARGET_REVISION'] === 2);
Option::$iiko['iiko_outbound'] = 'N';
assert(ReservationSyncService::deliveryFields(Visit::$row) === []);
$now = new DateTimeImmutable('2026-12-15 10:00 UTC');
$visit += [
    'START_AT' => $now->modify('+1 hour'), 'END_AT' => $now->modify('+2 hours'),
    'CONTACT_PHONE' => '+1 (000) 000-0000', 'CONTACT_NAME' => 'Test', 'GUEST_COUNT' => 2, 'COMMENT_TEXT' => null,
];
$org = ['EXTERNAL_ID' => 'o', 'TIMEZONE' => 'Asia/Yekaterinburg'];
$rules = Policy::effective([
    'send' => 'Y', 'create' => 'Y', 'create_phone' => 'Y', 'create_customer' => 'Y',
    'change_tables' => 'Y', 'change_estimated_start_time' => 'Y', 'cancel' => 'Y',
]);
$decide = static function ($info, $override = [], $tables = ['t'], $policy = []) use ($visit, $org, $rules, $now) {
    return Outbound::decide($override + $visit, $tables, $policy + $rules, $org, $info, $now);
};
assert($decide(null, [], [])['state'] === 'local');
assert($decide(null)['operation'] === 'create');
assert($decide(null, [], ['t'], ['create' => 'N'])['state'] === 'local');
$info = ['id' => 'r', 'organizationId' => 'o', 'creationStatus' => 'InProgress'];
assert($decide($info)['state'] === 'waiting');
$info['creationStatus'] = 'Success';
$info['reserve'] = [
    'status' => 'New', 'tableIds' => ['old'], 'estimatedStartTime' => '2026-12-15 15:00:00.000', 'durationInMinutes' => 60,
];
assert($decide($info)['operation'] === 'change_tables');
assert($decide($info, [], ['t'], ['change_tables' => 'N'])['state'] === 'local');
assert($decide(['creationStatus' => 'Error'] + $info)['state'] === 'rejected');
assert($decide($info, ['STATUS' => Visit::STATUS_CANCELED], ['t'], ['cancel' => 'N'])['state'] === 'local');
$info['reserve']['tableIds'] = ['t'];
assert($decide($info)['operation'] === 'change_estimated_start_time');
assert($decide($info, [], ['t'], ['change_estimated_start_time' => 'N'])['state'] === 'local');
$info['reserve']['estimatedStartTime'] = '2026-12-15 16:00:00.000';
assert($decide($info)['state'] === 'confirmed');
assert($decide($info, ['STATUS' => Visit::STATUS_FAILED])['payload']['cancelReason'] === 'ClientNotAppeared');
assert($decide($info, ['STATUS' => Visit::STATUS_CANCELED])['operation'] === 'cancel');
$info['reserve']['status'] = 'Started';
assert($decide($info, ['STATUS' => Visit::STATUS_CANCELED])['state'] === 'conflict');
$entry = [
    'id' => 'external', 'estimatedStartTime' => '2026-12-15 23:53:00.000', 'durationInMinutes' => 46,
    'tableIds' => ['t1', 'unmapped'], 'phone' => 'private',
];
$zone = new DateTimeZone('Asia/Yekaterinburg');
$rows = Workload::normalize(['reserves' => [$entry]], ['t1' => 7], $zone);
assert(count($rows) === 1 && !isset($rows['external:7']['phone']));
assert($rows['external:7']['END_AT']->getTimestamp() === strtotime('2026-12-16 00:39:00 +0500'));
foreach ([[], ['reserves' => [$entry, $entry]], ['reserves' => [['durationInMinutes' => 0] + $entry]]] as $bad) {
    try {
        Workload::normalize($bad, ['t1' => 7], $zone);
        assert(false);
    } catch (RuntimeException $error) {
        assert($error->getMessage() === 'IIKO_PARTIAL_WORKLOAD');
    }
}
$event = [
    'eventType' => 'ReserveUpdate', 'organizationId' => 'org',
    'eventTime' => '2026-12-15 11:52:11.123', 'correlationId' => '00000000-0000-4000-8000-000000000001',
    'eventInfo' => ['organizationId' => 'org', 'id' => '00000000-0000-4000-8000-000000000002', 'phone' => 'private'],
];
$events = Webhook::normalize([$event, $event], 'org');
assert(count($events) === 1 && !str_contains(json_encode($events), 'private'));
assert(!Webhook::normalize([$event, ['organizationId' => 'foreign'] + $event], 'org'));
assert(count(Webhook::normalize([$event, ['eventType' => 'ReserveError'] + $event], 'org')) === 2);
assert(Webhook::receive(1, '', '[]') === 403);
$original = ['webHooksUri' => '', 'authToken' => null, 'webHooksFilter' => ['deliveryOrderFilter' => ['errors' => true]]];
$url = 'https://example.invalid/iiko';
$installed = Subscription::plan($original, $url, [], false);
$saved = ['previous' => $original, 'installed' => $installed];
assert($installed['webHooksFilter']['deliveryOrderFilter'] === ['errors' => true]);
assert(Subscription::plan($installed, $url, $saved, true) === $original);
assert(Subscription::plan($installed, $url, $saved, false) === $installed);
foreach ([true, false] as $restore) {
    try {
        Subscription::plan(['webHooksUri' => 'https://other.invalid'] + $installed, $url, $saved, $restore);
        assert(false);
    } catch (RuntimeException $error) {
        assert($error->getMessage() === 'IIKO_FOREIGN_HOOK');
    }
}
$base = ['place' => 'same', 'state' => 1, 'guest' => 'same'];
foreach (array_keys($base) as $group) {
    $incoming = [$group => 'remote'] + $base;
    $local = [$group => 'local'] + $base;
    assert(VisitImport::resolve($base, $local, $incoming, [$group => 'manual']) === [[], true]);
    assert(VisitImport::resolve($base, $local, $incoming, [$group => 'module']) === [[], false]);
    assert(VisitImport::resolve($base, $local, $incoming, [$group => 'iiko']) === [[$group], false]);
    assert(VisitImport::resolve($base, $base, $incoming, [$group => 'manual']) === [[$group], false]);
}
echo "OK\n";
