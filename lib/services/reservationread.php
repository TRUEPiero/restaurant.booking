<?php

namespace Restaurant\Booking;

use Bitrix\Main\Entity;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime as BitrixDateTime;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\ReservationRepositoryTable;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable;

Loc::loadMessages(__DIR__ . '/adminreservationread.php');

final class ReservationReadService
{
    private const PAGE_SIZE = 25;

    public function __construct(private int $restaurantId = 0, private ?array $allowed = null, private bool $withCrm = true)
    {
    }

    public function restaurantId(): int
    {
        return $this->restaurantId;
    }

    public function scope(): array
    {
        if ($this->restaurantId) {
            return ['=RESTAURANT_ID' => $this->restaurantId];
        }
        return $this->allowed === null ? [] : ['@RESTAURANT_ID' => $this->allowed ?: [0]];
    }


    private static function date(string $value): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_INVALID_DATE'));
        }
        return $date;
    }

    public static function bitrixDate(\DateTimeImmutable $date): BitrixDateTime
    {
        return BitrixDateTime::createFromTimestamp($date->getTimestamp());
    }

    public function halls(): array
    {
        $rows = HallRepositoryTable::getList([
            'select' => ['ID', 'NAME', 'RESTAURANT_ID'],
            'filter' => $this->scope() + ['=ACTIVE' => 'Y'],
            'order' => ['NAME' => 'ASC'],
        ]);
        $restaurants = $this->restaurantId ? [] : RestaurantService::list();
        $halls = [];
        while ($row = $rows->fetch()) {
            $prefix = count($restaurants) > 1 ? $restaurants[$row['RESTAURANT_ID']]['LABEL'] . ' / ' : '';
            $halls[] = ['restaurantId' => (int)$row['RESTAURANT_ID'], 'id' => (int)$row['ID'], 'name' => $prefix . $row['NAME']];
        }
        return $halls;
    }

    public function listing(array $input): array
    {
        $filter = $this->scope();
        $runtime = [];
        $search = trim((string)($input['search'] ?? ''));
        if (mb_strlen($search) > 100) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_SEARCH_TOO_LONG'));
        }
        if ($search !== '') {
            $filter[] = ctype_digit($search)
                ? ['LOGIC' => 'OR', '=ID' => (int)$search, '%CONTACT_NAME' => $search, '%CONTACT_PHONE' => $search]
                : ['LOGIC' => 'OR', '%CONTACT_NAME' => $search, '%CONTACT_PHONE' => $search];
        }
        $from = (string)($input['from'] ?? '');
        $to = (string)($input['to'] ?? '');
        if ($from !== '') {
            $filter['>=START_AT'] = self::bitrixDate(self::date($from));
        }
        if ($to !== '') {
            $filter['<START_AT'] = self::bitrixDate(self::date($to)->modify('+1 day'));
        }
        if ($from !== '' && $to !== '' && $from > $to) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_DATE_ORDER'));
        }
        $hall = (string)($input['hall'] ?? '');
        if ($hall === 'none') {
            $filter['=HALL_ID'] = null;
        } elseif ($hall !== '') {
            $filter['=HALL_ID'] = ReservationValidator::positiveId($hall);
        }
        $status = (string)($input['status'] ?? '');
        $statusGroup = (string)($input['statusGroup'] ?? '');
        if ($statusGroup !== '') {
            if ($status !== '' || !in_array($statusGroup, ['guests', 'active'], true)) {
                throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_INVALID_STATUS_GROUP'));
            }
            $filter['@STATUS'] = $statusGroup === 'guests'
                ? ReservationStatus::GUEST_STATUSES
                : ReservationRepositoryTable::OCCUPYING_STATUSES;
        }
        if ($status !== '') {
            if (!isset(ReservationStatus::getStatuses()[(int)$status]) || !ctype_digit($status)) {
                throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_INVALID_STATUS'));
            }
            $filter['=STATUS'] = (int)$status;
        }
        if (($input['unassigned'] ?? '') === 'Y') {
            $runtime[] = new Entity\ReferenceField(
                'ASSIGNMENT', ReservationTableRepositoryTable::class,
                ['=this.ID' => 'ref.RESERVATION_ID'], ['join_type' => 'left']
            );
            $filter['=ASSIGNMENT.TABLE_ID'] = null;
        }
        $sort = (string)($input['sort'] ?? 'START_AT');
        if (!in_array($sort, ['START_AT', 'CREATED_AT'], true)) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_INVALID_SORT'));
        }
        $direction = strtoupper((string)($input['direction'] ?? 'DESC'));
        if (!in_array($direction, ['ASC', 'DESC'], true)) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_INVALID_SORT_ORDER'));
        }
        $page = (string)($input['page'] ?? '1');
        if (!ctype_digit($page) || (int)$page < 1 || (int)$page > 100000) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_INVALID_PAGE'));
        }
        $page = (int)$page;
        $total = ReservationRepositoryTable::countMatching($filter, $runtime);
        $rows = ReservationRepositoryTable::getList([
            'filter' => $filter,
            'runtime' => $runtime,
            'select' => self::selectFields(),
            'order' => [$sort => $direction, 'ID' => 'DESC'],
            'limit' => self::PAGE_SIZE,
            'offset' => ($page - 1) * self::PAGE_SIZE,
        ]);
        $items = [];
        while ($row = $rows->fetch()) {
            $items[] = self::formatRow($row);
        }
        self::attachTables($items);
        $this->attachCrm($items);
        return ['items' => $items, 'total' => (int)$total, 'page' => $page, 'pageSize' => self::PAGE_SIZE];
    }

    private static function selectFields(): array
    {
        return [
            'ID', 'RESTAURANT_ID', 'USER_ID', 'HALL_ID',
            'ADDRESS' => 'RESTAURANT.ADDRESS', 'RESTAURANT_NAME' => 'RESTAURANT.NAME', 'CONTACT_NAME', 'CONTACT_PHONE', 'SOURCE', 'GUEST_COUNT',
            'START_AT', 'END_AT', 'STATUS', 'COMMENT_TEXT', 'CREATED_AT',
            'HALL_NAME' => 'HALL.NAME', 'USER_LOGIN' => 'USER.LOGIN',
            'USER_NAME' => 'USER.NAME', 'USER_LAST_NAME' => 'USER.LAST_NAME',
        ];
    }

    private static function formatRow(array $row): array
    {
        $status = (int)$row['STATUS'];
        return [
            'restaurantId' => (int)$row['RESTAURANT_ID'],
            'restaurant' => implode(' · ', array_filter([$row['RESTAURANT_NAME'] ?? '', $row['ADDRESS'] ?? ''])),
            'id' => (int)$row['ID'], 'userId' => (int)$row['USER_ID'],
            'userName' => trim((string)$row['USER_NAME'] . ' ' . (string)$row['USER_LAST_NAME']) ?: (string)$row['USER_LOGIN'],
            'hallId' => (int)$row['HALL_ID'], 'hallName' => (string)$row['HALL_NAME'],
            'name' => (string)$row['CONTACT_NAME'], 'phone' => (string)$row['CONTACT_PHONE'],
            'source' => (string)($row['SOURCE'] ?: ReservationRepositoryTable::SOURCE_PUBLIC),
            'guests' => (int)$row['GUEST_COUNT'], 'status' => $status,
            'start' => $row['START_AT']->format('Y-m-d H:i'),
            'end' => $row['END_AT']->format('Y-m-d H:i'),
            'created' => $row['CREATED_AT']->format('Y-m-d H:i'),
            'comment' => (string)$row['COMMENT_TEXT'],
            'transitions' => ReservationStatus::getAllowedTransitions($status),
            'tables' => [],
        ];
    }

    private static function attachTables(array &$items): void
    {
        if (!$items) {
            return;
        }
        $positions = [];
        foreach ($items as $index => $item) {
            $positions[$item['id']] = $index;
        }
        $rows = ReservationTableRepositoryTable::getList([
            'select' => ['RESERVATION_ID', 'TABLE_ID', 'TABLE_NAME' => 'TABLE.NAME'],
            'filter' => ['@RESERVATION_ID' => array_keys($positions)],
            'order' => ['TABLE_ID' => 'ASC'],
        ]);
        while ($row = $rows->fetch()) {
            $items[$positions[(int)$row['RESERVATION_ID']]]['tables'][] = [
                'id' => (int)$row['TABLE_ID'], 'name' => (string)$row['TABLE_NAME'],
            ];
        }
    }

    private function attachCrm(array &$items): void
    {
        if (!$this->withCrm) {
            return;
        }
        $ids = array_column($items, 'id');
        $summaries = CrmSyncService::summaries($ids);
        $amo = class_exists(AmoSync::class) ? AmoSync::summaries($ids) : [];
        foreach ($items as &$item) {
            $item['crm'] = $summaries[$item['id']] ?? ['status' => 'not_required', 'error' => '', 'links' => []];
            $item['integrations'] = ['bitrix24' => $item['crm']];
            if (isset($amo[$item['id']])) {
                $item['integrations']['amocrm'] = $amo[$item['id']];
            }
        }
        unset($item);
    }

    public function detail($id): array
    {
        $row = ReservationRepositoryTable::getList([
            'select' => self::selectFields(),
            'filter' => $this->scope() + ['=ID' => ReservationValidator::positiveId($id)], 'limit' => 1,
        ])->fetch();
        if (!$row) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_ADMIN_READ_RESERVATION_NOT_FOUND'));
        }
        $items = [self::formatRow($row)];
        self::attachTables($items);
        $this->attachCrm($items);
        return $items[0];
    }

    public function dayVisits(array $hallIds, \DateTimeImmutable $moment): array
    {
        $day = $moment->setTime(0, 0);
        $rows = ReservationRepositoryTable::getList([
            'select' => self::selectFields(),
            'filter' => $this->scope() + [
                '<START_AT' => self::bitrixDate($day->modify('+1 day')),
                '>END_AT' => self::bitrixDate($day),
                ['LOGIC' => 'OR', '@HALL_ID' => $hallIds, ['=HALL_ID' => null]],
            ],
            'order' => ['START_AT' => 'ASC', 'ID' => 'ASC'],
        ]);
        $items = [];
        $currentVisits = [];
        while ($row = $rows->fetch()) {
            $item = self::formatRow($row);
            $item['canAssign'] = in_array($item['status'], ReservationRepositoryTable::OCCUPYING_STATUSES, true);
            if ($item['canAssign'] && ReservationAvailabilityService::fromDates($row['START_AT'], $row['END_AT'])->contains($moment)) {
                $currentVisits[$item['id']] = true;
            }
            $items[] = $item;
        }
        self::attachTables($items);

        return ['items' => $items, 'currentVisits' => $currentVisits];
    }
}
