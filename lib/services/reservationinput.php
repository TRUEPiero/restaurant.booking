<?php

namespace Restaurant\Booking;

use Bitrix\Main\Localization\Loc;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Reservation;

Loc::loadMessages(__DIR__ . '/reservation.php');

final class ReservationInput
{
    private function __construct(
        public int $userId,
        public int $hallId,
        public array $tableIds,
        public ReservationInterval $visit,
        public string $name,
        public string $phone,
        public int $guestCount,
        public string $comment,
        public string $source,
        public int $waitlistId = 0,
        public int $groupOwner = 0
    ) {}

    public static function fromPublic(array $values): self
    {
        return self::fromForm($values, Reservation::SOURCE_PUBLIC);
    }

    public static function fromManager(array $values, string $source): self
    {
        if (!in_array($source, [Reservation::SOURCE_PHONE, Reservation::SOURCE_WALK_IN], true)) {
            throw new BookingValidationException(
                BookingFailure::MANUAL_TYPE_REQUIRED,
                Loc::getMessage('RB_RESERVATION_ERROR_MANUAL_TYPE_REQUIRED')
            );
        }
        return self::fromForm($values, $source);
    }

    private static function fromForm(array $values, string $source): self
    {
        $public = $source === Reservation::SOURCE_PUBLIC;
        $hallId = (int)($values['hallId'] ?? 0);
        $ids = ReservationValidator::normalizeTableIds($values['tableIds'] ?? []);
        $owner = $public ? 0 : (int)($values['groupOwner'] ?? 0);
        if ($owner && !$ids) {
            throw new BookingValidationException(BookingFailure::TABLES_REQUIRED, Loc::getMessage('RB_RESERVATION_ERROR_TABLES_REQUIRED'));
        }
        if ($hallId < 0 || ($ids && !$hallId)) {
            throw new BookingValidationException(BookingFailure::HALL_REQUIRED, Loc::getMessage('RB_RESERVATION_ERROR_HALL_REQUIRED'));
        }
        if ($source === Reservation::SOURCE_WALK_IN) {
            if (!$ids) {
                throw new BookingValidationException(
                    BookingFailure::SEATING_TABLE_REQUIRED,
                    Loc::getMessage('RB_RESERVATION_ERROR_SEATING_TABLE_REQUIRED')
                );
            }
            $now = new \DateTimeImmutable();
            $start = $now->setTime((int)$now->format('H'), (int)$now->format('i'));
        } else {
            $start = ReservationValidator::parseStart($values['startValue'] ?? '');
        }
        $minutes = $ids ? ReservationValidator::validateDuration($values['durationMinutes'] ?? null)
            : ReservationValidator::DEFAULT_DURATION_MINUTES;
        $contact = [$values['name'] ?? '', $values['phone'] ?? '', $values['guestCount'] ?? null];
        [$name, $phone, $guests] = $public
            ? ReservationValidator::validateContact(...$contact)
            : ReservationValidator::validateManualContact(...$contact);

        return new self(
            $public ? (int)($values['userId'] ?? 0) : 0, $hallId, $ids,
            ReservationInterval::fromDuration($start, $minutes), $name, $phone, $guests,
            ReservationValidator::comment($values['comment'] ?? ''), $source, 0, $owner
        );
    }

    public static function fromWaitlist(array $row, int $hallId, int $tableId): self
    {
        return new self(
            0, $hallId, [$tableId],
            ReservationAvailabilityService::fromDates($row['REQUESTED_AT'], $row['END_AT']),
            (string)$row['CONTACT_NAME'], (string)$row['CONTACT_PHONE'], (int)$row['GUEST_COUNT'],
            ReservationValidator::comment((string)$row['COMMENT_TEXT']), Reservation::SOURCE_WAITLIST, (int)$row['ID']
        );
    }

    public static function fromIiko(int $hallId, array $tableIds, ReservationInterval $interval, array $values): self
    {
        [$name, $phone, $guests] = ReservationValidator::validateManualContact(
            $values['name'] ?? '', $values['phone'] ?? '', $values['guests'] ?? null
        );
        $ids = ReservationValidator::normalizeTableIds($tableIds);
        if (!$ids || $hallId < 1) {
            throw new BookingValidationException(
                BookingFailure::TABLES_REQUIRED, Loc::getMessage('RB_RESERVATION_ERROR_TABLES_REQUIRED')
            );
        }
        return new self(
            0, $hallId, $ids, $interval, $name, $phone, $guests,
            ReservationValidator::comment($values['comment'] ?? ''), Reservation::SOURCE_IIKO
        );
    }

    public function initialStatus(): int
    {
        return $this->source === Reservation::SOURCE_WALK_IN ? Reservation::STATUS_ARRIVED : Reservation::STATUS_NEW;
    }
}
