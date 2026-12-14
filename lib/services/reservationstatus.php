<?php

namespace Restaurant\Booking;

use Bitrix\Main\Localization\Loc;
use Restaurant\Booking\Repo\ReservationRepositoryTable;

Loc::loadMessages(__DIR__ . '/reservation.php');

final class ReservationStatus
{
    public const GUEST_STATUSES = [
        ReservationRepositoryTable::STATUS_NEW, ReservationRepositoryTable::STATUS_APPROVED,
        ReservationRepositoryTable::STATUS_ARRIVED, ReservationRepositoryTable::STATUS_SUCCESS,
    ];

    public static function getStatuses(): array
    {
        return [
            ReservationRepositoryTable::STATUS_NEW => Loc::getMessage('RB_RESERVATION_STATUS_NEW'),
            ReservationRepositoryTable::STATUS_CANCELED => Loc::getMessage('RB_RESERVATION_STATUS_CANCELED'),
            ReservationRepositoryTable::STATUS_APPROVED => Loc::getMessage('RB_RESERVATION_STATUS_APPROVED'),
            ReservationRepositoryTable::STATUS_SUCCESS => Loc::getMessage('RB_RESERVATION_STATUS_SUCCESS'),
            ReservationRepositoryTable::STATUS_FAILED => Loc::getMessage('RB_RESERVATION_STATUS_FAILED'),
            ReservationRepositoryTable::STATUS_ARRIVED => Loc::getMessage('RB_RESERVATION_STATUS_ARRIVED'),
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
}
