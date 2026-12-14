<?php

use Bitrix\Main\Config\Option;
use Restaurant\Booking\Bitrix24FieldMapper;
use Restaurant\Booking\CrmClient;
use Restaurant\Booking\CrmSettings;
use Restaurant\Booking\CrmSyncService as Sync;
use Restaurant\Booking\Repo\CrmSyncRepositoryTable as Queue;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Reservations;
use Restaurant\Booking\ReservationSyncService;

require __DIR__ . '/integrationfixtures.php';
define('LANGUAGE_ID', ($argv[1] ?? '') === 'en' ? 'en' : 'ru');
require dirname(__DIR__) . '/lib/integrations/bitrix24/settings.php';
require dirname(__DIR__) . '/lib/integrations/bitrix24/fieldmapper.php';
require dirname(__DIR__) . '/lib/integrations/bitrix24/sync.php';
require dirname(__DIR__) . '/lib/integrations/reservationsync.php';

function prepareVisit(string $mode, bool $phone = true): void
{
    Queue::$task = CrmClient::$calls = CrmClient::$found = $GLOBALS['dispatch'] = [];
    CrmClient::$fail = '';
    $fields = ['HALL' => 'UF_H', 'TABLES' => 'UF_T', 'STATUS' => 'UF_S', 'COMMENT' => 'UF_C', 'GUEST_COUNT' => 'UF_G'];
    Option::$settings = [
        'ENABLED' => 'Y', 'MODE' => $mode, 'PORTAL_ID' => 'test', 'RESPONSIBLE_ID' => 5,
        'CATEGORY_ID' => 2, 'STAGE_ID' => 'NEW', 'FIELD_MAP' => $fields, 'LEAD_FIELD_MAP' => $fields,
    ];
    Reservations::$row = [
        'ID' => 7, 'HALL_ID' => 1, 'CONTACT_PHONE' => $phone ? '1234567890' : '',
        'CONTACT_NAME' => '', 'STATUS' => 1, 'COMMENT_TEXT' => 'abc', 'GUEST_COUNT' => 3,
        'START_AT' => new DateTime('2030-01-01 19:00'), 'END_AT' => new DateTime('2030-01-01 21:00'),
    ];
}

function dispatchVisit(): void
{
    ReservationSyncService::reservationChanged(7);
    assert(count($GLOBALS['dispatch']) === 1);
    array_shift($GLOBALS['dispatch'])();
}

foreach ([CrmSettings::MODE_CONTACT_DEAL, CrmSettings::MODE_DEAL, CrmSettings::MODE_LEAD] as $mode) {
    foreach ([true, false] as $phone) {
        prepareVisit($mode, $phone);
        $lead = $mode === CrmSettings::MODE_LEAD;
        $type = $lead ? 'lead' : 'deal';
        $contact = $phone && $mode === CrmSettings::MODE_CONTACT_DEAL;
        dispatchVisit();
        $expected = $contact ? ['crm.duplicate.findbycomm', 'crm.contact.add'] : [];
        $expected[] = "crm.$type.list";
        $expected[] = "crm.$type.add";
        assert(array_column(CrmClient::$calls, 0) === $expected);
        $create = end(CrmClient::$calls)[1]['fields'];
        assert(isset($create['CONTACT_ID']) === $contact && isset($create['PHONE']) === ($lead && $phone));
        assert($create[$lead ? 'STATUS_ID' : 'STAGE_ID'] === 'NEW');
        assert($create['UF_H'] === 'A' && $create['UF_T'] === 'T' && $create['UF_C'] === 'abc');
        assert(str_contains($create['COMMENTS'], 'abc') && $create['UF_S'] === 'S1');
        Reservations::$row['STATUS'] = 2;
        Reservations::$row['HALL_ID'] = 0;
        dispatchVisit();
        [$method, $params] = end(CrmClient::$calls);
        assert($method === "crm.$type.update" && $params['id'] === 42);
        $update = $params['fields'];
        assert($update['UF_H'] === '' && $update['UF_T'] === '' && $update['UF_S'] === 'S2');
        assert(!isset($update['STAGE_ID']) && !isset($update['STATUS_ID']));
        assert(str_contains($update['COMMENTS'], 'S2'));
        $requests[] = CrmClient::$calls;
    }
}

echo LANGUAGE_ID . ' ' . hash('sha256', json_encode($requests)) . PHP_EOL;
prepareVisit(CrmSettings::MODE_CONTACT_DEAL);
Option::$settings['ENABLED'] = 'N';
ReservationSyncService::reservationChanged(7);
assert(!Queue::$task && !$dispatch);
Option::$settings['ENABLED'] = 'Y';
CrmClient::$fail = 'crm.deal.add';
dispatchVisit();
assert(Queue::$task['STATUS'] === Queue::STATUS_PENDING && Queue::$task['CONTACT_ID'] === 42);
CrmClient::$fail = '';
CrmClient::$found = [['ID' => 88]];
Reservations::$row['GUEST_COUNT'] = 5;
Sync::enqueue(7);
Reservations::$row['GUEST_COUNT'] = 6;
Sync::enqueue(7);
Sync::runAgent();
assert(Queue::$task['DEAL_ID'] === 88 && Queue::$task['SENT_VERSION'] === 3);
assert(end(CrmClient::$calls)[1]['fields']['UF_G'] === 6);
assert(array_count_values(array_column(CrmClient::$calls, 0))['crm.contact.add'] === 1);
assert(array_count_values(array_column(CrmClient::$calls, 0))['crm.deal.add'] === 1);
$sent = count(CrmClient::$calls);
Option::$settings['PORTAL_ID'] = 'another';
dispatchVisit();
assert(Queue::$task['ERROR_CODE'] === 'CRM_PORTAL_CHANGED' && count(CrmClient::$calls) === $sent);
Option::$settings['PORTAL_ID'] = 'test';
Sync::retry(7);
Bitrix\Main\Application::$locked = true;
Sync::process(1);
assert(count(CrmClient::$calls) === $sent);
Bitrix\Main\Application::$locked = false;
Sync::runAgent();
assert(count(CrmClient::$calls) === $sent + 1);
assert(Sync::summaries([7])[7]['links']['deal'] === 'https://test.invalid/crm/deal/details/88/');

$visit = Reservations::$row;
$visit['COMMENT_TEXT'] = '';
$task = Queue::$task;
$task['FIELD_MAP'] = json_encode(['HALL' => 'UF_SHARED', 'COMMENT' => 'UF_SHARED', 'STATUS' => '']);
$details = ['HALL' => 'A', 'TABLES' => ''];
$mapper = new Bitrix24FieldMapper($visit, $task, $details);
assert($mapper->createFields(null)['UF_SHARED'] === 'A');
assert($mapper->updateFields()['UF_SHARED'] === '');
assert(!isset($mapper->updateFields()['']));
$task['MODE'] = CrmSettings::MODE_LEAD;
$mapper = new Bitrix24FieldMapper($visit, $task, $details);
assert(!isset($mapper->updateFields()['UF_SHARED']));

$received = [];
$notify = new ReflectionMethod(ReservationSyncService::class, 'notify');
$notify->invoke(null, 7, [
    'first' => static function (int $id) use (&$received) {
        $received[] = $id;
        throw new RuntimeException('private data');
    },
    'second' => static function (int $id) use (&$received) {
        $received[] = $id;
    },
]);
assert($received === [7, 7]);
assert($logs === ['CRM_QUEUE_ERROR first reservation #7']);
echo "OK\n";
