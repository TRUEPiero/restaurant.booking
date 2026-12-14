<?php

namespace Restaurant\Booking;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\ReservationRepositoryTable;

Loc::loadMessages(__DIR__ . '/reservation.php');

final class AvailabilityLocks
{
    private array $keys = [];
    private int $started;

    private function __construct(private object $connection)
    {
        $this->started = hrtime(true);
    }

    // Переключать только после остановки старых писателей и проверки GET_LOCK на СУБД.
    private static function parallel(): bool
    {
        return Option::get('restaurant.booking', 'parallel_hall_locks', 'N') === 'Y';
    }

    public static function acquire(?int $hallId, int $reservationId = 0, int $requestId = 0): self
    {
        $locks = new self(Application::getConnection());
        try {
            $locks->take(AvailabilityService::LOCK_NAME);
            if (!self::parallel()) {
                if ($hallId > 0) {
                    $locks->take('restaurant_booking_hall_' . $hallId);
                }
                return $locks;
            }

            // Пока удерживается барьер, новые операции не могут изменить набор залов.
            do {
                $oldHall = $reservationId ? self::currentHall($reservationId) : null;
                $ids = array_filter([$oldHall, $hallId], static fn($id) => $id !== null);
                $locks->takeHalls($ids);
                if ($reservationId) {
                    $locks->take('restaurant_booking_reservation_' . $reservationId);
                }
                if ($requestId) {
                    $locks->take('restaurant_booking_waitlist_' . $requestId);
                }
                if (!$reservationId || self::currentHall($reservationId) === $oldHall) {
                    break;
                }
                $locks->release(1);
            } while (true);

            $locks->connection->unlock(AvailabilityService::LOCK_NAME);
            array_shift($locks->keys);
            return $locks;
        } catch (\Throwable $error) {
            $locks->release();
            throw $error;
        }
    }

    public static function catalog(): self
    {
        $locks = new self(Application::getConnection());
        try {
            $locks->take(AvailabilityService::LOCK_NAME);
            if (self::parallel()) {
                $ids = [0];
                $rows = HallRepositoryTable::getList(['select' => ['ID']]);
                while ($row = $rows->fetch()) {
                    $ids[] = (int)$row['ID'];
                }
                $locks->takeHalls($ids);
            }
            return $locks;
        } catch (\Throwable $error) {
            $locks->release();
            throw $error;
        }
    }

    private static function currentHall(int $id): int
    {
        $row = ReservationRepositoryTable::getList([
            'select' => ['HALL_ID'], 'filter' => ['=ID' => $id], 'limit' => 1,
        ])->fetch();
        return (int)($row['HALL_ID'] ?? 0);
    }

    private function takeHalls(array $ids): void
    {
        sort($ids, SORT_NUMERIC);
        foreach (array_unique($ids) as $id) {
            $this->take('restaurant_booking_hall_' . $id);
        }
    }

    private function take(string $key): void
    {
        $remaining = ReservationService::LOCK_TIMEOUT - $this->elapsedMs() / 1000;
        if ($remaining <= 0 || !$this->connection->lock($key, (int)ceil($remaining))) {
            throw new BookingConflictException(
                BookingFailure::BOOKING_BUSY,
                Loc::getMessage('RB_RESERVATION_ERROR_BOOKING_BUSY')
            );
        }
        $this->keys[] = $key;
    }

    public function elapsedMs(): float
    {
        return (hrtime(true) - $this->started) / 1000000;
    }

    public function release(int $keep = 0): void
    {
        while (count($this->keys) > $keep) {
            $this->connection->unlock(array_pop($this->keys));
        }
    }
}
