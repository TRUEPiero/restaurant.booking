<?php

namespace Restaurant\Booking;

use Bitrix\Main\Localization\Loc;

final class PublicBookingError
{
    private const MESSAGES = [
        BookingFailure::START_REQUIRED => 'RB_AJAX_START_REQUIRED',
        BookingFailure::START_IN_PAST => 'RB_AJAX_START_FUTURE',
        BookingFailure::DURATION_REQUIRED => 'RB_AJAX_DURATION_REQUIRED',
        BookingFailure::INVALID_DURATION => 'RB_AJAX_DURATION_INVALID',
        BookingFailure::TABLES_INVALID => 'RB_AJAX_TABLES_INVALID',
        BookingFailure::TABLES_DUPLICATE => 'RB_AJAX_TABLES_DUPLICATE',
        BookingFailure::HALL_UNAVAILABLE => 'RB_AJAX_HALL_UNAVAILABLE',
        BookingFailure::TABLE_UNAVAILABLE => 'RB_AJAX_TABLE_UNAVAILABLE',
        BookingFailure::HALL_REQUIRED => 'RB_AJAX_HALL_REQUIRED',
        BookingFailure::CONTACT_REQUIRED => 'RB_AJAX_CONTACT_REQUIRED',
        BookingFailure::NAME_INVALID => 'RB_AJAX_NAME_INVALID',
        BookingFailure::INVALID_PHONE => 'RB_AJAX_PHONE_INVALID',
        BookingFailure::GUESTS_REQUIRED => 'RB_AJAX_GUESTS_INVALID',
        BookingFailure::COMMENT_INVALID => 'RB_AJAX_COMMENT_INVALID',
        BookingFailure::COMMENT_TOO_LONG => 'RB_AJAX_COMMENT_LONG',
        BookingFailure::BOOKING_BUSY => 'RB_AJAX_RETRY',
        BookingFailure::TABLE_OCCUPIED => 'RB_AJAX_CONFLICT',
        BookingFailure::TABLE_CLOSED => 'RB_AJAX_TABLE_CLOSED',
        BookingFailure::OUTSIDE_WORKING_HOURS => 'RB_AJAX_WORKING_HOURS',
        BookingFailure::CAPACITY_MISMATCH => 'RB_AJAX_CAPACITY',
        BookingFailure::WAITLIST_CAPACITY_MISMATCH => 'RB_AJAX_TABLE_UNAVAILABLE',
        BookingFailure::WAITLIST_TABLE_FREE => 'RB_AJAX_WAITLIST_FREE',
        BookingFailure::CONTACT_TOO_LONG => 'RB_AJAX_COMMENT_LONG',
        BookingFailure::INVALID_REQUEST => 'RB_AJAX_INVALID_REQUEST',
        BookingFailure::UNKNOWN_ACTION => 'RB_AJAX_UNKNOWN_ACTION',
        BookingFailure::INVALID_TIME_STEP => 'RB_AJAX_TIME_STEP',
    ];

    public static function status(\Throwable $error): int
    {
        if ($error instanceof \DomainException) {
            return 409;
        }

        return $error instanceof \InvalidArgumentException ? 400 : 500;
    }

    public static function message(\Throwable $error): string
    {
        $key = $error instanceof BookingFailure ? self::MESSAGES[$error->reason()] ?? null : null;
        if ($key !== null) {
            $message = Loc::getMessage($key);
            if ($message !== null && $message !== '') {
                return $message;
            }
        }

        return (string)Loc::getMessage('RB_AJAX_GENERIC');
    }
}
