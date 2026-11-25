<?php

namespace Restaurant\Booking;

use Restaurant\Booking\Repo\ReservationTableRepositoryTable;

class ReservationTableService
{
    public static function deleteByReservationId(int $reservationID)
    {
        $res = ReservationTableRepositoryTable::getList([
            'filter' => [
                '=RESERVATION_ID' => $reservationID,
            ],
        ]);

        while ($reservation = $res->fetch()) {
            $result = ReservationTableRepositoryTable::delete([
                'RESERVATION_ID' => $reservation['RESERVATION_ID'],
                'TABLE_ID' => $reservation['TABLE_ID'],
            ]);

            if (!$result->isSuccess()) {
                throw new \RuntimeException(
                    implode('; ', $result->getErrorMessages())
                );
            }
        }
    }

    public static function deleteByTableId(int $tableID)
    {
        $res = ReservationTableRepositoryTable::getList([
            'filter' => [
                '=TABLE_ID' => $tableID,
            ],
        ]);

        while ($reservation = $res->fetch()) {
            $result = ReservationTableRepositoryTable::delete([
                'RESERVATION_ID' => $reservation['RESERVATION_ID'],
                'TABLE_ID' => $reservation['TABLE_ID'],
            ]);

            if (!$result->isSuccess()) {
                throw new \RuntimeException(
                    implode('; ', $result->getErrorMessages())
                );
            }
        }
    }
}