<?php
namespace Restaurant\Booking;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\HallVersionTable;
use Restaurant\Booking\Repo\HallMediaTable;
use Restaurant\Booking\Repo\TableRepositoryTable;
use Restaurant\Booking\Repo\TableProfileTable;
use Restaurant\Booking\Repo\TableFeatureTable;
use Restaurant\Booking\Repo\ZoneTable;

Loc::loadMessages(__FILE__);

final class HallLayouts
{
    private int $id;
    private array $hall;
    private array $input;
    private array $map;
    private array $tableCodes = [];
    private array $rows = [];

    public function __construct(int $id, array $input)
    {
        $this->id = $id;
        $this->input = $input;
        $this->hall = $id ? (HallRepositoryTable::getById($id)->fetch() ?: []) : [];
        if ($id && !$this->hall) {
            throw new \DomainException(Loc::getMessage('RB_LAYOUT_CHANGED'));
        }
        $this->map = $this->readSource();
    }

    private function readSource(): array
    {
        $source = (string)($this->input['source'] ?? '');
        if ($this->input['layoutAction'] === 'version' || $source === 'copy') {
            return HallMap::decode((string)($this->hall['MAP'] ?? ''));
        }
        if ($source === 'main' || $source === 'garden') {
            return HallMap::decode(self::starter($source === 'main' ? 'starter-hall.json' : 'starter-garden-hall.json'));
        }
        $version = HallVersionTable::getList([
            'select' => ['MAP'], 'filter' => ['=HALL_ID' => $this->id, '=ID' => (int)$source],
        ])->fetch();
        if (!$this->id || !$version || $this->isNew()) {
            throw new \DomainException(Loc::getMessage('RB_LAYOUT_CHANGED'));
        }
        return HallMap::decode($version['MAP']);
    }

    public function sourceId(): int
    {
        return $this->id;
    }

    public function isCopy(): bool
    {
        return ($this->input['source'] ?? '') === 'copy';
    }

    public function isNew(): bool
    {
        return !$this->id || $this->isCopy() || ($this->input['create'] ?? '') === 'Y';
    }

    private function name(): string
    {
        $name = trim((string)($this->input['label'] ?? ''));
        if ($name === '' || mb_strlen($name) > 255) {
            throw new \DomainException(Loc::getMessage('RB_LAYOUT_NAME_REQUIRED'));
        }
        return $name;
    }

    public function fields(): array
    {
        if (!$this->isNew()) {
            return $this->hall;
        }
        return ['NAME' => $this->name(), 'CODE' => 'hall-' . bin2hex(random_bytes(12)), 'ACTIVE' => 'N'];
    }

    public function saveVersion(int $author): array
    {
        $id = self::insert(HallVersionTable::class, [
            'HALL_ID' => $this->id, 'NAME' => $this->name(), 'CREATED_AT' => new DateTime(),
            'AUTHOR_ID' => $author, 'MAP' => $this->hall['MAP'],
        ]);
        return ['id' => $id];
    }

    public function preview(): array
    {
        $old = !empty($this->hall['MAP']) ? HallMap::decode($this->hall['MAP']) : [];
        $before = $this->isNew() ? [] : array_column(HallMap::tables($old), 'NAME', 'ID');
        if ($this->id) {
            $this->rows = array_column(TableRepositoryTable::getList([
                'select' => ['ID', 'CODE', 'ACTIVE', 'NAME', 'CAPACITY'],
                'filter' => ['=HALL_ID' => $this->id], 'order' => ['ID' => 'ASC'],
            ])->fetchAll(), null, 'ID');
        }
        $added = [];
        $removed = $before;
        $disabled = [];
        $tables = HallMap::tables($this->map);
        $missing = array_filter(array_diff(array_column($tables, 'ID'), array_keys($this->rows)));
        if ($missing && TableRepositoryTable::getCount(['@ID' => array_values($missing)])) {
            throw new \DomainException(Loc::getMessage('RB_LAYOUT_CHANGED'));
        }
        foreach ($tables as $table) {
            $id = $table['ID'];
            if ($this->isNew() || !$id || !isset($before[$id])) {
                $added[] = $table['NAME'];
            }
            if ($id && !$this->isNew()) {
                unset($removed[$id]);
                if ($table['ACTIVE'] === 'N') {
                    $disabled[] = $id;
                }
            }
        }
        $affected = array_values(array_filter(array_merge(array_keys($removed), $disabled),
            fn($id) => ($this->rows[$id]['ACTIVE'] ?? '') === 'Y'));
        $visits = PlacementService::affectedVisits(0, $affected);
        $stamp = hash_hmac('sha256', serialize([
            $this->hall, $this->rows, $this->map, $this->input['source'], $this->isNew(), $visits,
        ]), bitrix_sessid());
        $display = $this->map;
        HallMedia::decorate($display);
        $background = (int)($display['attrs']['background']['imageId'] ?? 0);
        return [
            'stamp' => $stamp, 'map' => $display, 'url' => $background ? \CFile::GetPath($background) : '',
            'added' => $added, 'removed' => array_values($removed), 'visits' => $visits,
            'transitions' => $this->isNew() ? [] : array_keys(HallMap::transitions($old)),
            'targets' => $this->isCopy() ? [] : array_keys(HallMap::transitions($display)),
            'confirmation' => PlacementService::confirmationFor(0, $affected, $visits),
        ];
    }

    public function materialize(): string
    {
        $map = $this->map;
        $groups = [];
        foreach ($map['children'] as &$layer) {
            $nodes = [];
            foreach ($layer['children'] ?? [] as $node) {
                $attrs = $node['attrs'];
                $type = $attrs['objectType'] ?? '';
                if ($this->isCopy() && $type === 'transition') {
                    continue;
                }
                $id = (int)($attrs['tableId'] ?? 0);
                if ($this->isNew() || (($type === 'table' || $id) && (!$id || !isset($this->rows[$id])))) {
                    $attrs['uuid'] = bin2hex(random_bytes(16));
                    if ($type === 'table' || $id) {
                        $attrs['tableId'] = 0;
                        if ($id) {
                            $this->tableCodes[$id] = $attrs['uuid'];
                        }
                    }
                    if (!empty($attrs['groupId'])) {
                        $attrs['groupId'] = $groups[$attrs['groupId']] ??= bin2hex(random_bytes(12));
                    }
                }
                $node['attrs'] = $attrs;
                $nodes[] = $node;
            }
            $layer['children'] = $nodes;
        }
        unset($layer);
        return Json::encode($map);
    }

    private static function insert(string $model, array $fields): int
    {
        unset($fields['ID']);
        $result = $model::add($fields);
        if (!$result->isSuccess()) {
            throw new \RuntimeException('LAYOUT_WRITE_FAILED');
        }
        return (int)$result->getId();
    }

    public function copyProfiles(int $target, array $map): void
    {
        $tables = HallMap::tables($map);
        $ids = [];
        foreach ($this->tableCodes as $old => $code) {
            $ids[$old] = $tables[$code]['ID'];
        }
        $zones = [];
        $filter = ['=HALL_ID' => $this->id];
        $rows = ZoneTable::getList(['filter' => $filter]);
        while ($row = $rows->fetch()) {
            $zones[$row['ID']] = self::insert(ZoneTable::class, ['HALL_ID' => $target, 'NAME' => $row['NAME']]);
        }
        if ($ids) {
            foreach ([TableFeatureTable::class, TableProfileTable::class] as $model) {
                $rows = $model::getList(['filter' => ['@TABLE_ID' => array_keys($ids)]]);
                while ($row = $rows->fetch()) {
                    $row['TABLE_ID'] = $ids[$row['TABLE_ID']];
                    if (isset($row['ZONE_ID'])) {
                        $row['ZONE_ID'] = $zones[$row['ZONE_ID']] ?? 0;
                    }
                    self::insert($model, $row);
                }
            }
        }
        $rows = HallMediaTable::getList(['filter' => $filter]);
        while ($row = $rows->fetch()) {
            if ($row['TABLE_ID'] && !isset($ids[$row['TABLE_ID']])) {
                continue;
            }
            $row['HALL_ID'] = $target;
            $row['TABLE_ID'] = $ids[$row['TABLE_ID']] ?? 0;
            $row['ZONE_ID'] = $zones[$row['ZONE_ID']] ?? 0;
            self::insert(HallMediaTable::class, $row);
        }
    }

    public static function starter(string $fileName): string
    {
        if (!in_array($fileName, ['starter-hall.json', 'starter-garden-hall.json'], true)) {
            throw new \InvalidArgumentException('UNKNOWN_LAYOUT');
        }
        IncludeModuleLangFile(dirname(__DIR__, 2) . '/install/index.php');
        $map = file_get_contents(dirname(__DIR__, 2) . '/install/seed/' . $fileName);
        if ($map === false) {
            throw new \RuntimeException(GetMessage('RB_SEED_MAP_READ_FAILED'));
        }

        $labels = [
            '@MAIN_HALL_LABEL@' => GetMessage('RB_SEED_MAIN_HALL_LABEL'),
            '@GARDEN_HALL_LABEL@' => GetMessage('RB_SEED_GARDEN_HALL_LABEL'),
            '@LOUNGE_LABEL@' => GetMessage('RB_SEED_LOUNGE_LABEL'),
        ];
        for ($number = 1; $number <= 10; $number++) {
            $labels['@TABLE_' . $number . '@'] = GetMessage('RB_SEED_TABLE', ['#NUMBER#' => $number]);
        }
        $replacements = [];
        foreach ($labels as $token => $label) {
            $replacements['"' . $token . '"'] = \Bitrix\Main\Web\Json::encode($label, JSON_UNESCAPED_UNICODE);
        }

        return strtr($map, $replacements);
    }
}
