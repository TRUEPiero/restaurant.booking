<?php

namespace Restaurant\Booking;

use Bitrix\Main\Web\Json;

/**
 * The public map uses this small, versioned format instead of editor XML.
 */
class HallMapDocument
{
    public const VERSION = 1;
    public const WIDTH = 1000;
    public const HEIGHT = 700;

    private const TYPES = [
        'room', 'entrance', 'window', 'partition', 'interior',
        'table-round', 'table-square', 'table-rectangle',
    ];

    public static function decode($value): array
    {
        if (!is_string($value) || strlen($value) > 200000) {
            throw new \InvalidArgumentException('Некорректный размер карты.');
        }

        try {
            $document = Json::decode($value);
        } catch (\Throwable $error) {
            throw new \InvalidArgumentException('Некорректный формат карты.');
        }

        return self::validate($document);
    }

    public static function validate($document): array
    {
        if (!is_array($document) || ($document['version'] ?? null) !== self::VERSION
            || !isset($document['objects']) || !is_array($document['objects'])
            || count($document['objects']) > 300
            || array_diff(array_keys($document), ['version', 'objects'])) {
            throw new \InvalidArgumentException('Некорректный формат карты.');
        }

        $keys = [];
        $objects = [];
        foreach ($document['objects'] as $object) {
            if (!is_array($object) || !in_array($object['type'] ?? null, self::TYPES, true)) {
                throw new \InvalidArgumentException('Неизвестный объект карты.');
            }
            $isTable = strpos($object['type'], 'table-') === 0;
            $allowed = ['key', 'type', 'x', 'y', 'width', 'height'];
            if ($isTable) {
                $allowed = array_merge($allowed, ['tableId', 'name', 'capacity', 'active']);
            }
            if (array_diff(array_keys($object), $allowed)) {
                throw new \InvalidArgumentException('Объект карты содержит недопустимые данные.');
            }
            $key = $object['key'] ?? null;
            if (!is_string($key) || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $key) || isset($keys[$key])) {
                throw new \InvalidArgumentException('Некорректный ключ объекта.');
            }
            $keys[$key] = true;

            foreach (['x', 'y', 'width', 'height'] as $field) {
                if (!isset($object[$field]) || !is_numeric($object[$field])
                    || !is_finite((float)$object[$field])) {
                    throw new \InvalidArgumentException('Некорректная геометрия карты.');
                }
            }
            $x = (float)$object['x'];
            $y = (float)$object['y'];
            $width = (float)$object['width'];
            $height = (float)$object['height'];
            if ($x < 0 || $y < 0 || $width < 1 || $height < 1
                || $x + $width > self::WIDTH || $y + $height > self::HEIGHT) {
                throw new \InvalidArgumentException('Объект выходит за границы карты.');
            }
            $clean = [
                'key' => $key,
                'type' => $object['type'],
                'x' => $x,
                'y' => $y,
                'width' => $width,
                'height' => $height,
            ];
            if ($isTable) {
                $id = $object['tableId'] ?? null;
                if ($id !== null && (!is_int($id) || $id <= 0)) {
                    throw new \InvalidArgumentException('Некорректный ID стола.');
                }
                $name = trim((string)($object['name'] ?? ''));
                $capacity = $object['capacity'] ?? null;
                if ($name === '' || strlen($name) > 255 || preg_match('/[<>]/', $name)
                    || !is_int($capacity) || $capacity < 1 || $capacity > 100
                    || !is_bool($object['active'] ?? null)) {
                    throw new \InvalidArgumentException('Укажите название и вместимость стола.');
                }
                $clean += [
                    'tableId' => $id === null ? null : (int)$id,
                    'name' => $name,
                    'capacity' => (int)$capacity,
                    'active' => ($object['active'] ?? true) === true,
                ];
            }
            $objects[] = $clean;
        }

        return ['version' => self::VERSION, 'objects' => $objects];
    }

    public static function encode(array $document): string
    {
        return Json::encode(self::validate($document));
    }
}
