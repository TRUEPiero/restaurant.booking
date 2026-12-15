<?php

namespace Restaurant\Booking\Iiko;

use RuntimeException;

final class Catalog
{
    private Client $client;

    public function __construct(Client $client)
    {
        $this->client = $client;
    }

    public function organizations(): array
    {
        $response = $this->client->call('reserve/available_organizations', ['includeDisabled' => false]);
        return $this->index($response['organizations'] ?? null);
    }

    public function groups(string $organization): array
    {
        $response = $this->client->call('reserve/available_terminal_groups', ['organizationIds' => [$organization]]);
        foreach ($response['terminalGroups'] ?? [] as $group) {
            if ($group['organizationId'] === $organization) {
                return array_filter($this->index($group['items']), static function ($item) use ($organization) {
                    return $item['organizationId'] === $organization;
                });
            }
        }
        return [];
    }

    public function sections(array $groups): array
    {
        if (!$groups) {
            return [];
        }
        $response = $this->client->call('reserve/available_restaurant_sections', [
            'terminalGroupIds' => array_keys($groups),
        ]);
        $sections = $this->index($response['restaurantSections'] ?? null);
        foreach ($sections as $id => $section) {
            if (!isset($groups[$section['terminalGroupId']])) {
                throw new RuntimeException('IIKO_UNKNOWN_GROUP');
            }
            $sections[$id]['tables'] = array_filter($this->index($section['tables'] ?? null), static function ($table) {
                return empty($table['isDeleted']);
            });
        }
        return $sections;
    }

    // Версия кассы ограничивает набор команд, но не подтверждает права ключа.
    public static function supportedOperations(array $groups): array
    {
        $versions = [
            ReserveRequest::CREATE => '7.1.5',
            ReserveRequest::CANCEL => '8.2.6',
            ReserveRequest::TABLES => '9.0.5',
            ReserveRequest::START => '9.0.5',
        ];
        if (!$groups) {
            return [];
        }
        foreach ($groups as $group) {
            $version = $group['posVersion'] ?? '';
            if (!preg_match('/^\d+\.\d+\.\d+(?:\.\d+)?$/D', $version)) {
                return [];
            }
            $versions = array_filter($versions, static fn($minimum) => version_compare($version, $minimum, '>='));
        }
        return array_keys($versions);
    }

    private function index($records): array
    {
        if (!is_array($records)) {
            throw new RuntimeException('IIKO_INCOMPLETE_CATALOG');
        }
        $indexed = [];
        foreach ($records as $record) {
            $id = $record['id'] ?? null;
            if (!is_string($id) || $id === '' || isset($indexed[$id])) {
                throw new RuntimeException('IIKO_INVALID_CATALOG_ID');
            }
            $indexed[$id] = $record;
        }
        return $indexed;
    }
}
