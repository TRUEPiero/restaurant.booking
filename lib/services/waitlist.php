<?php

namespace Restaurant\Booking;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime as BitrixDateTime;
use Restaurant\Booking\Repo\TableRepositoryTable;
use Restaurant\Booking\Repo\WaitlistRepositoryTable;

Loc::loadMessages(__FILE__);

class WaitlistService
{
    private static function bitrixDate(\DateTimeImmutable $date): BitrixDateTime
    {
        return BitrixDateTime::createFromTimestamp($date->getTimestamp());
    }

    public static function create($startValue, $guestCount, $name, $phone, $comment,
        int $hallId = 0, int $tableId = 0): int
    {
        $locks = AvailabilityLocks::acquire($hallId);
        try {
            return self::createLocked($startValue, $guestCount, $name, $phone, $comment, $hallId, $tableId);
        } finally {
            $locks->release();
        }
    }

    private static function createLocked($startValue, $guestCount, $name, $phone, $comment,
        int $hallId = 0, int $tableId = 0): int
    {
        $start = ReservationService::parseStart($startValue);
        $end = $start->modify('+' . ReservationService::DEFAULT_DURATION_MINUTES . ' minutes');
        if (!BookingSettings::isOpenInterval($start, $end, BookingSettings::get())) {
            throw new BookingValidationException(
                BookingFailure::OUTSIDE_WORKING_HOURS,
                Loc::getMessage('RB_WAIT_WORKING_HOURS')
            );
        }
        if (!is_scalar($guestCount) || !ctype_digit((string)$guestCount)
            || (int)$guestCount < 1 || (int)$guestCount > 1000) {
            throw new BookingValidationException(
                BookingFailure::GUESTS_REQUIRED,
                Loc::getMessage('RB_WAIT_GUEST_COUNT_REQUIRED')
            );
        }
        if (!is_string($name) || !is_string($phone) || !is_string($comment)) {
            throw new BookingValidationException(
                BookingFailure::CHECK_CONTACT,
                Loc::getMessage('RB_WAIT_CHECK_CONTACT')
            );
        }
        $name = trim($name);
        $phone = trim($phone);
        $comment = trim($comment);
        if (mb_strlen($name) > 255 || mb_strlen($phone) > 50
            || mb_strlen($comment) > ReservationService::MAX_COMMENT_LENGTH) {
            throw new BookingValidationException(
                BookingFailure::CONTACT_TOO_LONG,
                Loc::getMessage('RB_WAIT_CONTACT_TOO_LONG')
            );
        }
        if ($phone !== '') {
            $digits = preg_replace('/\D+/', '', $phone);
            if (!preg_match('/^\+?[0-9()\s-]+$/', $phone)
                || strlen($digits) < 10 || strlen($digits) > 15) {
                throw new BookingValidationException(
                    BookingFailure::INVALID_PHONE,
                    Loc::getMessage('RB_WAIT_PHONE_INVALID')
                );
            }
        }

        $result = WaitlistRepositoryTable::add([
            'REQUESTED_AT' => self::bitrixDate($start),
            'END_AT' => self::bitrixDate($end),
            'GUEST_COUNT' => (int)$guestCount,
            'CONTACT_NAME' => $name,
            'CONTACT_PHONE' => $phone,
            'COMMENT_TEXT' => $comment,
            'HALL_ID' => $hallId > 0 ? $hallId : null,
            'TABLE_ID' => $tableId > 0 ? $tableId : null,
            'STATUS' => WaitlistRepositoryTable::STATUS_WAITING,
            'CREATED_AT' => new BitrixDateTime(),
        ]);
        if (!$result->isSuccess()) {
            throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
        }
        HostessUpdates::changed();
        return (int)$result->getId();
    }

    public static function createPublic(int $hallId, int $tableId, $startValue,
        $guestCount, $name, $phone, $comment): int
    {
        $locks = AvailabilityLocks::acquire($hallId);
        try {
            return self::createPublicLocked($hallId, $tableId, $startValue, $guestCount, $name, $phone, $comment);
        } finally {
            $locks->release();
        }
    }

    private static function createPublicLocked(int $hallId, int $tableId, $startValue,
        $guestCount, $name, $phone, $comment): int
    {
        if (!is_string($name) || !is_string($phone) || trim($name) === '' || trim($phone) === '') {
            throw new BookingValidationException(
                BookingFailure::CONTACT_REQUIRED,
                Loc::getMessage('RB_WAIT_CONTACT_REQUIRED')
            );
        }
        if (mb_strlen(trim($name)) > 255) {
            throw new BookingValidationException(
                BookingFailure::NAME_INVALID,
                Loc::getMessage('RB_WAIT_NAME_INVALID')
            );
        }
        $table = TableRepositoryTable::getList([
            'select' => ['ID', 'CAPACITY'],
            'filter' => ['=ID' => $tableId, '=HALL_ID' => $hallId, '=ACTIVE' => 'Y'],
            'limit' => 1,
        ])->fetch();
        if (!$table || (int)$table['CAPACITY'] < (int)$guestCount) {
            throw new BookingValidationException(
                BookingFailure::WAITLIST_CAPACITY_MISMATCH,
                Loc::getMessage('RB_WAIT_CAPACITY_MISMATCH')
            );
        }
        $start = ReservationService::parseStart($startValue);
        $visit = ReservationInterval::fromDuration($start, ReservationService::DEFAULT_DURATION_MINUTES);
        $availability = new ReservationAvailabilityService($visit);
        if (!in_array($tableId, $availability->getBusyTableIds($hallId), true)) {
            throw new BookingConflictException(
                BookingFailure::WAITLIST_TABLE_FREE,
                Loc::getMessage('RB_WAIT_TABLE_FREE')
            );
        }
        if ($availability->getClosedIntervals([$tableId])) {
            throw new BookingConflictException(
                BookingFailure::TABLE_CLOSED,
                Loc::getMessage('RB_WAIT_TABLE_CLOSED')
            );
        }
        return self::createLocked($startValue, $guestCount, $name, $phone, $comment, $hallId, $tableId);
    }

    public static function close(int $id): void
    {
        if ($id < 1) {
            throw new BookingValidationException(
                BookingFailure::REQUEST_NOT_FOUND,
                Loc::getMessage('RB_WAIT_REQUEST_NOT_FOUND')
            );
        }
        try {
            $locks = AvailabilityLocks::acquire(null, 0, $id);
        } catch (BookingConflictException $error) {
            throw new BookingConflictException(
                BookingFailure::REQUEST_BUSY,
                Loc::getMessage('RB_WAIT_REQUEST_BUSY')
            );
        }
        try {
            $row = WaitlistRepositoryTable::getById($id)->fetch();
            if (!$row || $row['STATUS'] !== WaitlistRepositoryTable::STATUS_WAITING) {
                throw new BookingConflictException(
                    BookingFailure::REQUEST_PROCESSED,
                    Loc::getMessage('RB_WAIT_REQUEST_PROCESSED')
                );
            }
            $result = WaitlistRepositoryTable::update($id, ['STATUS' => WaitlistRepositoryTable::STATUS_CLOSED]);
            if (!$result->isSuccess()) {
                throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
            }
        } finally {
            $locks->release();
        }
        HostessUpdates::changed();
    }

    public static function reschedule(int $id, $startValue): void
    {
        if ($id < 1) {
            throw new BookingValidationException(
                BookingFailure::REQUEST_NOT_FOUND,
                Loc::getMessage('RB_WAIT_REQUEST_NOT_FOUND')
            );
        }
        $start = ReservationService::parseStart($startValue);
        $end = $start->modify('+' . ReservationService::DEFAULT_DURATION_MINUTES . ' minutes');
        if (!BookingSettings::isOpenInterval($start, $end, BookingSettings::get())) {
            throw new BookingValidationException(
                BookingFailure::OUTSIDE_WORKING_HOURS,
                Loc::getMessage('RB_WAIT_WORKING_HOURS')
            );
        }
        try {
            $locks = AvailabilityLocks::acquire(null, 0, $id);
        } catch (BookingConflictException $error) {
            throw new BookingConflictException(
                BookingFailure::REQUEST_BUSY,
                Loc::getMessage('RB_WAIT_REQUEST_BUSY')
            );
        }
        try {
            $row = WaitlistRepositoryTable::getById($id)->fetch();
            if (!$row || $row['STATUS'] !== WaitlistRepositoryTable::STATUS_WAITING) {
                throw new BookingConflictException(
                    BookingFailure::REQUEST_PROCESSED,
                    Loc::getMessage('RB_WAIT_REQUEST_PROCESSED')
                );
            }
            $result = WaitlistRepositoryTable::update($id, [
                'REQUESTED_AT' => self::bitrixDate($start),
                'END_AT' => self::bitrixDate($end),
            ]);
            if (!$result->isSuccess()) {
                throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
            }
        } finally {
            $locks->release();
        }
        HostessUpdates::changed();
    }

    public static function forWorkspace(int $hallId, \DateTimeImmutable $day): array
    {
        $nextDay = $day->modify('+1 day');
        $rows = WaitlistRepositoryTable::getList([
            'select' => ['ID', 'REQUESTED_AT', 'END_AT', 'GUEST_COUNT', 'CONTACT_NAME',
                'CONTACT_PHONE', 'COMMENT_TEXT', 'CREATED_AT', 'STATUS', 'RESERVATION_ID',
                'HALL_ID', 'TABLE_ID'],
            'filter' => [
                '>=REQUESTED_AT' => self::bitrixDate($day),
                '<REQUESTED_AT' => self::bitrixDate($nextDay),
            ],
            'order' => ['CREATED_AT' => 'ASC', 'ID' => 'ASC'],
        ])->fetchAll();
        $preferredIds = array_values(array_unique(array_filter(array_map(static function ($row) {
            return (int)$row['TABLE_ID'];
        }, $rows))));
        $preferredNames = [];
        if ($preferredIds) {
            $preferredRows = TableRepositoryTable::getList([
                'select' => ['ID', 'NAME'], 'filter' => ['@ID' => $preferredIds],
            ]);
            while ($table = $preferredRows->fetch()) {
                $preferredNames[(int)$table['ID']] = (string)$table['NAME'];
            }
        }
        $items = [];
        $history = [];
        $waitingRows = [];
        foreach ($rows as $row) {
            $item = [
                'id' => (int)$row['ID'],
                'start' => $row['REQUESTED_AT']->format('Y-m-d H:i'),
                'end' => $row['END_AT']->format('Y-m-d H:i'),
                'guests' => (int)$row['GUEST_COUNT'],
                'name' => (string)$row['CONTACT_NAME'],
                'phone' => (string)$row['CONTACT_PHONE'],
                'comment' => (string)$row['COMMENT_TEXT'],
                'created' => $row['CREATED_AT']->format('Y-m-d H:i'),
                'status' => (string)$row['STATUS'],
                'reservationId' => (int)$row['RESERVATION_ID'],
                'hallId' => (int)$row['HALL_ID'],
                'tableId' => (int)$row['TABLE_ID'],
                'tableName' => $preferredNames[(int)$row['TABLE_ID']] ?? '',
            ];
            if ($row['STATUS'] === WaitlistRepositoryTable::STATUS_WAITING) {
                $items[] = $item;
                $waitingRows[] = $row;
            } else {
                $history[] = $item;
            }
        }

        return ['items' => $items, 'history' => $history,
            'suggestions' => self::suggestions($hallId, $waitingRows)];
    }

    private static function suggestions(int $hallId, array $requests): array
    {
        if ($hallId < 1 || !$requests) {
            return [];
        }
        $tables = TableRepositoryTable::getList([
            'select' => ['ID', 'CAPACITY'],
            'filter' => ['=HALL_ID' => $hallId, '=ACTIVE' => 'Y'],
        ])->fetchAll();
        if (!$tables) {
            return [];
        }

        $start = $requests[0]['REQUESTED_AT'];
        $end = $requests[0]['END_AT'];
        foreach ($requests as $request) {
            if ($request['REQUESTED_AT'] < $start) {
                $start = $request['REQUESTED_AT'];
            }
            if ($request['END_AT'] > $end) {
                $end = $request['END_AT'];
            }
        }
        $tableIds = array_map(static function ($table) { return (int)$table['ID']; }, $tables);
        $range = ReservationAvailabilityService::fromDates($start, $end);
        $blocked = (new ReservationAvailabilityService($range))->blockedIntervals($tableIds);

        $suggestions = [];
        $now = new \DateTimeImmutable();
        $settings = BookingSettings::get();
        foreach ($requests as $request) {
            $visit = ReservationAvailabilityService::fromDates($request['REQUESTED_AT'], $request['END_AT']);
            if ($visit->getStart() <= $now || !BookingSettings::isOpenInterval($visit->getStart(), $visit->getEnd(), $settings)) {
                continue;
            }
            foreach ($tables as $table) {
                if ((int)$request['HALL_ID'] > 0 && (int)$request['HALL_ID'] !== $hallId) {
                    continue;
                }
                if ((int)$table['CAPACITY'] < (int)$request['GUEST_COUNT']) {
                    continue;
                }
                $tableId = (int)$table['ID'];
                if (ReservationAvailabilityService::intersectsAny($visit, $blocked[$tableId] ?? [])) {
                    continue;
                }
                $suggestions[$tableId][] = (int)$request['ID'];
            }
        }
        return $suggestions;
    }
}
