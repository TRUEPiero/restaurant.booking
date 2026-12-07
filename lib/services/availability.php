<?php

namespace Restaurant\Booking;

use Bitrix\Main\Type\DateTime as BitrixDateTime;
use Restaurant\Booking\Repo\ReservationRepositoryTable;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable;
use Restaurant\Booking\Repo\TableClosureRepositoryTable;

class AvailabilityService
{
    public const LOCK_NAME = 'restaurant_booking_availability';

    private static function date(\DateTimeImmutable $date): BitrixDateTime
    {
        return BitrixDateTime::createFromTimestamp($date->getTimestamp());
    }

    public static function closures(array $tableIds, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        if (!$tableIds) {
            return [];
        }
        $rows = TableClosureRepositoryTable::getList([
            'select' => ['ID', 'TABLE_ID', 'START_AT', 'END_AT'],
            'filter' => [
                '@TABLE_ID' => $tableIds,
                '<START_AT' => self::date($end),
                '>END_AT' => self::date($start),
            ],
            'order' => ['START_AT' => 'ASC'],
        ]);
        $result = [];
        while ($row = $rows->fetch()) {
            $result[(int)$row['TABLE_ID']][] = [
                'start_at' => $row['START_AT']->format('Y-m-d\TH:i'),
                'end_at' => $row['END_AT']->format('Y-m-d\TH:i'),
            ];
        }
        return $result;
    }

    public static function affectedReservations(\DateTimeImmutable $start, \DateTimeImmutable $end, ?int $tableId = null): array
    {
        $filter = [
            '@STATUS' => [ReservationRepositoryTable::STATUS_NEW, ReservationRepositoryTable::STATUS_APPROVED],
            '<START_AT' => self::date($end),
            '>END_AT' => self::date($start > new \DateTimeImmutable() ? $start : new \DateTimeImmutable()),
        ];
        if ($tableId !== null) {
            $links = ReservationTableRepositoryTable::getList([
                'select' => ['RESERVATION_ID'], 'filter' => ['=TABLE_ID' => $tableId],
            ]);
            $ids = [];
            while ($link = $links->fetch()) {
                $ids[] = (int)$link['RESERVATION_ID'];
            }
            if (!$ids) {
                return [];
            }
            $filter['@ID'] = $ids;
        }
        $rows = ReservationRepositoryTable::getList([
            'select' => ['ID', 'START_AT', 'END_AT'], 'filter' => $filter,
            'order' => ['START_AT' => 'ASC'],
        ]);
        $result = [];
        while ($row = $rows->fetch()) {
            $result[] = $row;
        }
        return $result;
    }

    public static function affectedBySettings(array $settings): array
    {
        $rows = ReservationRepositoryTable::getList([
            'select' => ['ID', 'START_AT', 'END_AT'],
            'filter' => [
                '@STATUS' => [ReservationRepositoryTable::STATUS_NEW, ReservationRepositoryTable::STATUS_APPROVED],
                '>END_AT' => self::date(new \DateTimeImmutable()),
            ],
        ]);
        $ids = [];
        while ($row = $rows->fetch()) {
            $start = (new \DateTimeImmutable())->setTimestamp($row['START_AT']->getTimestamp());
            $end = (new \DateTimeImmutable())->setTimestamp($row['END_AT']->getTimestamp());
            if (!BookingSettings::isOpenInterval($start, $end, $settings)) {
                $ids[] = (int)$row['ID'];
            }
        }
        return $ids;
    }

    public static function addClosure(int $tableId, \DateTimeImmutable $start, \DateTimeImmutable $end, string $reason): int
    {
        if ($tableId < 1 || $end <= $start || $end <= new \DateTimeImmutable() || mb_strlen($reason) > 1000) {
            throw new \InvalidArgumentException('Проверьте период и причину закрытия.');
        }
        $result = TableClosureRepositoryTable::add([
            'TABLE_ID' => $tableId, 'START_AT' => self::date($start),
            'END_AT' => self::date($end), 'REASON' => $reason,
        ]);
        if (!$result->isSuccess()) {
            throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
        }
        return (int)$result->getId();
    }

    public static function removeTableClosures(int $tableId): void
    {
        $rows = TableClosureRepositoryTable::getList(['select' => ['ID'], 'filter' => ['=TABLE_ID' => $tableId]]);
        while ($row = $rows->fetch()) {
            $result = TableClosureRepositoryTable::delete((int)$row['ID']);
            if (!$result->isSuccess()) {
                throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
            }
        }
    }
}
