<?php

namespace Restaurant\Booking;

use Bitrix\Main\Entity;
use Bitrix\Main\Localization\Loc;
use Restaurant\Booking\Repo\ReservationRepositoryTable;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable;
use Restaurant\Booking\Repo\TableRepositoryTable;

Loc::loadMessages(__DIR__ . '/adminreservationread.php');

final class BookingStatisticsService
{
    private ReservationReadService $reservations;

    public function __construct(ReservationReadService $reservations)
    {
        $this->reservations = $reservations;
    }

    public function occupancy(\DateTimeImmutable $moment): array
    {
        $at = ReservationReadService::bitrixDate($moment);
        $halls = $this->reservations->halls();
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
        $busyIds = ReservationAvailabilityService::busyAt(array_keys($tableHalls), $moment);
        foreach ($busyIds as $tableId) {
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
            'filter' => $this->reservations->scope() + [
                '@STATUS' => ReservationRepositoryTable::OCCUPYING_STATUSES,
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
        return ['halls' => array_values($byHall), 'withoutHall' => $withoutHall, 'at' => $moment->format('Y-m-d\TH:i')];
    }

    public function dashboard($days): array
    {
        if (!in_array((int)$days, [7, 30], true)) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_INVALID_PERIOD'));
        }
        $days = (int)$days;
        $id = $this->reservations->restaurantId();
        $today = $id ? RestaurantService::wallNow($id)->setTime(0, 0) : new \DateTimeImmutable('today');
        $first = $today->modify('-' . ($days - 1) . ' days');
        $series = [];
        for ($i = 0; $i < $days; $i++) {
            $key = $first->modify('+' . $i . ' days')->format('Y-m-d');
            $series[$key] = 0;
        }
        $metrics = ['total' => 0, 'guests' => 0, 'new' => 0, 'unassigned' => 0, 'canceled' => 0];
        $rows = ReservationRepositoryTable::getList([
            'select' => ['ID', 'STATUS', 'GUEST_COUNT', 'START_AT'],
            'filter' => $this->reservations->scope() + [
                '>=START_AT' => ReservationReadService::bitrixDate($first),
                '<START_AT' => ReservationReadService::bitrixDate($today->modify('+1 day')),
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
            if (in_array($status, ReservationStatus::GUEST_STATUSES, true)) {
                $metrics['guests'] += (int)$row['GUEST_COUNT'];
            }
            if (in_array($status, ReservationRepositoryTable::OCCUPYING_STATUSES, true)) {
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
