<?php

namespace Restaurant\Booking\Iiko;

use InvalidArgumentException;

final class Policy
{
    public const OPTIONS = [
        'send' => ['N', 'Y'],
        'receive' => ['off', 'busy', 'visit'],
        'webhooks' => ['N', 'Y'],
        'poll' => ['Y', 'N'],
        'public' => ['Y', 'N'],
        'phone' => ['Y', 'N'],
        'walk_in' => ['N', 'Y'],
        'waitlist' => ['Y', 'N'],
        'new_visit' => ['N', 'Y'],
        'approved' => ['Y', 'N'],
        'arrived' => ['N', 'Y'],
        'create' => ['N', 'Y'],
        'change_tables' => ['N', 'Y'],
        'change_estimated_start_time' => ['N', 'Y'],
        'cancel' => ['N', 'Y'],
        'remind' => ['N', 'Y'],
        'refused' => ['ClientRefused', 'Other'],
        'missed' => ['ClientNotAppeared', 'Other'],
        'confirmation' => ['local', 'manager', 'pos'],
        'failure' => ['warn', 'block'],
        'place' => ['manual', 'module', 'iiko'],
        'guest' => ['manual', 'module', 'iiko'],
        'state' => ['manual', 'module', 'iiko'],
        'depth' => ['7', '1', '3', '14', '30', '60', '90'],
        'frequency' => ['5', '1', '10', '15', '30', '60'],
        'freshness' => ['10', '1', '5', '15', '30', '60'],
    ];

    public const FIELDS = [
        'create' => ['customer', 'phone', 'durationInMinutes', 'shouldRemind', 'tableIds', 'estimatedStartTime', 'guestsCount', 'comment'],
        'change_tables' => ['tableIds'],
        'change_estimated_start_time' => ['newEstimatedStartTime'],
        'cancel' => ['cancelReason'],
        'import' => ['customer', 'phone', 'durationInMinutes', 'tableIds', 'estimatedStartTime', 'guestsCount', 'comment', 'status'],
    ];

    public static function options(): array
    {
        $choices = self::OPTIONS;
        foreach (self::FIELDS as $operation => $fields) {
            foreach ($fields as $field) {
                $choices[$operation . '_' . $field] = in_array($field, ['comment', 'customer', 'phone'], true)
                    ? ['N', 'Y'] : ['Y', 'N'];
            }
        }
        return $choices;
    }

    public static function normalize(array $input): array
    {
        $values = [];
        foreach (self::options() as $key => $choices) {
            $value = $input[$key] ?? '';
            if ($value === '') {
                continue;
            }
            if (!in_array($value, $choices, true)) {
                throw new InvalidArgumentException('IIKO_INVALID_POLICY');
            }
            $values[$key] = $value;
        }
        return $values;
    }

    public static function effective(array $defaults, array $overrides = []): array
    {
        $rules = self::normalize($overrides) + self::normalize($defaults)
            + array_map(static fn($choices) => $choices[0], self::options());
        if ($rules['send'] === 'Y') {
            foreach (ReserveRequest::REQUIRED as $operation => $required) {
                if ($rules[$operation] === 'Y' && array_diff($required, self::fields($operation, $rules))) {
                    throw new InvalidArgumentException('IIKO_REQUIRED_FIELD');
                }
            }
        }
        if ($rules['confirmation'] === 'pos' && ($rules['send'] !== 'Y' || $rules['create'] !== 'Y'
            || $rules['new_visit'] !== 'Y' || $rules['public'] !== 'Y')) {
            throw new InvalidArgumentException('IIKO_CONFIRMATION_REQUIRES_CREATE');
        }
        if ($rules['receive'] !== 'off' && $rules['poll'] !== 'Y' && $rules['webhooks'] !== 'Y') {
            throw new InvalidArgumentException('IIKO_RECEIVER_REQUIRED');
        }
        if ($rules['receive'] === 'visit' && array_diff(
            ['durationInMinutes', 'tableIds', 'estimatedStartTime', 'guestsCount'], self::fields('import', $rules)
        )) {
            throw new InvalidArgumentException('IIKO_REQUIRED_FIELD');
        }
        return $rules;
    }

    public static function fields(string $operation, array $rules): array
    {
        $inbound = $operation === 'import';
        if ($inbound && ($rules['receive'] ?? 'off') !== 'visit') {
            return [];
        }
        if (!$inbound && (($rules['send'] ?? 'N') !== 'Y' || ($rules[$operation] ?? 'N') !== 'Y')) {
            return [];
        }
        return array_values(array_filter(self::FIELDS[$operation] ?? [], static function ($field) use ($operation, $rules) {
            return ($rules[$operation . '_' . $field] ?? 'N') === 'Y';
        }));
    }
}
