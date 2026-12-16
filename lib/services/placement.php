<?php

namespace Restaurant\Booking;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Restaurant\Booking\Repo\HallRepositoryTable as Hall;
use Restaurant\Booking\Repo\TableRepositoryTable as DiningTable;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Visit;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable as Assignment;
use Restaurant\Booking\Repo\TableClosureRepositoryTable as Closure;
use Restaurant\Booking\Repo\WaitlistRepositoryTable as Waitlist;

Loc::loadMessages(__FILE__);

final class PlacementService
{
    private static string $confirmation = '';

    public static function confirmation(): string
    {
        return self::$confirmation;
    }

    public static function locked(callable $operation)
    {
        try {
            $locks = AvailabilityLocks::catalog();
        } catch (BookingConflictException $error) {
            throw new \DomainException(Loc::getMessage('RB_PLACEMENT_BUSY'));
        }
        try {
            return $operation();
        } finally {
            $locks->release();
        }
    }

    public static function confirm(int $hallId, array $tableIds, string $token): void
    {
        $ids = self::affectedVisits($hallId, $tableIds);
        if (!$ids) {
            return;
        }
        $expected = self::confirmationFor($hallId, $tableIds, $ids);
        if (!hash_equals($expected, $token)) {
            self::$confirmation = $expected;
            throw new \DomainException(Loc::getMessage('RB_PLACEMENT_WARNING', ['#COUNT#' => count($ids)]));
        }
    }

    public static function affectedVisits(int $hallId, array $tableIds): array
    {
        if (!$hallId && !$tableIds) {
            return [];
        }
        sort($tableIds, SORT_NUMERIC);
        if ($hallId) {
            $rows = Visit::getList([
                'select' => ['ID'],
                'filter' => ['=HALL_ID' => $hallId, '@STATUS' => Visit::OCCUPYING_STATUSES, '>END_AT' => new DateTime()],
            ]);
            $ids = array_column($rows->fetchAll(), 'ID');
        } else {
            $rows = Assignment::getList([
                'select' => ['RESERVATION_ID'],
                'filter' => ['@TABLE_ID' => $tableIds, '@RESERVATION.STATUS' => Visit::OCCUPYING_STATUSES,
                    '>RESERVATION.END_AT' => new DateTime()],
            ]);
            $ids = array_unique(array_column($rows->fetchAll(), 'RESERVATION_ID'));
        }
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    public static function confirmationFor(int $hallId, array $tableIds, array $ids): string
    {
        sort($tableIds, SORT_NUMERIC);
        return hash_hmac('sha256', serialize([$hallId, $tableIds, $ids]), bitrix_sessid());
    }

    public static function change(bool $hall, int $id, ?array $fields, string $token = '')
    {
        try {
            return self::locked(static function () use ($hall, $id, $fields, $token) {
                $model = $hall ? Hall::class : DiningTable::class;
                $old = $id ? $model::getById($id)->fetch() : null;
                if ($id && !$old) {
                    throw new \DomainException(Loc::getMessage('RB_PLACEMENT_MISSING'));
                }
                if ($fields === null) {
                    self::requireUnused($hall, $id, $old);
                    return $model::delete($id);
                }
                $fields = array_intersect_key($fields, array_flip($hall
                    ? ['ACTIVE', 'NAME', 'CODE']
                    : ['ACTIVE', 'NAME', 'CODE', 'HALL_ID', 'CAPACITY', 'JOIN_IDS']));
                if (!$hall) {
                    $parent = (int)($fields['HALL_ID'] ?? $old['HALL_ID'] ?? 0);
                    if (!$parent || !Hall::getById($parent)->fetch()) {
                        throw new \DomainException(Loc::getMessage('RB_PLACEMENT_MISSING'));
                    }
                    if (isset($fields['JOIN_IDS'])) {
                        $partners = array_unique(array_map('intval', (array)$fields['JOIN_IDS']));
                        sort($partners, SORT_NUMERIC);
                        if ($partners && (!$id || in_array($id, $partners, true)
                            || DiningTable::getCount(['@ID' => $partners, '=HALL_ID' => $parent]) !== count($partners))) {
                            throw new \DomainException(Loc::getMessage('RB_PLACEMENT_MISSING'));
                        }
                        $fields['JOIN_IDS'] = \Bitrix\Main\Web\Json::encode($partners);
                    }
                    if ($old && $parent !== (int)$old['HALL_ID']) {
                        if (RestaurantService::forHall($parent) !== RestaurantService::forHall((int)$old['HALL_ID'])) {
                            throw new \DomainException(Loc::getMessage('RB_PLACEMENT_MISSING'));
                        }
                        self::requireUnused(false, $id, $old);
                    }
                }
                if ($old && $old['ACTIVE'] === 'Y' && ($fields['ACTIVE'] ?? 'Y') === 'N') {
                    self::confirm($hall ? $id : 0, $hall ? [] : [$id], $token);
                }
                return $id ? $model::update($id, $fields) : $model::add($fields);
            });
        } catch (\DomainException $error) {
            $result = new Result();
            $result->addError(new Error($error->getMessage()));
            return $result;
        }
    }

    private static function requireUnused(bool $hall, int $id, array $old): void
    {
        $used = $hall
            ? Visit::getCount(['=HALL_ID' => $id]) || DiningTable::getCount(['=HALL_ID' => $id])
                || Waitlist::getCount(['=HALL_ID' => $id])
            : Assignment::getCount(['=TABLE_ID' => $id]) || Closure::getCount(['=TABLE_ID' => $id])
                || Waitlist::getCount(['=TABLE_ID' => $id]);
        if (!$hall && !$used) {
            $groups = DiningTable::getList(['select' => ['ID', 'JOIN_IDS'], 'filter' => ['=HALL_ID' => $old['HALL_ID']]]);
            while ($row = $groups->fetch()) {
                $partners = json_decode($row['JOIN_IDS'] ?? '[]', true);
                if ($partners && ((int)$row['ID'] === $id || in_array($id, $partners, true))) {
                    $used = true;
                    break;
                }
            }
        }
        if (!$used) {
            $maps = Hall::getList([
                'select' => ['MAP'],
                'filter' => $hall ? [] : ['=ID' => (int)$old['HALL_ID']],
            ]);
            while ($row = $maps->fetch()) {
                if (!$row['MAP']) {
                    continue;
                }
                $map = HallMap::decode($row['MAP']);
                if ($hall ? isset(HallMap::transitions($map)[$id]) : in_array($id, array_column(HallMap::tables($map), 'ID'), true)) {
                    $used = true;
                    break;
                }
            }
        }
        if ($used) {
            throw new \DomainException(Loc::getMessage('RB_PLACEMENT_REFERENCED'));
        }
    }
}
