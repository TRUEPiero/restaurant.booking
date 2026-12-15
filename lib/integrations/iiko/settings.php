<?php

namespace Restaurant\Booking\Iiko;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\Repo\IikoProfileTable as Profile;
use Restaurant\Booking\Repo\IikoOrganizationTable as Organization;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Visit;
use RuntimeException;
use Throwable;

final class Settings
{
    private const MODULE = 'restaurant.booking';
    private const LOCK = 'restaurant_booking_iiko_settings';
    public const CREDENTIALS = ['appId', 'apiKey', 'clientSecret'];

    public static function profiles(): array
    {
        $profiles = Profile::getList(['order' => ['ID' => 'ASC']])->fetchAll();
        return array_column($profiles, null, 'ID');
    }

    public static function organizations(): array
    {
        $rows = Organization::getList(['order' => ['ID' => 'ASC']])->fetchAll();
        return array_column($rows, null, 'EXTERNAL_ID');
    }

    public static function defaults(): array
    {
        return Json::decode(Option::get(self::MODULE, 'iiko_defaults', '{}'));
    }

    public static function names(int $id): array
    {
        return Json::decode(Option::get(self::MODULE, 'iiko_names_' . $id, '{}'));
    }

    public static function client(array $profile): Client
    {
        if ($profile['API_HOST'] !== Client::HOST) {
            throw new RuntimeException('IIKO_INVALID_HOST');
        }
        $ref = $profile['SECRET_REF'];
        $credentials = Vault::open($ref, Option::get(self::MODULE, $ref, ''));
        return new Client((int)$profile['ID'], (int)$profile['REVISION'], $credentials);
    }

    public static function prepare(array $input): array
    {
        if (!Vault::ready()) {
            throw new RuntimeException('IIKO_KEY_UNAVAILABLE');
        }
        $previous = self::defaults();
        $defaults = Policy::normalize($input['defaults'] ?? $previous);
        if (Policy::effective([]) === $defaults) {
            $defaults = [];
        }
        Policy::effective($defaults);
        unset($input['defaults']);
        $changes = [];
        $profiles = self::profiles();
        $owners = self::organizations();
        foreach ($input as $id => $row) {
            if (!is_int($id) || !is_array($row) || ($id && !isset($profiles[$id]))) {
                throw new RuntimeException('IIKO_INVALID_PROFILE');
            }
            $old = $profiles[$id] ?? [];
            $name = trim((string)($row['name'] ?? ''));
            $keys = array_intersect_key($row, array_flip(self::CREDENTIALS));
            $keys = array_filter($keys, static fn($value) => is_string($value) && trim($value) !== '');
            if (!$id && !$keys && $name === '' && !isset($row['enabled'])) {
                continue;
            }
            $revision = (int)($old['REVISION'] ?? 0);
            if ($revision !== (int)($row['revision'] ?? 0) || $name === '' || mb_strlen($name) > 100) {
                throw new RuntimeException('IIKO_INVALID_PROFILE');
            }
            $active = isset($row['enabled']) ? 'Y' : 'N';
            $ref = $old['SECRET_REF'] ?? 'iiko_key_' . bin2hex(random_bytes(12));
            $names = self::names($id);
            $secret = null;
            if ($keys || !$id || isset($row['refresh'])) {
                $client = $keys || !$id ? new Client($id, $revision + 1, $keys) : self::client($old);
                $organizations = (new Catalog($client))->organizations();
                $names = [];
                foreach ($organizations as $uuid => $org) {
                    if (!preg_match('/^[a-f0-9-]{36}$/iD', $uuid)) {
                        throw new RuntimeException('IIKO_INVALID_ID');
                    }
                    $names[$uuid] = (string)($org['name'] ?? $uuid);
                }
                if ($keys) {
                    $secret = Vault::seal($ref, $keys);
                }
            }
            foreach ($owners as $uuid => $owner) {
                if ((int)$owner['PROFILE_ID'] === $id && $owner['ACTIVE'] === 'Y' && !isset($names[$uuid])) {
                    throw new RuntimeException('IIKO_ORGANIZATION_UNREACHABLE');
                }
            }
            $selected = [];
            $mapping = [];
            foreach ($row['organizations'] ?? [] as $uuid => $item) {
                $owner = $owners[$uuid] ?? null;
                if ($owner && (int)$owner['PROFILE_ID'] !== $id) {
                    if (isset($item['enabled'])) {
                        throw new RuntimeException('IIKO_DUPLICATE_ORGANIZATION');
                    }
                    continue;
                }
                $enabled = isset($item['enabled']) ? 'Y' : 'N';
                if (!$owner && $enabled === 'N') {
                    continue;
                }
                if (!isset($names[$uuid]) && $enabled === 'Y') {
                    throw new RuntimeException('IIKO_UNKNOWN_ORGANIZATION');
                }
                $zone = (string)($item['zone'] ?? '');
                if (!in_array($zone, \DateTimeZone::listIdentifiers(), true)) {
                    throw new RuntimeException('IIKO_INVALID_ZONE');
                }
                if (isset($item['load'], $item['confirm'])) {
                    throw new RuntimeException('IIKO_REFRESH_BEFORE_MAPPING');
                }
                if (isset($item['load']) || isset($item['confirm'])) {
                    if (!$owner || $keys || !isset($names[$uuid])) {
                        throw new RuntimeException('IIKO_SAVE_PROFILE_FIRST');
                    }
                    $sections = Mapping::catalog(self::client($old), $uuid);
                    $mapping[$uuid] = ['sections' => $sections, 'input' => isset($item['confirm']) ? ($item['map'] ?? []) : []];
                }
                $oldRules = Json::decode($owner['RULES'] ?? '{}');
                $rules = Policy::normalize($item['rules'] ?? $oldRules);
                Policy::effective($defaults, $rules);
                if (!$owner || $owner['TIMEZONE'] !== $zone || $owner['ACTIVE'] !== $enabled || $rules !== $oldRules) {
                    $selected[$uuid] = ['ACTIVE' => $enabled, 'TIMEZONE' => $zone, 'RULES' => Json::encode($rules)];
                    $owners[$uuid] = ['PROFILE_ID' => $id] + $selected[$uuid];
                }
            }
            if ($id && !$keys && !isset($row['refresh']) && !$selected && !$mapping
                && $old['NAME'] === $name && $old['ACTIVE'] === $active) {
                continue;
            }
            $changes[] = compact('id', 'revision', 'name', 'ref', 'secret', 'names', 'active', 'selected', 'mapping');
        }
        foreach ($owners as $owner) {
            Policy::effective($defaults, Json::decode($owner['RULES'] ?? '{}'));
        }
        if (!$changes && $defaults === $previous) {
            return [];
        }
        return ['profiles' => $changes, 'defaults' => $defaults, 'previous' => $previous];
    }

    public static function save(array $changes, callable $saveOtherSettings): void
    {
        if (!$changes) {
            $saveOtherSettings();
            return;
        }

        $db = Application::getConnection();
        if (!$db->lock(self::LOCK, 5)) {
            throw new \RuntimeException(GetMessage('RB_IIKO_ERROR'));
        }
        try {
            $db->startTransaction();
            try {
                $profiles = self::profiles();
                $owners = self::organizations();
                if (self::defaults() !== $changes['previous']) {
                    throw new RuntimeException('IIKO_STALE_SETTINGS');
                }
                Option::set(self::MODULE, 'iiko_defaults', Json::encode($changes['defaults']));
                foreach ($changes['profiles'] as $change) {
                    self::persist($change, $profiles, $owners);
                }
                self::refreshRoutes($changes['defaults']);
                $saveOtherSettings();
                $db->commitTransaction();
            } catch (Throwable $error) {
                $db->rollbackTransaction();
                throw new \RuntimeException(GetMessage('RB_IIKO_ERROR'), 0, $error);
            }
        } finally {
            $db->unlock(self::LOCK);
        }
    }

    private static function refreshRoutes(array $defaults): void
    {
        $profiles = self::profiles();
        $public = [];
        $publicOrganizations = [];
        $destinations = [];
        $poll = false;
        foreach (self::organizations() as $org) {
            $profile = $profiles[$org['PROFILE_ID']] ?? null;
            if ($org['ACTIVE'] !== 'Y' || !$profile || $profile['ACTIVE'] !== 'Y') {
                continue;
            }
            $policy = Policy::effective($defaults, Json::decode($org['RULES']));
            if ($policy['receive'] !== 'off' && ($policy['poll'] === 'Y' || $policy['webhooks'] === 'Y')) {
                $poll = true;
            }
            if ($policy['receive'] !== 'off' || $policy['confirmation'] !== 'local') {
                $publicOrganizations[$org['ID']] = true;
            }
            if ($policy['send'] !== 'Y') {
                continue;
            }
            $sources = [Visit::SOURCE_PUBLIC, Visit::SOURCE_PHONE, Visit::SOURCE_WALK_IN, Visit::SOURCE_WAITLIST];
            $statuses = [
                'new_visit' => Visit::STATUS_NEW, 'approved' => Visit::STATUS_APPROVED, 'arrived' => Visit::STATUS_ARRIVED,
            ];
            $destinations[$org['ID']] = [
                'organization' => (int)$org['ID'], 'profile' => (int)$profile['ID'],
                'sources' => array_values(array_filter($sources, static fn($key) => $policy[$key] === 'Y')),
                'statuses' => array_values(array_filter($statuses, static fn($key) => $policy[$key] === 'Y', ARRAY_FILTER_USE_KEY)),
            ];
        }
        $routes = [];
        foreach (Mapping::bindings() as $hallId => $binding) {
            if ($binding['ACTIVE'] === 'Y' && isset($publicOrganizations[$binding['ORGANIZATION_ID']])) {
                $public[$hallId] = [
                    'organization' => (int)$binding['ORGANIZATION_ID'],
                    'tables' => array_keys($binding['tables'] ?? []),
                ];
            }
            if ($binding['ACTIVE'] === 'Y' && isset($destinations[$binding['ORGANIZATION_ID']])) {
                $routes[$hallId] = $destinations[$binding['ORGANIZATION_ID']];
            }
        }
        Option::set(self::MODULE, 'iiko_public', Json::encode($public));
        Option::set(self::MODULE, 'iiko_poll', $poll ? 'Y' : 'N');
        if ($poll) {
            Option::set(self::MODULE, 'iiko_intervals', 'Y');
        }
        Option::set(self::MODULE, 'iiko_routes', Json::encode($routes));
        Option::set(self::MODULE, 'iiko_outbound', $routes ? 'Y' : 'N');
    }

    private static function persist(array $change, array $profiles, array $owners): void
    {
        $id = $change['id'];
        if ($id && (int)($profiles[$id]['REVISION'] ?? -1) !== $change['revision']) {
            throw new RuntimeException('IIKO_STALE_SETTINGS');
        }
        $fields = [
            'NAME' => $change['name'], 'ACTIVE' => $change['active'], 'API_HOST' => Client::HOST,
            'SECRET_REF' => $change['ref'], 'REVISION' => $change['revision'] + 1,
        ];
        $result = $id ? Profile::update($id, $fields) : Profile::add($fields);
        if (!$result->isSuccess()) {
            throw new RuntimeException('IIKO_PROFILE_WRITE');
        }
        $id = $id ?: (int)$result->getId();
        if ($change['secret'] !== null) {
            Option::set(self::MODULE, $change['ref'], $change['secret']);
            foreach ($owners as $owner) {
                if ((int)$owner['PROFILE_ID'] === $id) {
                    Option::set(self::MODULE, 'iiko_sections_' . $owner['ID'], '{}');
                }
            }
        }
        Option::set(self::MODULE, 'iiko_names_' . $id, Json::encode($change['names']));
        if ($change['mapping']) {
            $halls = Mapping::local();
            $bindings = Mapping::bindings();
            foreach ($change['mapping'] as $uuid => $entry) {
                $orgId = (int)$owners[$uuid]['ID'];
                $rows = Mapping::validate($entry['input'], $entry['sections'], $halls, $bindings, $orgId);
                Mapping::persist($orgId, $rows);
                Option::set(self::MODULE, 'iiko_sections_' . $orgId, Json::encode($entry['sections']));
            }
        }
        foreach ($change['selected'] as $uuid => $values) {
            $old = $owners[$uuid] ?? null;
            if ($old && (int)$old['PROFILE_ID'] !== $id) {
                throw new RuntimeException('IIKO_DUPLICATE_ORGANIZATION');
            }
            $values['REVISION'] = (int)($old['REVISION'] ?? 0) + 1;
            $result = $old ? Organization::update($old['ID'], $values) : Organization::add($values + [
                'PROFILE_ID' => $id, 'API_HOST' => Client::HOST, 'EXTERNAL_ID' => $uuid,
            ]);
            if (!$result->isSuccess()) {
                throw new RuntimeException('IIKO_ORGANIZATION_WRITE');
            }
        }
    }
}
