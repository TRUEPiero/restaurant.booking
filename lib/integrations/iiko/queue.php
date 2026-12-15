<?php

namespace Restaurant\Booking\Iiko;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\IntegrationJournal;
use Restaurant\Booking\Repo\IikoLinkTable as Link;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Visit;
use RuntimeException;
use Throwable;

final class Queue
{
    private const MODULE = 'restaurant.booking';
    public const PROVIDER = 'iiko';
    public const PENDING = 'pending';
    public const CONFLICT = 'conflict';

    public static function deliveryRoute(?array $previous, array $visit): ?array
    {
        if (($visit['SOURCE'] ?? '') === Visit::SOURCE_IIKO) {
            return null;
        }
        $routes = Json::decode(Option::get(self::MODULE, 'iiko_routes', '{}'));
        $hall = (int)($visit['HALL_ID'] ?? 0);
        if ($previous) {
            // Отсутствие или смена зала не меняет ресторан уже отправленного резерва.
            return in_array($previous['organization'], array_column($routes, 'organization'), true) ? $previous : null;
        }
        $route = $routes[$hall] ?? null;
        if (!$route || !in_array($visit['SOURCE'] ?? '', $route['sources'], true)
            || !in_array((int)($visit['STATUS'] ?? 0), $route['statuses'], true)) {
            return null;
        }
        return ['organization' => $route['organization'], 'profile' => $route['profile'], 'confirmation' => $visit['CONFIRMATION'] ?? Confirmation::LOCAL];
    }

    public static function reservationChanged(int $reservationId): void
    {
        $db = Application::getConnection();
        $key = 'rb_iiko_link_' . $reservationId;
        if (!$db->lock($key, 3)) {
            throw new RuntimeException('IIKO_QUEUE_BUSY');
        }
        try {
            $row = Visit::getList([
                'select' => ['SYNC_ROUTES'], 'filter' => ['=ID' => $reservationId],
            ])->fetch();
            $route = self::route($row ?: []);
            if (!$route) {
                return;
            }
            $link = Link::getList([
                'select' => ['ID', 'TARGET_REVISION', 'ORGANIZATION_ID', 'STATE', 'COMMAND_ID', 'LEASE_UNTIL'],
                'filter' => ['=RESERVATION_ID' => $reservationId],
            ])->fetch();
            $revision = (int)$route['revision'];
            if ($link && (int)$link['TARGET_REVISION'] >= $revision) {
                return;
            }
            $fields = ['TARGET_REVISION' => $revision];
            if (!$link || (!$link['LEASE_UNTIL'] && !in_array($link['STATE'], [self::CONFLICT, Outbound::WAITING], true))) {
                $fields += ['STATE' => self::PENDING, 'NEXT_RUN' => new DateTime(), 'ATTEMPTS' => 0];
            }
            if ($link && (int)$link['ORGANIZATION_ID'] !== $route['organization']) {
                $fields['STATE'] = self::CONFLICT;
            }
            $result = $link ? Link::update($link['ID'], $fields) : Link::add($fields + [
                'RESERVATION_ID' => $reservationId, 'ORGANIZATION_ID' => $route['organization'], 'SENT_REVISION' => 0,
            ]);
            if (!$result->isSuccess()) {
                throw new RuntimeException('IIKO_QUEUE_ERROR');
            }
        } finally {
            $db->unlock($key);
        }
        if (PHP_SAPI !== 'cli') {
            register_shutdown_function(static function () use ($reservationId) {
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }
                try {
                    Delivery::process($reservationId);
                } catch (Throwable $error) {
                    IntegrationJournal::record($reservationId, self::PROVIDER, 'queue', 0, 1, 'IIKO_QUEUE_ERROR');
                }
            });
        }
    }

    public static function recover(): void
    {
        $cursor = (int)Option::get(self::MODULE, 'iiko_cursor', '0');
        $rows = Visit::getList([
            'select' => ['ID', 'SYNC_ROUTES'], 'filter' => ['>ID' => $cursor, '>SYNC_REVISION' => 0],
            'order' => ['ID' => 'ASC'], 'limit' => 100,
        ]);
        $last = 0;
        $missing = [];
        while ($row = $rows->fetch()) {
            $last = (int)$row['ID'];
            $route = self::route($row);
            if ($route) {
                $missing[$last] = (int)$route['revision'];
            }
        }
        if ($missing) {
            $links = Link::getList([
                'select' => ['RESERVATION_ID', 'TARGET_REVISION'],
                'filter' => ['@RESERVATION_ID' => array_keys($missing)],
            ]);
            while ($link = $links->fetch()) {
                $id = (int)$link['RESERVATION_ID'];
                if ((int)$link['TARGET_REVISION'] >= $missing[$id]) {
                    unset($missing[$id]);
                }
            }
            foreach ($missing as $id => $revision) {
                try {
                    self::reservationChanged($id);
                } catch (Throwable $error) {
                    IntegrationJournal::record($id, self::PROVIDER, 'recover', $revision, 1, 'IIKO_QUEUE_ERROR');
                }
            }
        }
        if ($cursor !== $last) {
            Option::set(self::MODULE, 'iiko_cursor', (string)$last);
        }
    }

    private static function route(array $row): ?array
    {
        return empty($row['SYNC_ROUTES']) ? null : (Json::decode($row['SYNC_ROUTES'])[self::PROVIDER] ?? null);
    }
}
