<?php
namespace Restaurant\Booking;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Restaurant\Booking\Repo\HallMediaTable;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\HallVersionTable;

Loc::loadMessages(__FILE__);

final class HallMedia
{
    public static function upload(int $hallId, array $file, string $kind, int $tableId = 0, int $zoneId = 0): int
    {
        if (!$hallId || !HallRepositoryTable::getById($hallId)->fetch()
            || ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])
            || filesize($file['tmp_name']) > 5242880) {
            throw new \DomainException(Loc::getMessage('RB_INVALID_UPLOAD'));
        }
        $image = getimagesize($file['tmp_name']);
        $extensions = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
        if (!$image || !isset($extensions[$image['mime']]) || max($image[0], $image[1]) > 4096) {
            throw new \DomainException(Loc::getMessage('RB_INVALID_UPLOAD'));
        }
        $file['name'] = bin2hex(random_bytes(12)) . '.' . $extensions[$image['mime']];
        $file['type'] = $image['mime'];
        $file['MODULE_ID'] = 'restaurant.booking';
        if (\CFile::CheckImageFile($file, 5242880, 4096, 4096)) {
            throw new \DomainException(Loc::getMessage('RB_INVALID_UPLOAD'));
        }
        $id = (int)\CFile::SaveFile($file, 'restaurant.booking');
        if (!$id) {
            throw new \RuntimeException('FILE_SAVE_FAILED');
        }
        try {
            $result = HallMediaTable::add([
                'FILE_ID' => $id, 'HALL_ID' => $hallId, 'TABLE_ID' => $tableId,
                'ZONE_ID' => $zoneId, 'KIND' => $kind, 'SORT' => 100, 'CREATED_AT' => new DateTime(),
            ]);
            if (!$result->isSuccess()) {
                throw new \RuntimeException('MEDIA_SAVE_FAILED');
            }
        } catch (\Throwable $error) {
            \CFile::Delete($id);
            throw $error;
        }
        return $id;
    }

    public static function urls(array $ids): array
    {
        $urls = [];
        if ($ids) {
            $files = \Bitrix\Main\FileTable::getList(['filter' => ['@ID' => array_unique($ids)]]);
            while ($file = $files->fetch()) {
                $urls[(int)$file['ID']] = \CFile::GetFileSRC($file);
            }
        }
        return $urls;
    }

    public static function decorate(array &$map): void
    {
        $ids = [];
        foreach ($map['children'] ?? [] as $layer) {
            foreach ($layer['children'] ?? [] as $node) {
                if (!empty($node['attrs']['artId'])) {
                    $ids[] = (int)$node['attrs']['artId'];
                }
            }
        }
        if ($ids) {
            $map['attrs']['artUrls'] = self::urls($ids);
        }
    }

    // Вызывается под блокировкой каталога. Версии и копии могут ссылаться на один файл.
    public static function collect(int $oldBackground = 0): void
    {
        $expired = HallMediaTable::getList([
            'select' => ['ID', 'FILE_ID'],
            'filter' => ['=KIND' => 'art', '<CREATED_AT' => DateTime::createFromTimestamp(time() - 86400)],
        ])->fetchAll();
        if (!$expired && !$oldBackground) {
            return;
        }
        $used = [];
        foreach ([HallRepositoryTable::class, HallVersionTable::class] as $source) {
            $maps = $source::getList(['select' => ['MAP']]);
            while ($row = $maps->fetch()) {
                $map = json_decode((string)$row['MAP'], true);
                if (!$map && $row['MAP']) {
                    return;
                }
                $used[(int)($map['attrs']['background']['imageId'] ?? 0)] = true;
                foreach ($map['children'] ?? [] as $layer) {
                    foreach ($layer['children'] ?? [] as $node) {
                        $used[(int)($node['attrs']['artId'] ?? 0)] = true;
                    }
                }
            }
        }
        $unused = array_filter([$oldBackground]);
        foreach ($expired as $row) {
            if (!isset($used[$row['FILE_ID']])) {
                if (!HallMediaTable::delete($row['ID'])->isSuccess()) {
                    throw new \RuntimeException('MEDIA_DELETE_FAILED');
                }
                $unused[] = $row['FILE_ID'];
            }
        }
        self::release(array_diff($unused, array_keys($used)));
    }

    public static function release(array $ids): void
    {
        if (!$ids) {
            return;
        }
        $remaining = HallMediaTable::getList(['select' => ['FILE_ID'], 'filter' => ['@FILE_ID' => $ids]])->fetchAll();
        foreach (array_diff(array_unique($ids), array_column($remaining, 'FILE_ID')) as $id) {
            \CFile::Delete($id);
        }
    }
}
