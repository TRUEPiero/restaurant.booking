<?php

namespace Restaurant\Booking;

use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime as BitrixDateTime;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\ReservationRepositoryTable;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable;
use Restaurant\Booking\Repo\TableRepositoryTable;
use Restaurant\Booking\Repo\WaitlistRepositoryTable;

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

    public static function busyTableIntervalsForRange(
        int $hallId,
        \DateTimeImmutable $start,
        \DateTimeImmutable $end
    ): array {
        return self::busyTableIntervalsForInterval($hallId, $start, $end);
    }

    private static function busyTableIdsForInterval(
        int $hallId,
        \DateTimeImmutable $start,
        \DateTimeImmutable $end,
        int $excludeReservationId = 0
    ): array {
        $filter = self::busyTableFilter($hallId, $start, $end);
        if ($excludeReservationId > 0) {
            $filter['!=RESERVATION_ID'] = $excludeReservationId;
        }
        $result = ReservationTableRepositoryTable::getList([
            'select' => ['TABLE_ID'],
            'filter' => $filter,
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
            '@RESERVATION.STATUS' => ReservationRepositoryTable::OCCUPYING_STATUSES,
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
        return self::save($userId, $hallId, $ids, $start, $end, $name, $phone, $guestCount,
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
            throw new \InvalidArgumentException('Выберите тип ручной брони.');
        }
        $hallId = (int)$hallId;
        $ids = self::normalizeTableIds($tableIds);
        if ($hallId < 0 || ($ids && $hallId === 0)) {
            throw new \InvalidArgumentException('Выберите зал для выбранных столиков.');
        }
        if ($source === ReservationRepositoryTable::SOURCE_WALK_IN && !$ids) {
            throw new \InvalidArgumentException('Для посадки выберите хотя бы один стол.');
        }

        if ($source === ReservationRepositoryTable::SOURCE_WALK_IN) {
            $now = new \DateTimeImmutable();
            $start = $now->setTime((int)$now->format('H'), (int)$now->format('i'));
        } else {
            $start = self::parseStart($startValue);
        }
        $duration = $ids ? self::validateDuration($durationMinutes) : self::DEFAULT_DURATION_MINUTES;
        $end = self::getEnd($start, $duration);
        [$name, $phone, $guestCount] = self::validateManualContact($name, $phone, $guestCount);

        return self::save(0, $hallId, $ids, $start, $end, $name, $phone, $guestCount, $comment,
            $source, $source === ReservationRepositoryTable::SOURCE_WALK_IN
                ? ReservationRepositoryTable::STATUS_ARRIVED : ReservationRepositoryTable::STATUS_NEW);
    }

    public static function createFromWaitlist(int $waitlistId, int $hallId, int $tableId): int
    {
        if ($waitlistId < 1 || $hallId < 1 || $tableId < 1) {
            throw new \InvalidArgumentException('Выберите заявку и стол.');
        }
        $request = WaitlistRepositoryTable::getById($waitlistId)->fetch();
        if (!$request || $request['STATUS'] !== WaitlistRepositoryTable::STATUS_WAITING) {
            throw new \DomainException('Заявка уже обработана.');
        }
        $start = (new \DateTimeImmutable())->setTimestamp($request['REQUESTED_AT']->getTimestamp());
        $end = (new \DateTimeImmutable())->setTimestamp($request['END_AT']->getTimestamp());
        return self::save(0, $hallId, [$tableId], $start, $end,
            (string)$request['CONTACT_NAME'], (string)$request['CONTACT_PHONE'],
            (int)$request['GUEST_COUNT'], (string)$request['COMMENT_TEXT'],
            ReservationRepositoryTable::SOURCE_WAITLIST, ReservationRepositoryTable::STATUS_NEW, $waitlistId);
    }

    private static function validateManualContact($name, $phone, $guestCount): array
    {
        if (!is_string($name) || !is_string($phone)) {
            throw new \InvalidArgumentException('Проверьте имя и телефон.');
        }
        $name = trim($name);
        $phone = trim($phone);
        if (strlen($name) > 255) {
            throw new \InvalidArgumentException('Имя слишком длинное.');
        }
        if ($phone !== '') {
            $digits = preg_replace('/\D+/', '', $phone);
            if (strlen($phone) > 50 || !preg_match('/^\+?[0-9()\s-]+$/', $phone)
                || strlen($digits) < 10 || strlen($digits) > 15) {
                throw new \InvalidArgumentException('Укажите корректный номер телефона.');
            }
        }
        if (!is_scalar($guestCount) || !ctype_digit((string)$guestCount)
            || (int)$guestCount < 1 || (int)$guestCount > 1000) {
            throw new \InvalidArgumentException('Укажите количество гостей.');
        }
        return [$name, $phone, (int)$guestCount];
    }

    private static function save(
        int $userId,
        int $hallId,
        array $ids,
        \DateTimeImmutable $start,
        \DateTimeImmutable $end,
        string $name,
        string $phone,
        int $guestCount,
        $comment,
        string $source,
        int $status,
        int $waitlistId = 0
    ): int {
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
                if ($waitlistId > 0) {
                    $request = WaitlistRepositoryTable::getById($waitlistId)->fetch();
                    if (!$request || $request['STATUS'] !== WaitlistRepositoryTable::STATUS_WAITING) {
                        throw new \DomainException('Заявка уже обработана.');
                    }
                    if ($request['REQUESTED_AT']->getTimestamp() !== $start->getTimestamp()
                        || $request['END_AT']->getTimestamp() !== $end->getTimestamp()) {
                        throw new \DomainException('Данные заявки изменились. Обновите рабочий стол.');
                    }
                    if ((int)$request['HALL_ID'] > 0 && (int)$request['HALL_ID'] !== $hallId) {
                        throw new \DomainException('Выберите стол в зале, указанном в заявке.');
                    }
                }
                if ($source !== ReservationRepositoryTable::SOURCE_WALK_IN && $start->getTimestamp() <= time()) {
                    throw new \InvalidArgumentException('Время брони должно быть в будущем.');
                }
                if ($source !== ReservationRepositoryTable::SOURCE_PUBLIC) {
                    if (!BookingSettings::isOpenInterval($start, $end, BookingSettings::get())) {
                        throw new \InvalidArgumentException('Весь визит должен проходить в рабочее время ресторана.');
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
                            throw new \DomainException('Стол не подходит по количеству гостей.');
                        }
                    }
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
        $interval = [];
        foreach ([$start, $end] as $value) {
            $date = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $value)
                ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value)
                : false;
            if (!$date || $date->format('Y-m-d\TH:i') !== $value) {
                throw new \InvalidArgumentException('Укажите корректные дату и время начала и окончания визита.');
            }
            $interval[] = $date;
        }

        if ($interval[1] <= $interval[0]) {
            throw new \InvalidArgumentException('Окончание визита должно быть позже начала.');
        }

        return $interval;
    }

    public static function assignTables($reservationId, $hallId, $tableIds, bool $allowMove = false, ?array $interval = null): void
    {
        $reservationId = (int)$reservationId;
        $hallId = (int)$hallId;
        $ids = self::normalizeTableIds($tableIds);
        if ($reservationId <= 0 || $hallId < 0 || ($hallId === 0 && $ids) || (!$interval && !$ids)) {
            throw new \InvalidArgumentException('Выберите зал и столики.');
        }

        $connection = Application::getConnection();
        $lockName = 'restaurant_booking_hall_' . $hallId;
        if (!$connection->lock(AvailabilityService::LOCK_NAME, self::LOCK_TIMEOUT)) {
            throw new \DomainException('В данный момент выполняется бронирование. Попробуйте ещё раз.');
        }
        if ($hallId > 0 && !$connection->lock($lockName, self::LOCK_TIMEOUT)) {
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
                if (!$reservation || !in_array((int)$reservation['STATUS'], ReservationRepositoryTable::OCCUPYING_STATUSES, true)) {
                    throw new \InvalidArgumentException('Заявка недоступна для назначения столиков.');
                }
                $existing = ReservationTableRepositoryTable::getList([
                    'select' => ['TABLE_ID'],
                    'filter' => ['=RESERVATION_ID' => $reservationId],
                ])->fetchAll();
                if ($existing && !$allowMove) {
                    throw new \InvalidArgumentException('Столики уже назначены этой брони.');
                }

                if ($existing && !$ids) {
                    throw new \InvalidArgumentException('Выберите столики для брони.');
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
                    throw new \InvalidArgumentException('Весь визит должен проходить в рабочее время ресторана.');
                }
                if ($ids && array_intersect($ids, self::busyTableIdsForInterval($hallId, $start, $end, $reservationId))) {
                    throw new \DomainException('Выбранный столик уже занят на это время.');
                }
                if ($ids && AvailabilityService::closures($ids, $start, $end)) {
                    throw new \DomainException('Выбранный столик временно закрыт на это время.');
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
            ReservationRepositoryTable::STATUS_ARRIVED => 'Гости пришли',
        ];
    }

    public static function getAllowedTransitions(int $status): array
    {
        $transitions = [
            ReservationRepositoryTable::STATUS_NEW => [
                ReservationRepositoryTable::STATUS_APPROVED,
                ReservationRepositoryTable::STATUS_CANCELED,
                ReservationRepositoryTable::STATUS_ARRIVED,
                ReservationRepositoryTable::STATUS_FAILED,
            ],
            ReservationRepositoryTable::STATUS_APPROVED => [
                ReservationRepositoryTable::STATUS_ARRIVED,
                ReservationRepositoryTable::STATUS_CANCELED,
                ReservationRepositoryTable::STATUS_SUCCESS,
                ReservationRepositoryTable::STATUS_FAILED,
            ],
            ReservationRepositoryTable::STATUS_ARRIVED => [ReservationRepositoryTable::STATUS_SUCCESS],
            ReservationRepositoryTable::STATUS_CANCELED => [],
            ReservationRepositoryTable::STATUS_SUCCESS => [],
            ReservationRepositoryTable::STATUS_FAILED => [],
        ];

        return $transitions[$status] ?? [];
    }

    public static function changeStatus(int $reservationId, int $status): void
    {
        $connection = Application::getConnection();
        if (!$connection->lock(AvailabilityService::LOCK_NAME, self::LOCK_TIMEOUT)) {
            throw new \DomainException('Бронь обновляется. Попробуйте ещё раз.');
        }
        try {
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
        } finally {
            $connection->unlock(AvailabilityService::LOCK_NAME);
        }
        ReservationSyncService::reservationChanged($reservationId);
    }
}
