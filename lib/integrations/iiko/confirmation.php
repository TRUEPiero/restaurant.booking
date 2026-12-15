<?php

namespace Restaurant\Booking\Iiko;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\BookingConflictException;
use Restaurant\Booking\BookingFailure;
use Restaurant\Booking\Repo\IikoLinkTable as Link;
use Restaurant\Booking\Repo\IikoOrganizationTable as Organization;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Visit;

final class Confirmation
{
    public const LOCAL = 'local';
    public const MANAGER = 'manager';
    public const POS = 'pos';

    public static function mode(int $hallId, array $tableIds, bool $refresh = false): string
    {
        if (!$hallId || !$tableIds) {
            return self::LOCAL;
        }
        $routes = Json::decode(Option::get('restaurant.booking', 'iiko_public', '{}'));
        $route = $routes[$hallId] ?? null;
        if (!$route) {
            return self::LOCAL;
        }
        $unmapped = array_diff(array_map('intval', $tableIds), $route['tables']);
        if (count($unmapped) === count($tableIds)) {
            return self::LOCAL;
        }
        $org = Organization::getById($route['organization'])->fetch();
        if (!$org || $org['ACTIVE'] !== 'Y') {
            return self::LOCAL;
        }
        $policy = Policy::effective(Settings::defaults(), Json::decode($org['RULES']));
        if ($policy['receive'] !== 'off' && (!$org['LAST_SYNC']
            || $org['LAST_SYNC']->getTimestamp() < time() - 60 * (int)$policy['freshness'])) {
            if ($refresh && ($policy['confirmation'] === self::POS || $policy['failure'] === 'block')) {
                Workload::run((int)$org['ID']);
                return self::mode($hallId, $tableIds);
            }
            if ($policy['failure'] === 'block') {
                throw new BookingConflictException(BookingFailure::BOOKING_BUSY, 'IIKO_STALE');
            }
            return self::MANAGER;
        }
        return $unmapped ? self::MANAGER : $policy['confirmation'];
    }

    public static function status(int $id): string
    {
        $visit = Visit::getList(['select' => ['STATUS'], 'filter' => ['=ID' => $id]])->fetch();
        if (!$visit || (int)$visit['STATUS'] === Visit::STATUS_CANCELED) {
            return Outbound::REJECTED;
        }
        $link = Link::getList([
            'select' => ['STATE', 'SENT_REVISION', 'TARGET_REVISION'], 'filter' => ['=RESERVATION_ID' => $id],
        ])->fetch();
        if ($link && $link['STATE'] === Outbound::CONFIRMED && (int)$link['SENT_REVISION'] === (int)$link['TARGET_REVISION']) {
            return Outbound::CONFIRMED;
        }
        return $link && in_array($link['STATE'], [Queue::CONFLICT, Outbound::LOCAL], true)
            ? self::MANAGER : Outbound::WAITING;
    }
}
