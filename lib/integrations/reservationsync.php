<?php

namespace Restaurant\Booking;

use Bitrix\Main\Web\Json;

class ReservationSyncService
{
    private const HANDLERS = [
        'amocrm' => [AmoSync::class, 'reservationChanged'],
        'bitrix24' => [CrmSyncService::class, 'reservationChanged'],
    ];

    public static function deliveryFields(array $reservation = []): array
    {
        $routes = empty($reservation['SYNC_ROUTES']) ? [] : Json::decode($reservation['SYNC_ROUTES']);
        $revision = (int)($reservation['SYNC_REVISION'] ?? 0) + 1;
        $changed = false;
        foreach (self::HANDLERS as $provider => [$service]) {
            if (!class_exists($service)) {
                continue;
            }
            try {
                $route = $service::deliveryRoute($routes[$provider] ?? null, (int)($reservation['RESTAURANT_ID'] ?? 1));
            } catch (\Throwable $error) {
                \AddMessage2Log('CRM_STATE_ERROR ' . $provider, 'restaurant.booking');
                continue;
            }
            if ($route !== null) {
                $route['revision'] = $revision;
                $routes[$provider] = $route;
                $changed = true;
            }
        }
        return $changed ? ['SYNC_REVISION' => $revision, 'SYNC_ROUTES' => Json::encode($routes)] : [];
    }

    public static function reservationChanged(int $reservationId): void
    {
        self::notify($reservationId, self::HANDLERS);
    }

    /** @param array<string, callable(int): void> $handlers */
    private static function notify(int $reservationId, array $handlers): void
    {
        foreach ($handlers as $provider => $handler) {
            try {
                if (is_array($handler) && !class_exists($handler[0])) {
                    continue;
                }
                $handler($reservationId);
            } catch (\Throwable $error) {
                IntegrationJournal::record($reservationId, $provider, 'queue', 0, 1, 'CRM_QUEUE_ERROR');
                \AddMessage2Log('CRM_QUEUE_ERROR ' . $provider . ' reservation #' . $reservationId, 'restaurant.booking');
            }
        }
    }
}
