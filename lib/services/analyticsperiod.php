<?php
namespace Restaurant\Booking;

use Bitrix\Main\Localization\Loc;
use DateTimeImmutable;
use DateTimeZone;

final class AnalyticsPeriod
{
    public DateTimeImmutable $start;
    public DateTimeImmutable $end;

    public function __construct(string $from, string $to, DateTimeZone $zone)
    {
        $this->start = self::date($from, $zone);
        $this->end = self::date($to, $zone)->modify('+1 day');
        if ($this->end <= $this->start) {
            self::invalid();
        }
    }

    public static function invalid(): void
    {
        throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_INVALID_PERIOD'));
    }

    private static function date(string $value, DateTimeZone $zone): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);
        if (!$date || $date->format('Y-m-d') !== $value || (int)$date->format('Y') < 1000) {
            self::invalid();
        }
        return $date;
    }

    public function days(): int
    {
        return $this->start->diff($this->end)->days;
    }

    public function previous(): self
    {
        return new self(
            $this->start->modify('-' . $this->days() . ' days')->format('Y-m-d'),
            $this->start->modify('-1 day')->format('Y-m-d'),
            $this->start->getTimezone()
        );
    }

    public function contains(int $time): bool
    {
        return $time >= $this->start->getTimestamp() && $time < $this->end->getTimestamp();
    }

    public function describe(): array
    {
        return [
            'from' => $this->start->format('Y-m-d'),
            'to' => $this->end->modify('-1 day')->format('Y-m-d'),
            'days' => $this->days(),
        ];
    }
}
