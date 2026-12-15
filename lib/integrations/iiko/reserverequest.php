<?php

namespace Restaurant\Booking\Iiko;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class ReserveRequest
{
    public const CREATE = 'create';
    public const START = 'change_estimated_start_time';
    public const TABLES = 'change_tables';
    public const CANCEL = 'cancel';

    public const REQUIRED = [
        self::CREATE => ['customer', 'phone', 'durationInMinutes', 'shouldRemind', 'tableIds', 'estimatedStartTime'],
        self::START => ['newEstimatedStartTime'],
        self::TABLES => ['tableIds'],
        self::CANCEL => ['cancelReason'],
    ];

    public static function build(
        string $operation,
        string $organizationId,
        ?string $reserveId,
        array $values,
        array $allowedFields,
        DateTimeZone $terminalZone,
        DateTimeImmutable $now
    ): array {
        if (!isset(self::REQUIRED[$operation]) || trim($organizationId) === '') {
            throw new InvalidArgumentException('IIKO_INVALID_ROUTE');
        }

        $payload = ['organizationId' => $organizationId];
        if ($operation !== self::CREATE) {
            if (trim((string)$reserveId) === '') {
                throw new InvalidArgumentException('IIKO_MISSING_RESERVE');
            }
            $payload['reserveId'] = $reserveId;
        } elseif ($reserveId !== null) {
            throw new InvalidArgumentException('IIKO_ALREADY_LINKED');
        }

        foreach (self::REQUIRED[$operation] as $field) {
            if (!in_array($field, $allowedFields, true) || !isset($values[$field])) {
                throw new InvalidArgumentException('IIKO_REQUIRED_FIELD');
            }
            $payload[$field] = $values[$field];
        }

        if ($operation === self::CANCEL) {
            if (!in_array($payload['cancelReason'], ['ClientNotAppeared', 'ClientRefused', 'Other'], true)) {
                throw new InvalidArgumentException('IIKO_INVALID_CANCEL_REASON');
            }
            return $payload;
        }

        if ($operation === self::START) {
            $payload['newEstimatedStartTime'] = self::startTime($payload['newEstimatedStartTime'], $now, $terminalZone);
            return $payload;
        }

        $tables = $payload['tableIds'];
        if (!is_array($tables) || !$tables) {
            throw new InvalidArgumentException('IIKO_MISSING_TABLE');
        }
        foreach ($tables as $table) {
            if (!is_string($table) || trim($table) === '') {
                throw new InvalidArgumentException('IIKO_MISSING_TABLE');
            }
        }
        $payload['tableIds'] = array_values(array_unique($tables));
        if ($operation === self::TABLES) {
            return $payload;
        }

        $payload['estimatedStartTime'] = self::startTime($payload['estimatedStartTime'], $now, $terminalZone);
        $name = $payload['customer']['name'] ?? null;
        if (!is_string($name) || trim($name) === '' || !is_string($payload['phone'])
            || !preg_match('/^\+[1-9][0-9]{6,14}$/D', $payload['phone'])) {
            throw new InvalidArgumentException('IIKO_INVALID_CONTACT');
        }
        $payload['customer'] = ['type' => 'regular', 'name' => trim($name)];
        if (!is_bool($payload['shouldRemind']) || !is_int($payload['durationInMinutes'])
            || $payload['durationInMinutes'] < 1) {
            throw new InvalidArgumentException('IIKO_INVALID_VISIT');
        }
        if (in_array('guestsCount', $allowedFields, true) && isset($values['guestsCount'])) {
            if (!is_int($values['guestsCount']) || $values['guestsCount'] < 1) {
                throw new InvalidArgumentException('IIKO_INVALID_GUESTS');
            }
            $payload['guestsCount'] = $values['guestsCount'];
        }
        if (in_array('comment', $allowedFields, true) && is_string($values['comment'] ?? null)) {
            $payload['comment'] = $values['comment'];
        }
        return $payload;
    }

    private static function startTime($start, DateTimeImmutable $now, DateTimeZone $zone): string
    {
        if (!$start instanceof DateTimeImmutable || $start <= $now) {
            throw new InvalidArgumentException('IIKO_INVALID_START');
        }
        return $start->setTimezone($zone)->format('Y-m-d H:i:s.v');
    }
}
