<?php
namespace Restaurant\Booking;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;
use Restaurant\Booking\Repo\HallRepositoryTable as Hall;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Reservation;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable as Assignment;
use Restaurant\Booking\Repo\TableRepositoryTable as DiningTable;
use Restaurant\Booking\Repo\WaitlistRepositoryTable as Queue;
use DateTimeImmutable;
use DateTimeZone;

Loc::loadMessages(__DIR__ . '/adminreservationread.php');

final class BookingAnalytics
{
    public static function messages(): array
    {
        $messages = [];
        foreach (Loc::loadLanguageFile(__FILE__) as $key => $value) {
            if (strpos($key, 'RB_ANALYTICS_') === 0) {
                $messages[substr($key, strlen('RB_ANALYTICS_'))] = $value;
            }
        }
        return $messages;
    }

    private const PAGE = 500;
    private DateTimeImmutable $now;
    private array $restaurants = [];

    public function __construct(private int $restaurantId = 0, private ?array $allowed = null)
    {
    }

    private function scope(): array
    {
        if ($this->restaurantId) {
            return ['=RESTAURANT_ID' => $this->restaurantId];
        }
        return $this->allowed === null ? [] : ['@RESTAURANT_ID' => $this->allowed ?: [0]];
    }

    private int $since;
    private bool $actual;
    private int $hall;

    public static function clock(): DateTimeImmutable
    {
        $zone = Option::get('main', 'default_time_zone', '') ?: date_default_timezone_get();
        return new DateTimeImmutable('now', new DateTimeZone($zone));
    }

    public function report(array $params, bool $withMap = true): array
    {
        $this->restaurants = RestaurantService::list();
        if ($this->allowed !== null) {
            $this->restaurants = array_intersect_key($this->restaurants, array_flip($this->allowed));
        }
        $this->now = $this->restaurantId ? RestaurantService::now($this->restaurantId) : self::clock();
        $zone = $this->now->getTimezone();
        $this->since = (int)Option::get('restaurant.booking', 'analytics_since', '0');
        $mode = $params['mode'] ?? 'plan';
        $compare = $params['compare'] ?? 'none';
        $hall = $params['hall'] ?? '0';
        if (!in_array($mode, ['plan', 'actual'], true) || !in_array($compare, ['none', 'previous', 'custom'], true)
            || !is_scalar($hall) || !ctype_digit((string)$hall)) {
            AnalyticsPeriod::invalid();
        }
        $this->actual = $mode === 'actual';
        $this->hall = (int)$hall;
        foreach (['from', 'to', 'otherFrom', 'otherTo'] as $key) {
            if (isset($params[$key]) && !is_string($params[$key])) {
                AnalyticsPeriod::invalid();
            }
        }
        $first = new AnalyticsPeriod($params['from'] ?? '', $params['to'] ?? '', $zone);
        $ranges = [$first];
        if ($compare === 'previous') {
            $ranges[] = $first->previous();
        } elseif ($compare === 'custom') {
            $ranges[] = new AnalyticsPeriod((string)($params['otherFrom'] ?? ''), (string)($params['otherTo'] ?? ''), $zone);
        }

        $halls = [];
        $rows = Hall::getList([
            'filter' => $this->scope(), 'select' => ['ID', 'NAME', 'RESTAURANT_ID'], 'order' => ['NAME' => 'ASC'],
        ]);
        while ($row = $rows->fetch()) {
            $prefix = count($this->restaurants) > 1 ? $this->restaurants[$row['RESTAURANT_ID']]['LABEL'] . ' / ' : '';
            $halls[$row['ID']] = $prefix . $row['NAME'];
        }
        if ($this->hall && !isset($halls[$this->hall])) {
            AnalyticsPeriod::invalid();
        }
        $periods = array_map([$this, 'calculate'], $ranges);
        $ranking = [];
        foreach ($halls as $id => $name) {
            if (!$this->hall || $this->hall === (int)$id) {
                $ranking[] = ['id' => (int)$id, 'name' => $name, 'values' => array_map(
                    static fn($p) => $p['unavailable'] ? null : ($p['halls'][$id] ?? 0), $periods
                )];
            }
        }
        usort($ranking, static fn($a, $b) => $b['values'][0] <=> $a['values'][0]);
        $tables = $this->tableRows($periods, $halls);
        $metrics = [];
        foreach ($periods[0]['metrics'] as $key => $value) {
            $other = $periods[1]['metrics'][$key] ?? null;
            $delta = $value !== null && $other !== null ? $value - $other : null;
            $percent = in_array($key, ['CANCEL_RATE', 'FAIL_RATE', 'CONVERSION'], true);
            $growth = !$percent && $delta !== null && $other ? 100 * $delta / $other : null;
            $metrics[] = ['key' => $key, 'percent' => $percent, 'values' => array_map(
                static fn($v) => $v === null ? null : round($v, 1), [$value, $other, $delta, $growth]
            )];
        }
        foreach ($periods as &$period) {
            unset($period['tables'], $period['metrics'], $period['halls']);
        }
        unset($period);
        return compact('periods', 'metrics', 'ranking', 'tables', 'mode') + [
            'generated' => $this->now->format('Y-m-d H:i:s T'),
            'since' => $this->now->setTimestamp($this->since)->format('Y-m-d H:i'),
            'hallName' => $halls[$this->hall] ?? '',
            'map' => $withMap && $this->hall ? $this->map() : null,
        ];
    }

    private function map(): ?array
    {
        $row = Hall::getList(['select' => ['MAP'], 'filter' => ['=ID' => $this->hall]])->fetch();
        $map = json_decode((string)($row['MAP'] ?? ''), true);
        if (!is_array($map) || !$map) {
            return null;
        }
        // Рисунок столешницы перекрывает цвет шкалы популярности.
        unset($map['attrs']['artUrls']);
        $image = (int)($map['attrs']['background']['imageId'] ?? 0);
        return ['MAP' => $map, 'BACKGROUND_URL' => $image ? \CFile::GetPath($image) : ''];
    }

    private function tableRows(array $periods, array $halls): array
    {
        $rows = [];
        $filter = $this->hall ? ['=HALL_ID' => $this->hall] : ['@HALL_ID' => array_keys($halls) ?: [0]];
        $result = DiningTable::getList(['select' => ['ID', 'NAME', 'CODE', 'HALL_ID'], 'filter' => $filter]);
        while ($table = $result->fetch()) {
            $key = $table['HALL_ID'] . ':' . $table['ID'];
            $rows[$key] = ['id' => (int)$table['ID'], 'hall' => (int)$table['HALL_ID'],
                'name' => $table['NAME'], 'code' => $table['CODE']];
        }
        foreach ($periods as $period) {
            foreach ($period['tables'] as $key => $item) {
                $rows[$key] ??= ['id' => $item['id'], 'hall' => $item['hall'], 'code' => '', 'name' => '#' . $item['id']];
            }
        }
        foreach ($rows as $key => &$row) {
            $row['key'] = $key;
            $row['hallName'] = $halls[$row['hall']] ?? '#' . $row['hall'];
            foreach ($periods as $period) {
                $item = $period['tables'][$key] ?? [];
                $row['counts'][] = $period['unavailable'] ? null : ($item['count'] ?? 0);
                $row['minutes'][] = $period['unavailable'] ? null : round(($item['seconds'] ?? 0) / 60, 1);
            }
        }
        unset($row);
        usort($rows, static fn($a, $b) => $b['counts'][0] <=> $a['counts'][0]);
        return $rows;
    }

    // В START_AT и END_AT сохранены местные часы формы. Метки событий хранят серверный момент.
    private function plannedTime($value): int
    {
        return (new DateTimeImmutable($value->format('Y-m-d H:i:s'), $this->now->getTimezone()))->getTimestamp();
    }

    private function plannedBoundary(DateTimeImmutable $day)
    {
        return ReservationReadService::bitrixDate(new DateTimeImmutable($day->format('Y-m-d')));
    }

    // Сводный отчёт группирует фактические события по местным часам каждого ресторана.
    private function localTime($date, int $id): int
    {
        if ($this->restaurantId || count($this->restaurants) === 1) {
            return $date->getTimestamp();
        }
        $zone = new DateTimeZone($this->restaurants[$id]['TIMEZONE']);
        return $this->plannedTime($this->now->setTimestamp($date->getTimestamp())->setTimezone($zone));
    }

    private function calculate(AnalyticsPeriod $period): array
    {
        $stats = new AnalyticsMetrics($period, $this->actual, $this->since, $this->now->getTimestamp());
        $hall = $this->scope() + ($this->hall ? ['=HALL_ID' => $this->hall] : []);
        $from = ReservationReadService::bitrixDate($period->start);
        $to = ReservationReadService::bitrixDate($period->end);
        $network = !$this->restaurantId && count($this->restaurants) > 1;
        if ($network) {
            $from = ReservationReadService::bitrixDate($period->start->modify('-2 days'));
            $to = ReservationReadService::bitrixDate($period->end->modify('+2 days'));
        }
        $planFrom = $this->plannedBoundary($period->start);
        $planTo = $this->plannedBoundary($period->end);
        $start = $this->actual ? 'ARRIVED_AT' : 'START_AT';
        $end = $this->actual ? 'COMPLETED_AT' : 'END_AT';
        $statuses = $this->actual ? [Reservation::STATUS_SUCCESS] : [
            Reservation::STATUS_NEW, Reservation::STATUS_APPROVED, Reservation::STATUS_ARRIVED, Reservation::STATUS_SUCCESS,
        ];
        $offset = 0;
        do {
            $batch = Reservation::getList([
                'select' => ['ID', 'RESTAURANT_ID', 'HALL_ID', 'GUEST_COUNT', $start, $end],
                'filter' => $hall + ['@STATUS' => $statuses, '<' . $start => $this->actual ? $to : $planTo,
                    '>' . $end => $this->actual ? $from : $planFrom],
                'order' => [$start => 'ASC', 'ID' => 'ASC'], 'limit' => self::PAGE, 'offset' => $offset,
            ])->fetchAll();
            if (!$batch) {
                break;
            }
            $links = Assignment::getList(['select' => ['RESERVATION_ID', 'TABLE_ID'],
                'filter' => ['@RESERVATION_ID' => array_column($batch, 'ID')]]);
            $assigned = [];
            while ($link = $links->fetch()) {
                $assigned[$link['RESERVATION_ID']][] = (int)$link['TABLE_ID'];
            }
            foreach ($batch as $row) {
                $stats->visit(
                    $this->actual ? $this->localTime($row[$start], (int)$row['RESTAURANT_ID']) : $this->plannedTime($row[$start]),
                    $this->actual ? $this->localTime($row[$end], (int)$row['RESTAURANT_ID']) : $this->plannedTime($row[$end]),
                    (int)$row['GUEST_COUNT'], (int)$row['HALL_ID'], $assigned[$row['ID']] ?? []);
            }
            $offset += count($batch);
        } while (count($batch) === self::PAGE);

        $counts = [];
        $missing = 0;
        $rows = Reservation::getList([
            'select' => ['STATUS', 'ARRIVED_AT', 'COMPLETED_AT'],
            'filter' => $hall + ['>=START_AT' => $planFrom, '<START_AT' => $planTo],
        ]);
        while ($row = $rows->fetch()) {
            $status = (int)$row['STATUS'];
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            if ($status === Reservation::STATUS_SUCCESS && (!$row['ARRIVED_AT'] || !$row['COMPLETED_AT']
                || $row['COMPLETED_AT']->getTimestamp() <= $row['ARRIVED_AT']->getTimestamp())) {
                $missing++;
            }
        }
        $queue = Queue::getList(['select' => ['STATUS', 'RESERVATION_ID', 'RESTAURANT_ID', 'CREATED_AT'],
            'filter' => $hall + ['>=CREATED_AT' => $from, '<CREATED_AT' => $to]]);
        $requests = $converted = 0;
        while ($row = $queue->fetch()) {
            if ($network && !$period->contains($this->localTime($row['CREATED_AT'], (int)$row['RESTAURANT_ID']))) {
                continue;
            }
            $requests++;
            if ($row['STATUS'] === Queue::STATUS_BOOKED && $row['RESERVATION_ID']) {
                $converted++;
            }
        }
        $result = $stats->result();
        $result['metrics'] += ['MISSING' => $missing, 'RETURNING' => $this->returning($period)]
            + AnalyticsMetrics::outcomes($counts, $converted, $requests);
        return $result;
    }

    private function returning(AnalyticsPeriod $period): int
    {
        $filter = $this->scope() + ['=STATUS' => Reservation::STATUS_SUCCESS, '<START_AT' => $this->plannedBoundary($period->end)];
        $first = $returned = [];
        $lastId = 0;
        do {
            $rows = Reservation::getList([
                'select' => ['ID', 'START_AT', 'CONTACT_PHONE', 'USER_ID', 'HALL_ID'],
                'filter' => $filter + ['>ID' => $lastId], 'order' => ['ID' => 'ASC'], 'limit' => self::PAGE,
            ])->fetchAll();
            foreach ($rows as $row) {
                $lastId = (int)$row['ID'];
                $key = AnalyticsMetrics::guestKey((string)$row['CONTACT_PHONE'], (int)$row['USER_ID']);
                if (!$key) {
                    continue;
                }
                $time = $this->plannedTime($row['START_AT']);
                $first[$key] = min($first[$key] ?? $time, $time);
                if ($period->contains($time) && (!$this->hall || $this->hall === (int)$row['HALL_ID'])) {
                    $returned[$key] = max($returned[$key] ?? $time, $time);
                }
            }
        } while (count($rows) === self::PAGE);
        $count = 0;
        foreach ($returned as $key => $last) {
            $count += (int)($first[$key] < $last);
        }
        return $count;
    }
}
