<?php

namespace Restaurant\Booking;

use Bitrix\Main\Web\Json;
use Restaurant\Booking\Repo\AmoStorageTable;
use Restaurant\Booking\Repo\CrmSyncRepositoryTable as Queue;
use Restaurant\Booking\Repo\ReservationRepositoryTable;

class AmoSync extends CrmDelivery
{
    public const PROVIDER_CODE = 'amocrm';
    protected const CURSOR = 'amo_recovery_cursor';

    protected static function requiresRoute(): bool
    {
        return true;
    }

    protected static function settings(int $restaurantId): array
    {
        return AmoSettings::get($restaurantId);
    }

    protected static function host(array $settings, int $restaurantId): string
    {
        return $settings['HOST'];
    }

    protected static function validAccount(array $task, int $restaurantId): bool
    {
        return $task['PORTAL_HOST'] === self::settings($restaurantId)['HOST'];
    }

    protected static function validMode(array $task): bool
    {
        return in_array($task['MODE'], AmoSettings::MODES, true);
    }

    protected static function path(string $type, int $id): string
    {
        return ($type === 'contact' ? '/contacts/detail/' : '/leads/detail/') . $id;
    }

    protected static function fieldMap(array $settings, ?array $task = null): string
    {
        return Json::encode($settings['FIELD_MAP']);
    }

    public static function runAgent(): void
    {
        AmoStorageTable::purge();
        $enabled = [];
        $accounts = AmoStorageTable::getList([
            'select' => ['CODE', 'PAYLOAD'], 'filter' => ['=EXPIRES' => 0],
        ]);
        while ($account = $accounts->fetch()) {
            if (!str_starts_with($account['CODE'], 'account:')) {
                continue;
            }
            $id = (int)substr($account['CODE'], strlen('account:'));
            try {
                $row = Json::decode($account['PAYLOAD']);
                if (($row['settings']['ENABLED'] ?? 'N') === 'Y' && empty($row['revoked'])) {
                    AmoConnection::token($id, $row['account']);
                    $enabled[] = $id;
                }
            } catch (\Throwable $error) {
                \AddMessage2Log('AMO_REFRESH_ERROR #' . $id, 'restaurant.booking');
            }
        }
        self::processQueue($enabled);
    }

    protected static function deliver(array $task, int $restaurantId): void
    {
        $reservation = ReservationRepositoryTable::getById((int)$task['RESERVATION_ID'])->fetch();
        if (!$reservation || (int)$reservation['RESTAURANT_ID'] !== $restaurantId) {
            throw new \RuntimeException('CRM_RESERVATION_MISSING');
        }
        $api = new AmoClient($restaurantId, $task['PORTAL_ID'], $task['PORTAL_HOST']);
        $sender = new AmoSender($api, $task);
        $sender->send($reservation, RestaurantService::find($restaurantId), self::reservationDetails($reservation));
    }

    public static function reconcile(int $reservation, int $restaurant, string $answer): void
    {
        $owner = ReservationRepositoryTable::getById($reservation)->fetch();
        if (!$owner || (int)$owner['RESTAURANT_ID'] !== $restaurant) {
            throw new \RuntimeException('AMO_INVALID');
        }
        $task = Queue::getList(['filter' => ['=RESERVATION_ID' => $reservation, '=PROVIDER' => self::PROVIDER_CODE]])->fetch();
        $settings = self::settings($restaurant);
        if (!$task || $task['STATUS'] !== Queue::STATUS_ERROR || $settings['ENABLED'] !== 'Y'
            || $task['PORTAL_ID'] !== $settings['PORTAL_ID'] || !self::validAccount($task, $restaurant)) {
            throw new \RuntimeException('AMO_INVALID');
        }
        $api = new AmoClient($restaurant, $task['PORTAL_ID'], $task['PORTAL_HOST']);
        $sender = new AmoSender($api, $task);
        $fields = $sender->verification($answer);
        $db = \Bitrix\Main\Application::getConnection();
        $lock = self::lockName($reservation);
        if (!$db->lock($lock, 5)) {
            throw new \RuntimeException('CRM_QUEUE_LOCK_ERROR');
        }
        try {
            $current = Queue::getById($task['ID'])->fetch();
            if (!$current || $current['STATUS'] !== Queue::STATUS_ERROR
                || $current['DELIVERY_PROGRESS'] !== $task['DELIVERY_PROGRESS']) {
                throw new \RuntimeException('AMO_STATE');
            }
            if ($fields) {
                self::update($task['ID'], $fields);
            }
            parent::retry($reservation);
        } finally {
            $db->unlock($lock);
        }
    }
}
