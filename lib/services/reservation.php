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
    const DURATION_SECONDS = 7200;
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
        \DateTimeImmutable $start
    ): \DateTimeImmutable {
        return $start->setTimestamp(
            $start->getTimestamp() + self::DURATION_SECONDS
        );
    }

    /**
     * Получение ID занятых столиков.
     */
    public static function busyTableIds(
        $hallId,
        \DateTimeImmutable $start
    ): array {
        $end = self::getEnd($start);

        $result = ReservationTableRepositoryTable::getList([
            'select' => [
                'TABLE_ID',
            ],
            'filter' => [
                '=RESERVATION.HALL_ID' => (int)$hallId,

                '@RESERVATION.STATUS' => [
                    ReservationRepositoryTable::STATUS_NEW,
                    ReservationRepositoryTable::STATUS_APPROVED,
                ],

                '<RESERVATION.START_AT' =>
                    self::toBitrixDateTime($end),

                '>RESERVATION.END_AT' =>
                    self::toBitrixDateTime($start),
            ],
            'group' => [
                'TABLE_ID',
            ],
        ]);

        $ids = [];

        while ($row = $result->fetch()) {
            $ids[] = (int)$row['TABLE_ID'];
        }

        return $ids;
    }

    /**
     * Проверка и нормализация списка столиков.
     */
    private static function normalizeTableIds($tableIds): array
    {
        if (
            !is_array($tableIds)
            || empty($tableIds)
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
        $comment
    ): int {
        $userId = (int)$userId;
        $hallId = (int)$hallId;

        if ($userId <= 0) {
            throw new \DomainException(
                'Для бронирования необходимо авторизоваться.'
            );
        }

        if ($hallId <= 0) {
            throw new \InvalidArgumentException(
                'Выберите зал.'
            );
        }

        $ids = self::normalizeTableIds($tableIds);

        $start = self::parseStart($startValue);
        $end = self::getEnd($start);

        $comment = trim((string)$comment);

        if (strlen($comment) > self::MAX_COMMENT_LENGTH) {
            throw new \InvalidArgumentException(
                'Комментарий слишком длинный.'
            );
        }

        $connection = Application::getConnection();

        // Блокировка создания бронирований в рамках зала.
        $lockName = 'restaurant_booking_hall_' . $hallId;

        if (!$connection->lock($lockName, self::LOCK_TIMEOUT)) {
            throw new \DomainException(
                'В данный момент выполняется бронирование. '
                . 'Попробуйте ещё раз.'
            );
        }

        try {
            $connection->startTransaction();

            try {
                // Проверяем, что время не истекло,
                // пока ожидали получения блокировки.
                if ($start->getTimestamp() <= time()) {
                    throw new \InvalidArgumentException(
                        'Время брони должно быть в будущем.'
                    );
                }

                // Проверяем зал и столики после блокировки.
                self::validateHall($hallId);
                self::validateTables($hallId, $ids);

                // Проверяем пересечения с существующими бронями.
                $busyIds = self::busyTableIds(
                    $hallId,
                    $start
                );

                if (array_intersect($ids, $busyIds)) {
                    throw new \DomainException(
                        'Выбранный столик уже занят на это время.'
                    );
                }

                // Создаём бронирование.
                $result = ReservationRepositoryTable::add([
                    'USER_ID' => $userId,
                    'HALL_ID' => $hallId,

                    'START_AT' =>
                        self::toBitrixDateTime($start),

                    'END_AT' =>
                        self::toBitrixDateTime($end),

                    'STATUS' =>
                        ReservationRepositoryTable::STATUS_NEW,

                    'COMMENT_TEXT' => $comment,

                    'CREATED_AT' => new BitrixDateTime(),
                ]);

                if (!$result->isSuccess()) {
                    throw new \RuntimeException(
                        implode('; ', $result->getErrorMessages())
                    );
                }

                $reservationId = (int)$result->getId();

                // Создаём связи бронирования со столиками.
                foreach ($ids as $tableId) {
                    $result = ReservationTableRepositoryTable::add([
                        'RESERVATION_ID' => $reservationId,
                        'TABLE_ID' => $tableId,
                    ]);

                    if (!$result->isSuccess()) {
                        throw new \RuntimeException(
                            implode('; ', $result->getErrorMessages())
                        );
                    }
                }

                $connection->commitTransaction();

                return $reservationId;

            } catch (\Throwable $error) {
                $connection->rollbackTransaction();

                throw $error;
            }

        } finally {
            $connection->unlock($lockName);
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
}