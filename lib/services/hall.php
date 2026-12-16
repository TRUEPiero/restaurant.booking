<?php
namespace Restaurant\Booking;

use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\TableRepositoryTable;

Loc::loadMessages(__FILE__);

class HallService {
    public static function save(int $hallId, array $fields, string $mapJson, array $backgroundFile = []): int
    {
        return PlacementService::locked(static fn() => self::saveLocked($hallId, $fields, $mapJson, $backgroundFile));
    }

    public static function layout(int $id, array $input, int $author): array
    {
        return PlacementService::locked(static function () use ($id, $input, $author) {
            $layout = new HallLayouts($id, $input);
            if ($input['layoutAction'] === 'version') {
                return $layout->saveVersion($author);
            }
            $preview = $layout->preview();
            if ($input['layoutAction'] === 'preview') {
                return $preview;
            }
            if ($input['layoutAction'] !== 'apply' || !hash_equals($preview['stamp'], (string)($input['stamp'] ?? ''))
                || ($preview['visits'] && ($input['confirmed'] ?? '') !== 'Y')) {
                throw new \DomainException(Loc::getMessage('RB_LAYOUT_CHANGED'));
            }
            $fields = $layout->fields();
            $fields['RESTAURANT_ID'] = $id ? RestaurantService::forHall($id) : (int)($input['restaurant_id'] ?? 1);
            $fields['CONFIRM'] = $preview['confirmation'];
            $target = $layout->isNew() ? 0 : $id;
            return ['id' => self::saveLocked($target, $fields, $layout->materialize(), [], $layout)];
        });
    }

    private static function saveLocked(int $hallId, array $fields, string $mapJson, array $backgroundFile, ?HallLayouts $layout = null): int
    {
        $existingHall = $hallId > 0 ? HallRepositoryTable::getById($hallId)->fetch() : null;
        $restaurantId = (int)($existingHall['RESTAURANT_ID'] ?? $fields['RESTAURANT_ID'] ?? 1);
        if (!$hallId) {
            RestaurantService::find($restaurantId);
        } elseif (isset($fields['RESTAURANT_ID']) && (int)$fields['RESTAURANT_ID'] !== $restaurantId) {
            throw new \DomainException(Loc::getMessage('RB_HALL_SERVICE_TARGET_HALL_UNAVAILABLE'));
        }
        $map = HallMap::decode($mapJson);
        $artIds = [];
        foreach ($map['children'] ?? [] as $layer) {
            foreach ($layer['children'] ?? [] as $node) {
                if (isset($node['attrs']['artId'])) {
                    $artIds[] = $node['attrs']['artId'];
                }
            }
        }
        if ($artIds) {
            $owner = $layout ? $layout->sourceId() : $hallId;
            $allowed = Repo\HallMediaTable::getList([
                'select' => ['FILE_ID'],
                'filter' => ['=HALL_ID' => $owner, '=KIND' => 'art', '@FILE_ID' => $artIds],
            ])->fetchAll();
            if (!$owner || array_diff($artIds, array_column($allowed, 'FILE_ID'))) {
                throw new \DomainException(Loc::getMessage('RB_HALL_SERVICE_TABLE_HALL_MISMATCH'));
            }
        }
        $tables = HallMap::tables($map);
        $transitions = HallMap::transitions($map);
        if ($transitions) {
            if ($hallId <= 0) {
                throw new \DomainException(Loc::getMessage('RB_HALL_SERVICE_SAVE_HALL_FIRST'));
            }
            if (isset($transitions[$hallId])) {
                throw new \DomainException(Loc::getMessage('RB_HALL_SERVICE_TRANSITION_SAME_HALL'));
            }
            $targets = HallRepositoryTable::getList([
                'select' => ['ID'],
                'filter' => ['@ID' => array_keys($transitions), '=RESTAURANT_ID' => $restaurantId, '=ACTIVE' => 'Y'],
            ]);
            $activeTargets = [];
            while ($target = $targets->fetch()) {
                $activeTargets[(int)$target['ID']] = true;
            }
            if (count($activeTargets) !== count($transitions)) {
                throw new \DomainException(Loc::getMessage('RB_HALL_SERVICE_TARGET_HALL_UNAVAILABLE'));
            }
        }
        if ($hallId > 0 && !$existingHall) {
            throw new \DomainException(Loc::getMessage('RB_HALL_SERVICE_HALL_NOT_FOUND'));
        }

        $existingTables = [];
        $tableIdsByCode = [];
        if ($hallId > 0) {
            $rows = TableRepositoryTable::getList([
                'select' => ['ID', 'CODE', 'ACTIVE', 'NAME', 'CAPACITY'],
                'filter' => ['=HALL_ID' => $hallId],
                'order' => ['ID' => 'ASC'],
            ]);
            while ($row = $rows->fetch()) {
                $existingTables[(int)$row['ID']] = $row;
                if ($row['CODE'] !== null && $row['CODE'] !== '') {
                    $tableIdsByCode[$row['CODE']] = $tableIdsByCode[$row['CODE']] ?? (int)$row['ID'];
                }
            }
        }

        $seenIds = [];
        foreach ($tables as $uuid => &$table) {
            $table['ID'] = $table['ID'] ?: ($tableIdsByCode[$uuid] ?? 0);
            if ($table['ID'] === 0) {
                continue;
            }
            if (!isset($existingTables[$table['ID']]) || isset($seenIds[$table['ID']])) {
                throw new \DomainException(Loc::getMessage('RB_HALL_SERVICE_TABLE_HALL_MISMATCH'));
            }
            $seenIds[$table['ID']] = true;
        }
        unset($table);

        $oldMap = [];
        if ($existingHall && $existingHall['MAP']) {
            try {
                $oldMap = Json::decode($existingHall['MAP']);
                if (!is_array($oldMap)) {
                    $oldMap = [];
                }
            } catch (\Throwable $exception) {
                // Карты старого формата могли быть обрезаны прежним полем varchar(255).
            }
        }
        $disabled = array_diff(self::oldTableIds($oldMap), array_keys($seenIds));
        foreach ($tables as $table) {
            if ($table['ID'] && $table['ACTIVE'] === 'N') {
                $disabled[] = $table['ID'];
            }
        }
        $disabled = array_filter($disabled, static fn($id) => ($existingTables[$id]['ACTIVE'] ?? 'N') === 'Y');
        $hideHall = $existingHall && $existingHall['ACTIVE'] === 'Y' && ($fields['ACTIVE'] ?? 'N') !== 'Y';
        PlacementService::confirm($hideHall ? $hallId : 0, array_values($disabled), $fields['CONFIRM'] ?? '');
        $oldBackgroundId = (int)($oldMap['attrs']['background']['imageId'] ?? 0);
        $background = $map['attrs']['background'] ?? ['kind' => 'color', 'color' => '#ffffff', 'imageId' => 0];
        $newBackgroundId = 0;
        if (($background['kind'] ?? '') === 'image') {
            $background['imageId'] = $layout ? (int)$background['imageId'] : $oldBackgroundId;
            if (!empty($backgroundFile['name'])) {
                $newBackgroundId = self::saveBackgroundFile($backgroundFile);
                $background['imageId'] = $newBackgroundId;
            }
            if (!$background['imageId']) {
                throw new \DomainException(Loc::getMessage('RB_HALL_SERVICE_BACKGROUND_REQUIRED'));
            }
        } else {
            $background['imageId'] = 0;
        }
        $map['attrs']['background'] = $background;

        $connection = Application::getConnection();
        try {
            $connection->startTransaction();
            $hallFields = [
                'CODE' => trim((string)($fields['CODE'] ?? '')),
                'NAME' => trim((string)($fields['NAME'] ?? '')),
                'ACTIVE' => ($fields['ACTIVE'] ?? 'N') === 'Y' ? 'Y' : 'N',
            ];
            if ($hallFields['NAME'] === '') {
                throw new \DomainException(Loc::getMessage('RB_HALL_SERVICE_HALL_NAME_REQUIRED'));
            }

            if ($hallId === 0) {
                $hallFields['RESTAURANT_ID'] = $restaurantId;
                $result = HallRepositoryTable::add($hallFields);
                self::requireSuccess($result);
                $hallId = (int)$result->getId();
                $hallFields = [];
            }

            $map['children'] = $map['children'] ?? [];
            foreach ($map['children'] as &$layer) {
                $layer['children'] = $layer['children'] ?? [];
                foreach ($layer['children'] as &$node) {
                    $attrs = &$node['attrs'];
                    $uuid = (string)($attrs['uuid'] ?? '');
                    if ($uuid === '' && !empty($attrs['tableId'])) {
                        $uuid = 'legacy-' . (int)$attrs['tableId'];
                    }
                    if (!isset($tables[$uuid])) {
                        continue;
                    }

                    $table = $tables[$uuid];
                    $tableFields = [
                        'NAME' => $table['NAME'] !== '' ? $table['NAME'] : Loc::getMessage('RB_HALL_SERVICE_DEFAULT_TABLE_NAME', ['#NUMBER#' => count($seenIds) + 1]),
                        'CAPACITY' => $table['CAPACITY'],
                        'ACTIVE' => $table['ACTIVE'],
                    ];
                    if ($table['ID'] > 0) {
                        $tableId = $table['ID'];
                        $changes = array_diff_assoc($tableFields, $existingTables[$tableId]);
                        if ($changes) {
                            self::requireSuccess(TableRepositoryTable::update($tableId, $changes));
                        }
                    } else {
                        $tableFields['HALL_ID'] = $hallId;
                        $tableFields['CODE'] = $uuid;
                        $created = TableRepositoryTable::add($tableFields);
                        self::requireSuccess($created);
                        $tableId = (int)$created->getId();
                    }
                    $attrs['tableId'] = $tableId;
                    $attrs['uuid'] = $uuid;
                    $attrs['name'] = $tableFields['NAME'];
                    $seenIds[$tableId] = true;
                    unset($attrs);
                }
                unset($node);
            }
            unset($layer);

            foreach (self::oldTableIds($oldMap) as $oldTableId) {
                if (($existingTables[$oldTableId]['ACTIVE'] ?? 'N') === 'Y' && !isset($seenIds[$oldTableId])) {
                    self::requireSuccess(TableRepositoryTable::update($oldTableId, ['ACTIVE' => 'N']));
                }
            }

            $hallFields['MAP'] = Json::encode($map);
            $changes = array_diff_assoc($hallFields, $existingHall ?: []);
            if ($changes) {
                self::requireSuccess(HallRepositoryTable::update($hallId, $changes));
            }
            if ($layout && $layout->isCopy()) {
                $layout->copyProfiles($hallId, $map);
            }
            $connection->commitTransaction();
        } catch (\Throwable $exception) {
            $connection->rollbackTransaction();
            if ($newBackgroundId) {
                \CFile::Delete($newBackgroundId);
            }
            throw $exception;
        }

        if ($oldBackgroundId && $oldBackgroundId !== (int)$background['imageId']) {
            HallMedia::collect($oldBackgroundId);
        }
        return $hallId;
    }

    private static function saveBackgroundFile(array $file): int
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || (int)($file['size'] ?? 0) > 5242880
            || empty($file['tmp_name'])
            || !is_uploaded_file($file['tmp_name'])) {
            throw new \DomainException(Loc::getMessage('RB_HALL_SERVICE_BACKGROUND_UPLOAD_FAILED'));
        }
        $image = getimagesize($file['tmp_name']);
        if (!$image || !in_array($image['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)) {
            throw new \DomainException(Loc::getMessage('RB_HALL_SERVICE_BACKGROUND_TYPE'));
        }
        $error = \CFile::CheckImageFile($file, 5242880, 5000, 5000);
        if ($error) {
            throw new \DomainException(Loc::getMessage('RB_HALL_SERVICE_BACKGROUND_INVALID'));
        }
        $fileId = (int)\CFile::SaveFile($file, 'restaurant.booking');
        if ($fileId <= 0) {
            throw new \RuntimeException(Loc::getMessage('RB_HALL_SERVICE_BACKGROUND_SAVE_FAILED'));
        }
        return $fileId;
    }

    private static function oldTableIds(array $map): array
    {
        $ids = [];
        foreach ($map['children'] ?? [] as $layer) {
            foreach ($layer['children'] ?? [] as $node) {
                $id = (int)($node['attrs']['tableId'] ?? 0);
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }
        return $ids;
    }

    private static function requireSuccess($result): void
    {
        if (!$result->isSuccess()) {
            throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
        }
    }

    public static function getWithTables(int $restaurantId = 1)
    {
        $halls = HallRepositoryTable::getList(['filter' => ['=RESTAURANT_ID' => $restaurantId], 'order' => ['ID' => 'ASC']])->fetchAll();
        $tables = TableRepositoryTable::getGroupedByHallIds(array_column($halls, 'ID'));

        foreach ($halls as $index => $arItem) {
            $halls[$index]['TABLES'] = $tables[(int)$arItem['ID']] ?? [];
            $background = [];
            if (!empty($arItem['MAP'])) {
                try {
                    $background = Json::decode($arItem['MAP'])['attrs']['background'] ?? [];
                } catch (\Throwable $exception) {
                    // Прежняя карта может быть обрезана старым полем MAP.
                }
            }
            $imageId = (int)($background['imageId'] ?? 0);
            $halls[$index]['BACKGROUND_URL'] = $imageId > 0 ? (string)\CFile::GetPath($imageId) : '';
        }

        return $halls;
    }
}
?>
