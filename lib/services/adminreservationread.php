<?php

namespace Restaurant\Booking;

class AdminReservationReadService
{
    public static function halls(): array
    {
        return (new ReservationReadService())->halls();
    }

    public static function listing(array $input): array
    {
        return (new ReservationReadService())->listing($input);
    }

    public static function detail($id): array
    {
        return (new ReservationReadService())->detail($id);
    }

    public static function workspace($hallId, string $value): array
    {
        return self::hostess()->workspace($hallId, ReservationValidator::moment($value));
    }

    private static function hostess(): HostessWorkspaceService
    {
        return new HostessWorkspaceService(new ReservationReadService());
    }

    public static function occupancy(string $value): array
    {
        return self::statistics()->occupancy(ReservationValidator::moment($value));
    }

    public static function manualAvailableTables($hallId, string $startValue, $duration, string $source): array
    {
        return self::hostess()->manualAvailableTables($hallId, $startValue, $duration, $source);
    }

    public static function availableTables($reservationId, $hallId, bool $allowMove = false, ?array $interval = null): array
    {
        return self::hostess()->availableTables($reservationId, $hallId, $allowMove, $interval);
    }

    public static function analytics(array $input, bool $withMap = true): array
    {
        return (new BookingAnalytics())->report($input, $withMap);
    }

    public static function dashboard($days): array
    {
        return self::statistics()->dashboard($days);
    }

    private static function statistics(): BookingStatisticsService
    {
        return new BookingStatisticsService(new ReservationReadService());
    }
}
