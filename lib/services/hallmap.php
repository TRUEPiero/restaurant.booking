<?php

namespace Restaurant\Booking;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Json;

Loc::loadMessages(__FILE__);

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
        'groupId', 'locked', 'artId',
        'roomVertices', 'cornerRadii', 'themeId', 'targetHallId',
    ];

    public static function decode(string $json): array
    {
        if (strlen($json) > 1000000) {
            throw new \DomainException(Loc::getMessage('RB_MAP_MAP_TOO_LARGE'));
        }

        try {
            $map = Json::decode($json);
        } catch (\Throwable $exception) {
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_JSON'));
        }

        if (!is_array($map) || ($map['className'] ?? null) !== 'Stage') {
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_FORMAT'));
        }

        $width = $map['attrs']['width'] ?? 0;
        $height = $map['attrs']['height'] ?? 0;
        if (!is_numeric($width) || !is_numeric($height) || $width < 100 || $height < 100 || $width > 5000 || $height > 5000) {
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_DIMENSIONS'));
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
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_TABLE_IDS'));
                }

                $capacity = $attrs['capacity'] ?? 1;
                if (!is_numeric($capacity) || (int)$capacity < 1 || (int)$capacity > 100) {
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_CAPACITY'));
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
            throw new \DomainException(Loc::getMessage('RB_MAP_DUPLICATE_TRANSITION'));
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
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_OBJECT', ['#OBJECT#' => $node['className']]));
        }

        $attrs = $node['attrs'] ?? [];
        if (!is_array($attrs)) {
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_ATTRIBUTES'));
        }
        foreach ($attrs as $name => $value) {
            if (in_array($name, ['groupId', 'locked', 'artId'], true) && (
                $depth !== 2 || empty($attrs['objectType'])
                || ($name === 'locked' && !is_bool($value))
                || ($name === 'groupId' && ($attrs['objectType'] === 'room' || !is_string($value)
                    || !preg_match('/^[a-zA-Z0-9_-]{1,50}$/D', $value)))
                || ($name === 'artId' && ($attrs['objectType'] !== 'table' || !is_int($value) || $value < 1))
            )) {
                throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_ATTRIBUTES'));
            }
            if (!in_array($name, self::ATTRS, true)) {
                throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_OBJECT_PROPERTY', ['#PROPERTY#' => $name]));
            }
            if ((in_array($name, ['background', 'themeId'], true) && $depth !== 0)
                || (in_array($name, ['tableId', 'objectType', 'uuid', 'capacity', 'active', 'variant', 'targetHallId'], true) && $depth !== 2)) {
            throw new \DomainException(Loc::getMessage('RB_MAP_WRONG_LAYER'));
            }
            if (in_array($name, ['x', 'y', 'width', 'height', 'radius', 'radiusX', 'radiusY', 'rotation', 'scaleX', 'scaleY', 'offsetX', 'offsetY'], true)
                && (!is_numeric($value) || abs((float)$value) > 10000 || (in_array($name, ['width', 'height', 'radius', 'radiusX', 'radiusY'], true) && (float)$value <= 0) || (in_array($name, ['scaleX', 'scaleY'], true) && (float)$value == 0))) {
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_POSITION'));
            }
            if (in_array($name, ['strokeWidth', 'cornerRadius', 'fontSize', 'padding', 'letterSpacing'], true)
                && (!is_numeric($value) || (float)$value < 0 || (float)$value > 200)) {
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_STYLE_SIZE'));
            }
            if ($name === 'strokeEnabled' && !is_bool($value)) {
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_STROKE'));
            }
            if ($name === 'opacity' && (!is_numeric($value) || (float)$value < 0 || (float)$value > 1)) {
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_OPACITY'));
            }
            if ($name === 'tension' && (!is_numeric($value) || (float)$value < 0 || (float)$value > 0.4)) {
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_RADIUS'));
            }
            if ($name === 'tableId' && (!is_numeric($value) || (int)$value < 0)) {
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_TABLE_ID'));
            }
            if ($name === 'targetHallId' && (!is_int($value) || $value <= 0 || ($attrs['objectType'] ?? '') !== 'transition')) {
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_TARGET_HALL'));
            }
            if ($name === 'uuid' && (!is_string($value) || !preg_match('/^[a-zA-Z0-9_-]{1,50}$/', $value))) {
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_OBJECT_ID'));
            }
            if (is_string($value) && strlen($value) > 2000) {
            throw new \DomainException(Loc::getMessage('RB_MAP_PROPERTY_TOO_LONG'));
            }
            if ($name === 'objectType' && !in_array($value, self::TYPES, true)) {
            throw new \DomainException(Loc::getMessage('RB_MAP_UNKNOWN_OBJECT_TYPE'));
            }
            if ($name === 'variant' && !in_array($value, self::VARIANTS, true)) {
            throw new \DomainException(Loc::getMessage('RB_MAP_UNKNOWN_OBJECT_VARIANT'));
            }
            if ($name === 'background') {
                self::validateBackground($value);
            }
            if ($name === 'themeId' && !in_array($value, ['quiet-olive', 'warm-amber', 'scandi', 'loft'], true)) {
            throw new \DomainException(Loc::getMessage('RB_MAP_UNKNOWN_THEME'));
            }
            if (in_array($name, ['points', 'dash', 'roomVertices'], true)
                && (!is_array($value)
                    || count($value) > ($name === 'points' && ($attrs['objectType'] ?? '') === 'room' ? 500 : 100)
                    || array_filter($value, function ($number) {
                    return !is_numeric($number) || abs((float)$number) > 10000;
                }))) {
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_LINE'));
            }
            if ($name === 'cornerRadii'
                && (!is_array($value) || count($value) > 50 || array_filter($value, function ($radius) {
                    return !is_numeric($radius) || (float)$radius < 0 || (float)$radius > 100;
                }))) {
                throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_RADIUS'));
            }
            if (is_array($value) && !in_array($name, ['points', 'dash', 'background', 'roomVertices', 'cornerRadii'], true)) {
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_PROPERTY'));
            }
        }
        if (isset($attrs['roomVertices']) !== isset($attrs['cornerRadii'])
            || (isset($attrs['roomVertices'], $attrs['cornerRadii'])
                && (($attrs['objectType'] ?? '') !== 'room'
                || count($attrs['roomVertices']) < 6
                || count($attrs['roomVertices']) % 2 !== 0
                || count($attrs['roomVertices']) / 2 !== count($attrs['cornerRadii'])))) {
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_ROOM_ANGLES'));
        }

        $children = $node['children'] ?? [];
        if (!is_array($children) || ($children && !in_array($node['className'], ['Stage', 'Layer', 'Group'], true))) {
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_STRUCTURE'));
        }
        foreach ($children as $child) {
            if (!is_array($child)) {
                throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_STRUCTURE'));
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
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_BACKGROUND'));
        }
        if (array_diff(array_keys($background), ['kind', 'color', 'imageId', 'presetId'])
            || (($background['kind'] ?? '') === 'theme'
                && !in_array($background['presetId'] ?? '', ['olive-mist', 'warm-sand', 'light-slate'], true))
            || (isset($background['presetId'])
                && !in_array($background['presetId'], ['olive-mist', 'warm-sand', 'light-slate'], true))) {
            throw new \DomainException(Loc::getMessage('RB_MAP_INVALID_BACKGROUND_PROPERTIES'));
        }
    }
}
