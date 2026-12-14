<?php

namespace Restaurant\Booking;

class ReservationSyncService
{
    private const HANDLERS = [
        'bitrix24' => [CrmSyncService::class, 'reservationChanged'],
    ];

    public static function reservationChanged(int $reservationId): void
    {
        self::notify($reservationId, self::HANDLERS);
    }

    /** @param array<string, callable(int): void> $handlers */
    private static function notify(int $reservationId, array $handlers): void
    {
        foreach ($handlers as $provider => $handler) {
            try {
                $handler($reservationId);
            } catch (\Throwable $error) {
                \AddMessage2Log('CRM_QUEUE_ERROR ' . $provider . ' reservation #' . $reservationId, 'restaurant.booking');
            }
        }
    }
}
