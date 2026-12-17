<?php

namespace Restaurant\Booking;

use Bitrix\Main\Type\DateTime as BitrixDateTime;
use DateTimeImmutable;
use Restaurant\Booking\Repo\ReservationRepositoryTable;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable;
use Restaurant\Booking\Repo\TableClosureRepositoryTable;
use Restaurant\Booking\Repo\TableRepositoryTable;

final class ReservationAvailabilityService
{
    private ReservationInterval $range;

    public function __construct(ReservationInterval $range)
    {
        $this->range = $range;
    }

    private function busyFilter(): array
    {
        return [
            '@RESERVATION.STATUS' => ReservationRepositoryTable::OCCUPYING_STATUSES,
            '<RESERVATION.START_AT' => BitrixDateTime::createFromTimestamp($this->range->getEnd()->getTimestamp()),
            '>RESERVATION.END_AT' => BitrixDateTime::createFromTimestamp($this->range->getStart()->getTimestamp()),
        ];
    }

    private static function tableIds(array $filter): array
    {
        $rows = ReservationTableRepositoryTable::getList([
            'select' => ['TABLE_ID'],
            'filter' => $filter,
            'group' => ['TABLE_ID'],
        ]);
        $ids = [];
        while ($row = $rows->fetch()) {
            $ids[] = (int)$row['TABLE_ID'];
        }
        return $ids;
    }

    public static function busyAt(array $tableIds, DateTimeImmutable $moment): array
    {
        if (!$tableIds) {
            return [];
        }
        $at = BitrixDateTime::createFromTimestamp($moment->getTimestamp());
        return self::tableIds([
            '@TABLE_ID' => $tableIds,
            '@RESERVATION.STATUS' => ReservationRepositoryTable::OCCUPYING_STATUSES,
            '<=RESERVATION.START_AT' => $at,
            '>RESERVATION.END_AT' => $at,
        ]);
    }

    public function getBusyTableIds(int $hallId, int $excludeReservationId = 0): array
    {
        $filter = $this->busyFilter();
        $filter['=RESERVATION.HALL_ID'] = $hallId;
        if ($excludeReservationId > 0) {
            $filter['!=RESERVATION_ID'] = $excludeReservationId;
        }
        return self::tableIds($filter);
    }

    /** @return array<int, ReservationInterval[]> */
    public function getBusyIntervals(int $hallId): array
    {
        return $this->readIntervals(['=RESERVATION.HALL_ID' => $hallId]);
    }

    private function readIntervals(array $scope): array
    {
        $rows = ReservationTableRepositoryTable::getList([
            'select' => [
                'TABLE_ID',
                'BOOKING_START' => 'RESERVATION.START_AT',
                'BOOKING_END' => 'RESERVATION.END_AT',
            ],
            'filter' => $this->busyFilter() + $scope,
            'order' => ['RESERVATION.START_AT' => 'ASC'],
        ]);
        $intervals = [];
        while ($row = $rows->fetch()) {
            $intervals[(int)$row['TABLE_ID']][] = self::fromDates($row['BOOKING_START'], $row['BOOKING_END']);
        }
        return $intervals;
    }

    public static function fromDates($start, $end): ReservationInterval
    {
        $date = new DateTimeImmutable();
        return new ReservationInterval(
            $date->setTimestamp($start->getTimestamp()),
            $date->setTimestamp($end->getTimestamp())
        );
    }

    public static function formatIntervals(array $byTable): array
    {
        $result = [];
        foreach ($byTable as $id => $intervals) {
            foreach ($intervals as $interval) {
                $result[$id][] = [
                    'start_at' => $interval->getStart()->format('Y-m-d\TH:i'),
                    'end_at' => $interval->getEnd()->format('Y-m-d\TH:i'),
                ];
            }
        }
        return $result;
    }

    public static function intersectsAny(ReservationInterval $visit, array $intervals): bool
    {
        foreach ($intervals as $interval) {
            if ($visit->overlaps($interval)) {
                return true;
            }
        }
        return false;
    }

    /** @return array<int, ReservationInterval[]> */
    public function getClosedIntervals(array $tableIds): array
    {
        if (!$tableIds) {
            return [];
        }
        $rows = TableClosureRepositoryTable::getList([
            'select' => ['ID', 'TABLE_ID', 'START_AT', 'END_AT'],
            'filter' => [
                '@TABLE_ID' => $tableIds,
                '<START_AT' => BitrixDateTime::createFromTimestamp($this->range->getEnd()->getTimestamp()),
                '>END_AT' => BitrixDateTime::createFromTimestamp($this->range->getStart()->getTimestamp()),
            ],
            'order' => ['START_AT' => 'ASC'],
        ]);
        $result = class_exists(RKeeperService::class) ? RKeeperService::closures($tableIds, $this->range) : [];
        while ($row = $rows->fetch()) {
            $result[(int)$row['TABLE_ID']][] = self::fromDates(
                $row['START_AT'], $row['END_AT']
            );
        }
        return $result;
    }

    private static function matchingIds(array $byTable, ?ReservationInterval $visit): array
    {
        $ids = [];
        if ($visit) {
            foreach ($byTable as $id => $intervals) {
                if (self::intersectsAny($visit, $intervals)) {
                    $ids[] = (int)$id;
                }
            }
        }
        return $ids;
    }

    public function hallAvailability(int $hallId, ?ReservationInterval $visit): array
    {
        $busy = $this->getBusyIntervals($hallId);
        $tables = TableRepositoryTable::getList([
            'select' => ['ID'],
            'filter' => ['=HALL_ID' => $hallId, '=ACTIVE' => 'Y'],
        ]);
        $closed = $this->getClosedIntervals(array_column($tables->fetchAll(), 'ID'));

        return [
            'busy_table_ids' => self::matchingIds($busy, $visit),
            'busy_table_intervals' => (object)self::formatIntervals($busy),
            'closed_table_ids' => self::matchingIds($closed, $visit),
            'closed_table_intervals' => (object)self::formatIntervals($closed),
        ];
    }

    public function blockedIntervals(array $tableIds): array
    {
        if (!$tableIds) {
            return [];
        }
        $blocked = $this->readIntervals(['@TABLE_ID' => $tableIds]);
        foreach ($this->getClosedIntervals($tableIds) as $id => $closures) {
            $blocked[$id] = array_merge($blocked[$id] ?? [], $closures);
        }
        return $blocked;
    }

    public function getAvailableTables(int $hallId, int $excludeReservationId = 0): array
    {
        $busy = array_flip($this->getBusyTableIds($hallId, $excludeReservationId));
        $rows = TableRepositoryTable::getList([
            'select' => ['ID', 'NAME', 'CAPACITY'],
            'filter' => ['=HALL_ID' => $hallId, '=ACTIVE' => 'Y'],
            'order' => ['NAME' => 'ASC'],
        ]);
        $tables = [];
        while ($row = $rows->fetch()) {
            $id = (int)$row['ID'];
            if (!isset($busy[$id])) {
                $tables[$id] = ['id' => $id, 'name' => (string)$row['NAME'], 'capacity' => (int)$row['CAPACITY']];
            }
        }
        $closed = $this->getClosedIntervals(array_keys($tables));
        return array_values(array_diff_key($tables, $closed));
    }
}
