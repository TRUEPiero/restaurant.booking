<?php

namespace Restaurant\Booking;

use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__DIR__ . '/reservation.php');
Loc::loadMessages(__DIR__ . '/adminreservationread.php');

final class ReservationValidator
{
    public const DEFAULT_DURATION_MINUTES = 120;
    public const MIN_DURATION_MINUTES = 30;
    public const MAX_DURATION_MINUTES = 300;
    public const MAX_TABLES = 50;
    public const MAX_COMMENT_LENGTH = 8000;

    public static function parseStart($value, int $restaurantId = 1): \DateTimeImmutable
    {
        if (
            !is_string($value)
            || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value)
        ) {
            throw new BookingValidationException(
                BookingFailure::START_REQUIRED,
                Loc::getMessage('RB_RESERVATION_ERROR_START_REQUIRED')
            );
        }

        $time = \DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i',
            $value
        );

        if (
            !$time
            || $time->format('Y-m-d\TH:i') !== $value
            || $time <= RestaurantService::wallNow($restaurantId)
        ) {
            throw new BookingValidationException(
                BookingFailure::START_IN_PAST,
                Loc::getMessage('RB_RESERVATION_ERROR_START_FUTURE')
            );
        }

        return $time;
    }

    public static function visitInterval(\DateTimeImmutable $start, $durationMinutes): ReservationInterval
    {
        return ReservationInterval::fromDuration($start, self::validateDuration($durationMinutes));
    }

    public static function validateDuration($durationMinutes): int
    {
        if (!is_scalar($durationMinutes) || !ctype_digit((string)$durationMinutes)) {
            throw new BookingValidationException(
                BookingFailure::DURATION_REQUIRED,
                Loc::getMessage('RB_RESERVATION_ERROR_DURATION_REQUIRED')
            );
        }
        $duration = (int)$durationMinutes;
        if ($duration < self::MIN_DURATION_MINUTES
            || $duration > self::MAX_DURATION_MINUTES
            || $duration % self::MIN_DURATION_MINUTES !== 0) {
            throw new BookingValidationException(
                BookingFailure::INVALID_DURATION,
                Loc::getMessage('RB_RESERVATION_ERROR_DURATION_INVALID')
            );
        }
        return $duration;
    }

    public static function normalizeTableIds($tableIds): array
    {
        if (
            !is_array($tableIds)
            || count($tableIds) > self::MAX_TABLES
        ) {
            throw new BookingValidationException(
                BookingFailure::TABLES_INVALID,
                Loc::getMessage('RB_RESERVATION_ERROR_TABLES_INVALID')
            );
        }

        foreach ($tableIds as $tableId) {
            if (
                !is_scalar($tableId)
                || !ctype_digit((string)$tableId)
                || (int)$tableId <= 0
            ) {
                throw new BookingValidationException(
                    BookingFailure::TABLES_INVALID,
                    Loc::getMessage('RB_RESERVATION_ERROR_TABLES_INVALID')
                );
            }
        }

        $ids = array_values(
            array_unique(
                array_map('intval', $tableIds)
            )
        );

        if (count($ids) !== count($tableIds)) {
            throw new BookingValidationException(
                BookingFailure::TABLES_DUPLICATE,
                Loc::getMessage('RB_RESERVATION_ERROR_TABLES_DUPLICATE')
            );
        }

        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    public static function parseVisitInterval($start, $end): array
    {
        $interval = [];
        foreach ([$start, $end] as $value) {
            $date = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $value)
                ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value)
                : false;
            if (!$date || $date->format('Y-m-d\TH:i') !== $value) {
                throw new BookingValidationException(
                    BookingFailure::INTERVAL_INVALID,
                    Loc::getMessage('RB_RESERVATION_ERROR_INTERVAL_INVALID')
                );
            }
            $interval[] = $date;
        }

        if ($interval[1] <= $interval[0]) {
            throw new BookingValidationException(
                BookingFailure::END_BEFORE_START,
                Loc::getMessage('RB_RESERVATION_ERROR_END_BEFORE_START')
            );
        }

        return $interval;
    }

    public static function validateContact($name, $phone, $guestCount): array
    {
        if (!is_string($name) || !is_string($phone)) {
            throw new BookingValidationException(
                BookingFailure::CONTACT_REQUIRED,
                Loc::getMessage('RB_RESERVATION_ERROR_CONTACT_REQUIRED')
            );
        }
        $name = trim((string)$name);
        $phone = trim((string)$phone);
        if ($name === '' || strlen($name) > 255) {
            throw new BookingValidationException(
                BookingFailure::NAME_INVALID,
                Loc::getMessage('RB_RESERVATION_ERROR_NAME_INVALID')
            );
        }
        self::validatePhone($phone);
        return [$name, $phone, self::guestCount($guestCount)];
    }

    public static function validateManualContact($name, $phone, $guestCount): array
    {
        if (!is_string($name) || !is_string($phone)) {
            throw new BookingValidationException(
                BookingFailure::CHECK_CONTACT,
                Loc::getMessage('RB_RESERVATION_ERROR_CHECK_CONTACT')
            );
        }
        $name = trim($name);
        $phone = trim($phone);
        if (strlen($name) > 255) {
            throw new BookingValidationException(
                BookingFailure::NAME_TOO_LONG,
                Loc::getMessage('RB_RESERVATION_ERROR_NAME_TOO_LONG')
            );
        }
        if ($phone !== '') {
            self::validatePhone($phone);
        }
        return [$name, $phone, self::guestCount($guestCount)];
    }

    private static function validatePhone(string $phone): void
    {
        $digits = preg_replace('/\D+/', '', $phone);
        if (strlen($phone) > 50 || !preg_match('/^\+?[0-9()\s-]+$/', $phone)
            || strlen($digits) < 10 || strlen($digits) > 15) {
            throw new BookingValidationException(
                BookingFailure::INVALID_PHONE,
                Loc::getMessage('RB_RESERVATION_ERROR_PHONE_INVALID')
            );
        }
    }

    private static function guestCount($guestCount): int
    {
        if (!is_scalar($guestCount) || !ctype_digit((string)$guestCount)
            || (int)$guestCount < 1 || (int)$guestCount > 1000) {
            throw new BookingValidationException(
                BookingFailure::GUESTS_REQUIRED,
                Loc::getMessage('RB_RESERVATION_ERROR_GUESTS_REQUIRED')
            );
        }
        return (int)$guestCount;
    }

    public static function comment($comment): string
    {
        if ($comment !== null && !is_string($comment)) {
            throw new BookingValidationException(
                BookingFailure::COMMENT_INVALID,
                Loc::getMessage('RB_RESERVATION_ERROR_COMMENT_INVALID')
            );
        }
        $comment = trim((string)$comment);
        if (strlen($comment) > self::MAX_COMMENT_LENGTH) {
            throw new BookingValidationException(
                BookingFailure::COMMENT_TOO_LONG,
                Loc::getMessage('RB_RESERVATION_ERROR_COMMENT_TOO_LONG')
            );
        }
        return $comment;
    }

    public static function moment(string $value): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);
        if (!$date || $date->format('Y-m-d\TH:i') !== $value) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_INVALID_DATETIME'));
        }
        return $date;
    }

    public static function positiveId($value): int
    {
        if (!is_scalar($value) || !ctype_digit((string)$value) || (int)$value < 1) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_INVALID_ID'));
        }
        return (int)$value;
    }
}
