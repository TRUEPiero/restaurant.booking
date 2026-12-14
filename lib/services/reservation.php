<?php

namespace Restaurant\Booking;

use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime as BitrixDateTime;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\ReservationRepositoryTable;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable;
use Restaurant\Booking\Repo\TableRepositoryTable;
use Restaurant\Booking\Repo\WaitlistRepositoryTable;

Loc::loadMessages(__FILE__);

class ReservationService
{
    const DEFAULT_DURATION_MINUTES = ReservationValidator::DEFAULT_DURATION_MINUTES;
    const MIN_DURATION_MINUTES = ReservationValidator::MIN_DURATION_MINUTES;
    const MAX_DURATION_MINUTES = ReservationValidator::MAX_DURATION_MINUTES;
    const MAX_TABLES = ReservationValidator::MAX_TABLES;
    const MAX_COMMENT_LENGTH = ReservationValidator::MAX_COMMENT_LENGTH;
    const LOCK_TIMEOUT = 5;

    public static function parseStart($value): \DateTimeImmutable
    {
        return ReservationValidator::parseStart($value);
    }

    private static function toBitrixDateTime(
        \DateTimeImmutable $time
    ): BitrixDateTime {
        return BitrixDateTime::createFromTimestamp(
            $time->getTimestamp()
        );
    }

    public static function visitInterval(\DateTimeImmutable $start, $durationMinutes): ReservationInterval
    {
        return ReservationValidator::visitInterval($start, $durationMinutes);
    }

    /**
     * Получение ID занятых столиков.
     */
    public static function busyTableIds(
        $hallId,
        \DateTimeImmutable $start,
        $durationMinutes = self::DEFAULT_DURATION_MINUTES
    ): array {
        $availability = new ReservationAvailabilityService(self::visitInterval($start, $durationMinutes));
        return $availability->getBusyTableIds((int)$hallId);
    }

    public static function busyTableIntervals(
        $hallId,
        \DateTimeImmutable $start,
        $durationMinutes = self::DEFAULT_DURATION_MINUTES
    ): array {
        $availability = new ReservationAvailabilityService(self::visitInterval($start, $durationMinutes));
        return ReservationAvailabilityService::formatIntervals($availability->getBusyIntervals((int)$hallId));
    }

    public static function busyTableIntervalsForRange(
        int $hallId,
        \DateTimeImmutable $start,
        \DateTimeImmutable $end
    ): array {
        $availability = new ReservationAvailabilityService(new ReservationInterval($start, $end));
        return ReservationAvailabilityService::formatIntervals($availability->getBusyIntervals($hallId));
    }

    /**
     * Проверка доступности зала.
     */
    private static function validateHall(int $hallId): void
    {
        $hall = HallRepositoryTable::getList([
            'select' => ['ID'],
            'filter' => [
                '=ID' => $hallId,
                '=ACTIVE' => 'Y',
            ],
            'limit' => 1,
        ])->fetch();

        if (!$hall) {
            throw new BookingValidationException(
                BookingFailure::HALL_UNAVAILABLE,
                Loc::getMessage('RB_RESERVATION_ERROR_HALL_UNAVAILABLE')
            );
        }
    }

    /**
     * Проверка принадлежности и активности столиков.
     */
    private static function validateTables(
        int $hallId,
        array $tableIds
    ): void {
        $result = TableRepositoryTable::getList([
            'select' => ['ID'],
            'filter' => [
                '@ID' => $tableIds,
                '=HALL_ID' => $hallId,
                '=ACTIVE' => 'Y',
            ],
        ]);

        $availableIds = [];

        while ($row = $result->fetch()) {
            $availableIds[] = (int)$row['ID'];
        }

        if (array_diff($tableIds, $availableIds)) {
            throw new BookingValidationException(
                BookingFailure::TABLE_UNAVAILABLE,
                Loc::getMessage('RB_RESERVATION_ERROR_TABLE_UNAVAILABLE')
            );
        }
    }

    /**
     * Создание бронирования.
     */
    public static function create(
        $userId,
        $hallId,
        $tableIds,
        $startValue,
        $durationMinutes,
        $name,
        $phone,
        $guestCount,
        $comment
    ): int {
        $userId = (int)$userId;
        $hallId = (int)$hallId;
        $ids = ReservationValidator::normalizeTableIds($tableIds);
        if ($hallId < 0 || ($ids && $hallId === 0)) {
            throw new BookingValidationException(
                BookingFailure::HALL_REQUIRED,
                Loc::getMessage('RB_RESERVATION_ERROR_HALL_REQUIRED')
            );
        }

        $start = self::parseStart($startValue);
        $duration = $ids
            ? ReservationValidator::validateDuration($durationMinutes)
            : self::DEFAULT_DURATION_MINUTES;
        $visit = ReservationInterval::fromDuration($start, $duration);
        [$name, $phone, $guestCount] = ReservationValidator::validateContact($name, $phone, $guestCount);
        return self::save($userId, $hallId, $ids, $visit, $name, $phone, $guestCount,
            $comment, ReservationRepositoryTable::SOURCE_PUBLIC, ReservationRepositoryTable::STATUS_NEW);
    }

    public static function createManual(
        string $source,
        $hallId,
        $tableIds,
        $startValue,
        $durationMinutes,
        $name,
        $phone,
        $guestCount,
        $comment
    ): int {
        if (!in_array($source, [ReservationRepositoryTable::SOURCE_PHONE, ReservationRepositoryTable::SOURCE_WALK_IN], true)) {
            throw new BookingValidationException(
                BookingFailure::MANUAL_TYPE_REQUIRED,
                Loc::getMessage('RB_RESERVATION_ERROR_MANUAL_TYPE_REQUIRED')
            );
        }
        $hallId = (int)$hallId;
        $ids = ReservationValidator::normalizeTableIds($tableIds);
        if ($hallId < 0 || ($ids && $hallId === 0)) {
            throw new BookingValidationException(
                BookingFailure::HALL_REQUIRED,
                Loc::getMessage('RB_RESERVATION_ERROR_HALL_REQUIRED')
            );
        }
        if ($source === ReservationRepositoryTable::SOURCE_WALK_IN && !$ids) {
            throw new BookingValidationException(
                BookingFailure::SEATING_TABLE_REQUIRED,
                Loc::getMessage('RB_RESERVATION_ERROR_SEATING_TABLE_REQUIRED')
            );
        }

        if ($source === ReservationRepositoryTable::SOURCE_WALK_IN) {
            $now = new \DateTimeImmutable();
            $start = $now->setTime((int)$now->format('H'), (int)$now->format('i'));
        } else {
            $start = self::parseStart($startValue);
        }
        $duration = $ids ? ReservationValidator::validateDuration($durationMinutes) : self::DEFAULT_DURATION_MINUTES;
        $visit = ReservationInterval::fromDuration($start, $duration);
        [$name, $phone, $guestCount] = ReservationValidator::validateManualContact($name, $phone, $guestCount);

        return self::save(0, $hallId, $ids, $visit, $name, $phone, $guestCount, $comment,
            $source, $source === ReservationRepositoryTable::SOURCE_WALK_IN
                ? ReservationRepositoryTable::STATUS_ARRIVED : ReservationRepositoryTable::STATUS_NEW);
    }

    public static function createFromWaitlist(int $waitlistId, int $hallId, int $tableId): int
    {
        if ($waitlistId < 1 || $hallId < 1 || $tableId < 1) {
            throw new BookingValidationException(
                BookingFailure::WAITLIST_SELECTION_REQUIRED,
                Loc::getMessage('RB_RESERVATION_ERROR_WAITLIST_SELECTION_REQUIRED')
            );
        }
        $request = WaitlistRepositoryTable::getById($waitlistId)->fetch();
        if (!$request || $request['STATUS'] !== WaitlistRepositoryTable::STATUS_WAITING) {
            throw new BookingConflictException(
                BookingFailure::WAITLIST_PROCESSED,
                Loc::getMessage('RB_RESERVATION_ERROR_WAITLIST_PROCESSED')
            );
        }
        $visit = ReservationAvailabilityService::fromDates($request['REQUESTED_AT'], $request['END_AT']);
        return self::save(0, $hallId, [$tableId], $visit,
            (string)$request['CONTACT_NAME'], (string)$request['CONTACT_PHONE'],
            (int)$request['GUEST_COUNT'], (string)$request['COMMENT_TEXT'],
            ReservationRepositoryTable::SOURCE_WAITLIST, ReservationRepositoryTable::STATUS_NEW, $waitlistId);
    }

    private static function save(
        int $userId,
        int $hallId,
        array $ids,
        ReservationInterval $visit,
        string $name,
        string $phone,
        int $guestCount,
        $comment,
        string $source,
        int $status,
        int $waitlistId = 0
    ): int {
        $start = $visit->getStart();
        $end = $visit->getEnd();
        $comment = ReservationValidator::comment($comment);

        $connection = Application::getConnection();
        $lockName = $ids ? 'restaurant_booking_hall_' . $hallId : null;
        if (!$connection->lock(AvailabilityService::LOCK_NAME, self::LOCK_TIMEOUT)) {
            throw new BookingConflictException(
                BookingFailure::BOOKING_BUSY,
                Loc::getMessage('RB_RESERVATION_ERROR_BOOKING_BUSY')
            );
        }
        if ($lockName && !$connection->lock($lockName, self::LOCK_TIMEOUT)) {
            $connection->unlock(AvailabilityService::LOCK_NAME);
            throw new BookingConflictException(
                BookingFailure::BOOKING_BUSY,
                Loc::getMessage('RB_RESERVATION_ERROR_BOOKING_BUSY')
            );
        }

        try {
            $connection->startTransaction();
            try {
                if ($waitlistId > 0) {
                    $request = WaitlistRepositoryTable::getById($waitlistId)->fetch();
                    if (!$request || $request['STATUS'] !== WaitlistRepositoryTable::STATUS_WAITING) {
                        throw new BookingConflictException(
                            BookingFailure::WAITLIST_PROCESSED,
                            Loc::getMessage('RB_RESERVATION_ERROR_WAITLIST_PROCESSED')
                        );
                    }
                    if ($request['REQUESTED_AT']->getTimestamp() !== $start->getTimestamp()
                        || $request['END_AT']->getTimestamp() !== $end->getTimestamp()) {
                        throw new BookingConflictException(
                            BookingFailure::WAITLIST_CHANGED,
                            Loc::getMessage('RB_RESERVATION_ERROR_WAITLIST_CHANGED')
                        );
                    }
                    if ((int)$request['HALL_ID'] > 0 && (int)$request['HALL_ID'] !== $hallId) {
                        throw new BookingConflictException(
                            BookingFailure::WAITLIST_HALL_MISMATCH,
                            Loc::getMessage('RB_RESERVATION_ERROR_WAITLIST_HALL_MISMATCH')
                        );
                    }
                }
                if ($source !== ReservationRepositoryTable::SOURCE_WALK_IN && $start->getTimestamp() <= time()) {
                    throw new BookingValidationException(
                        BookingFailure::START_IN_PAST,
                        Loc::getMessage('RB_RESERVATION_ERROR_START_FUTURE')
                    );
                }
                if ($source !== ReservationRepositoryTable::SOURCE_PUBLIC) {
                    if (!BookingSettings::isOpenInterval($start, $end, BookingSettings::get())) {
                        throw new BookingValidationException(
                            BookingFailure::OUTSIDE_WORKING_HOURS,
                            Loc::getMessage('RB_RESERVATION_ERROR_WORKING_HOURS')
                        );
                    }
                } else {
                    BookingSettings::validateInterval($start, $end);
                }
                if ($hallId > 0) {
                    self::validateHall($hallId);
                }
                if ($ids) {
                    self::validateTables($hallId, $ids);
                    if ($waitlistId > 0) {
                        $table = TableRepositoryTable::getById($ids[0])->fetch();
                        if (!$table || (int)$table['CAPACITY'] < $guestCount) {
                            throw new BookingConflictException(
                                BookingFailure::CAPACITY_MISMATCH,
                                Loc::getMessage('RB_RESERVATION_ERROR_CAPACITY_MISMATCH')
                            );
                        }
                    }
                    self::assertTablesAvailable($visit, $hallId, $ids);
                }

                $result = ReservationRepositoryTable::add([
                    'USER_ID' => $userId > 0 ? $userId : null,
                    'HALL_ID' => $hallId > 0 ? $hallId : null,
                    'CONTACT_NAME' => $name,
                    'CONTACT_PHONE' => $phone,
                    'SOURCE' => $source,
                    'GUEST_COUNT' => $guestCount,
                    'START_AT' => self::toBitrixDateTime($start),
                    'END_AT' => self::toBitrixDateTime($end),
                    'STATUS' => $status,
                    'COMMENT_TEXT' => $comment,
                    'CREATED_AT' => new BitrixDateTime(),
                ]);
                if (!$result->isSuccess()) {
                    throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
                }

                $reservationId = (int)$result->getId();
                self::addTableLinks($reservationId, $ids);
                if ($waitlistId > 0) {
                    $waitlistResult = WaitlistRepositoryTable::update($waitlistId, [
                        'STATUS' => WaitlistRepositoryTable::STATUS_BOOKED,
                        'RESERVATION_ID' => $reservationId,
                    ]);
                    if (!$waitlistResult->isSuccess()) {
                        throw new \RuntimeException(implode('; ', $waitlistResult->getErrorMessages()));
                    }
                }
                $connection->commitTransaction();
            } catch (\Throwable $error) {
                $connection->rollbackTransaction();
                throw $error;
            }
        } finally {
            if ($lockName) {
                $connection->unlock($lockName);
            }
            $connection->unlock(AvailabilityService::LOCK_NAME);
        }

        ReservationSyncService::reservationChanged($reservationId);
        ManagerNotificationService::notifyCreated($reservationId);
        return $reservationId;
    }

    // Вызывать под блокировками после проверки зала и принадлежности столов.
    private static function assertTablesAvailable(
        ReservationInterval $visit,
        int $hallId,
        array $tableIds,
        int $excludeReservationId = 0
    ): void {
        $availability = new ReservationAvailabilityService($visit);
        if (array_intersect($tableIds, $availability->getBusyTableIds($hallId, $excludeReservationId))) {
            throw new BookingConflictException(
                BookingFailure::TABLE_OCCUPIED,
                Loc::getMessage('RB_RESERVATION_ERROR_TABLE_OCCUPIED')
            );
        }
        if ($availability->getClosedIntervals($tableIds)) {
            throw new BookingConflictException(
                BookingFailure::TABLE_CLOSED,
                Loc::getMessage('RB_RESERVATION_ERROR_TABLE_CLOSED')
            );
        }
    }

    private static function addTableLinks(int $reservationId, array $tableIds): void
    {
        foreach ($tableIds as $tableId) {
            $result = ReservationTableRepositoryTable::add([
                'RESERVATION_ID' => $reservationId,
                'TABLE_ID' => $tableId,
            ]);
            if (!$result->isSuccess()) {
                throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
            }
        }
    }

    public static function parseVisitInterval($start, $end): array
    {
        return ReservationValidator::parseVisitInterval($start, $end);
    }

    public static function assignTables($reservationId, $hallId, $tableIds, bool $allowMove = false, ?array $interval = null): void
    {
        $reservationId = (int)$reservationId;
        $hallId = (int)$hallId;
        $ids = ReservationValidator::normalizeTableIds($tableIds);
        if ($reservationId <= 0 || $hallId < 0 || ($hallId === 0 && $ids) || (!$interval && !$ids)) {
            throw new BookingValidationException(
                BookingFailure::HALL_AND_TABLES_REQUIRED,
                Loc::getMessage('RB_RESERVATION_ERROR_HALL_AND_TABLES_REQUIRED')
            );
        }

        $connection = Application::getConnection();
        $lockName = 'restaurant_booking_hall_' . $hallId;
        if (!$connection->lock(AvailabilityService::LOCK_NAME, self::LOCK_TIMEOUT)) {
            throw new BookingConflictException(
                BookingFailure::BOOKING_BUSY,
                Loc::getMessage('RB_RESERVATION_ERROR_BOOKING_BUSY')
            );
        }
        if ($hallId > 0 && !$connection->lock($lockName, self::LOCK_TIMEOUT)) {
            $connection->unlock(AvailabilityService::LOCK_NAME);
            throw new BookingConflictException(
                BookingFailure::BOOKING_BUSY,
                Loc::getMessage('RB_RESERVATION_ERROR_BOOKING_BUSY')
            );
        }

        try {
            $connection->startTransaction();
            try {
                $reservation = ReservationRepositoryTable::getList([
                    'select' => ['ID', 'STATUS', 'START_AT', 'END_AT'],
                    'filter' => ['=ID' => $reservationId],
                    'limit' => 1,
                ])->fetch();
                if (!$reservation || !in_array((int)$reservation['STATUS'], ReservationRepositoryTable::OCCUPYING_STATUSES, true)) {
                    throw new BookingValidationException(
                        BookingFailure::WAITLIST_ASSIGN_UNAVAILABLE,
                        Loc::getMessage('RB_RESERVATION_ERROR_WAITLIST_ASSIGN_UNAVAILABLE')
                    );
                }
                $existing = ReservationTableRepositoryTable::getList([
                    'select' => ['TABLE_ID'],
                    'filter' => ['=RESERVATION_ID' => $reservationId],
                ])->fetchAll();
                if ($existing && !$allowMove) {
                    throw new BookingValidationException(
                        BookingFailure::TABLES_ALREADY_ASSIGNED,
                        Loc::getMessage('RB_RESERVATION_ERROR_TABLES_ALREADY_ASSIGNED')
                    );
                }

                if ($existing && !$ids) {
                    throw new BookingValidationException(
                        BookingFailure::TABLES_REQUIRED,
                        Loc::getMessage('RB_RESERVATION_ERROR_TABLES_REQUIRED')
                    );
                }
                if ($hallId > 0) {
                    self::validateHall($hallId);
                }
                if ($ids) {
                    self::validateTables($hallId, $ids);
                }
                [$start, $end] = $interval ?? [
                    (new \DateTimeImmutable())->setTimestamp($reservation['START_AT']->getTimestamp()),
                    (new \DateTimeImmutable())->setTimestamp($reservation['END_AT']->getTimestamp()),
                ];
                if (!BookingSettings::isOpenInterval($start, $end, BookingSettings::get())) {
                    throw new BookingValidationException(
                        BookingFailure::OUTSIDE_WORKING_HOURS,
                        Loc::getMessage('RB_RESERVATION_ERROR_WORKING_HOURS')
                    );
                }
                if ($ids) {
                    self::assertTablesAvailable(new ReservationInterval($start, $end), $hallId, $ids, $reservationId);
                }

                $fields = ['HALL_ID' => $hallId ?: null];
                if ($interval !== null) {
                    $fields['START_AT'] = self::toBitrixDateTime($start);
                    $fields['END_AT'] = self::toBitrixDateTime($end);
                }
                $result = ReservationRepositoryTable::update($reservationId, $fields);
                if (!$result->isSuccess()) {
                    throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
                }
                foreach ($existing as $link) {
                    $deleted = ReservationTableRepositoryTable::delete([
                        'RESERVATION_ID' => $reservationId,
                        'TABLE_ID' => (int)$link['TABLE_ID'],
                    ]);
                    if (!$deleted->isSuccess()) {
                        throw new \RuntimeException(implode('; ', $deleted->getErrorMessages()));
                    }
                }
                self::addTableLinks($reservationId, $ids);
                $connection->commitTransaction();
            } catch (\Throwable $error) {
                $connection->rollbackTransaction();
                throw $error;
            }
        } finally {
            if ($hallId > 0) {
                $connection->unlock($lockName);
            }
            $connection->unlock(AvailabilityService::LOCK_NAME);
        }
        ReservationSyncService::reservationChanged($reservationId);
    }

    public static function getStatuses(): array
    {
        return ReservationStatus::getStatuses();
    }

    public static function getAllowedTransitions(int $status): array
    {
        return ReservationStatus::getAllowedTransitions($status);
    }

    public static function changeStatus(int $reservationId, int $status): void
    {
        $connection = Application::getConnection();
        if (!$connection->lock(AvailabilityService::LOCK_NAME, self::LOCK_TIMEOUT)) {
            throw new BookingConflictException(
                BookingFailure::RESERVATION_BUSY,
                Loc::getMessage('RB_RESERVATION_ERROR_RESERVATION_BUSY')
            );
        }
        try {
            $reservation = ReservationRepositoryTable::getList([
                'select' => ['ID', 'STATUS'],
                'filter' => ['=ID' => $reservationId],
                'limit' => 1,
            ])->fetch();
            if (!$reservation) {
                throw new BookingValidationException(
                    BookingFailure::RESERVATION_NOT_FOUND,
                    Loc::getMessage('RB_RESERVATION_ERROR_RESERVATION_NOT_FOUND')
                );
            }
            if (!in_array($status, ReservationStatus::getAllowedTransitions((int)$reservation['STATUS']), true)) {
                throw new BookingConflictException(
                    BookingFailure::STATUS_TRANSITION_INVALID,
                    Loc::getMessage('RB_RESERVATION_ERROR_STATUS_TRANSITION_INVALID')
                );
            }
            $result = ReservationRepositoryTable::update($reservationId, ['STATUS' => $status]);
            if (!$result->isSuccess()) {
                throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
            }
        } finally {
            $connection->unlock(AvailabilityService::LOCK_NAME);
        }
        ReservationSyncService::reservationChanged($reservationId);
    }
}
