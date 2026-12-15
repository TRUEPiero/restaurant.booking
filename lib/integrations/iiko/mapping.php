<?php

namespace Restaurant\Booking\Iiko;

use Restaurant\Booking\Repo\HallRepositoryTable as Hall;
use Restaurant\Booking\Repo\TableRepositoryTable as DiningTable;
use Restaurant\Booking\Repo\IikoHallTable as HallBinding;
use Restaurant\Booking\Repo\IikoTableTable as TableBinding;
use RuntimeException;

final class Mapping
{
    public static function local(): array
    {
        $halls = Hall::getList(['select' => ['ID', 'NAME'], 'filter' => ['=ACTIVE' => 'Y']])->fetchAll();
        $halls = array_column($halls, null, 'ID');
        $tables = DiningTable::getList([
            'select' => ['ID', 'NAME', 'HALL_ID'], 'filter' => ['=ACTIVE' => 'Y'],
        ]);
        while ($table = $tables->fetch()) {
            if (isset($halls[$table['HALL_ID']])) {
                $halls[$table['HALL_ID']]['tables'][$table['ID']] = $table['NAME'];
            }
        }
        return $halls;
    }

    public static function bindings(): array
    {
        $rows = HallBinding::getList([])->fetchAll();
        $halls = array_column($rows, null, 'ID');
        $tables = TableBinding::getList(['filter' => ['=ACTIVE' => 'Y']]);
        while ($row = $tables->fetch()) {
            $halls[$row['HALL_BINDING_ID']]['tables'][$row['TABLE_ID']] = $row['TABLE_UUID'];
        }
        return array_column($halls, null, 'HALL_ID');
    }

    public static function catalog(Client $client, string $organization): array
    {
        $catalog = new Catalog($client);
        $groups = $catalog->groups($organization);
        $sections = [];
        foreach ($catalog->sections($groups) as $id => $section) {
            $group = $groups[$section['terminalGroupId']];
            $sections[$id] = [
                'group' => $group['id'],
                'name' => $group['name'] . ' / ' . $section['name'],
                'operations' => Catalog::supportedOperations([$group]),
                'tables' => [],
            ];
            foreach ($section['tables'] as $tableId => $table) {
                $sections[$id]['tables'][$tableId] = (string)(($table['name'] ?? '') ?: $table['number']);
            }
        }
        return $sections;
    }

    public static function validate(array $input, array $sections, array $halls, array $bindings, int $orgId): array
    {
        $changes = [];
        $usedSections = [];
        $usedTables = [];
        foreach ($bindings as $hallId => $binding) {
            if ((int)$binding['ORGANIZATION_ID'] === $orgId) {
                $usedSections[$binding['SECTION_UUID']] = $hallId;
                foreach ($binding['tables'] ?? [] as $tableId => $uuid) {
                    $usedTables[$uuid] = $tableId;
                }
            }
        }
        foreach ($input as $hallId => $row) {
            $sectionId = $row['section'] ?? '';
            $tables = array_filter($row['tables'] ?? [], static fn($uuid) => $uuid !== '');
            if (!$sectionId && !$tables && !isset($bindings[$hallId])) {
                continue;
            }
            $section = $sections[$sectionId] ?? null;
            $existing = $bindings[$hallId] ?? null;
            if (!$section || !isset($halls[$hallId]) || ($usedSections[$sectionId] ?? $hallId) !== $hallId
                || ($existing && ((int)$existing['ORGANIZATION_ID'] !== $orgId
                    || $existing['SECTION_UUID'] !== $sectionId || $existing['GROUP_UUID'] !== $section['group']))) {
                throw new RuntimeException('IIKO_WRONG_SECTION');
            }
            $usedSections[$sectionId] = $hallId;
            foreach ($tables as $tableId => $uuid) {
                if (!isset($halls[$hallId]['tables'][$tableId], $section['tables'][$uuid])
                    || ($usedTables[$uuid] ?? $tableId) !== $tableId
                    || ($existing['tables'][$tableId] ?? $uuid) !== $uuid) {
                    throw new RuntimeException('IIKO_WRONG_TABLE');
                }
                $usedTables[$uuid] = $tableId;
            }
            if ($existing && array_diff_assoc($existing['tables'] ?? [], $tables)) {
                throw new RuntimeException('IIKO_WRONG_TABLE');
            }
            $added = array_diff_key($tables, $existing['tables'] ?? []);
            if (!$existing || $added) {
                $changes[$hallId] = [
                    'binding' => $existing['ID'] ?? null, 'group' => $section['group'],
                    'section' => $sectionId, 'tables' => $added,
                ];
            }
        }
        return $changes;
    }

    public static function persist(int $organizationId, array $changes): void
    {
        foreach ($changes as $hallId => $row) {
            $bindingId = $row['binding'];
            if (!$bindingId) {
                $result = HallBinding::add([
                    'ORGANIZATION_ID' => $organizationId, 'HALL_ID' => $hallId, 'ACTIVE' => 'Y',
                    'GROUP_UUID' => $row['group'], 'SECTION_UUID' => $row['section'],
                ]);
                if (!$result->isSuccess()) {
                    throw new RuntimeException('IIKO_HALL_WRITE');
                }
                $bindingId = (int)$result->getId();
            }
            foreach ($row['tables'] as $id => $uuid) {
                $result = TableBinding::add([
                    'ORGANIZATION_ID' => $organizationId, 'HALL_BINDING_ID' => $bindingId,
                    'TABLE_ID' => $id, 'TABLE_UUID' => $uuid, 'ACTIVE' => 'Y',
                ]);
                if (!$result->isSuccess()) {
                    throw new RuntimeException('IIKO_TABLE_WRITE');
                }
            }
        }
    }
}
