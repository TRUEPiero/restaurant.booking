<?php

namespace Restaurant\Booking\Iiko;

use Bitrix\Main\Web\Json;
use DateTimeImmutable;
use DateTimeZone;
use Restaurant\Booking\ReservationInput;
use Restaurant\Booking\ReservationInterval;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Visit;
use RuntimeException;
use Throwable;

final class VisitImport
{
    public static function sync(
        Client $client,
        array $org,
        array $policy,
        array $bindings,
        array $ids,
        string $generation,
        ?string $choice = null
    ): void
    {
        if ($policy['receive'] !== 'visit') {
            throw new RuntimeException('IIKO_DISABLED');
        }
        $tables = [];
        foreach ($bindings as $hallId => $binding) {
            if ($binding['ACTIVE'] !== 'Y' || (int)$binding['ORGANIZATION_ID'] !== (int)$org['ID']) {
                continue;
            }
            foreach ($binding['tables'] ?? [] as $tableId => $external) {
                $tables[$external] = ['hall' => (int)$hallId, 'table' => (int)$tableId];
            }
        }
        $incomplete = false;
        foreach (array_chunk(array_unique($ids), 50) as $batch) {
            $response = $client->call('reserve/status_by_id', [
                'organizationId' => $org['EXTERNAL_ID'], 'reserveIds' => $batch,
            ]);
            $missing = array_fill_keys($batch, true);
            foreach ($response['reserves'] ?? [] as $info) {
                if (($info['organizationId'] ?? null) !== $org['EXTERNAL_ID'] || !in_array($info['id'] ?? null, $batch, true)) {
                    continue;
                }
                try {
                    $status = self::status($info);
                    if (($info['creationStatus'] ?? null) === 'Error') {
                        unset($missing[$info['id']]);
                        continue;
                    }
                    if ($status === null) {
                        continue;
                    }
                    if ($policy['import_status'] !== 'Y') {
                        if (!in_array($status, Visit::OCCUPYING_STATUSES, true)) {
                            unset($missing[$info['id']]);
                            continue;
                        }
                        $status = Visit::STATUS_NEW;
                    }
                    $input = in_array($status, Visit::OCCUPYING_STATUSES, true)
                        ? self::input($info['reserve'], $tables, $policy, new DateTimeZone($org['TIMEZONE'])) : null;
                    VisitWriter::save($input, (int)$org['ID'], $info['id'], $status, $generation, $policy, $choice);
                    unset($missing[$info['id']]);
                } catch (Throwable $error) {
                    // Интервалы сохранены до импорта. Ошибка одной записи не блокирует другие.
                    \AddMessage2Log('IIKO_IMPORT_ERROR #' . (int)$org['ID'], 'restaurant.booking');
                }
            }
            $incomplete = $incomplete || !empty($missing);
        }
        if ($incomplete) {
            throw new RuntimeException('IIKO_INCOMPLETE_IMPORT');
        }
    }

    private static function status(array $info): ?int
    {
        $reserve = $info['reserve'] ?? [];
        if (!empty($info['isDeleted']) || ($info['creationStatus'] ?? null) === 'Cancelled' || !empty($reserve['cancelReason'])) {
            return ($reserve['cancelReason'] ?? null) === 'ClientNotAppeared' ? Visit::STATUS_FAILED : Visit::STATUS_CANCELED;
        }
        if (($info['creationStatus'] ?? null) !== 'Success') {
            return null;
        }
        return match ($reserve['status'] ?? '') {
            'New' => Visit::STATUS_APPROVED,
            'Started' => Visit::STATUS_ARRIVED,
            'Closed' => Visit::STATUS_SUCCESS,
            default => null,
        };
    }

    public static function input(array $reserve, array $tables, array $policy, DateTimeZone $zone): ReservationInput
    {
        $fields = array_intersect_key($reserve, array_flip(Policy::fields('import', $policy)));
        $ids = [];
        $hall = null;
        foreach ($fields['tableIds'] ?? [] as $uuid) {
            $place = $tables[$uuid] ?? null;
            if (!$place || ($hall !== null && $hall !== $place['hall'])) {
                throw new RuntimeException('IIKO_WRONG_TABLE');
            }
            $hall = $place['hall'];
            $ids[] = $place['table'];
        }
        $value = $fields['estimatedStartTime'] ?? '';
        $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $value, $zone);
        $duration = $fields['durationInMinutes'] ?? null;
        if (!$hall || !$start || $start->format('Y-m-d H:i:s.v') !== $value || !is_int($duration) || $duration <= 0) {
            throw new RuntimeException('IIKO_INVALID_VISIT');
        }
        $interval = ReservationInterval::fromDuration($start->setTimezone(new DateTimeZone(date_default_timezone_get())), $duration);
        return ReservationInput::fromIiko($hall, $ids, $interval, [
            'name' => $fields['customer']['name'] ?? '', 'phone' => $fields['phone'] ?? '',
            'guests' => $fields['guestsCount'] ?? null, 'comment' => $fields['comment'] ?? '',
        ]);
    }

    public static function snapshot(array $values, array $tables): array
    {
        sort($tables, SORT_NUMERIC);
        return [
            'place' => hash('sha256', Json::encode([
                (int)$values['HALL_ID'], array_map('intval', $tables),
                $values['START_AT']->getTimestamp(), $values['END_AT']->getTimestamp(),
            ])),
            'guest' => hash('sha256', Json::encode([
                (string)$values['CONTACT_NAME'], (string)$values['CONTACT_PHONE'],
                (int)$values['GUEST_COUNT'], (string)$values['COMMENT_TEXT'],
            ])),
            'state' => (int)$values['STATUS'],
        ];
    }

    public static function resolve(array $previous, array $local, array $incoming, array $policy): array
    {
        $take = [];
        $conflict = false;
        foreach (['place', 'guest', 'state'] as $group) {
            if ($incoming[$group] === $local[$group] || $incoming[$group] === ($previous[$group] ?? null)) {
                continue;
            }
            if ($local[$group] === ($previous[$group] ?? null) || $policy[$group] === 'iiko') {
                $take[] = $group;
            } elseif ($policy[$group] !== 'module') {
                $conflict = true;
            }
        }
        return [$take, $conflict];
    }
}
