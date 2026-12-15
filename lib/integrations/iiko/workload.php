<?php

namespace Restaurant\Booking\Iiko;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use DateTimeImmutable;
use DateTimeZone;
use Restaurant\Booking\AvailabilityLocks;
use Restaurant\Booking\Repo\IikoIntervalTable as Interval;
use Restaurant\Booking\Repo\IikoOrganizationTable as Organization;
use Restaurant\Booking\Repo\IikoLinkTable as Link;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Visit;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable as Assignment;
use RuntimeException;
use Throwable;

final class Workload
{
    private const MODULE = 'restaurant.booking';

    public static function schedule(int $id): void
    {
        $org = Organization::getById($id)->fetch();
        if (!$org || $org['ACTIVE'] !== 'Y'
            || Policy::effective(Settings::defaults(), Json::decode($org['RULES']))['receive'] === 'off') {
            throw new RuntimeException('IIKO_DISABLED');
        }
        Option::set(self::MODULE, 'iiko_refresh_' . $id, bin2hex(random_bytes(8)));
    }

    public static function run(?int $onlyOrganization = null): void
    {
        if (Option::get(self::MODULE, 'iiko_poll', 'N') !== 'Y') {
            return;
        }
        $profiles = Settings::profiles();
        $bindings = Mapping::bindings();
        $defaults = Settings::defaults();
        foreach (Settings::organizations() as $org) {
            if ($onlyOrganization !== null && (int)$org['ID'] !== $onlyOrganization) {
                continue;
            }
            $profile = $profiles[$org['PROFILE_ID']] ?? null;
            if ($org['ACTIVE'] !== 'Y' || !$profile || $profile['ACTIVE'] !== 'Y') {
                continue;
            }
            $requestKey = 'iiko_refresh_' . $org['ID'];
            $retryKey = 'iiko_retry_' . $org['ID'];
            $retry = (int)Option::get(self::MODULE, $retryKey, '0');
            if ($retry > time()) {
                continue;
            }
            $db = Application::getConnection();
            $lock = 'rb_iiko_fetch_' . $org['ID'];
            if (!$db->lock($lock, 0)) {
                continue;
            }
            $client = null;
            try {
                $requested = Option::get(self::MODULE, $requestKey, '');
                $policy = Policy::effective($defaults, Json::decode($org['RULES']));
                $cursor = Json::decode($org['CURSOR_DATA'] ?: '{}');
                $events = $policy['webhooks'] === 'Y' ? Webhook::pending((int)$org['ID']) : [];
                $scheduled = $policy['poll'] === 'Y' && ($cursor['next'] ?? 0) <= time();
                if ($policy['receive'] === 'off' || (!$events && !$scheduled && !$requested && !$onlyOrganization)) {
                    continue;
                }
                $sections = [];
                $tables = [];
                foreach ($bindings as $hall) {
                    if ($hall['ACTIVE'] === 'Y' && (int)$hall['ORGANIZATION_ID'] === (int)$org['ID']) {
                        $sections[] = $hall['SECTION_UUID'];
                        $tables += array_flip($hall['tables'] ?? []);
                    }
                }
                if (!$sections || !$tables) {
                    throw new RuntimeException('IIKO_WRONG_SECTION');
                }
                $client = Settings::client($profile);
                $zone = new DateTimeZone($org['TIMEZONE']);
                $day = new DateTimeImmutable('today', $zone);
                $from = $day->modify('-1 day');
                $to = $day->modify('+' . (int)$policy['depth'] . ' days');
                $generation = bin2hex(random_bytes(16));
                $rows = [];
                while ($from < $to) {
                    $end = min($to, $from->modify('+7 days'));
                    $response = $client->call('reserve/restaurant_sections_workload', [
                        'restaurantSectionIds' => $sections,
                        'dateFrom' => $from->format('Y-m-d H:i:s.v'),
                        'dateTo' => $end->format('Y-m-d H:i:s.v'),
                    ]);
                    $chunk = self::normalize($response, $tables, $zone);
                    foreach (array_intersect_key($chunk, $rows) as $key => $row) {
                        if ($rows[$key]['START_AT']->getTimestamp() !== $row['START_AT']->getTimestamp()
                            || $rows[$key]['END_AT']->getTimestamp() !== $row['END_AT']->getTimestamp()) {
                            throw new RuntimeException('IIKO_PARTIAL_WORKLOAD');
                        }
                    }
                    $rows += $chunk;
                    $from = $end;
                }
                $cancelled = self::confirmMissing($client, $org, $rows);
                $currentProfile = Settings::profiles()[$org['PROFILE_ID']] ?? null;
                if (!$currentProfile || $currentProfile['REVISION'] !== $profile['REVISION']
                    || Policy::effective(Settings::defaults(), Json::decode($org['RULES'])) !== $policy) {
                    continue;
                }
                $import = $policy['receive'] === 'visit';
                $eventIds = array_keys($events);
                $linked = self::publish($org, $rows, $cancelled, $generation, (int)$policy['frequency'], $import ? [] : $eventIds);
                if ($import && $linked !== null) {
                    // Читаем карточки только после публикации полной занятости.
                    $ids = array_merge($linked, array_column($rows, 'EXTERNAL_ID'), array_keys($cancelled), array_column($events, 'id'));
                    VisitImport::sync($client, $org, $policy, $bindings, $ids, $generation);
                    Webhook::acknowledge($eventIds);
                }
                if ($linked !== null && $requested && Option::get(self::MODULE, $requestKey, '') === $requested) {
                    Option::set(self::MODULE, $requestKey, '');
                }
                if ($retry && $linked !== null) {
                    Option::set(self::MODULE, $retryKey, '0');
                }
            } catch (Throwable $error) {
                Option::set(self::MODULE, $retryKey, (string)(time() + max(60, $client ? $client->retryAfter() : 0)));
                \AddMessage2Log('IIKO_WORKLOAD_ERROR #' . (int)$org['ID'], self::MODULE);
            } finally {
                $db->unlock($lock);
            }
        }
    }

    public static function normalize(array $response, array $tables, DateTimeZone $zone): array
    {
        if (!is_array($response['reserves'] ?? null)) {
            throw new RuntimeException('IIKO_PARTIAL_WORKLOAD');
        }
        $rows = [];
        foreach ($response['reserves'] as $reserve) {
            $id = $reserve['id'] ?? '';
            $minutes = $reserve['durationInMinutes'] ?? null;
            $value = $reserve['estimatedStartTime'] ?? '';
            $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $value, $zone);
            if (!$id || !$start || $start->format('Y-m-d H:i:s.v') !== $value || !is_int($minutes)
                || $minutes <= 0 || !is_array($reserve['tableIds'] ?? null) || !$reserve['tableIds']) {
                throw new RuntimeException('IIKO_PARTIAL_WORKLOAD');
            }
            foreach ($reserve['tableIds'] as $external) {
                if (!isset($tables[$external])) {
                    continue;
                }
                $tableId = $tables[$external];
                if (isset($rows[$id . ':' . $tableId])) {
                    throw new RuntimeException('IIKO_PARTIAL_WORKLOAD');
                }
                $rows[$id . ':' . $tableId] = [
                    'EXTERNAL_ID' => $id, 'TABLE_ID' => $tableId,
                    'START_AT' => DateTime::createFromTimestamp($start->getTimestamp()),
                    'END_AT' => DateTime::createFromTimestamp($start->getTimestamp() + $minutes * 60),
                ];
            }
        }
        return $rows;
    }

    private static function confirmMissing(Client $client, array $org, array $rows): array
    {
        $active = Interval::getList([
            'select' => ['EXTERNAL_ID'],
            'filter' => ['=ORGANIZATION_ID' => $org['ID'], '>END_AT' => new DateTime()],
            'group' => ['EXTERNAL_ID'],
        ]);
        $missing = array_diff(array_column($active->fetchAll(), 'EXTERNAL_ID'), array_column($rows, 'EXTERNAL_ID'));
        $cancelled = [];
        foreach (array_chunk($missing, 50) as $ids) {
            $response = $client->call('reserve/status_by_id', [
                'organizationId' => $org['EXTERNAL_ID'], 'reserveIds' => $ids,
            ]);
            foreach ($response['reserves'] ?? [] as $info) {
                if ($info['organizationId'] === $org['EXTERNAL_ID'] && in_array($info['id'], $ids, true)
                    && (!empty($info['isDeleted']) || $info['creationStatus'] === 'Cancelled'
                        || ($info['reserve']['status'] ?? '') === 'Closed' || !empty($info['reserve']['cancelReason']))) {
                    $cancelled[$info['id']] = true;
                }
            }
        }
        return $cancelled;
    }

    private static function publish(array $org, array $rows, array $cancelled, string $generation, int $frequency, array $eventIds): ?array
    {
        $locks = AvailabilityLocks::catalog();
        $db = Application::getConnection();
        try {
            $current = Organization::getById($org['ID'])->fetch();
            if (!$current || $current['REVISION'] !== $org['REVISION'] || $current['CURSOR_DATA'] !== $org['CURSOR_DATA']) {
                return null;
            }
            $filter = ['=ORGANIZATION_ID' => $org['ID']];
            $links = Link::getList([
                'select' => ['EXTERNAL_ID', 'RESERVATION_ID'], 'filter' => $filter + ['>RESERVATION_ID' => 0, '!=EXTERNAL_ID' => false],
            ]);
            $external = array_column($links->fetchAll(), 'EXTERNAL_ID', 'RESERVATION_ID');
            $linked = [];
            $local = [];
            if ($external) {
                $assignments = Assignment::getList([
                    'select' => [
                        'RESERVATION_ID', 'TABLE_ID', 'SOURCE' => 'RESERVATION.SOURCE',
                        'START_AT' => 'RESERVATION.START_AT', 'END_AT' => 'RESERVATION.END_AT',
                    ],
                    'filter' => [
                        '@RESERVATION_ID' => array_keys($external),
                        '@RESERVATION.STATUS' => Visit::OCCUPYING_STATUSES,
                    ],
                ]);
                while ($assignment = $assignments->fetch()) {
                    $id = $external[$assignment['RESERVATION_ID']];
                    if ($assignment['SOURCE'] === Visit::SOURCE_IIKO) {
                        $linked[$id] = $id;
                    }
                    $local[$id . ':' . $assignment['TABLE_ID']] = $assignment;
                }
            }
            $existing = Interval::getList(['filter' => $filter]);
            $previous = [];
            while ($row = $existing->fetch()) {
                $previous[$row['EXTERNAL_ID'] . ':' . $row['TABLE_ID']] = $row;
            }
            $db->startTransaction();
            try {
                foreach ($rows as $key => $row) {
                    if (isset($local[$key]) && $local[$key]['START_AT']->getTimestamp() === $row['START_AT']->getTimestamp()
                        && $local[$key]['END_AT']->getTimestamp() === $row['END_AT']->getTimestamp()) {
                        continue;
                    }
                    $fields = $row + ['ORGANIZATION_ID' => $org['ID'], 'GENERATION' => $generation];
                    $result = isset($previous[$key])
                        ? Interval::update($previous[$key]['ID'], $fields) : Interval::add($fields);
                    self::check($result);
                    unset($previous[$key]);
                }
                $present = array_flip(array_column($rows, 'EXTERNAL_ID'));
                foreach ($previous as $row) {
                    // Пропуск в ответе не подтверждает отмену.
                    $id = $row['EXTERNAL_ID'];
                    if ($row['END_AT']->getTimestamp() <= time() || isset($cancelled[$id]) || isset($present[$id])) {
                        self::check(Interval::delete($row['ID']));
                    }
                }
                self::check(Organization::update($org['ID'], [
                    'LAST_SYNC' => new DateTime(),
                    'CURSOR_DATA' => Json::encode(['generation' => $generation, 'next' => time() + $frequency * 60]),
                ]));
                Webhook::acknowledge($eventIds);
                $db->commitTransaction();
                return array_values($linked);
            } catch (Throwable $error) {
                $db->rollbackTransaction();
                throw $error;
            }
        } finally {
            $locks->release();
        }
    }

    private static function check($result): void
    {
        if (!$result->isSuccess()) {
            throw new RuntimeException('IIKO_WORKLOAD_WRITE');
        }
    }
}
