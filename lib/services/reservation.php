<?php

namespace Restaurant\Booking;

use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime as BitrixDateTime;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\ReservationRepositoryTable;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable;
use Restaurant\Booking\Repo\TableRepositoryTable;

class ReservationService
{
    const DEFAULT_DURATION_MINUTES = 120;
    const MIN_DURATION_MINUTES = 30;
    const MAX_DURATION_MINUTES = 300;
    const MAX_TABLES = 50;
    const MAX_COMMENT_LENGTH = 8000;
    const LOCK_TIMEOUT = 5;

    public static function parseStart($value): \DateTimeImmutable
    {
        if (
            !is_string($value)
            || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value)
        ) {
            throw new \InvalidArgumentException(
                'Укажите дату и время брони.'
            );
        }

        $time = \DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i',
            $value
        );

        if (
            !$time
            || $time->format('Y-m-d\TH:i') !== $value
            || $time->getTimestamp() <= time()
        ) {
            throw new \InvalidArgumentException(
                'Время брони должно быть в будущем.'
            );
        }

        return $time;
    }

    private static function toBitrixDateTime(
        \DateTimeImmutable $time
    ): BitrixDateTime {
        return BitrixDateTime::createFromTimestamp(
            $time->getTimestamp()
        );
    }

    private static function getEnd(
        \DateTimeImmutable $start,
        int $durationMinutes
    ): \DateTimeImmutable {
        return $start->setTimestamp(
            $start->getTimestamp() + $durationMinutes * 60
        );
    }

    private static function validateDuration($durationMinutes): int
    {
        if (!is_scalar($durationMinutes) || !ctype_digit((string)$durationMinutes)) {
            throw new \InvalidArgumentException('Выберите длительность брони.');
        }
        $duration = (int)$durationMinutes;
        if ($duration < self::MIN_DURATION_MINUTES
            || $duration > self::MAX_DURATION_MINUTES
            || $duration % self::MIN_DURATION_MINUTES !== 0) {
            throw new \InvalidArgumentException('Недопустимая длительность брони.');
        }
        return $duration;
    }

    private static function validateContact($name, $phone, $guestCount): array
    {
        if (!is_string($name) || !is_string($phone)) {
            throw new \InvalidArgumentException('Укажите имя и телефон.');
        }
        $name = trim((string)$name);
        $phone = trim((string)$phone);
        $digits = preg_replace('/\D+/', '', $phone);
        if ($name === '' || strlen($name) > 255) {
            throw new \InvalidArgumentException('Укажите имя до 255 символов.');
        }
        if (strlen($phone) > 50 || !preg_match('/^\+?[0-9()\s-]+$/', $phone)
            || strlen($digits) < 10 || strlen($digits) > 15) {
            throw new \InvalidArgumentException('Укажите корректный номер телефона.');
        }
        if (!is_scalar($guestCount) || !ctype_digit((string)$guestCount)
            || (int)$guestCount < 1 || (int)$guestCount > 1000) {
            throw new \InvalidArgumentException('Укажите количество гостей.');
        }
        return [$name, $phone, (int)$guestCount];
    }

    /**
     * Получение ID занятых столиков.
     */
    public static function busyTableIds(
        $hallId,
        \DateTimeImmutable $start,
        $durationMinutes = self::DEFAULT_DURATION_MINUTES
    ): array {
        $end = self::getEnd($start, self::validateDuration($durationMinutes));
        return self::busyTableIdsForInterval((int)$hallId, $start, $end);
    }

    public static function busyTableIntervals(
        $hallId,
        \DateTimeImmutable $start,
        $durationMinutes = self::DEFAULT_DURATION_MINUTES
    ): array {
        $end = self::getEnd($start, self::validateDuration($durationMinutes));
        return self::busyTableIntervalsForInterval((int)$hallId, $start, $end);
    }

    private static function busyTableIdsForInterval(
        int $hallId,
        \DateTimeImmutable $start,
        \DateTimeImmutable $end
    ): array {
        $result = ReservationTableRepositoryTable::getList([
            'select' => ['TABLE_ID'],
            'filter' => self::busyTableFilter($hallId, $start, $end),
            'group' => ['TABLE_ID'],
        ]);

        $ids = [];
        while ($row = $result->fetch()) {
            $ids[] = (int)$row['TABLE_ID'];
        }

        return $ids;
    }

    private static function busyTableIntervalsForInterval(
        int $hallId,
        \DateTimeImmutable $start,
        \DateTimeImmutable $end
    ): array {
        $result = ReservationTableRepositoryTable::getList([
            'select' => [
                'TABLE_ID',
                'BOOKING_START' => 'RESERVATION.START_AT',
                'BOOKING_END' => 'RESERVATION.END_AT',
            ],
            'filter' => self::busyTableFilter($hallId, $start, $end),
            'order' => ['RESERVATION.START_AT' => 'ASC'],
        ]);

        $intervals = [];

        while ($row = $result->fetch()) {
            $tableId = (int)$row['TABLE_ID'];
            $intervals[$tableId][] = [
                'start_at' => $row['BOOKING_START']->format('Y-m-d\TH:i'),
                'end_at' => $row['BOOKING_END']->format('Y-m-d\TH:i'),
            ];
        }

        return $intervals;
    }

    private static function busyTableFilter(
        int $hallId,
        \DateTimeImmutable $start,
        \DateTimeImmutable $end
    ): array {
        return [
            '=RESERVATION.HALL_ID' => $hallId,
            '@RESERVATION.STATUS' => [
                ReservationRepositoryTable::STATUS_NEW,
                ReservationRepositoryTable::STATUS_APPROVED,
            ],
            '<RESERVATION.START_AT' => self::toBitrixDateTime($end),
            '>RESERVATION.END_AT' => self::toBitrixDateTime($start),
        ];
    }

    /**
     * Проверка и нормализация списка столиков.
     */
    private static function normalizeTableIds($tableIds): array
    {
        if (
            !is_array($tableIds)
            || count($tableIds) > self::MAX_TABLES
        ) {
            throw new \InvalidArgumentException(
                'Некорректный список столиков.'
            );
        }

        foreach ($tableIds as $tableId) {
            if (
                !is_scalar($tableId)
                || !ctype_digit((string)$tableId)
                || (int)$tableId <= 0
            ) {
                throw new \InvalidArgumentException(
                    'Некорректный список столиков.'
                );
            }
        }

        $ids = array_values(
            array_unique(
                array_map('intval', $tableIds)
            )
        );

        if (count($ids) !== count($tableIds)) {
            throw new \InvalidArgumentException(
                'Список столиков содержит дубликаты.'
            );
        }

        sort($ids, SORT_NUMERIC);

        return $ids;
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
            throw new \InvalidArgumentException(
                'Зал недоступен.'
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
            throw new \InvalidArgumentException(
                'Один или несколько столиков недоступны.'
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
        $ids = self::normalizeTableIds($tableIds);
        if ($hallId < 0 || ($ids && $hallId === 0)) {
            throw new \InvalidArgumentException('Выберите зал для выбранных столиков.');
        }

        $start = self::parseStart($startValue);
        $duration = $ids
            ? self::validateDuration($durationMinutes)
            : self::DEFAULT_DURATION_MINUTES;
        $end = self::getEnd($start, $duration);
        [$name, $phone, $guestCount] = self::validateContact($name, $phone, $guestCount);
        if ($comment !== null && !is_string($comment)) {
            throw new \InvalidArgumentException('Некорректный комментарий.');
        }
        $comment = trim((string)$comment);
        if (strlen($comment) > self::MAX_COMMENT_LENGTH) {
            throw new \InvalidArgumentException('Комментарий слишком длинный.');
        }

        $connection = Application::getConnection();
        $lockName = $ids ? 'restaurant_booking_hall_' . $hallId : null;
        if (!$connection->lock(AvailabilityService::LOCK_NAME, self::LOCK_TIMEOUT)) {
            throw new \DomainException('В данный момент выполняется бронирование. Попробуйте ещё раз.');
        }
        if ($lockName && !$connection->lock($lockName, self::LOCK_TIMEOUT)) {
            $connection->unlock(AvailabilityService::LOCK_NAME);
            throw new \DomainException('В данный момент выполняется бронирование. Попробуйте ещё раз.');
        }

        try {
            $connection->startTransaction();
            try {
                if ($start->getTimestamp() <= time()) {
                    throw new \InvalidArgumentException('Время брони должно быть в будущем.');
                }
                BookingSettings::validateInterval($start, $end);
                if ($hallId > 0) {
                    self::validateHall($hallId);
                }
                if ($ids) {
                    self::validateTables($hallId, $ids);
                    $busyIds = self::busyTableIdsForInterval($hallId, $start, $end);
                    if (array_intersect($ids, $busyIds)) {
                        throw new \DomainException('Выбранный столик уже занят на это время.');
                    }
                    if (AvailabilityService::closures($ids, $start, $end)) {
                        throw new \DomainException('Выбранный столик временно закрыт на это время.');
                    }
                }

                $result = ReservationRepositoryTable::add([
                    'USER_ID' => $userId > 0 ? $userId : null,
                    'HALL_ID' => $hallId > 0 ? $hallId : null,
                    'CONTACT_NAME' => $name,
                    'CONTACT_PHONE' => $phone,
                    'GUEST_COUNT' => $guestCount,
                    'START_AT' => self::toBitrixDateTime($start),
                    'END_AT' => self::toBitrixDateTime($end),
                    'STATUS' => ReservationRepositoryTable::STATUS_NEW,
                    'COMMENT_TEXT' => $comment,
                    'CREATED_AT' => new BitrixDateTime(),
                ]);
                if (!$result->isSuccess()) {
                    throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
                }

                $reservationId = (int)$result->getId();
                self::addTableLinks($reservationId, $ids);
                $crmTaskId = CrmSyncService::enqueue($reservationId);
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

        if ($crmTaskId !== null) {
            CrmSyncService::dispatchAfterResponse($crmTaskId, $reservationId);
        }
        ManagerNotificationService::notifyCreated($reservationId);
        return $reservationId;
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

    public static function assignTables($reservationId, $hallId, $tableIds): void
    {
        $reservationId = (int)$reservationId;
        $hallId = (int)$hallId;
        $ids = self::normalizeTableIds($tableIds);
        if ($reservationId <= 0 || $hallId <= 0 || !$ids) {
            throw new \InvalidArgumentException('Выберите зал и столики.');
        }

        $connection = Application::getConnection();
        $lockName = 'restaurant_booking_hall_' . $hallId;
        if (!$connection->lock(AvailabilityService::LOCK_NAME, self::LOCK_TIMEOUT)) {
            throw new \DomainException('В данный момент выполняется бронирование. Попробуйте ещё раз.');
        }
        if (!$connection->lock($lockName, self::LOCK_TIMEOUT)) {
            $connection->unlock(AvailabilityService::LOCK_NAME);
            throw new \DomainException('В данный момент выполняется бронирование. Попробуйте ещё раз.');
        }

        try {
            $connection->startTransaction();
            try {
                $reservation = ReservationRepositoryTable::getList([
                    'select' => ['ID', 'STATUS', 'START_AT', 'END_AT'],
                    'filter' => ['=ID' => $reservationId],
                    'limit' => 1,
                ])->fetch();
                if (!$reservation || !in_array((int)$reservation['STATUS'], [
                    ReservationRepositoryTable::STATUS_NEW,
                    ReservationRepositoryTable::STATUS_APPROVED,
                ], true)) {
                    throw new \InvalidArgumentException('Заявка недоступна для назначения столиков.');
                }
                $existing = ReservationTableRepositoryTable::getList([
                    'select' => ['TABLE_ID'],
                    'filter' => ['=RESERVATION_ID' => $reservationId],
                    'limit' => 1,
                ])->fetch();
                if ($existing) {
                    throw new \InvalidArgumentException('Столики уже назначены этой брони.');
                }

                self::validateHall($hallId);
                self::validateTables($hallId, $ids);
                $start = (new \DateTimeImmutable())->setTimestamp($reservation['START_AT']->getTimestamp());
                $end = (new \DateTimeImmutable())->setTimestamp($reservation['END_AT']->getTimestamp());
                BookingSettings::validateInterval($start, $end);
                if (array_intersect($ids, self::busyTableIdsForInterval($hallId, $start, $end))) {
                    throw new \DomainException('Выбранный столик уже занят на это время.');
                }
                if (AvailabilityService::closures($ids, $start, $end)) {
                    throw new \DomainException('Выбранный столик временно закрыт на это время.');
                }

                $result = ReservationRepositoryTable::update($reservationId, ['HALL_ID' => $hallId]);
                if (!$result->isSuccess()) {
                    throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
                }
                self::addTableLinks($reservationId, $ids);
                $connection->commitTransaction();
            } catch (\Throwable $error) {
                $connection->rollbackTransaction();
                throw $error;
            }
        } finally {
            $connection->unlock($lockName);
            $connection->unlock(AvailabilityService::LOCK_NAME);
        }
    }

    /**
     * Получение списка статусов бронирования.
     */
    public static function getStatuses(): array
    {
        return [
            ReservationRepositoryTable::STATUS_NEW => 'Новая',
            ReservationRepositoryTable::STATUS_CANCELED => 'Отменена',
            ReservationRepositoryTable::STATUS_APPROVED => 'Подтверждена',
            ReservationRepositoryTable::STATUS_SUCCESS => 'Завершена',
            ReservationRepositoryTable::STATUS_FAILED => 'Не состоялась',
        ];
    }

    public static function getAllowedTransitions(int $status): array
    {
        $transitions = [
            ReservationRepositoryTable::STATUS_NEW => [
                ReservationRepositoryTable::STATUS_APPROVED,
                ReservationRepositoryTable::STATUS_CANCELED,
            ],
            ReservationRepositoryTable::STATUS_APPROVED => [
                ReservationRepositoryTable::STATUS_CANCELED,
                ReservationRepositoryTable::STATUS_SUCCESS,
                ReservationRepositoryTable::STATUS_FAILED,
            ],
            ReservationRepositoryTable::STATUS_CANCELED => [],
            ReservationRepositoryTable::STATUS_SUCCESS => [],
            ReservationRepositoryTable::STATUS_FAILED => [],
        ];

        return $transitions[$status] ?? [];
    }

    public static function changeStatus(int $reservationId, int $status): void
    {
        $reservation = ReservationRepositoryTable::getList([
            'select' => ['ID', 'STATUS'],
            'filter' => ['=ID' => $reservationId],
            'limit' => 1,
        ])->fetch();
        if (!$reservation) {
            throw new \InvalidArgumentException('Бронь не найдена.');
        }
        if (!in_array($status, self::getAllowedTransitions((int)$reservation['STATUS']), true)) {
            throw new \DomainException('Недопустимый переход статуса.');
        }
        $result = ReservationRepositoryTable::update($reservationId, ['STATUS' => $status]);
        if (!$result->isSuccess()) {
            throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
        }
    }
}
