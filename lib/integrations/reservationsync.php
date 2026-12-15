<?php

namespace Restaurant\Booking;

use Bitrix\Main\Web\Json;
use Bitrix\Main\Config\Option;
use Restaurant\Booking\Iiko\Queue;

class ReservationSyncService
{
    private const HANDLERS = [
        'bitrix24' => [CrmSyncService::class, 'reservationChanged'],
    ];

    private static function handlers(): array
    {
        $handlers = self::HANDLERS;
        if (Option::get('restaurant.booking', 'iiko_outbound', 'N') === 'Y') {
            $handlers[Queue::PROVIDER] = [Queue::class, 'reservationChanged'];
        }
        return $handlers;
    }

    public static function deliveryFields(array $reservation = []): array
    {
        $routes = empty($reservation['SYNC_ROUTES']) ? [] : Json::decode($reservation['SYNC_ROUTES']);
        $revision = (int)($reservation['SYNC_REVISION'] ?? 0) + 1;
        $changed = false;
        foreach (self::handlers() as $provider => [$service]) {
            $route = $service::deliveryRoute($routes[$provider] ?? null, $reservation);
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
        self::notify($reservationId, self::handlers());
    }

    /** @param array<string, callable(int): void> $handlers */
    private static function notify(int $reservationId, array $handlers): void
    {
        foreach ($handlers as $provider => $handler) {
            try {
                $handler($reservationId);
            } catch (\Throwable $error) {
                $code = $provider === 'iiko' ? 'IIKO_QUEUE_ERROR' : 'CRM_QUEUE_ERROR';
                IntegrationJournal::record($reservationId, $provider, 'queue', 0, 1, $code);
                \AddMessage2Log($code . ' ' . $provider . ' reservation #' . $reservationId, 'restaurant.booking');
            }
        }
    }
}
