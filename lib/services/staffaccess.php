<?php
namespace Restaurant\Booking;

use Bitrix\Main\Application;
use Bitrix\Main\GroupTable;
use Restaurant\Booking\Repo\StaffRoleTable;

final class StaffAccess
{
    public const HOSTESS = 'hostess';
    public const MANAGER = 'manager';
    public const DIRECTOR = 'director';
    public const ADMIN = 'admin';
    public const ROLES = [self::HOSTESS => 1, self::MANAGER => 2, self::DIRECTOR => 3];
    private const EVERYONE = 2;

    private array $levels = [];

    private function __construct(private bool $admin, array $rows)
    {
        foreach ($rows as $row) {
            $id = (int)$row['RESTAURANT_ID'];
            $this->levels[$id] = max($this->levels[$id] ?? 0, self::ROLES[$row['ROLE']] ?? 0);
        }
    }

    public static function current(): self
    {
        global $USER, $APPLICATION;
        if (!$USER || !$USER->IsAuthorized()) {
            return new self(false, []);
        }
        if ($USER->IsAdmin()) {
            return new self(true, []);
        }

        // GetUserGroupEx checks active groups and membership dates on each request.
        $memberships = \CUser::GetUserGroupEx((int)$USER->GetID());
        $groups = [];
        while ($row = $memberships->Fetch()) {
            $groups[] = (int)$row['GROUP_ID'];
        }
        if (!$groups || $APPLICATION->GetGroupRight('restaurant.booking', $groups) <= 'D'
            || !Application::getConnection()->isTableExists(StaffRoleTable::getTableName())) {
            return new self(false, []);
        }
        $groups = array_diff($groups, [self::EVERYONE]);
        return new self(false, $groups ? StaffRoleTable::getList([
            'select' => ['RESTAURANT_ID', 'ROLE'],
            'filter' => ['@GROUP_ID' => array_values($groups)],
        ])->fetchAll() : []);
    }

    public static function requiredRole(string $action): ?string
    {
        return match ($action) {
            'hostess', 'hostess_available', 'manual_create', 'manual_available', 'table_closure_create',
            'assign', 'move', 'status', 'waitlist_create', 'waitlist_close', 'waitlist_reschedule',
            'waitlist_book' => self::HOSTESS,
            'list', 'detail', 'available', 'halls', 'board_occupancy' => self::MANAGER,
            'dashboard', 'analytics', 'analytics_export', 'occupancy' => self::DIRECTOR,
            'crm_retry' => self::ADMIN,
            default => null,
        };
    }

    public function allows(string $role, int $id): bool
    {
        return $id > 0 && ($this->admin || (isset(self::ROLES[$role])
            && ($this->levels[$id] ?? 0) >= self::ROLES[$role]));
    }

    public function has(string $role): bool
    {
        return $this->admin || (isset(self::ROLES[$role]) && $this->levels
            && max($this->levels) >= self::ROLES[$role]);
    }

    public function restaurants(string $role): array
    {
        if (!$this->has($role)) {
            return [];
        }
        return array_filter(RestaurantService::list(), fn($id) => $this->allows($role, $id), ARRAY_FILTER_USE_KEY);
    }

    public function requireBatch(bool $hall, array $ids): void
    {
        $ids = array_unique(array_map('intval', $ids));
        $model = $hall ? Repo\HallRepositoryTable::class : Repo\TableRepositoryTable::class;
        $owner = $hall ? '@RESTAURANT_ID' : '@HALL.RESTAURANT_ID';
        $allowed = array_keys($this->restaurants(self::DIRECTOR));
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !check_bitrix_sessid() || !$allowed
            || !$ids || min($ids) < 1 || (int)$model::getCount(['@ID' => $ids, $owner => $allowed]) !== count($ids)) {
            http_response_code(403);
            exit;
        }
    }

    public static function groups(): array
    {
        return array_column(GroupTable::getList([
            'select' => ['ID', 'NAME'],
            'filter' => ['=ACTIVE' => 'Y', '!=ID' => self::EVERYONE],
            'order' => ['NAME' => 'ASC'],
        ])->fetchAll(), 'NAME', 'ID');
    }

    public static function assignments(int $id): array
    {
        return array_column(StaffRoleTable::getList([
            'select' => ['GROUP_ID', 'ROLE'], 'filter' => ['=RESTAURANT_ID' => $id],
        ])->fetchAll(), 'ROLE', 'GROUP_ID');
    }

    // Called inside the restaurant transaction under the catalog lock.
    public static function replace(int $id, array $submitted): void
    {
        global $USER;
        if (!$USER->IsAdmin()) {
            throw new \RuntimeException('ACCESS_DENIED');
        }
        $groups = self::groups();
        $roles = [];
        foreach ($submitted as $row) {
            $group = $row['group'] ?? null;
            $role = $row['role'] ?? null;
            if (!is_string($group) || !isset($groups[$group]) || isset($roles[$group])
                || !is_string($role) || ($role !== '' && !isset(self::ROLES[$role]))) {
                throw new \RuntimeException('INVALID_ROLE');
            }
            $roles[$group] = $role;
        }
        if (count($roles) !== count($groups)) {
            throw new \RuntimeException('INCOMPLETE_ROLES');
        }
        $existing = self::assignments($id);
        foreach ($existing as $group => $role) {
            if (($roles[$group] ?? '') !== $role) {
                $result = StaffRoleTable::delete(['RESTAURANT_ID' => $id, 'GROUP_ID' => $group]);
                if (!$result->isSuccess()) {
                    throw new \RuntimeException('ROLE_DELETE_FAILED');
                }
            }
        }
        foreach ($roles as $group => $role) {
            if ($role !== '' && ($existing[$group] ?? '') !== $role) {
                $result = StaffRoleTable::add(['RESTAURANT_ID' => $id, 'GROUP_ID' => $group, 'ROLE' => $role]);
                if (!$result->isSuccess()) {
                    throw new \RuntimeException('ROLE_SAVE_FAILED');
                }
            }
        }
    }
}
