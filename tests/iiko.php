<?php

use Restaurant\Booking\Iiko\ReserveRequest;
use Restaurant\Booking\Iiko\Policy;
use Restaurant\Booking\Iiko\Mapping;

require_once __DIR__ . '/../lib/integrations/iiko/mapping.php';

require_once __DIR__ . '/../lib/integrations/iiko/policy.php';

require_once __DIR__ . '/../lib/integrations/iiko/reserverequest.php';

$now = new DateTimeImmutable('2026-12-14 18:00:00 UTC');
$zone = new DateTimeZone('Asia/Yekaterinburg');
$data = [
    'customer' => ['name' => 'Test', 'email' => 'private@example.invalid'],
    'phone' => '+10000000000',
    'durationInMinutes' => 120,
    'shouldRemind' => false,
    'tableIds' => ['t1', 't2', 't1'],
    'estimatedStartTime' => $now->modify('+2 hours'),
    'guestsCount' => 4,
    'comment' => 'private',
    'organizationId' => 'foreign',
    'cancelReason' => 'Other',
];
$move = ['newEstimatedStartTime' => $data['estimatedStartTime']];
assert(ReserveRequest::build(ReserveRequest::START, 'org', 'r1', $move, array_keys($move), $zone, $now)
    ['newEstimatedStartTime'] === '2026-12-15 01:00:00.000');
$allowed = array_diff(array_keys($data), ['comment']);
$create = ReserveRequest::build(ReserveRequest::CREATE, 'org', null, $data, $allowed, $zone, $now);
assert($create['estimatedStartTime'] === '2026-12-15 01:00:00.000');
assert($create['organizationId'] === 'org' && $create['guestsCount'] === 4);
assert($create['customer'] === ['type' => 'regular', 'name' => 'Test']);
assert(!isset($create['comment']) && !isset($create['cancelReason']));
assert($create['shouldRemind'] === false);
$base = ['organizationId' => 'org', 'reserveId' => 'r1'];
assert(ReserveRequest::build(ReserveRequest::TABLES, 'org', 'r1', $data, $allowed, $zone, $now)
    === $base + ['tableIds' => ['t1', 't2']]);
assert(ReserveRequest::build(ReserveRequest::CANCEL, 'org', 'r1', $data, $allowed, $zone, $now)
    === $base + ['cancelReason' => 'Other']);

foreach ([
    [[], array_diff($allowed, ['phone']), null],
    [['estimatedStartTime' => $now], $allowed, null],
    [['tableIds' => ['t1', null]], $allowed, null],
    [['phone' => ''], $allowed, null],
    [[], $allowed, 'r1'],
] as [$override, $fields, $id]) {
    try {
        ReserveRequest::build(ReserveRequest::CREATE, 'org', $id, $override + $data, $fields, $zone, $now);
        assert(false);
    } catch (InvalidArgumentException $exception) {
        assert(strpos($exception->getMessage(), 'IIKO_') === 0);
    }
}
$outbound = ['send' => 'Y', 'create' => 'Y', 'create_customer' => 'Y', 'create_phone' => 'Y'];
$incoming = ['send' => 'N', 'receive' => 'busy', 'place' => 'iiko'];
$effective = Policy::effective($outbound, $incoming);
assert(Policy::fields('create', $effective) === [] && Policy::fields('import', $effective) === []);
assert($effective['place'] === 'iiko');
assert(Policy::effective($outbound, ['place' => ''])['place'] === 'manual');
assert(!in_array('comment', Policy::fields('create', Policy::effective($outbound)), true));
foreach ([
    ['create_phone' => 'N'], ['receive' => 'visit', 'import_tableIds' => 'N'],
    ['confirmation' => 'pos'], ['receive' => 'busy', 'poll' => 'N'], ['state' => 'unexpected'],
] as $invalid) {
    try {
        Policy::effective($outbound, $invalid);
        assert(false);
    } catch (InvalidArgumentException $error) {
        assert(str_starts_with($error->getMessage(), 'IIKO_'));
    }
}
$sections = ['s' => ['group' => 'g', 'tables' => ['t1' => 'One', 't2' => 'Two']]];
$halls = [1 => ['tables' => [1 => 'A', 2 => 'B']], 2 => ['tables' => [3 => 'C']]];
$input = [1 => ['section' => 's', 'tables' => [1 => 't1', 2 => 't2']]];
assert(Mapping::validate($input, $sections, $halls, [], 1)[1]['tables'] === [1 => 't1', 2 => 't2']);
$bound = [1 => ['ID' => 1, 'ORGANIZATION_ID' => 1, 'GROUP_UUID' => 'g', 'SECTION_UUID' => 's', 'tables' => $input[1]['tables']]];
$sections['s']['tables']['t1'] = 'Renamed';
assert(Mapping::validate($input, $sections, $halls, $bound, 1) === []);
assert(Mapping::validate([], $sections, $halls, [], 1) === []);
foreach ([
    [$input, $bound, 2],
    [[1 => ['section' => 's', 'tables' => [1 => 't1', 2 => 't1']]], [], 1],
    [[1 => ['section' => 's', 'tables' => [1 => 'removed']]], [], 1],
    [[1 => ['section' => 's', 'tables' => [3 => 't1']]], [], 1],
    [$input + [2 => ['section' => 's']], [], 1],
] as [$request, $bindings, $orgId]) {
    try {
        Mapping::validate($request, $sections, $halls, $bindings, $orgId);
        assert(false);
    } catch (RuntimeException $error) {
        assert(str_starts_with($error->getMessage(), 'IIKO_WRONG_'));
    }
}
echo "OK\n";
