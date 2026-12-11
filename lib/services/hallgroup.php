<?php

namespace Restaurant\Booking;

use Bitrix\Main\Web\Json;

class HallGroupService
{
    private const OPENING_HALF_WIDTH = 12;
    private const OPENING_HALF_LENGTH = 36;

    public static function groups(array $halls): array
    {
        $active = [];
        $links = [];
        foreach ($halls as $hall) {
            if (($hall['ACTIVE'] ?? '') !== 'Y') {
                continue;
            }
            $id = (int)$hall['ID'];
            $active[$id] = $hall;
            try {
                $map = Json::decode((string)$hall['MAP']);
                $links[$id] = HallMap::transitions($map);
            } catch (\Throwable $error) {
                $links[$id] = [];
            }
        }
        ksort($active, SORT_NUMERIC);

        $groups = [];
        $visited = [];
        foreach (array_keys($active) as $rootId) {
            if (isset($visited[$rootId])) {
                continue;
            }
            $queue = [$rootId];
            $members = [];
            $visited[$rootId] = true;
            while ($queue) {
                $id = array_shift($queue);
                $members[] = $id;
                foreach ($links[$id] ?? [] as $targetId => $transition) {
                    if (!isset($active[$targetId], $links[$targetId][$id]) || isset($visited[$targetId])) {
                        continue;
                    }
                    $visited[$targetId] = true;
                    $queue[] = $targetId;
                }
                sort($queue, SORT_NUMERIC);
            }
            sort($members, SORT_NUMERIC);
            $groups[] = self::compose($members, $active, $links);
        }
        return $groups;
    }

    private static function compose(array $memberIds, array $halls, array $links): array
    {
        $source = array_map(static function ($id) use ($halls) { return $halls[$id]; }, $memberIds);
        if (count($source) === 1) {
            $hall = $source[0];
            $hall['HALL_IDS'] = $memberIds;
            $hall['HALL_NAMES'] = [$memberIds[0] => $hall['NAME']];
            return $hall;
        }

        $maps = [];
        $bounds = [];
        foreach ($source as $hall) {
            $map = Json::decode((string)$hall['MAP']);
            $hallId = (int)$hall['ID'];
            $maps[$hallId] = $map;
            $bounds[$hallId] = self::roomBounds($map);
        }

        $positions = self::positions($memberIds, $bounds, $links);
        $children = [];
        $tables = [];
        $backgrounds = [];
        $width = 0;
        $height = 0;
        foreach ($source as $hall) {
            $hallId = (int)$hall['ID'];
            $map = $maps[$hallId];
            $position = $positions[$hallId];
            $room = $bounds[$hallId];
            $clipPoints = [];
            foreach (array_chunk($room['points'], 2) as $point) {
                $clipPoints[] = $position['x'] + $point[0];
                $clipPoints[] = $position['y'] + $point[1];
            }
            $roomNodes = [];
            foreach ($map['children'] ?? [] as $layer) {
                foreach ($layer['children'] ?? [] as $node) {
                    if (($node['attrs']['objectType'] ?? '') === 'transition') {
                        continue;
                    }
                    if (($node['attrs']['objectType'] ?? '') === 'table') {
                        $node['attrs']['hallId'] = $hallId;
                    }
                    $roomNodes[] = $node;
                }
            }
            $children[] = ['className' => 'Group', 'attrs' => $position, 'children' => $roomNodes];
            $backgrounds[] = [
                'x' => $position['x'] + $room['left'], 'y' => $position['y'] + $room['top'],
                'width' => $room['right'] - $room['left'], 'height' => $room['bottom'] - $room['top'],
                'background' => $map['attrs']['background'] ?? [],
                'url' => $hall['BACKGROUND_URL'] ?? '',
                'clipPoints' => $clipPoints,
            ];
            foreach ($hall['TABLES'] ?? [] as $table) {
                $table['HALL_ID'] = $hallId;
                $table['HALL_NAME'] = $hall['NAME'];
                $tables[] = $table;
            }
            $width = max($width, $position['x'] + (float)$map['attrs']['width']);
            $height = max($height, $position['y'] + (float)$map['attrs']['height']);
        }

        foreach ($memberIds as $hallId) {
            foreach ($links[$hallId] ?? [] as $targetId => $transition) {
                if ($hallId >= $targetId || !isset($positions[$targetId], $links[$targetId][$hallId])) {
                    continue;
                }
                $children = array_merge($children, self::opening(
                    $hallId, $transition, $positions, $bounds
                ));
            }
        }

        $map = [
            'className' => 'Stage',
            'attrs' => ['width' => $width, 'height' => $height],
            'children' => [['className' => 'Layer', 'attrs' => [], 'children' => $children]],
        ];
        return [
            'ID' => $memberIds[0],
            'NAME' => implode(' / ', array_column($source, 'NAME')),
            'ACTIVE' => 'Y',
            'MAP' => Json::encode($map),
            'TABLES' => $tables,
            'HALL_IDS' => $memberIds,
            'HALL_NAMES' => array_column($source, 'NAME', 'ID'),
            'BACKGROUNDS' => $backgrounds,
            'POSITIONS' => $positions,
        ];
    }

    private static function roomBounds(array $map): array
    {
        foreach ($map['children'] ?? [] as $layer) {
            foreach ($layer['children'] ?? [] as $node) {
                $attrs = $node['attrs'] ?? [];
                if (($attrs['objectType'] ?? '') !== 'room') {
                    continue;
                }
                $points = $attrs['roomVertices'] ?? $attrs['points'] ?? [];
                if (count($points) < 6) {
                    continue;
                }
                $x = (float)($attrs['x'] ?? 0);
                $y = (float)($attrs['y'] ?? 0);
                $xs = [];
                $ys = [];
                $outline = [];
                foreach (array_chunk($points, 2) as $point) {
                    $pointX = $x + (float)$point[0];
                    $pointY = $y + (float)$point[1];
                    $xs[] = $pointX;
                    $ys[] = $pointY;
                    $outline[] = $pointX;
                    $outline[] = $pointY;
                }
                return [
                    'left' => min($xs), 'top' => min($ys),
                    'right' => max($xs), 'bottom' => max($ys),
                    'points' => $outline,
                    'fill' => (string)($attrs['fill'] ?? '#ffffff'),
                    'stroke' => (string)($attrs['stroke'] ?? '#70877c'),
                ];
            }
        }
        return [
            'left' => 0, 'top' => 0,
            'right' => (float)$map['attrs']['width'],
            'bottom' => (float)$map['attrs']['height'],
            'points' => [0, 0, (float)$map['attrs']['width'], 0,
                (float)$map['attrs']['width'], (float)$map['attrs']['height'],
                0, (float)$map['attrs']['height']],
            'fill' => '#ffffff', 'stroke' => '#70877c',
        ];
    }

    private static function side(array $transition, array $room): string
    {
        $x = (float)($transition['x'] ?? 0);
        $y = (float)($transition['y'] ?? 0);
        $distances = [
            'right' => abs($room['right'] - $x),
            'left' => abs($x - $room['left']),
            'bottom' => abs($room['bottom'] - $y),
            'top' => abs($y - $room['top']),
        ];
        asort($distances, SORT_NUMERIC);
        return (string)key($distances);
    }

    private static function positions(array $memberIds, array $bounds, array $links): array
    {
        $positions = [$memberIds[0] => ['x' => 0, 'y' => 0]];
        $queue = [$memberIds[0]];
        while ($queue) {
            $hallId = array_shift($queue);
            foreach ($links[$hallId] ?? [] as $targetId => $transition) {
                if (!isset($bounds[$targetId], $links[$targetId][$hallId]) || isset($positions[$targetId])) {
                    continue;
                }
                $source = $bounds[$hallId];
                $target = $bounds[$targetId];
                $other = $links[$targetId][$hallId];
                $side = self::side($transition, $source);
                $x = $positions[$hallId]['x'];
                $y = $positions[$hallId]['y'];
                if ($side === 'right') {
                    $x += $source['right'] - $target['left'];
                    $y += (float)($transition['y'] ?? 0) - (float)($other['y'] ?? 0);
                } elseif ($side === 'left') {
                    $x += $source['left'] - $target['right'];
                    $y += (float)($transition['y'] ?? 0) - (float)($other['y'] ?? 0);
                } elseif ($side === 'bottom') {
                    $y += $source['bottom'] - $target['top'];
                    $x += (float)($transition['x'] ?? 0) - (float)($other['x'] ?? 0);
                } else {
                    $y += $source['top'] - $target['bottom'];
                    $x += (float)($transition['x'] ?? 0) - (float)($other['x'] ?? 0);
                }
                $positions[$targetId] = ['x' => $x, 'y' => $y];
                $queue[] = $targetId;
            }
        }
        $minX = min(array_column($positions, 'x'));
        $minY = min(array_column($positions, 'y'));
        foreach ($positions as &$position) {
            $position['x'] -= $minX;
            $position['y'] -= $minY;
        }
        unset($position);
        return $positions;
    }

    private static function opening(int $hallId, array $transition, array $positions, array $bounds): array
    {
        $side = self::side($transition, $bounds[$hallId]);
        $source = $bounds[$hallId];
        $vertical = $side === 'left' || $side === 'right';
        $x = $positions[$hallId]['x'] + ($side === 'left' ? $source['left'] : $source['right']);
        $y = $positions[$hallId]['y'] + (float)($transition['y'] ?? 0);
        if (!$vertical) {
            $x = $positions[$hallId]['x'] + (float)($transition['x'] ?? 0);
            $y = $positions[$hallId]['y'] + ($side === 'top' ? $source['top'] : $source['bottom']);
        }
        $halfWidth = self::OPENING_HALF_WIDTH;
        $halfLength = self::OPENING_HALF_LENGTH;
        $rect = $vertical
            ? ['x' => $x - $halfWidth, 'y' => $y - $halfLength,
                'width' => $halfWidth * 2, 'height' => $halfLength * 2]
            : ['x' => $x - $halfLength, 'y' => $y - $halfWidth,
                'width' => $halfLength * 2, 'height' => $halfWidth * 2];
        return [[
            'className' => 'Rect',
            'attrs' => $rect + ['fill' => $source['fill'], 'strokeEnabled' => false, 'listening' => false],
        ]];
    }
}
