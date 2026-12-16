<?php

namespace Restaurant\Booking;

class AdminReservationReadService
{
    public static function halls(int $restaurantId = 0): array
    {
        return (new ReservationReadService($restaurantId))->halls();
    }

    public static function listing(array $input, int $restaurantId = 0): array
    {
        return (new ReservationReadService($restaurantId))->listing($input);
    }

    public static function detail($id, int $restaurantId = 0): array
    {
        return (new ReservationReadService($restaurantId))->detail($id);
    }

    public static function workspace($hallId, string $value, int $restaurantId = 1): array
    {
        return self::hostess($restaurantId)->workspace($hallId, ReservationValidator::moment($value));
    }

    private static function hostess(int $restaurantId = 1): HostessWorkspaceService
    {
        return new HostessWorkspaceService(new ReservationReadService($restaurantId));
    }

    public static function occupancy(string $value, int $restaurantId = 0): array
    {
        return self::statistics($restaurantId)->occupancy(ReservationValidator::moment($value));
    }

    public static function manualAvailableTables($hallId, string $startValue, $duration, string $source, int $restaurantId = 1): array
    {
        return self::hostess($restaurantId)->manualAvailableTables($hallId, $startValue, $duration, $source);
    }

    public static function availableTables($reservationId, $hallId, bool $allowMove = false, ?array $interval = null, int $restaurantId = 1): array
    {
        return self::hostess($restaurantId)->availableTables($reservationId, $hallId, $allowMove, $interval);
    }

    public static function analytics(array $input, bool $withMap = true, int $restaurantId = 0): array
    {
        return (new BookingAnalytics($restaurantId))->report($input, $withMap);
    }

    public static function dashboard($days, int $restaurantId = 0): array
    {
        return self::statistics($restaurantId)->dashboard($days);
    }

    private static function statistics(int $restaurantId = 0): BookingStatisticsService
    {
        return new BookingStatisticsService(new ReservationReadService($restaurantId));
    }
}
