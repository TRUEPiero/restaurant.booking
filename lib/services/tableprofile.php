<?php
namespace Restaurant\Booking;

use Bitrix\Main\Application;
use Restaurant\Booking\Repo\FeatureTable;
use Restaurant\Booking\Repo\HallMediaTable;
use Restaurant\Booking\Repo\TableFeatureTable;
use Restaurant\Booking\Repo\TableProfileTable;
use Restaurant\Booking\Repo\TableRepositoryTable;
use Restaurant\Booking\Repo\ZoneTable;

final class TableProfile
{
    public static function attach(array &$halls): void
    {
        $tables = [];
        foreach ($halls as $hall) {
            foreach ($hall['TABLES'] as $table) {
                if ($table['ACTIVE'] === 'Y') {
                    $tables[(int)$table['ID']] = (int)$hall['ID'];
                }
            }
        }
        if (!$tables) {
            return;
        }
        $filter = ['@TABLE_ID' => array_keys($tables)];
        $hallFilter = ['@HALL_ID' => array_values(array_unique($tables))];
        $language = LANGUAGE_ID === 'en' ? 'NAME_EN' : 'NAME_RU';
        $owners = array_unique(array_column($halls, 'RESTAURANT_ID'));
        $features = FeatureTable::getList(['select' => ['ID', $language], 'filter' => ['=ACTIVE' => 'Y', '@RESTAURANT_ID' => $owners]])->fetchAll();
        $names = array_column($features, $language, 'ID');
        $links = TableFeatureTable::getList(['filter' => $filter]);
        $assigned = [];
        while ($link = $links->fetch()) {
            $key = $link['FEATURE_ID'];
            if (isset($names[$key])) {
                $assigned[$link['TABLE_ID']][$key] = $names[$key];
            }
        }
        $profiles = TableProfileTable::getList(['filter' => $filter])->fetchAll();
        $zoneIds = array_column($profiles, 'ZONE_ID', 'TABLE_ID');
        $zones = array_column(ZoneTable::getList(['filter' => $hallFilter])->fetchAll(), null, 'ID');
        $media = HallMediaTable::getList([
            'filter' => $hallFilter + ['=KIND' => 'photo'],
            'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
        ])->fetchAll();
        $urls = HallMedia::urls(array_column($media, 'FILE_ID'));
        $photos = [];
        foreach ($media as $row) {
            $file = $row['FILE_ID'];
            if (isset($urls[$file])) {
                $photos[$row['HALL_ID']][$row['TABLE_ID']][$row['ZONE_ID']][] = $urls[$file];
            }
        }
        foreach ($halls as &$hall) {
            $hallId = $hall['ID'];
            foreach ($hall['TABLES'] as &$table) {
                $id = $table['ID'];
                if (!isset($tables[$id])) {
                    continue;
                }
                $zone = $zones[$zoneIds[$id] ?? 0] ?? null;
                $table['FEATURES'] = (object)($assigned[$id] ?? []);
                $table['PHOTOS'] = $photos[$hallId][$id][0] ?? [];
                if ($zone && (int)$zone['HALL_ID'] === (int)$hallId) {
                    $table['ZONE'] = $zone['NAME'];
                    $table['ZONE_PHOTOS'] = $photos[$hallId][0][$zone['ID']] ?? [];
                }
            }
            unset($table);
        }
    }

    public static function read(int $id): array
    {
        $table = TableRepositoryTable::getById($id)->fetch();
        if (!$table) {
            throw new \DomainException('INVALID_TABLE');
        }
        $hallId = (int)$table['HALL_ID'];
        $filter = ['=TABLE_ID' => $id];
        $profile = TableProfileTable::getList(['filter' => $filter])->fetch();
        $links = TableFeatureTable::getList(['filter' => $filter])->fetchAll();
        $restaurantId = RestaurantService::forHall($hallId);
        $features = FeatureTable::getList(['filter' => ['=RESTAURANT_ID' => $restaurantId], 'order' => ['ID' => 'ASC']])->fetchAll();
        $zones = ZoneTable::getList(['filter' => ['=HALL_ID' => $hallId]])->fetchAll();
        $media = HallMediaTable::getList([
            'filter' => ['=HALL_ID' => $hallId, '=KIND' => 'photo',
                ['LOGIC' => 'OR', '=TABLE_ID' => $id, '>ZONE_ID' => 0]],
            'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
        ])->fetchAll();
        return compact('table', 'hallId', 'restaurantId', 'profile', 'links', 'features', 'zones', 'media');
    }

    private static function check($result): int
    {
        if (!$result->isSuccess()) {
            throw new \RuntimeException('PROFILE_WRITE_FAILED');
        }
        return method_exists($result, 'getId') ? (int)$result->getId() : 0;
    }

    public static function save(int $id, array $input, array $file): void
    {
        PlacementService::locked(static function () use ($id, $input, $file) {
            $data = self::read($id);
            if (!hash_equals(self::stamp($data), (string)($input['stamp'] ?? ''))) {
                throw new \DomainException('PROFILE_CHANGED');
            }
            $hallId = $data['hallId'];
            $zoneId = (int)($input['zone'] ?? 0);
            if ($zoneId && !in_array($zoneId, array_column($data['zones'], 'ID'))) {
                throw new \DomainException('INVALID_ZONE');
            }
            $connection = Application::getConnection();
            $connection->startTransaction();
            $removed = [];
            $uploaded = 0;
            try {
                $name = trim((string)($input['newZone'] ?? ''));
                if ($name !== '') {
                    $zoneId = self::check(ZoneTable::add(['HALL_ID' => $hallId, 'NAME' => $name]));
                }
                $profile = ['TABLE_ID' => $id, 'ZONE_ID' => $zoneId];
                self::check($data['profile'] ? TableProfileTable::update($data['profile']['ID'], $profile)
                    : TableProfileTable::add($profile));
                self::saveFeatures($id, $data, $input);
                foreach ($data['media'] as $photo) {
                    $key = $photo['ID'];
                    if (isset($input['remove'][$key])) {
                        self::check(HallMediaTable::delete($key));
                        $removed[] = $photo['FILE_ID'];
                    } elseif (isset($input['sort'][$key]) && (int)$input['sort'][$key] !== (int)$photo['SORT']) {
                        self::check(HallMediaTable::update($key, ['SORT' => (int)$input['sort'][$key]]));
                    }
                }
                if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $zonePhoto = ($input['target'] ?? '') === 'zone';
                    if ($zonePhoto && !$zoneId) {
                        throw new \DomainException('INVALID_ZONE');
                    }
                    $uploaded = HallMedia::upload($hallId, $file, 'photo', $zonePhoto ? 0 : $id, $zonePhoto ? $zoneId : 0);
                }
                $connection->commitTransaction();
            } catch (\Throwable $error) {
                if ($uploaded) {
                    \CFile::Delete($uploaded);
                }
                $connection->rollbackTransaction();
                throw $error;
            }
            HallMedia::release($removed);
        });
    }

    public static function stamp(array $data): string
    {
        return hash_hmac('sha256', serialize($data), bitrix_sessid());
    }

    public static function isCustomFeature(string $code): bool
    {
        return preg_match('/^[a-f0-9]{24}$/D', $code) === 1;
    }

    private static function saveFeatures(int $id, array $data, array $input): void
    {
        $links = array_column($data['links'], 'ID', 'FEATURE_ID');
        $removed = [];
        foreach ($data['features'] as $row) {
            $key = $row['ID'];
            if (!isset($input['feature'][$key])) {
                throw new \DomainException('INCOMPLETE_FORM');
            }
            if (($input['removeFeature'][$key] ?? '') === 'Y') {
                if (!self::isCustomFeature($row['CODE'])) {
                    throw new \DomainException('INVALID_FEATURE');
                }
                $removed[] = $key;
                continue;
            }
            $fields = self::labels($input['feature'][$key]);
            $fields['ACTIVE'] = isset($input['active'][$key]) ? 'Y' : 'N';
            if (array_diff_assoc($fields, $row)) {
                self::check(FeatureTable::update($key, $fields));
            }
            if (isset($input['assigned'][$key]) && !isset($links[$key])) {
                self::check(TableFeatureTable::add(['TABLE_ID' => $id, 'FEATURE_ID' => $key]));
            } elseif (!isset($input['assigned'][$key]) && isset($links[$key])) {
                self::check(TableFeatureTable::delete($links[$key]));
            }
        }
        if ($removed) {
            $assignments = TableFeatureTable::getList([
                'select' => ['ID'],
                'filter' => ['@FEATURE_ID' => $removed],
            ])->fetchAll();
            foreach ($assignments as $assignment) {
                self::check(TableFeatureTable::delete($assignment['ID']));
            }
            foreach ($removed as $key) {
                self::check(FeatureTable::delete($key));
            }
        }
        if (trim($input['new']['ru'] ?? '') !== '' || trim($input['new']['en'] ?? '') !== '') {
            $feature = self::check(FeatureTable::add(self::labels($input['new']) + [
                'RESTAURANT_ID' => $data['restaurantId'],
                'CODE' => bin2hex(random_bytes(12)), 'ACTIVE' => 'Y',
            ]));
            self::check(TableFeatureTable::add(['TABLE_ID' => $id, 'FEATURE_ID' => $feature]));
        }
    }

    private static function labels(array $labels): array
    {
        $ru = trim($labels['ru'] ?? '');
        $en = trim($labels['en'] ?? '');
        if ($ru === '' && $en === '') {
            throw new \DomainException('EMPTY_LABEL');
        }
        return ['NAME_RU' => $ru ?: $en, 'NAME_EN' => $en ?: $ru];
    }
}
