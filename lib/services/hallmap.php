<?php

namespace Restaurant\Booking;

use Bitrix\Main\Web\Json;

class HallMap
{
    const MAX_OBJECTS = 2000;

    private const CLASSES = ['Stage', 'Layer', 'Group', 'Circle', 'Rect', 'Ellipse', 'Line', 'Text', 'Path'];
    private const TYPES = [
        'table', 'bar', 'stairs', 'partition', 'wall', 'column', 'room', 'door', 'window', 'exit',
        'plant', 'chair', 'armchair', 'sofa', 'corner-sofa', 'bar-stool', 'label', 'hostess', 'speaker', 'transition',
    ];
    private const VARIANTS = [
        'circle', 'square', 'rectangle', 'oval', 'round-4', 'round-6', 'square-dressed',
        'rectangle-dressed', 'oval-dressed', 'banquet', 'chair', 'armchair', 'sofa',
        'corner-sofa', 'bar-stool',
    ];
    private const ATTRS = [
        'x', 'y', 'data', 'width', 'height', 'radius', 'radiusX', 'radiusY', 'rotation',
        'scaleX', 'scaleY', 'offsetX', 'offsetY', 'skewX', 'skewY', 'points', 'fill', 'stroke',
        'strokeWidth', 'cornerRadius', 'opacity', 'visible', 'listening', 'draggable',
        'name', 'uuid', 'tableId', 'objectType', 'variant', 'capacity', 'active',
        'text', 'fontSize', 'fontFamily', 'fontStyle', 'align', 'verticalAlign',
        'padding', 'letterSpacing', 'lineCap', 'lineJoin', 'closed', 'dash', 'tension', 'background',
        'strokeEnabled',
        'roomVertices', 'cornerRadii', 'themeId', 'targetHallId',
    ];

    public static function decode(string $json): array
    {
        if (strlen($json) > 1000000) {
            throw new \DomainException('Карта зала слишком велика.');
        }

        try {
            $map = Json::decode($json);
        } catch (\Throwable $exception) {
            throw new \DomainException('Некорректный JSON карты.');
        }

        if (!is_array($map) || ($map['className'] ?? null) !== 'Stage') {
            throw new \DomainException('Некорректный формат карты.');
        }

        $width = $map['attrs']['width'] ?? 0;
        $height = $map['attrs']['height'] ?? 0;
        if (!is_numeric($width) || !is_numeric($height) || $width < 100 || $height < 100 || $width > 5000 || $height > 5000) {
            throw new \DomainException('Некорректные размеры карты.');
        }

        $count = 0;
        self::validateNode($map, 0, $count);
        return $map;
    }

    public static function tables(array $map): array
    {
        $tables = [];
        foreach ($map['children'] ?? [] as $layer) {
            foreach ($layer['children'] ?? [] as $node) {
                $attrs = $node['attrs'] ?? [];
                if (($attrs['objectType'] ?? '') !== 'table' && !isset($attrs['tableId'])) {
                    continue;
                }

                $uuid = (string)($attrs['uuid'] ?? '');
                $tableId = (int)($attrs['tableId'] ?? 0);
                if ($uuid === '' && $tableId > 0) {
                    $uuid = 'legacy-' . $tableId;
                }
                if ($uuid === '' || strlen($uuid) > 50 || isset($tables[$uuid])) {
                    throw new \DomainException('Идентификаторы столов на карте некорректны.');
                }

                $capacity = $attrs['capacity'] ?? 1;
                if (!is_numeric($capacity) || (int)$capacity < 1 || (int)$capacity > 100) {
                    throw new \DomainException('Вместимость стола должна быть от 1 до 100.');
                }

                $tables[$uuid] = [
                    'ID' => $tableId,
                    'NAME' => trim((string)($attrs['name'] ?? '')),
                    'CAPACITY' => (int)$capacity,
                    'ACTIVE' => ($attrs['active'] ?? true) === false ? 'N' : 'Y',
                ];
            }
        }

        return $tables;
    }

    public static function transitions(array $map): array
    {
        $transitions = [];
        foreach ($map['children'] ?? [] as $layer) {
            foreach ($layer['children'] ?? [] as $node) {
                $attrs = $node['attrs'] ?? [];
                if (($attrs['objectType'] ?? '') !== 'transition') {
                    continue;
                }
                $targetHallId = (int)($attrs['targetHallId'] ?? 0);
                if ($targetHallId <= 0 || isset($transitions[$targetHallId])) {
                    throw new \DomainException('Укажите уникальный целевой зал для каждого перехода.');
                }
                $transitions[$targetHallId] = $attrs;
            }
        }
        return $transitions;
    }

    private static function validateNode(array $node, int $depth, int &$count): void
    {
        $count++;
        if ($count > self::MAX_OBJECTS || $depth > 5 || !in_array($node['className'] ?? '', self::CLASSES, true)) {
            throw new \DomainException('Карта содержит недопустимый объект: ' . $node['className']);
        }

        $attrs = $node['attrs'] ?? [];
        if (!is_array($attrs)) {
            throw new \DomainException('Некорректные свойства объекта карты.');
        }
        foreach ($attrs as $name => $value) {
            if (!in_array($name, self::ATTRS, true)) {
                throw new \DomainException('Недопустимое свойство объекта карты: ' . $name);
            }
            if ((in_array($name, ['background', 'themeId'], true) && $depth !== 0)
                || (in_array($name, ['tableId', 'objectType', 'uuid', 'capacity', 'active', 'variant', 'targetHallId'], true) && $depth !== 2)) {
                throw new \DomainException('Свойство объекта расположено не в том слое.');
            }
            if (in_array($name, ['x', 'y', 'width', 'height', 'radius', 'radiusX', 'radiusY', 'rotation', 'scaleX', 'scaleY', 'offsetX', 'offsetY'], true)
                && (!is_numeric($value) || abs((float)$value) > 10000 || (in_array($name, ['width', 'height', 'radius', 'radiusX', 'radiusY'], true) && (float)$value <= 0) || (in_array($name, ['scaleX', 'scaleY'], true) && (float)$value == 0))) {
                throw new \DomainException('Некорректный размер или положение объекта.');
            }
            if (in_array($name, ['strokeWidth', 'cornerRadius', 'fontSize', 'padding', 'letterSpacing'], true)
                && (!is_numeric($value) || (float)$value < 0 || (float)$value > 200)) {
                throw new \DomainException('Некорректный размер оформления объекта.');
            }
            if ($name === 'strokeEnabled' && !is_bool($value)) {
                throw new \DomainException('Некорректное свойство контура объекта.');
            }
            if ($name === 'opacity' && (!is_numeric($value) || (float)$value < 0 || (float)$value > 1)) {
                throw new \DomainException('Некорректная прозрачность объекта.');
            }
            if ($name === 'tension' && (!is_numeric($value) || (float)$value < 0 || (float)$value > 0.4)) {
                throw new \DomainException('Некорректное скругление контура.');
            }
            if ($name === 'tableId' && (!is_numeric($value) || (int)$value < 0)) {
                throw new \DomainException('Некорректный идентификатор стола.');
            }
            if ($name === 'targetHallId' && (!is_int($value) || $value <= 0 || ($attrs['objectType'] ?? '') !== 'transition')) {
                throw new \DomainException('Некорректный целевой зал перехода.');
            }
            if ($name === 'uuid' && (!is_string($value) || !preg_match('/^[a-zA-Z0-9_-]{1,50}$/', $value))) {
                throw new \DomainException('Некорректный идентификатор объекта.');
            }
            if (is_string($value) && strlen($value) > 2000) {
                throw new \DomainException('Слишком длинное свойство объекта.');
            }
            if ($name === 'objectType' && !in_array($value, self::TYPES, true)) {
                throw new \DomainException('Неизвестный тип объекта карты.');
            }
            if ($name === 'variant' && !in_array($value, self::VARIANTS, true)) {
                throw new \DomainException('Неизвестный вариант объекта карты.');
            }
            if ($name === 'background') {
                self::validateBackground($value);
            }
            if ($name === 'themeId' && !in_array($value, ['quiet-olive', 'warm-amber'], true)) {
                throw new \DomainException('Неизвестная тема карты.');
            }
            if (in_array($name, ['points', 'dash', 'roomVertices'], true)
                && (!is_array($value)
                    || count($value) > ($name === 'points' && ($attrs['objectType'] ?? '') === 'room' ? 500 : 100)
                    || array_filter($value, function ($number) {
                    return !is_numeric($number) || abs((float)$number) > 10000;
                }))) {
                throw new \DomainException('Некорректная линия на карте.');
            }
            if ($name === 'cornerRadii'
                && (!is_array($value) || count($value) > 50 || array_filter($value, function ($radius) {
                    return !is_numeric($radius) || (float)$radius < 0 || (float)$radius > 100;
                }))) {
                throw new \DomainException('Некорректное скругление контура.');
            }
            if (is_array($value) && !in_array($name, ['points', 'dash', 'background', 'roomVertices', 'cornerRadii'], true)) {
                throw new \DomainException('Некорректное свойство объекта карты.');
            }
        }
        if (isset($attrs['roomVertices']) !== isset($attrs['cornerRadii'])
            || (isset($attrs['roomVertices'], $attrs['cornerRadii'])
                && (($attrs['objectType'] ?? '') !== 'room'
                || count($attrs['roomVertices']) < 6
                || count($attrs['roomVertices']) % 2 !== 0
                || count($attrs['roomVertices']) / 2 !== count($attrs['cornerRadii'])))) {
            throw new \DomainException('Некорректные углы зала.');
        }

        $children = $node['children'] ?? [];
        if (!is_array($children) || ($children && !in_array($node['className'], ['Stage', 'Layer', 'Group'], true))) {
            throw new \DomainException('Некорректная структура карты.');
        }
        foreach ($children as $child) {
            if (!is_array($child)) {
                throw new \DomainException('Некорректная структура карты.');
            }
            self::validateNode($child, $depth + 1, $count);
        }
    }

    private static function validateBackground($background): void
    {
        if (!is_array($background)
            || !in_array($background['kind'] ?? '', ['color', 'grid', 'tiles', 'image', 'theme'], true)
            || !preg_match('/^#[0-9a-fA-F]{6}$/', (string)($background['color'] ?? ''))
            || !is_numeric($background['imageId'] ?? 0)
            || (int)$background['imageId'] < 0) {
            throw new \DomainException('Некорректный фон карты.');
        }
        if (array_diff(array_keys($background), ['kind', 'color', 'imageId', 'presetId'])
            || (($background['kind'] ?? '') === 'theme'
                && !in_array($background['presetId'] ?? '', ['olive-mist', 'warm-sand', 'light-slate'], true))
            || (isset($background['presetId'])
                && !in_array($background['presetId'], ['olive-mist', 'warm-sand', 'light-slate'], true))) {
            throw new \DomainException('Некорректные свойства фона.');
        }
    }
}
