<?php

namespace Restaurant\Booking;

use Restaurant\Booking\Repo\AmoStorageTable as Store;

final class AmoSettings
{
    public const MODES = ['contact_deal', 'deal'];
    public const TYPES = [
        'STATUS' => ['text', 'textarea'],
        'START_AT' => ['date_time'],
        'END_AT' => ['date_time'],
        'GUEST_COUNT' => ['numeric'],
        'RESTAURANT' => ['text', 'textarea'],
        'HALL' => ['text', 'textarea'],
        'TABLES' => ['text', 'textarea'],
        'COMMENT' => ['text', 'textarea'],
    ];

    public static function get(int $id): array
    {
        $row = Store::read('account:' . $id);
        $settings = $row['settings'] ?? [];
        if (!empty($row['revoked'])) {
            $settings['ENABLED'] = 'N';
        }
        return $settings + [
            'ENABLED' => 'N', 'PORTAL_ID' => $row['account'] ?? '', 'HOST' => $row['host'] ?? '',
            'REVOKED' => !empty($row['revoked']), 'VERSION' => $row['nonce'] ?? '',
            'MODE' => self::MODES[0], 'FIELD_MAP' => [],
        ];
    }

    public static function catalog(int $id, array $settings, bool $refresh = false, ?string $initialToken = null): array
    {
        $key = 'catalog:' . $id . ':' . $settings['PORTAL_ID'] . ':' . $settings['VERSION'];
        if (!$refresh && ($data = Store::read($key))) {
            return $data;
        }
        $api = new AmoClient($id, $settings['PORTAL_ID'], $settings['HOST'], $initialToken);
        $data = ['RESPONSIBLE_ID' => [], 'CATEGORY_ID' => [], 'STAGE_ID' => [], 'fields' => []];
        foreach ($api->pages('users', 'users') as $user) {
            if (!empty($user['rights']['is_active'])) {
                $data['RESPONSIBLE_ID'][$user['id']] = $user['name'];
            }
        }
        foreach ($api->pages('leads/pipelines', 'pipelines') as $pipeline) {
            if (!empty($pipeline['is_archive'])) {
                continue;
            }
            if (!empty($pipeline['is_main'])) {
                $data['main'] = $pipeline['id'];
            }
            $data['CATEGORY_ID'][$pipeline['id']] = $pipeline['name'];
            $stages = $pipeline['_embedded']['statuses'] ?? [];
            usort($stages, static fn($a, $b) => ($a['sort'] ?? 0) <=> ($b['sort'] ?? 0));
            foreach ($stages as $stage) {
                if (empty($stage['type']) && !in_array($stage['id'], [142, 143], true)) {
                    $data['STAGE_ID'][$pipeline['id']][$stage['id']] = $stage['name'];
                }
            }
        }
        foreach ($api->pages('leads/custom_fields', 'custom_fields') as $field) {
            if (empty($field['is_api_only']) && empty($field['is_predefined'])) {
                $data['fields'][$field['type']][$field['id']] = $field['name'];
            }
        }
        Store::write($key, $data, time() + 300);
        return $data;
    }

    public static function defaults(array $catalog, int $user): array
    {
        $users = $catalog['RESPONSIBLE_ID'];
        $stages = $catalog['STAGE_ID'];
        $pipeline = $catalog['main'] ?? null;
        if (!isset($stages[$pipeline])) {
            $pipeline = array_key_first($stages);
        }
        if (!$users || !$pipeline) {
            return ['ENABLED' => 'N'];
        }
        return self::validate([
            'MODE' => self::MODES[0],
            'RESPONSIBLE_ID' => isset($users[$user]) ? $user : array_key_first($users),
            'CATEGORY_ID' => $pipeline,
            'STAGE_ID' => array_key_first($stages[$pipeline]),
        ], $catalog);
    }

    public static function validate(array $input, array $catalog): array
    {
        $user = (int)($input['RESPONSIBLE_ID'] ?? 0);
        $pipeline = (int)($input['CATEGORY_ID'] ?? 0);
        $stage = (int)($input['STAGE_ID'] ?? 0);
        $mode = $input['MODE'] ?? '';
        if (!isset($catalog['RESPONSIBLE_ID'][$user], $catalog['STAGE_ID'][$pipeline][$stage])
            || !in_array($mode, self::MODES, true)) {
            throw new \InvalidArgumentException('AMO_INVALID');
        }
        $map = [];
        foreach (self::TYPES as $property => $types) {
            $field = (int)($input['FIELD_MAP'][$property] ?? 0);
            if (!$field) {
                continue;
            }
            if (in_array($field, $map, true) || !array_filter($types, static fn($type) => isset($catalog['fields'][$type][$field]))) {
                throw new \InvalidArgumentException('AMO_INVALID');
            }
            $map[$property] = $field;
        }
        return [
            'ENABLED' => 'Y', 'MODE' => $mode, 'RESPONSIBLE_ID' => $user,
            'CATEGORY_ID' => $pipeline, 'STAGE_ID' => (string)$stage, 'FIELD_MAP' => $map,
        ];
    }

    public static function save(int $id, array $input): void
    {
        $old = self::get($id);
        $settings = null;
        if (isset($input['ENABLED']) && !isset($input['DISCONNECT'])) {
            $settings = self::validate($input, self::catalog($id, $old, true));
        }
        AmoConnection::locked('account:' . $id, static function () use ($id, $input, $settings) {
            $key = 'account:' . $id;
            $row = Store::read($key);
            if (!$row || $row['nonce'] !== ($input['VERSION'] ?? '')) {
                throw new \RuntimeException('AMO_STATE');
            }
            if (isset($input['DISCONNECT'])) {
                Store::remove($key);
                return;
            }
            if ($settings) {
                $row['settings'] = $settings;
            } else {
                $row['settings']['ENABLED'] = 'N';
            }
            Store::write($key, $row);
        });
    }
}
