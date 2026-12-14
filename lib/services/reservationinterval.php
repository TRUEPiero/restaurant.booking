<?php

namespace Restaurant\Booking;

use DateTimeImmutable;
use InvalidArgumentException;

final class ReservationInterval
{
    private DateTimeImmutable $start;
    private DateTimeImmutable $end;

    public function __construct(DateTimeImmutable $start, DateTimeImmutable $end)
    {
        if ($end <= $start) {
            throw new InvalidArgumentException();
        }

        $this->start = $start;
        $this->end = $end;
    }

    public static function fromDuration(DateTimeImmutable $start, int $minutes): self
    {
        return new self($start, $start->setTimestamp($start->getTimestamp() + $minutes * 60));
    }

    public function getStart(): DateTimeImmutable
    {
        return $this->start;
    }

    public function getEnd(): DateTimeImmutable
    {
        return $this->end;
    }

    public function getDurationMinutes(): int
    {
        return intdiv($this->end->getTimestamp() - $this->start->getTimestamp(), 60);
    }

    public function contains(DateTimeImmutable $moment): bool
    {
        return $this->start <= $moment && $moment < $this->end;
    }

    public function overlaps(self $other): bool
    {
        return $this->start < $other->end && $other->start < $this->end;
    }
}
