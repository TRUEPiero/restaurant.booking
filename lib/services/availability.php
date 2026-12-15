<?php

namespace Restaurant\Booking;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime as BitrixDateTime;
use Restaurant\Booking\Repo\ReservationRepositoryTable;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable;
use Restaurant\Booking\Repo\TableClosureRepositoryTable;
use Restaurant\Booking\Repo\TableRepositoryTable;

Loc::loadMessages(__FILE__);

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
        $availability = new ReservationAvailabilityService(new ReservationInterval($start, $end));
        return ReservationAvailabilityService::formatIntervals($availability->getClosedIntervals($tableIds));
    }

    public static function affectedReservations(\DateTimeImmutable $start, \DateTimeImmutable $end, ?int $tableId = null): array
    {
        $filter = [
            '@STATUS' => ReservationRepositoryTable::OCCUPYING_STATUSES,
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
                '@STATUS' => ReservationRepositoryTable::OCCUPYING_STATUSES,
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
            throw new BookingValidationException(
                BookingFailure::CLOSURE_REQUIRED,
                Loc::getMessage('RB_AVAIL_CHECK_CLOSURE')
            );
        }
        $result = TableClosureRepositoryTable::add([
            'TABLE_ID' => $tableId, 'START_AT' => self::date($start),
            'END_AT' => self::date($end), 'REASON' => $reason,
        ]);
        if (!$result->isSuccess()) {
            throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
        }
        HostessUpdates::changed();
        return (int)$result->getId();
    }

    public static function createTableClosure(int $tableId, string $startValue, string $endValue, string $reason, ?array $confirmedIds = null): array
    {
        $timeZoneName = Option::get('main', 'default_time_zone', '');
        $timeZone = $timeZoneName !== '' ? new \DateTimeZone($timeZoneName) : null;
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $startValue, $timeZone);
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $endValue, $timeZone);
        if (!$start || !$end || $start->format('Y-m-d\TH:i') !== $startValue
            || $end->format('Y-m-d\TH:i') !== $endValue || $end <= $start
            || $end <= new \DateTimeImmutable() || mb_strlen($reason) > 1000) {
            throw new BookingValidationException(
                BookingFailure::INVALID_CLOSURE,
                Loc::getMessage('RB_AVAIL_INVALID_CLOSURE')
            );
        }
        try {
            $locks = AvailabilityLocks::catalog();
        } catch (BookingConflictException $error) {
            throw new \RuntimeException(Loc::getMessage('RB_AVAIL_AVAILABILITY_BUSY'));
        }
        try {
            if ($tableId < 1 || !TableRepositoryTable::getById($tableId)->fetch()) {
                throw new BookingValidationException(
                    BookingFailure::TABLE_NOT_FOUND,
                    Loc::getMessage('RB_AVAIL_TABLE_NOT_FOUND')
                );
            }
            $affectedIds = array_map(static function (array $reservation): int {
                return (int)$reservation['ID'];
            }, self::affectedReservations($start, $end, $tableId));
            sort($affectedIds);
            if ($confirmedIds !== null) {
                $confirmedIds = array_map('intval', $confirmedIds);
                sort($confirmedIds);
            }
            if ($affectedIds && $confirmedIds !== $affectedIds) {
                return ['id' => null, 'affectedIds' => $affectedIds];
            }

            return ['id' => self::addClosure($tableId, $start, $end, $reason), 'affectedIds' => []];
        } finally {
            $locks->release();
        }
    }

    public static function removeTableClosures(int $tableId): void
    {
        $rows = TableClosureRepositoryTable::getList(['select' => ['ID'], 'filter' => ['=TABLE_ID' => $tableId]]);
        $changed = false;
        while ($row = $rows->fetch()) {
            $result = TableClosureRepositoryTable::delete((int)$row['ID']);
            if (!$result->isSuccess()) {
                throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
            }
            $changed = true;
        }
        if ($changed) {
            HostessUpdates::changed();
        }
    }
}
