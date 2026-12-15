<?php

namespace Restaurant\Booking;

interface BookingFailure extends \Throwable
{
    public const BOOKING_BUSY = 'BOOKING_BUSY';
    public const CAPACITY_MISMATCH = 'CAPACITY_MISMATCH';
    public const CHECK_CONTACT = 'CHECK_CONTACT';
    public const COMMENT_INVALID = 'COMMENT_INVALID';
    public const COMMENT_TOO_LONG = 'COMMENT_TOO_LONG';
    public const CONTACT_REQUIRED = 'CONTACT_REQUIRED';
    public const CONTACT_TOO_LONG = 'CONTACT_TOO_LONG';
    public const DURATION_REQUIRED = 'DURATION_REQUIRED';
    public const END_BEFORE_START = 'END_BEFORE_START';
    public const GUESTS_REQUIRED = 'GUESTS_REQUIRED';
    public const HALL_AND_TABLES_REQUIRED = 'HALL_AND_TABLES_REQUIRED';
    public const HALL_REQUIRED = 'HALL_REQUIRED';
    public const HALL_UNAVAILABLE = 'HALL_UNAVAILABLE';
    public const INTERVAL_INVALID = 'INTERVAL_INVALID';
    public const INVALID_DURATION = 'INVALID_DURATION';
    public const INVALID_PHONE = 'INVALID_PHONE';
    public const INVALID_REQUEST = 'INVALID_REQUEST';
    public const INVALID_TIME_STEP = 'INVALID_TIME_STEP';
    public const MANUAL_TYPE_REQUIRED = 'MANUAL_TYPE_REQUIRED';
    public const NAME_INVALID = 'NAME_INVALID';
    public const NAME_TOO_LONG = 'NAME_TOO_LONG';
    public const OUTSIDE_WORKING_HOURS = 'OUTSIDE_WORKING_HOURS';
    public const CLOSURE_REQUIRED = 'CLOSURE_REQUIRED';
    public const INVALID_CLOSURE = 'INVALID_CLOSURE';
    public const TABLE_NOT_FOUND = 'TABLE_NOT_FOUND';
    public const REQUEST_BUSY = 'REQUEST_BUSY';
    public const REQUEST_NOT_FOUND = 'REQUEST_NOT_FOUND';
    public const REQUEST_PROCESSED = 'REQUEST_PROCESSED';
    public const RESERVATION_BUSY = 'RESERVATION_BUSY';
    public const RESERVATION_NOT_FOUND = 'RESERVATION_NOT_FOUND';
    public const SEATING_TABLE_REQUIRED = 'SEATING_TABLE_REQUIRED';
    public const START_IN_PAST = 'START_IN_PAST';
    public const START_REQUIRED = 'START_REQUIRED';
    public const STATUS_TRANSITION_INVALID = 'STATUS_TRANSITION_INVALID';
    public const TABLES_ALREADY_ASSIGNED = 'TABLES_ALREADY_ASSIGNED';
    public const TABLES_DUPLICATE = 'TABLES_DUPLICATE';
    public const TABLES_INVALID = 'TABLES_INVALID';
    public const TABLES_REQUIRED = 'TABLES_REQUIRED';
    public const TABLE_CLOSED = 'TABLE_CLOSED';
    public const TABLE_OCCUPIED = 'TABLE_OCCUPIED';
    public const TABLE_UNAVAILABLE = 'TABLE_UNAVAILABLE';
    public const UNKNOWN_ACTION = 'UNKNOWN_ACTION';
    public const WAITLIST_ASSIGN_UNAVAILABLE = 'WAITLIST_ASSIGN_UNAVAILABLE';
    public const WAITLIST_CAPACITY_MISMATCH = 'WAITLIST_CAPACITY_MISMATCH';
    public const VISIT_CHANGED = 'VISIT_CHANGED';
    public const WAITLIST_CHANGED = 'WAITLIST_CHANGED';
    public const WAITLIST_HALL_MISMATCH = 'WAITLIST_HALL_MISMATCH';
    public const WAITLIST_PROCESSED = 'WAITLIST_PROCESSED';
    public const WAITLIST_SELECTION_REQUIRED = 'WAITLIST_SELECTION_REQUIRED';
    public const WAITLIST_TABLE_FREE = 'WAITLIST_TABLE_FREE';

    public function reason(): string;
}

trait BookingFailureReason
{
    private string $reason;

    public function __construct(string $reason, ?string $message)
    {
        $this->reason = $reason;
        parent::__construct((string)$message);
    }

    public function reason(): string
    {
        return $this->reason;
    }
}

final class BookingValidationException extends \InvalidArgumentException implements BookingFailure
{
    use BookingFailureReason;
}

final class BookingConflictException extends \DomainException implements BookingFailure
{
    use BookingFailureReason;
}
