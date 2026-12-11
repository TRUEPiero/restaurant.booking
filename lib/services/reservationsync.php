<?php

namespace Restaurant\Booking;

class ReservationSyncService
{
    public static function reservationChanged(int $reservationId): void
    {
        foreach ([CrmSyncService::class] as $integration) {
            try {
                $taskId = $integration::enqueue($reservationId);
                if ($taskId !== null) {
                    $integration::dispatchAfterResponse($taskId, $reservationId);
                }
            } catch (\Throwable $error) {
                \AddMessage2Log('CRM_QUEUE_ERROR reservation #' . $reservationId, 'restaurant.booking');
            }
        }
    }
}
