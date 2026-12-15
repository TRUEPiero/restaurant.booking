<?php

namespace Restaurant\Booking;

use Bitrix\Main\Loader;

final class HostessUpdates
{
    private const TAG = 'restaurant_booking_shift';

    private static function enabled(): bool
    {
        return class_exists(Loader::class) && Loader::includeModule('pull')
            && \CPullOptions::GetQueueServerStatus();
    }

    public static function watch(int $userId): bool
    {
        try {
            return self::enabled() && \CPullWatch::Add($userId, self::TAG, true) !== false;
        } catch (\Throwable $error) {
            error_log('restaurant.booking: pull subscription failed ' . get_class($error));
            return false;
        }
    }

    public static function changed(): void
    {
        try {
            if (self::enabled()) {
                \CPullWatch::AddToStack(self::TAG, [
                    'module_id' => 'restaurant.booking',
                    'command' => 'shiftChanged',
                    'params' => [],
                ]);
            }
        } catch (\Throwable $error) {
            // The write is already complete. Clients also reconcile by polling.
            error_log('restaurant.booking: pull notification failed ' . get_class($error));
        }
    }
}
