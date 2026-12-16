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

    public static function parseStart($value, int $restaurantId = 1): \DateTimeImmutable
    {
        return ReservationValidator::parseStart($value, $restaurantId);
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
    public static function validateHall(int $hallId, int $restaurantId): void
    {
        $hall = HallRepositoryTable::getList([
            'select' => ['ID'],
            'filter' => [
                '=ID' => $hallId,
                '=RESTAURANT_ID' => $restaurantId,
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
        array $tableIds,
        int $guests,
        bool $strict = false,
        int $groupOwner = 0,
        int $restaurantId = 1
    ): void {
        $result = TableRepositoryTable::getList([
            'select' => ['ID', 'CAPACITY', 'JOIN_IDS'],
            'filter' => [
                '@ID' => $tableIds,
                '=HALL_ID' => $hallId,
                '=ACTIVE' => 'Y',
            ],
        ]);

        $availableIds = [];
        $capacity = 0;
        $group = [];

        while ($row = $result->fetch()) {
            $availableIds[] = (int)$row['ID'];
            $capacity += (int)$row['CAPACITY'];
            if ($groupOwner === (int)$row['ID']) {
                $group = json_decode($row['JOIN_IDS'] ?? '[]', true) ?: [];
                $group[] = $groupOwner;
            }
        }

        sort($group, SORT_NUMERIC);
        sort($tableIds, SORT_NUMERIC);
        if (array_diff($tableIds, $availableIds) || ($groupOwner && ($tableIds !== $group || count($group) < 2))) {
            throw new BookingValidationException(
                BookingFailure::TABLE_UNAVAILABLE,
                Loc::getMessage('RB_RESERVATION_ERROR_TABLE_UNAVAILABLE')
            );
        }
        if ($guests > $capacity && ($strict || BookingSettings::get($restaurantId)['CAPACITY_MODE'] === BookingSettings::CAPACITY_STRICT)) {
            throw new BookingConflictException(
                BookingFailure::CAPACITY_MISMATCH,
                Loc::getMessage('RB_RESERVATION_ERROR_CAPACITY_MISMATCH')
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
        $comment,
        int $restaurantId = 1
    ): int {
        return self::save(ReservationInput::fromPublic(compact(
            'userId', 'hallId', 'tableIds', 'startValue', 'durationMinutes', 'name', 'phone', 'guestCount', 'comment', 'restaurantId'
        )));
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
        $comment,
        int $groupOwner = 0,
        int $restaurantId = 1
    ): int {
        return self::save(ReservationInput::fromManager(compact(
            'hallId', 'tableIds', 'startValue', 'durationMinutes', 'name', 'phone', 'guestCount', 'comment', 'groupOwner', 'restaurantId'
        ), $source));
    }

    public static function createFromWaitlist(int $waitlistId, int $hallId, int $tableId, int $restaurantId = 1): int
    {
        if ($waitlistId < 1 || $hallId < 1 || $tableId < 1) {
            throw new BookingValidationException(
                BookingFailure::WAITLIST_SELECTION_REQUIRED,
                Loc::getMessage('RB_RESERVATION_ERROR_WAITLIST_SELECTION_REQUIRED')
            );
        }
        $request = WaitlistRepositoryTable::getById($waitlistId)->fetch();
        if (!$request || (int)$request['RESTAURANT_ID'] !== $restaurantId || $request['STATUS'] !== WaitlistRepositoryTable::STATUS_WAITING) {
            throw new BookingConflictException(
                BookingFailure::WAITLIST_PROCESSED,
                Loc::getMessage('RB_RESERVATION_ERROR_WAITLIST_PROCESSED')
            );
        }
        return self::save(ReservationInput::fromWaitlist($request, $hallId, $tableId));
    }

    private static function save(ReservationInput $input): int
    {
        $restaurantId = $input->restaurantId;
        $hallId = $input->hallId;
        $ids = $input->tableIds;
        $visit = $input->visit;
        $start = $visit->getStart();
        $end = $visit->getEnd();
        $waitlistId = $input->waitlistId;

        $connection = Application::getConnection();
        $locks = AvailabilityLocks::acquire($hallId, 0, $waitlistId);

        try {
            $connection->startTransaction();
            try {
                RestaurantService::find($restaurantId, true);
                if ($waitlistId > 0) {
                    $request = WaitlistRepositoryTable::getById($waitlistId)->fetch();
                    if (!$request || $request['STATUS'] !== WaitlistRepositoryTable::STATUS_WAITING) {
                        throw new BookingConflictException(
                            BookingFailure::WAITLIST_PROCESSED,
                            Loc::getMessage('RB_RESERVATION_ERROR_WAITLIST_PROCESSED')
                        );
                    }
                    if ((int)$request['RESTAURANT_ID'] !== $restaurantId || $request['REQUESTED_AT']->getTimestamp() !== $start->getTimestamp()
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
                if ($input->source !== ReservationRepositoryTable::SOURCE_WALK_IN && $start <= RestaurantService::wallNow($restaurantId)) {
                    throw new BookingValidationException(
                        BookingFailure::START_IN_PAST,
                        Loc::getMessage('RB_RESERVATION_ERROR_START_FUTURE')
                    );
                }
                if ($input->source !== ReservationRepositoryTable::SOURCE_PUBLIC) {
                    if (!BookingSettings::isOpenInterval($start, $end, BookingSettings::get($restaurantId))) {
                        throw new BookingValidationException(
                            BookingFailure::OUTSIDE_WORKING_HOURS,
                            Loc::getMessage('RB_RESERVATION_ERROR_WORKING_HOURS')
                        );
                    }
                } else {
                    BookingSettings::validateInterval($start, $end, BookingSettings::get($restaurantId));
                }
                if ($hallId > 0) {
                    self::validateHall($hallId, $restaurantId);
                }
                if ($ids) {
                    self::validateTables($hallId, $ids, $input->guestCount, $waitlistId > 0, $input->groupOwner, $restaurantId);
                    self::assertTablesAvailable($visit, $hallId, $ids);
                }

                $result = ReservationRepositoryTable::add([
                    'RESTAURANT_ID' => $restaurantId,
                    'USER_ID' => $input->userId > 0 ? $input->userId : null,
                    'HALL_ID' => $hallId > 0 ? $hallId : null,
                    'CONTACT_NAME' => $input->name,
                    'CONTACT_PHONE' => $input->phone,
                    'SOURCE' => $input->source,
                    'GUEST_COUNT' => $input->guestCount,
                    'START_AT' => self::toBitrixDateTime($start),
                    'END_AT' => self::toBitrixDateTime($end),
                    'STATUS' => $input->initialStatus(),
                    'ARRIVED_AT' => $input->initialStatus() === ReservationRepositoryTable::STATUS_ARRIVED
                        ? new BitrixDateTime() : null,
                    'COMMENT_TEXT' => $input->comment,
                    'CREATED_AT' => new BitrixDateTime(),
                ] + ReservationSyncService::deliveryFields(['RESTAURANT_ID' => $restaurantId]));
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
            $locks->release();
        }

        HostessUpdates::changed($restaurantId);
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

    public static function assignTables(
        $reservationId,
        $hallId,
        $tableIds,
        bool $allowMove = false,
        ?array $interval = null,
        ?string $expectedVisit = null
    ): void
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
        $locks = AvailabilityLocks::acquire($hallId, $reservationId);

        try {
            $connection->startTransaction();
            try {
                $reservation = ReservationRepositoryTable::getList([
                    'select' => ['ID', 'RESTAURANT_ID', 'HALL_ID', 'STATUS', 'START_AT', 'END_AT', 'GUEST_COUNT', 'SYNC_REVISION', 'SYNC_ROUTES'],
                    'filter' => ['=ID' => $reservationId],
                    'limit' => 1,
                ])->fetch();
                if (!$reservation || !in_array((int)$reservation['STATUS'], ReservationRepositoryTable::OCCUPYING_STATUSES, true)) {
                    throw new BookingValidationException(
                        BookingFailure::WAITLIST_ASSIGN_UNAVAILABLE,
                        Loc::getMessage('RB_RESERVATION_ERROR_WAITLIST_ASSIGN_UNAVAILABLE')
                    );
                }
                $restaurantId = (int)$reservation['RESTAURANT_ID'];
                $existing = ReservationTableRepositoryTable::getList([
                    'select' => ['TABLE_ID'],
                    'filter' => ['=RESERVATION_ID' => $reservationId],
                ])->fetchAll();
                if ($expectedVisit !== null) {
                    self::checkMove($expectedVisit, $reservation, $existing, $interval, $ids);
                }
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
                    self::validateHall($hallId, $restaurantId);
                }
                if ($ids) {
                    self::validateTables($hallId, $ids, (int)$reservation['GUEST_COUNT'], false, 0, $restaurantId);
                }
                [$start, $end] = $interval ?? [
                    (new \DateTimeImmutable())->setTimestamp($reservation['START_AT']->getTimestamp()),
                    (new \DateTimeImmutable())->setTimestamp($reservation['END_AT']->getTimestamp()),
                ];
                if (!BookingSettings::isOpenInterval($start, $end, BookingSettings::get($restaurantId))) {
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
                $fields += ReservationSyncService::deliveryFields($reservation);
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
            $locks->release();
        }
        HostessUpdates::changed($restaurantId);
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

    private static function checkMove(string $expected, array $row, array $links, array $interval, array $ids): void
    {
        $tables = array_map('intval', array_column($links, 'TABLE_ID'));
        sort($tables);
        $snapshot = implode('|', [
            $row['ID'], $row['HALL_ID'], $row['STATUS'], $row['GUEST_COUNT'],
            $row['START_AT']->format('Y-m-d H:i'), $row['END_AT']->format('Y-m-d H:i'), implode(',', $tables),
        ]);
        if ($snapshot !== $expected) {
            throw new BookingConflictException(BookingFailure::VISIT_CHANGED, Loc::getMessage('RB_VISIT_CHANGED'));
        }

        [$start, $end] = $interval;
        $duration = $row['END_AT']->getTimestamp() - $row['START_AT']->getTimestamp();
        $shifted = $start->getTimestamp() !== $row['START_AT']->getTimestamp();
        if (!$tables || count($ids) !== count($tables) || count(array_diff($tables, $ids)) > 1
            || $end->getTimestamp() - $start->getTimestamp() !== $duration
            || ($shifted && (int)$start->format('i') % BookingSettings::get((int)$row['RESTAURANT_ID'])['TIME_STEP'] !== 0)) {
            throw new BookingValidationException(
                BookingFailure::INTERVAL_INVALID,
                Loc::getMessage('RB_RESERVATION_ERROR_INTERVAL_INVALID')
            );
        }
    }

    public static function changeStatus(int $reservationId, int $status): void
    {
        try {
            $locks = AvailabilityLocks::acquire(null, $reservationId);
        } catch (BookingConflictException $error) {
            throw new BookingConflictException(
                BookingFailure::RESERVATION_BUSY,
                Loc::getMessage('RB_RESERVATION_ERROR_RESERVATION_BUSY')
            );
        }
        try {
            $reservation = ReservationRepositoryTable::getList([
                'select' => ['ID', 'RESTAURANT_ID', 'STATUS', 'SYNC_REVISION', 'SYNC_ROUTES', 'ARRIVED_AT', 'COMPLETED_AT'],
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
            $fields = ['STATUS' => $status] + ReservationSyncService::deliveryFields($reservation);
            if ($status === ReservationRepositoryTable::STATUS_ARRIVED && empty($reservation['ARRIVED_AT'])) {
                $fields['ARRIVED_AT'] = new BitrixDateTime();
            }
            if ($status === ReservationRepositoryTable::STATUS_SUCCESS && empty($reservation['COMPLETED_AT'])) {
                $fields['COMPLETED_AT'] = new BitrixDateTime();
            }
            $result = ReservationRepositoryTable::update($reservationId, $fields);
            if (!$result->isSuccess()) {
                throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
            }
        } finally {
            $locks->release();
        }
        HostessUpdates::changed((int)$reservation['RESTAURANT_ID']);
        ReservationSyncService::reservationChanged($reservationId);
    }
}
