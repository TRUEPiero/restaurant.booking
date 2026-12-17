<?php

namespace Restaurant\Booking;

use Bitrix\Main\Entity\ExpressionField;
use Bitrix\Main\Localization\Loc;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\ReservationRepositoryTable;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable;
use Restaurant\Booking\Repo\TableRepositoryTable;

Loc::loadMessages(__DIR__ . '/adminreservationread.php');

final class HostessWorkspaceService
{
    private ReservationReadService $reservations;

    public function __construct(ReservationReadService $reservations)
    {
        $this->reservations = $reservations;
    }

    public function workspace($hallId, \DateTimeImmutable $moment): array
    {
        $day = $moment->setTime(0, 0);
        $sourceHalls = $this->reservations->halls();
        [$hallId, $hall, $halls] = $this->selectedHall($hallId, $sourceHalls);
        $hallIds = $hall['HALL_IDS'] ?? [$hallId];
        $visits = $this->reservations->dayVisits($hallIds, $moment);
        $items = $visits['items'];
        $tables = $hall ? $this->tables($hallIds, $hall, $moment, $visits) : [];
        $timeline = $this->timeline($day, $items, array_column($tables, 'id'), (bool)$hall);
        $waitlist = $this->waitlist($hallIds, $day);

        $map = json_decode((string)($hall['MAP'] ?? ''), true);
        if ($map && strpos($hall['MAP'], '"artId"') !== false) {
            HallMedia::decorate($map);
        }
        $background = $map['attrs']['background'] ?? [];
        $imageId = (int)($background['imageId'] ?? 0);
        $now = RestaurantService::now($this->reservations->restaurantId());
        $zone = $now->getTimezone()->getName();
        return [
            'siteClock' => $now->format('Y-m-d\TH:i:s'), 'timeZone' => $zone,
            'hallId' => $hallId, 'halls' => $halls, 'items' => $items, 'tables' => $tables,
            'sourceHalls' => $sourceHalls,
            'map' => $map, 'backgroundUrl' => $imageId > 0 ? (string)\CFile::GetPath($imageId) : '',
            'backgrounds' => $hall['BACKGROUNDS'] ?? null,
            'waitlist' => $waitlist['items'], 'waitlistHistory' => $waitlist['history'],
            'suggestions' => $waitlist['suggestions'],
            'timeline' => $timeline,
        ];
    }

    public function manualAvailableTables($hallId, string $startValue, $duration, string $source): array
    {
        $hallId = ReservationValidator::positiveId($hallId);
        $this->requireActiveHall($hallId);
        if ($source === ReservationRepositoryTable::SOURCE_WALK_IN) {
            $now = RestaurantService::wallNow($this->reservations->restaurantId());
            $start = $now->setTime((int)$now->format('H'), (int)$now->format('i'));
        } elseif ($source === ReservationRepositoryTable::SOURCE_PHONE) {
            $start = ReservationValidator::parseStart($startValue, $this->reservations->restaurantId());
        } else {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_SELECT_MANUAL_TYPE'));
        }
        $visit = ReservationValidator::visitInterval($start, $duration);
        if (!BookingSettings::isOpenInterval($start, $visit->getEnd(), BookingSettings::get($this->reservations->restaurantId()))) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_WORKING_HOURS'));
        }

        return (new ReservationAvailabilityService($visit))->getAvailableTables($hallId);
    }

    public function availableTables($reservationId, $hallId, bool $allowMove = false, ?array $interval = null): array
    {
        $reservation = $this->reservations->detail($reservationId);
        $hallId = ReservationValidator::positiveId($hallId);
        if ((!$allowMove && $reservation['tables']) || !in_array($reservation['status'], ReservationRepositoryTable::OCCUPYING_STATUSES, true)) {
            throw new \DomainException(Loc::getMessage('RB_ADMIN_READ_CANNOT_ASSIGN_TABLES'));
        }
        $this->requireActiveHall($hallId);
        [$start, $end] = $interval ?? [
            ReservationValidator::moment(str_replace(' ', 'T', $reservation['start'])),
            ReservationValidator::moment(str_replace(' ', 'T', $reservation['end'])),
        ];
        $availability = new ReservationAvailabilityService(new ReservationInterval($start, $end));
        return $availability->getAvailableTables($hallId, $reservation['id']);
    }

    private function requireActiveHall(int $hallId): void
    {
        $hall = HallRepositoryTable::getList([
            'select' => ['ID'], 'filter' => $this->reservations->scope() + ['=ID' => $hallId, '=ACTIVE' => 'Y'], 'limit' => 1,
        ])->fetch();
        if (!$hall) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_HALL_UNAVAILABLE'));
        }
    }

    private function selectedHall($hallId, array $halls): array
    {
        if (BookingSettings::get($this->reservations->restaurantId())['COMBINE_HALLS'] === 'Y') {
            $groups = HallGroupService::groups(HallService::getWithTables($this->reservations->restaurantId()));
            $halls = array_map(static function ($item) {
                return ['id' => (int)$item['ID'], 'name' => (string)$item['NAME'],
                    'hallIds' => $item['HALL_IDS']];
            }, $groups);
        }
        $hallId = $hallId === null || $hallId === '' ? ($halls[0]['id'] ?? 0) : ReservationValidator::positiveId($hallId);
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
                    'filter' => $this->reservations->scope() + ['=ID' => $hallId, '=ACTIVE' => 'Y'],
                    'limit' => 1,
                ])->fetch();
            }
            if (!$hall) {
                throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_HALL_UNAVAILABLE'));
            }
        }
        return [$hallId, $hall, $halls];
    }

    private function tables(array $hallIds, array $hall, \DateTimeImmutable $moment, array $visits): array
    {
        $closed = [];
        $tableRows = TableRepositoryTable::getList([
            'select' => ['ID', 'NAME', 'CAPACITY', 'CODE', 'HALL_ID', 'JOIN_IDS'],
            'filter' => ['@HALL_ID' => $hallIds, '=ACTIVE' => 'Y'],
            'order' => ['NAME' => 'ASC'],
        ]);
        $tableRows = $tableRows->fetchAll();
        if ($tableRows) {
            $closed = AvailabilityService::closures(array_column($tableRows, 'ID'), $moment, $moment->modify('+1 second'));
        }
        $busyUntil = [];
        foreach ($visits['items'] as $item) {
            if (!isset($visits['currentVisits'][$item['id']])) {
                continue;
            }
            foreach ($item['tables'] as $table) {
                $id = $table['id'];
                $busyUntil[$id] = max($busyUntil[$id] ?? '', $item['end']);
            }
        }

        $pos = class_exists(RKeeperService::class) ? RKeeperService::status($this->reservations->restaurantId()) : [];
        $next = $this->nextStarts(array_column($tableRows, 'ID'), $moment);
        $tables = [];
        foreach ($tableRows as $row) {
            $id = (int)$row['ID'];
            $tables[] = [
                'id' => $id,
                'hallId' => (int)$row['HALL_ID'],
                'hallName' => (string)($hall['HALL_NAMES'][(int)$row['HALL_ID']] ?? ''),
                'name' => (string)$row['NAME'],
                'capacity' => (int)$row['CAPACITY'],
                'joinIds' => json_decode($row['JOIN_IDS'] ?? '[]', true) ?: [],
                'code' => (string)$row['CODE'],
                'state' => isset($busyUntil[$id]) ? 'busy' : (isset($closed[$id]) ? 'closed' : 'free'),
                'pos' => $pos[$id] ?? null,
                'busyUntil' => $busyUntil[$id] ?? null,
                'nextStart' => $next[$id] ?? null,
            ];
        }
        return $tables;
    }

    private function nextStarts(array $ids, \DateTimeImmutable $moment): array
    {
        if (!$ids) {
            return [];
        }
        $rows = ReservationTableRepositoryTable::getList([
            'select' => ['TABLE_ID', 'NEXT_START'],
            'runtime' => [new ExpressionField('NEXT_START', 'MIN(%s)', ['RESERVATION.START_AT'])],
            'filter' => [
                '@TABLE_ID' => $ids,
                '@RESERVATION.STATUS' => ReservationRepositoryTable::OCCUPYING_STATUSES,
                '>RESERVATION.START_AT' => ReservationReadService::bitrixDate($moment),
            ],
            'group' => ['TABLE_ID'],
        ]);
        $starts = [];
        while ($row = $rows->fetch()) {
            $date = $row['NEXT_START'];
            $starts[(int)$row['TABLE_ID']] = is_object($date)
                ? $date->format('Y-m-d H:i') : substr((string)$date, 0, 16);
        }
        return $starts;
    }

    private function timeline(\DateTimeImmutable $day, array $items, array $tableIds, bool $hasHall): array
    {
        $timeline = ['visits' => [], 'closures' => [], 'openSlots' => []];
        if (!$hasHall) {
            return $timeline;
        }
        $activeTableIds = array_fill_keys(array_map('intval', $tableIds), true);
        foreach ($items as $item) {
            if (!in_array($item['status'], ReservationStatus::GUEST_STATUSES, true)) {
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
        $settings = BookingSettings::get($this->reservations->restaurantId());
        for ($index = 0; $index < 144; $index++) {
            $slotStart = $day->modify('+' . ($index * 10) . ' minutes');
            $timeline['openSlots'][] = BookingSettings::isOpenInterval(
                $slotStart, $slotStart->modify('+10 minutes'), $settings
            );
        }
        return $timeline;
    }

    private function waitlist(array $hallIds, \DateTimeImmutable $day): array
    {
        $waitlist = ['items' => [], 'history' => [], 'suggestions' => []];
        foreach ($hallIds as $sourceHallId) {
            $sourceWaitlist = WaitlistService::forWorkspace((int)$sourceHallId, $day, $this->reservations->restaurantId());
            $waitlist['items'] = array_merge($waitlist['items'], $sourceWaitlist['items']);
            $waitlist['history'] = array_merge($waitlist['history'], $sourceWaitlist['history']);
            $waitlist['suggestions'] += $sourceWaitlist['suggestions'];
        }
        return $waitlist;
    }
}
