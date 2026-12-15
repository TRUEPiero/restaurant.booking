<?php
namespace Restaurant\Booking;

use Restaurant\Booking\Repo\ReservationRepositoryTable as Reservation;
use DateTimeImmutable;

final class AnalyticsMetrics
{
    private AnalyticsPeriod $period;
    private bool $actual;
    private int $since;
    private int $now;
    private array $hours = [];
    private array $lastEnd = [];
    private array $halls = [];
    private array $tables = [];
    private int $visits = 0;
    private int $seconds = 0;
    private int $guests = 0;
    private int $companies = 0;

    public function __construct(AnalyticsPeriod $period, bool $actual, int $since, int $now)
    {
        $this->period = $period;
        $this->actual = $actual;
        $this->since = $since;
        $this->now = $now;
    }

    // Визиты приходят по возрастанию начала. Уже учтённые минуты стола повторно не добавляем.
    public function visit(int $start, int $end, int $guests, int $hall, array $tables): void
    {
        if ($end <= $start || ($this->actual && ($start < $this->since || $end > $this->now))) {
            return;
        }
        $startsHere = $this->period->contains($start);
        if ($startsHere) {
            $this->visits++;
            $this->seconds += $end - $start;
            if ($guests > 0) {
                $this->guests += $guests;
                $this->companies++;
            }
            $this->halls[$hall] = ($this->halls[$hall] ?? 0) + 1;
        }
        $end = min($end, $this->period->end->getTimestamp());
        foreach (array_unique($tables) as $id) {
            $key = $hall . ':' . $id;
            $this->tables[$key] ??= ['id' => (int)$id, 'hall' => $hall, 'count' => 0, 'seconds' => 0];
            $this->tables[$key]['count'] += (int)$startsHere;
            $cursor = max($start, $this->period->start->getTimestamp(), $this->lastEnd[$id] ?? 0);
            if ($cursor >= $end) {
                continue;
            }
            $this->lastEnd[$id] = $end;
            $this->tables[$key]['seconds'] += $end - $cursor;
            while ($cursor < $end) {
                $date = $this->period->start->setTimestamp($cursor);
                $next = min($end, $cursor + 3600 - (int)$date->format('i') * 60 - (int)$date->format('s'));
                $slot = self::slot($date);
                $this->hours[$slot] = ($this->hours[$slot] ?? 0) + $next - $cursor;
                $cursor = $next;
            }
        }
    }

    private static function slot(DateTimeImmutable $date): int
    {
        return ((int)$date->format('N') - 1) * 24 + (int)$date->format('G');
    }

    private function heatmap(): array
    {
        $samples = array_fill(0, 168, 0);
        $end = $this->period->end->getTimestamp();
        if ($this->actual) {
            $end = min($end, $this->now);
        }
        for ($hour = $this->period->start; $hour->getTimestamp() < $end; $hour = $hour->setTimestamp($hour->getTimestamp() + 3600)) {
            if (!$this->actual || $hour->getTimestamp() + 3600 > $this->since) {
                $samples[self::slot($hour)]++;
            }
        }
        foreach ($samples as $slot => $count) {
            $samples[$slot] = $count ? round(($this->hours[$slot] ?? 0) / 60 / $count, 1) : null;
        }
        return array_chunk($samples, 24);
    }

    public function result(): array
    {
        $unavailable = $this->actual && ($this->period->end->getTimestamp() <= $this->since
            || $this->period->start->getTimestamp() >= $this->now);
        return $this->period->describe() + [
            'partial' => $this->period->end->getTimestamp() > $this->now,
            'unavailable' => $unavailable,
            'incomplete' => $this->actual && $this->period->start->getTimestamp() < $this->since,
            'metrics' => [
                'VISITS' => $unavailable ? null : $this->visits,
                'DURATION' => $this->visits ? $this->seconds / 60 / $this->visits : null,
                'PARTY' => $this->companies ? $this->guests / $this->companies : null,
                'COMPANIES' => $unavailable ? null : $this->companies,
                'UNPLACED' => $unavailable ? null : ($this->halls[0] ?? 0),
            ],
            'halls' => $this->halls,
            'tables' => $this->tables,
            'heat' => $this->heatmap(),
        ];
    }

    public static function guestKey(string $phone, int $userId): ?string
    {
        $digits = preg_replace('/\D/', '', $phone);
        if (strlen($digits) === 11 && $digits[0] === '8') {
            $digits[0] = '7';
        }
        if (strlen($digits) >= 10 && strlen($digits) <= 15) {
            return 'p' . $digits;
        }
        return $userId > 0 ? 'u' . $userId : null;
    }

    public static function outcomes(array $counts, int $converted, int $requests): array
    {
        $total = array_sum($counts);
        $cancelled = $counts[Reservation::STATUS_CANCELED] ?? 0;
        $failed = $counts[Reservation::STATUS_FAILED] ?? 0;
        return [
            'TOTAL' => $total,
            'CANCELED' => $cancelled,
            'CANCEL_RATE' => $total ? 100 * $cancelled / $total : null,
            'FAILED' => $failed,
            'FAIL_RATE' => $total ? 100 * $failed / $total : null,
            'REQUESTS' => $requests,
            'CONVERTED' => $converted,
            'CONVERSION' => $requests ? 100 * $converted / $requests : null,
        ];
    }
}
