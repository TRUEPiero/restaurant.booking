<?php

namespace Restaurant\Booking;

use Bitrix\Main\Application;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\TableRepositoryTable;

class HallMapService
{
    public static function initialDocument(array $tables): array
    {
        $objects = [];
        foreach ($tables as $table) {
            $objects[] = [
                'key' => 'table-' . $table['ID'],
                'type' => 'table-round',
                'tableId' => (int)$table['ID'],
                'name' => (string)$table['NAME'],
                'capacity' => (int)$table['CAPACITY'],
                'active' => $table['ACTIVE'] === 'Y',
                'x' => max(0, min(900, (int)$table['POS_X'] * 10 - 30)),
                'y' => max(0, min(600, (int)$table['POS_Y'] * 7 - 30)),
                'width' => 60,
                'height' => 60,
            ];
        }
        return HallMapDocument::validate(['version' => 1, 'objects' => $objects]);
    }

    public static function forHall(array $hall, array $tables): array
    {
        if (empty($hall['MAP']) || substr((string)$hall['MAP'], 0, 1) !== '{') {
            return self::initialDocument($tables);
        }
        $document = HallMapDocument::decode($hall['MAP']);
        $byId = [];
        $mapped = [];
        foreach ($tables as $table) {
            $byId[(int)$table['ID']] = $table;
        }
        $document['objects'] = array_values(array_filter(
            $document['objects'],
            function (array $object) use ($byId): bool {
                return strpos($object['type'], 'table-') !== 0
                    || isset($byId[$object['tableId']]);
            }
        ));
        foreach ($document['objects'] as &$object) {
            if (strpos($object['type'], 'table-') !== 0 || !isset($byId[$object['tableId']])) {
                continue;
            }
            $table = $byId[$object['tableId']];
            $mapped[(int)$table['ID']] = true;
            $object['name'] = (string)$table['NAME'];
            $object['capacity'] = (int)$table['CAPACITY'];
            $object['active'] = $table['ACTIVE'] === 'Y';
        }
        unset($object);
        foreach ($tables as $table) {
            if ($table['ACTIVE'] !== 'Y' || isset($mapped[(int)$table['ID']])) {
                continue;
            }
            $document['objects'][] = [
                'key' => 'table-' . $table['ID'],
                'type' => 'table-round',
                'tableId' => (int)$table['ID'],
                'name' => (string)$table['NAME'],
                'capacity' => (int)$table['CAPACITY'],
                'active' => true,
                'x' => max(0, min(900, (int)$table['POS_X'] * 10 - 30)),
                'y' => max(0, min(600, (int)$table['POS_Y'] * 7 - 30)),
                'width' => 60,
                'height' => 60,
            ];
        }
        return $document;
    }

    public static function save(
        int $hallId,
        array $hallFields,
        string $map,
        int $expectedRevision,
        array $knownTableIds
    ): int
    {
        if ($hallId < 0 || $expectedRevision < 0 || ($hallId === 0 && $expectedRevision !== 0)) {
            throw new \InvalidArgumentException('Некорректная версия карты.');
        }
        $document = HallMapDocument::decode($map);
        $connection = Application::getConnection();
        $lock = 'restaurant_booking_hall_' . $hallId;
        if (!$connection->lock($lock, 5)) {
            throw new \DomainException('Зал сейчас редактируется. Повторите попытку.');
        }

        try {
            $connection->startTransaction();
            try {
                $hall = $hallId ? HallRepositoryTable::getById($hallId)->fetch() : null;
                if ($hallId && !$hall) {
                    throw new \InvalidArgumentException('Зал не найден.');
                }
                if ($hall && (int)$hall['MAP_REV'] !== $expectedRevision) {
                    throw new \DomainException('Карта была изменена. Обновите страницу перед сохранением.');
                }
                if (!$hall) {
                    $result = HallRepositoryTable::add($hallFields + ['MAP' => '', 'MAP_REV' => 0]);
                    self::check($result);
                    $hallId = (int)$result->getId();
                }

                $existing = [];
                $rows = TableRepositoryTable::getList([
                    'select' => ['ID', 'CODE', 'NAME', 'CAPACITY', 'ACTIVE'],
                    'filter' => ['=HALL_ID' => $hallId],
                ]);
                while ($row = $rows->fetch()) {
                    $existing[(int)$row['ID']] = $row;
                }

                $used = [];
                foreach ($document['objects'] as &$object) {
                    if (strpos($object['type'], 'table-') !== 0) {
                        continue;
                    }
                    $id = $object['tableId'];
                    if ($id === null) {
                        foreach ($existing as $candidateId => $candidate) {
                            if ($candidate['CODE'] === $object['key']) {
                                $id = $candidateId;
                                break;
                            }
                        }
                    }
                    if ($id !== null && (!isset($existing[$id]) || isset($used[$id]))) {
                        throw new \InvalidArgumentException('Стол не принадлежит залу или повторён на карте.');
                    }
                    $fields = [
                        'CODE' => $object['key'],
                        'NAME' => $object['name'],
                        'HALL_ID' => $hallId,
                        'CAPACITY' => $object['capacity'],
                        'ACTIVE' => $object['active'] ? 'Y' : 'N',
                        'POS_X' => (int)round(($object['x'] + $object['width'] / 2) / 10),
                        'POS_Y' => (int)round(($object['y'] + $object['height'] / 2) / 7),
                    ];
                    $result = $id === null
                        ? TableRepositoryTable::add($fields)
                        : TableRepositoryTable::update($id, $fields);
                    self::check($result);
                    $id = $id ?? (int)$result->getId();
                    $object['tableId'] = $id;
                    $used[$id] = true;
                }
                unset($object);

                foreach ($existing as $id => $table) {
                    if (in_array($id, $knownTableIds, true)
                        && !isset($used[$id]) && $table['ACTIVE'] === 'Y') {
                        self::check(TableRepositoryTable::update($id, ['ACTIVE' => 'N']));
                    }
                }

                $result = HallRepositoryTable::update($hallId, $hallFields + [
                    'MAP' => HallMapDocument::encode($document),
                    'MAP_REV' => $expectedRevision + 1,
                ]);
                self::check($result);
                $connection->commitTransaction();
                return $hallId;
            } catch (\Throwable $error) {
                $connection->rollbackTransaction();
                throw $error;
            }
        } finally {
            $connection->unlock($lock);
        }
    }

    private static function check($result): void
    {
        if (!$result->isSuccess()) {
            throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
        }
    }
}
