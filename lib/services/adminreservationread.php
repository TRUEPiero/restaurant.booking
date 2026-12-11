<?php

namespace Restaurant\Booking;

use Bitrix\Main\Entity;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime as BitrixDateTime;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\ReservationRepositoryTable;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable;
use Restaurant\Booking\Repo\TableRepositoryTable;

Loc::loadMessages(__FILE__);

class AdminReservationReadService
{
    private const PAGE_SIZE = 25;
    private const ACTIVE_STATUSES = ReservationRepositoryTable::OCCUPYING_STATUSES;

    private const GUEST_STATUSES = [
        ReservationRepositoryTable::STATUS_NEW, ReservationRepositoryTable::STATUS_APPROVED,
        ReservationRepositoryTable::STATUS_ARRIVED, ReservationRepositoryTable::STATUS_SUCCESS,
    ];

    private static function date(string $value): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_INVALID_DATE'));
        }
        return $date;
    }

    private static function moment(string $value): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);
        if (!$date || $date->format('Y-m-d\TH:i') !== $value) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_INVALID_DATETIME'));
        }
        return $date;
    }

    private static function bitrixDate(\DateTimeImmutable $date): BitrixDateTime
    {
        return BitrixDateTime::createFromTimestamp($date->getTimestamp());
    }

    private static function positiveId($value): int
    {
        if (!is_scalar($value) || !ctype_digit((string)$value) || (int)$value < 1) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_INVALID_ID'));
        }
        return (int)$value;
    }

    public static function halls(): array
    {
        $rows = HallRepositoryTable::getList([
            'select' => ['ID', 'NAME'],
            'filter' => ['=ACTIVE' => 'Y'],
            'order' => ['NAME' => 'ASC'],
        ]);
        $halls = [];
        while ($row = $rows->fetch()) {
            $halls[] = ['id' => (int)$row['ID'], 'name' => (string)$row['NAME']];
        }
        return $halls;
    }

    public static function listing(array $input): array
    {
        $filter = [];
        $runtime = [];
        $search = trim((string)($input['search'] ?? ''));
        if (mb_strlen($search) > 100) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_SEARCH_TOO_LONG'));
        }
        if ($search !== '') {
            $filter[] = ctype_digit($search)
                ? ['LOGIC' => 'OR', '=ID' => (int)$search, '%CONTACT_NAME' => $search, '%CONTACT_PHONE' => $search]
                : ['LOGIC' => 'OR', '%CONTACT_NAME' => $search, '%CONTACT_PHONE' => $search];
        }
        $from = (string)($input['from'] ?? '');
        $to = (string)($input['to'] ?? '');
        if ($from !== '') {
            $filter['>=START_AT'] = self::bitrixDate(self::date($from));
        }
        if ($to !== '') {
            $filter['<START_AT'] = self::bitrixDate(self::date($to)->modify('+1 day'));
        }
        if ($from !== '' && $to !== '' && $from > $to) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_DATE_ORDER'));
        }
        $hall = (string)($input['hall'] ?? '');
        if ($hall === 'none') {
            $filter['=HALL_ID'] = null;
        } elseif ($hall !== '') {
            $filter['=HALL_ID'] = self::positiveId($hall);
        }
        $status = (string)($input['status'] ?? '');
        $statusGroup = (string)($input['statusGroup'] ?? '');
        if ($statusGroup !== '') {
            if ($status !== '' || !in_array($statusGroup, ['guests', 'active'], true)) {
                throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_INVALID_STATUS_GROUP'));
            }
            $filter['@STATUS'] = $statusGroup === 'guests'
                ? self::GUEST_STATUSES
                : self::ACTIVE_STATUSES;
        }
        if ($status !== '') {
            if (!isset(ReservationService::getStatuses()[(int)$status]) || !ctype_digit($status)) {
                throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_INVALID_STATUS'));
            }
            $filter['=STATUS'] = (int)$status;
        }
        if (($input['unassigned'] ?? '') === 'Y') {
            $runtime[] = new Entity\ReferenceField(
                'ASSIGNMENT', ReservationTableRepositoryTable::class,
                ['=this.ID' => 'ref.RESERVATION_ID'], ['join_type' => 'left']
            );
            $filter['=ASSIGNMENT.TABLE_ID'] = null;
        }
        $sort = (string)($input['sort'] ?? 'START_AT');
        if (!in_array($sort, ['START_AT', 'CREATED_AT'], true)) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_INVALID_SORT'));
        }
        $direction = strtoupper((string)($input['direction'] ?? 'DESC'));
        if (!in_array($direction, ['ASC', 'DESC'], true)) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_INVALID_SORT_ORDER'));
        }
        $page = (string)($input['page'] ?? '1');
        if (!ctype_digit($page) || (int)$page < 1 || (int)$page > 100000) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_INVALID_PAGE'));
        }
        $page = (int)$page;
        $query = ['filter' => $filter, 'runtime' => $runtime];
        if ($runtime) {
            $countRows = ReservationRepositoryTable::getList($query + ['select' => ['ID']]);
            $total = 0;
            while ($countRows->fetch()) {
                $total++;
            }
        } else {
            $total = ReservationRepositoryTable::getCount($filter);
        }
        $rows = ReservationRepositoryTable::getList($query + [
            'select' => self::selectFields(),
            'order' => [$sort => $direction, 'ID' => 'DESC'],
            'limit' => self::PAGE_SIZE,
            'offset' => ($page - 1) * self::PAGE_SIZE,
        ]);
        $items = [];
        while ($row = $rows->fetch()) {
            $items[] = self::formatRow($row);
        }
        self::attachTables($items);
        self::attachCrm($items);
        return ['items' => $items, 'total' => (int)$total, 'page' => $page, 'pageSize' => self::PAGE_SIZE];
    }

    private static function selectFields(): array
    {
        return [
            'ID', 'USER_ID', 'HALL_ID', 'CONTACT_NAME', 'CONTACT_PHONE', 'SOURCE', 'GUEST_COUNT',
            'START_AT', 'END_AT', 'STATUS', 'COMMENT_TEXT', 'CREATED_AT',
            'HALL_NAME' => 'HALL.NAME', 'USER_LOGIN' => 'USER.LOGIN',
            'USER_NAME' => 'USER.NAME', 'USER_LAST_NAME' => 'USER.LAST_NAME',
        ];
    }

    private static function formatRow(array $row): array
    {
        $status = (int)$row['STATUS'];
        return [
            'id' => (int)$row['ID'], 'userId' => (int)$row['USER_ID'],
            'userName' => trim((string)$row['USER_NAME'] . ' ' . (string)$row['USER_LAST_NAME']) ?: (string)$row['USER_LOGIN'],
            'hallId' => (int)$row['HALL_ID'], 'hallName' => (string)$row['HALL_NAME'],
            'name' => (string)$row['CONTACT_NAME'], 'phone' => (string)$row['CONTACT_PHONE'],
            'source' => (string)($row['SOURCE'] ?: ReservationRepositoryTable::SOURCE_PUBLIC),
            'guests' => (int)$row['GUEST_COUNT'], 'status' => $status,
            'start' => $row['START_AT']->format('Y-m-d H:i'),
            'end' => $row['END_AT']->format('Y-m-d H:i'),
            'created' => $row['CREATED_AT']->format('Y-m-d H:i'),
            'comment' => (string)$row['COMMENT_TEXT'],
            'transitions' => ReservationService::getAllowedTransitions($status),
            'tables' => [],
            'crm' => ['status' => 'not_required', 'error' => '', 'links' => []],
        ];
    }

    private static function attachTables(array &$items): void
    {
        if (!$items) {
            return;
        }
        $positions = [];
        foreach ($items as $index => $item) {
            $positions[$item['id']] = $index;
        }
        $rows = ReservationTableRepositoryTable::getList([
            'select' => ['RESERVATION_ID', 'TABLE_ID', 'TABLE_NAME' => 'TABLE.NAME'],
            'filter' => ['@RESERVATION_ID' => array_keys($positions)],
            'order' => ['TABLE_ID' => 'ASC'],
        ]);
        while ($row = $rows->fetch()) {
            $items[$positions[(int)$row['RESERVATION_ID']]]['tables'][] = [
                'id' => (int)$row['TABLE_ID'], 'name' => (string)$row['TABLE_NAME'],
            ];
        }
    }

    private static function attachCrm(array &$items): void
    {
        $ids = array_column($items, 'id');
        $summaries = CrmSyncService::summaries($ids);
        foreach ($items as &$item) {
            $item['crm'] = $summaries[$item['id']] ?? $item['crm'];
        }
        unset($item);
    }

    public static function detail($id): array
    {
        $row = ReservationRepositoryTable::getList([
            'select' => self::selectFields(),
            'filter' => ['=ID' => self::positiveId($id)], 'limit' => 1,
        ])->fetch();
        if (!$row) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_RESERVATION_NOT_FOUND'));
        }
        $items = [self::formatRow($row)];
        self::attachTables($items);
        self::attachCrm($items);
        return $items[0];
    }

    public static function workspace($hallId, string $value): array
    {
        $moment = self::moment($value);
        $day = $moment->setTime(0, 0);
        $halls = self::halls();
        if (BookingSettings::get()['COMBINE_HALLS'] === 'Y') {
            $groups = HallGroupService::groups(HallService::getWithTables());
            $halls = array_map(static function ($item) {
                return ['id' => (int)$item['ID'], 'name' => (string)$item['NAME'],
                    'hallIds' => $item['HALL_IDS']];
            }, $groups);
        }
        $hallId = $hallId === null || $hallId === '' ? ($halls[0]['id'] ?? 0) : self::positiveId($hallId);
        $hall = null;
        if ($hallId > 0) {
            if (isset($groups)) {
                foreach ($groups as $item) {
                    if ((int)$item['ID'] === $hallId) {
                        $hall = $item;
                        break;
                    }
                }
            } else {
                $hall = HallRepositoryTable::getList([
                    'select' => ['ID', 'MAP'],
                    'filter' => ['=ID' => $hallId, '=ACTIVE' => 'Y'],
                    'limit' => 1,
                ])->fetch();
            }
            if (!$hall) {
                throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_HALL_UNAVAILABLE'));
            }
        }
        $hallIds = $hall['HALL_IDS'] ?? [$hallId];

        $rows = ReservationRepositoryTable::getList([
            'select' => self::selectFields(),
            'filter' => [
                '<START_AT' => self::bitrixDate($day->modify('+1 day')),
                '>END_AT' => self::bitrixDate($day),
                ['LOGIC' => 'OR', '@HALL_ID' => $hallIds, ['=HALL_ID' => null]],
            ],
            'order' => ['START_AT' => 'ASC', 'ID' => 'ASC'],
        ]);
        $items = [];
        while ($row = $rows->fetch()) {
            $item = self::formatRow($row);
            $item['canAssign'] = in_array($item['status'], self::ACTIVE_STATUSES, true);
            $items[] = $item;
        }
        self::attachTables($items);

        $tables = [];
        $timeline = ['visits' => [], 'closures' => [], 'openSlots' => []];
        if ($hall) {
            $closed = [];
            $tableRows = TableRepositoryTable::getList([
                'select' => ['ID', 'NAME', 'CAPACITY', 'CODE', 'HALL_ID'],
                'filter' => ['@HALL_ID' => $hallIds, '=ACTIVE' => 'Y'],
                'order' => ['NAME' => 'ASC'],
            ]);
            $tableRows = $tableRows->fetchAll();
            if ($tableRows) {
                $closed = AvailabilityService::closures(array_column($tableRows, 'ID'), $moment, $moment->modify('+1 second'));
            }
            $busyUntil = [];
            $at = $moment->format('Y-m-d H:i');
            foreach ($items as $item) {
                if ($item['canAssign'] && $item['start'] <= $at && $item['end'] > $at) {
                    foreach ($item['tables'] as $table) {
                        $tableId = (int)$table['id'];
                        if (!isset($busyUntil[$tableId]) || $item['end'] > $busyUntil[$tableId]) {
                            $busyUntil[$tableId] = $item['end'];
                        }
                    }
                }
            }
            foreach ($tableRows as $row) {
                $id = (int)$row['ID'];
                $tables[] = [
                    'id' => $id,
                    'hallId' => (int)$row['HALL_ID'],
                    'hallName' => (string)($hall['HALL_NAMES'][(int)$row['HALL_ID']] ?? ''),
                    'name' => (string)$row['NAME'],
                    'capacity' => (int)$row['CAPACITY'],
                    'code' => (string)$row['CODE'],
                    'state' => isset($busyUntil[$id]) ? 'busy' : (isset($closed[$id]) ? 'closed' : 'free'),
                    'busyUntil' => $busyUntil[$id] ?? null,
                ];
            }

            $tableIds = array_column($tableRows, 'ID');
            $activeTableIds = array_fill_keys(array_map('intval', $tableIds), true);
            foreach ($items as $item) {
                if (!in_array($item['status'], self::GUEST_STATUSES, true)) {
                    continue;
                }
                foreach ($item['tables'] as $table) {
                    if (!isset($activeTableIds[$table['id']])) {
                        continue;
                    }
                    $timeline['visits'][] = [
                        'id' => $item['id'], 'tableId' => $table['id'],
                        'start' => str_replace(' ', 'T', $item['start']),
                        'end' => str_replace(' ', 'T', $item['end']),
                        'status' => $item['status'], 'guests' => $item['guests'],
                        'state' => $item['status'] === ReservationRepositoryTable::STATUS_SUCCESS
                            ? 'completed' : 'occupied',
                    ];
                }
            }
            $dayClosures = AvailabilityService::closures($tableIds, $day, $day->modify('+1 day'));
            foreach ($dayClosures as $tableId => $intervals) {
                foreach ($intervals as $interval) {
                    $timeline['closures'][] = [
                        'tableId' => (int)$tableId,
                        'start' => $interval['start_at'],
                        'end' => $interval['end_at'],
                    ];
                }
            }
            $settings = BookingSettings::get();
            for ($index = 0; $index < 144; $index++) {
                $slotStart = $day->modify('+' . ($index * 10) . ' minutes');
                $timeline['openSlots'][] = BookingSettings::isOpenInterval(
                    $slotStart, $slotStart->modify('+10 minutes'), $settings
                );
            }
        }

        $map = json_decode((string)($hall['MAP'] ?? ''), true);
        $background = $map['attrs']['background'] ?? [];
        $imageId = (int)($background['imageId'] ?? 0);
        $waitlist = ['items' => [], 'history' => [], 'suggestions' => []];
        foreach ($hallIds as $sourceHallId) {
            $sourceWaitlist = WaitlistService::forWorkspace((int)$sourceHallId, $day);
            $waitlist['items'] = array_merge($waitlist['items'], $sourceWaitlist['items']);
            $waitlist['history'] = array_merge($waitlist['history'], $sourceWaitlist['history']);
            $waitlist['suggestions'] += $sourceWaitlist['suggestions'];
        }
        return [
            'hallId' => $hallId, 'halls' => $halls, 'items' => $items, 'tables' => $tables,
            'sourceHalls' => self::halls(),
            'map' => $map, 'backgroundUrl' => $imageId > 0 ? (string)\CFile::GetPath($imageId) : '',
            'backgrounds' => $hall['BACKGROUNDS'] ?? null,
            'waitlist' => $waitlist['items'], 'waitlistHistory' => $waitlist['history'],
            'suggestions' => $waitlist['suggestions'],
            'timeline' => $timeline,
        ];
    }

    public static function occupancy(string $value): array
    {
        $moment = self::moment($value);
        $at = self::bitrixDate($moment);
        $halls = self::halls();
        $byHall = [];
        foreach ($halls as $hall) {
            $byHall[$hall['id']] = $hall + ['total' => 0, 'busy' => 0, 'closed' => 0, 'free' => 0, 'unassigned' => 0];
        }
        $tables = TableRepositoryTable::getList([
            'select' => ['ID', 'HALL_ID'],
            'filter' => ['=ACTIVE' => 'Y', '@HALL_ID' => array_keys($byHall) ?: [0]],
        ]);
        $tableHalls = [];
        while ($table = $tables->fetch()) {
            $tableHalls[(int)$table['ID']] = (int)$table['HALL_ID'];
            $byHall[(int)$table['HALL_ID']]['total']++;
        }
        $occupied = ReservationTableRepositoryTable::getList([
            'select' => ['TABLE_ID'],
            'filter' => [
                '@RESERVATION.STATUS' => self::ACTIVE_STATUSES,
                '<=RESERVATION.START_AT' => $at, '>RESERVATION.END_AT' => $at,
                '@TABLE_ID' => array_keys($tableHalls) ?: [0],
            ],
            'group' => ['TABLE_ID'],
        ]);
        $busyIds = [];
        while ($row = $occupied->fetch()) {
            $tableId = (int)$row['TABLE_ID'];
            $busyIds[] = $tableId;
            $byHall[$tableHalls[$tableId]]['busy']++;
        }
        $closed = AvailabilityService::closures(array_keys($tableHalls), $moment, $moment->modify('+1 minute'));
        foreach (array_keys($closed) as $tableId) {
            if (!in_array($tableId, $busyIds, true)) {
                $byHall[$tableHalls[$tableId]]['closed']++;
            }
        }
        $unassigned = ReservationRepositoryTable::getList([
            'select' => ['ID', 'HALL_ID'],
            'runtime' => [new Entity\ReferenceField('ASSIGNMENT', ReservationTableRepositoryTable::class,
                ['=this.ID' => 'ref.RESERVATION_ID'], ['join_type' => 'left'])],
            'filter' => [
                '@STATUS' => self::ACTIVE_STATUSES,
                '<=START_AT' => $at, '>END_AT' => $at,
                '=ASSIGNMENT.TABLE_ID' => null,
            ],
        ]);
        $withoutHall = 0;
        while ($row = $unassigned->fetch()) {
            $hallId = (int)$row['HALL_ID'];
            if (isset($byHall[$hallId])) {
                $byHall[$hallId]['unassigned']++;
            } else {
                $withoutHall++;
            }
        }
        foreach ($byHall as &$hall) {
            $hall['free'] = $hall['total'] - $hall['busy'] - $hall['closed'];
        }
        unset($hall);
        return ['halls' => array_values($byHall), 'withoutHall' => $withoutHall, 'at' => $value];
    }

    public static function manualAvailableTables($hallId, string $startValue, $duration, string $source): array
    {
        $hallId = self::positiveId($hallId);
        $hall = HallRepositoryTable::getList([
            'select' => ['ID'], 'filter' => ['=ID' => $hallId, '=ACTIVE' => 'Y'], 'limit' => 1,
        ])->fetch();
        if (!$hall) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_HALL_UNAVAILABLE'));
        }
        if ($source === ReservationRepositoryTable::SOURCE_WALK_IN) {
            $now = new \DateTimeImmutable();
            $start = $now->setTime((int)$now->format('H'), (int)$now->format('i'));
        } elseif ($source === ReservationRepositoryTable::SOURCE_PHONE) {
            $start = ReservationService::parseStart($startValue);
        } else {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_SELECT_MANUAL_TYPE'));
        }
        $busy = ReservationService::busyTableIds($hallId, $start, $duration);
        $end = $start->modify('+' . (int)$duration . ' minutes');
        if (!BookingSettings::isOpenInterval($start, $end, BookingSettings::get())) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_WORKING_HOURS'));
        }
        $rows = TableRepositoryTable::getList([
            'select' => ['ID', 'NAME', 'CAPACITY'],
            'filter' => ['=HALL_ID' => $hallId, '=ACTIVE' => 'Y'],
            'order' => ['NAME' => 'ASC'],
        ])->fetchAll();
        $closed = AvailabilityService::closures(array_column($rows, 'ID'), $start, $end);
        $available = [];
        foreach ($rows as $row) {
            $id = (int)$row['ID'];
            if (!in_array($id, $busy, true) && !isset($closed[$id])) {
                $available[] = ['id' => $id, 'name' => (string)$row['NAME'], 'capacity' => (int)$row['CAPACITY']];
            }
        }
        return $available;
    }

    public static function availableTables($reservationId, $hallId, bool $allowMove = false, ?array $interval = null): array
    {
        $reservation = self::detail($reservationId);
        $hallId = self::positiveId($hallId);
        if ((!$allowMove && $reservation['tables']) || !in_array($reservation['status'], self::ACTIVE_STATUSES, true)) {
            throw new \DomainException(Loc::getMessage('RB_ADMIN_READ_CANNOT_ASSIGN_TABLES'));
        }
        $hall = HallRepositoryTable::getList([
            'select' => ['ID'], 'filter' => ['=ID' => $hallId, '=ACTIVE' => 'Y'], 'limit' => 1,
        ])->fetch();
        if (!$hall) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_HALL_UNAVAILABLE'));
        }
        [$start, $end] = $interval ?? [
            self::moment(str_replace(' ', 'T', $reservation['start'])),
            self::moment(str_replace(' ', 'T', $reservation['end'])),
        ];
        $busy = ReservationTableRepositoryTable::getList([
            'select' => ['TABLE_ID'],
            'filter' => [
                '=RESERVATION.HALL_ID' => $hallId, '@RESERVATION.STATUS' => self::ACTIVE_STATUSES,
                '!=RESERVATION_ID' => $reservation['id'],
                '<RESERVATION.START_AT' => self::bitrixDate($end),
                '>RESERVATION.END_AT' => self::bitrixDate($start),
            ],
            'group' => ['TABLE_ID'],
        ]);
        $busyIds = [];
        while ($row = $busy->fetch()) {
            $busyIds[] = (int)$row['TABLE_ID'];
        }
        $allTableIds = [];
        $tableRows = TableRepositoryTable::getList([
            'select' => ['ID'], 'filter' => ['=HALL_ID' => $hallId, '=ACTIVE' => 'Y'],
        ]);
        while ($tableRow = $tableRows->fetch()) {
            $allTableIds[] = (int)$tableRow['ID'];
        }
        $closedIds = array_keys(AvailabilityService::closures($allTableIds, $start, $end));
        $rows = TableRepositoryTable::getList([
            'select' => ['ID', 'NAME', 'CAPACITY'],
            'filter' => ['=HALL_ID' => $hallId, '=ACTIVE' => 'Y'],
            'order' => ['NAME' => 'ASC'],
        ]);
        $tables = [];
        while ($row = $rows->fetch()) {
            if (!in_array((int)$row['ID'], $busyIds, true) && !in_array((int)$row['ID'], $closedIds, true)) {
                $tables[] = ['id' => (int)$row['ID'], 'name' => (string)$row['NAME'], 'capacity' => (int)$row['CAPACITY']];
            }
        }
        return $tables;
    }

    public static function dashboard($days): array
    {
        if (!in_array((int)$days, [7, 30], true)) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_INVALID_PERIOD'));
        }
        $days = (int)$days;
        $today = new \DateTimeImmutable('today');
        $first = $today->modify('-' . ($days - 1) . ' days');
        $series = [];
        for ($i = 0; $i < $days; $i++) {
            $key = $first->modify('+' . $i . ' days')->format('Y-m-d');
            $series[$key] = 0;
        }
        $metrics = ['total' => 0, 'guests' => 0, 'new' => 0, 'unassigned' => 0, 'canceled' => 0];
        $rows = ReservationRepositoryTable::getList([
            'select' => ['ID', 'STATUS', 'GUEST_COUNT', 'START_AT'],
            'filter' => [
                '>=START_AT' => self::bitrixDate($first),
                '<START_AT' => self::bitrixDate($today->modify('+1 day')),
            ],
        ]);
        $activeIds = [];
        while ($row = $rows->fetch()) {
            $status = (int)$row['STATUS'];
            $series[$row['START_AT']->format('Y-m-d')]++;
            $metrics['total']++;
            if ($status === ReservationRepositoryTable::STATUS_NEW) {
                $metrics['new']++;
            }
            if ($status === ReservationRepositoryTable::STATUS_CANCELED) {
                $metrics['canceled']++;
            }
            if (in_array($status, self::GUEST_STATUSES, true)) {
                $metrics['guests'] += (int)$row['GUEST_COUNT'];
            }
            if (in_array($status, self::ACTIVE_STATUSES, true)) {
                $activeIds[] = (int)$row['ID'];
            }
        }
        if ($activeIds) {
            $links = ReservationTableRepositoryTable::getList([
                'select' => ['RESERVATION_ID'], 'filter' => ['@RESERVATION_ID' => $activeIds],
                'group' => ['RESERVATION_ID'],
            ]);
            $assigned = [];
            while ($link = $links->fetch()) {
                $assigned[] = (int)$link['RESERVATION_ID'];
            }
            $metrics['unassigned'] = count(array_diff($activeIds, $assigned));
        }
        return ['metrics' => $metrics, 'series' => array_map(
            static function ($date, $count) { return ['date' => $date, 'count' => $count]; },
            array_keys($series), array_values($series)
        ), 'from' => $first->format('Y-m-d'), 'to' => $today->format('Y-m-d')];
    }
}
