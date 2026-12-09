<?php

namespace Restaurant\Booking;

use Bitrix\Main\Application;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Reservation;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable;

class GuestReservationService
{
    private const LINK_LIFETIME = 90 * 86400;
    private const CANCELABLE_STATUSES = [Reservation::STATUS_NEW, Reservation::STATUS_APPROVED];

    private static function find($access, int $userId = 0): ?array
    {
        if ($userId > 0) {
            if (!is_string($access) || !preg_match('/^[1-9][0-9]{0,9}$/D', $access)) {
                return null;
            }
            $filter = ['=ID' => (int)$access, '=USER_ID' => $userId];
        } else {
            if (!is_string($access) || !preg_match('/^([1-9][0-9]{0,9})\.([a-f0-9]{64})$/D', $access, $parts)) {
                return null;
            }
            $filter = ['=ID' => (int)$parts[1]];
        }

        $row = Reservation::getList([
            'select' => [
                'ID', 'STATUS', 'START_AT', 'END_AT', 'CREATED_AT', 'GUEST_TOKEN_HASH', 'GUEST_COUNT',
                'HALL_NAME' => 'HALL.NAME',
            ],
            'filter' => $filter,
            'limit' => 1,
        ])->fetch();

        if (!$row || ($userId === 0 && (!$row['GUEST_TOKEN_HASH']
            || !hash_equals($row['GUEST_TOKEN_HASH'], hash('sha256', $parts[2]))
            || $row['CREATED_AT']->getTimestamp() + self::LINK_LIFETIME <= time()))) {
            return null;
        }

        return $row;
    }

    private static function canCancel(array $row): bool
    {
        return in_array((int)$row['STATUS'], self::CANCELABLE_STATUSES, true)
            && $row['START_AT']->getTimestamp() > time();
    }

    public static function listForUser(int $userId, int $page): array
    {
        if ($userId <= 0) {
            return ['items' => [], 'hasMore' => false];
        }
        $pageSize = 20;
        $rows = Reservation::getList([
            'select' => ['ID', 'START_AT', 'STATUS'],
            'filter' => ['=USER_ID' => $userId],
            'order' => ['START_AT' => 'DESC', 'ID' => 'DESC'],
            'limit' => $pageSize + 1,
            'offset' => ($page - 1) * $pageSize,
        ])->fetchAll();
        $items = [];
        foreach (array_slice($rows, 0, $pageSize) as $row) {
            $items[] = [
                'id' => (int)$row['ID'],
                'start' => $row['START_AT']->format('d.m.Y H:i'),
                'status' => (int)$row['STATUS'],
            ];
        }
        return ['items' => $items, 'hasMore' => count($rows) > $pageSize];
    }

    public static function details($access, int $userId = 0): ?array
    {
        $row = self::find($access, $userId);
        if (!$row) {
            return null;
        }

        $tables = ReservationTableRepositoryTable::getList([
            'select' => ['TABLE_NAME' => 'TABLE.NAME'],
            'filter' => ['=RESERVATION_ID' => (int)$row['ID']],
            'order' => ['TABLE_ID' => 'ASC'],
        ])->fetchAll();

        return [
            'id' => (int)$row['ID'],
            'status' => (int)$row['STATUS'],
            'start' => $row['START_AT']->format('d.m.Y H:i'),
            'end' => $row['END_AT']->format('d.m.Y H:i'),
            'guests' => (int)$row['GUEST_COUNT'],
            'hall' => (string)$row['HALL_NAME'],
            'tables' => array_column($tables, 'TABLE_NAME'),
            'canCancel' => self::canCancel($row),
        ];
    }

    public static function cancel($access, int $userId = 0): bool
    {
        $connection = Application::getConnection();
        if (!$connection->lock(AvailabilityService::LOCK_NAME, ReservationService::LOCK_TIMEOUT)) {
            throw new \RuntimeException('Reservation lock unavailable');
        }

        try {
            $row = self::find($access, $userId);
            if (!$row) {
                return false;
            }
            if ((int)$row['STATUS'] === Reservation::STATUS_CANCELED) {
                return true;
            }
            if (!self::canCancel($row)) {
                throw new \DomainException('Cancellation unavailable');
            }

            $result = Reservation::update((int)$row['ID'], ['STATUS' => Reservation::STATUS_CANCELED]);
            if (!$result->isSuccess()) {
                throw new \RuntimeException('Cancellation failed');
            }

            return true;
        } finally {
            $connection->unlock(AvailabilityService::LOCK_NAME);
        }
    }
}
