<?php

namespace Restaurant\Booking\Iiko;

use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\Repo\IikoEventTable as Event;
use Restaurant\Booking\Repo\IikoOrganizationTable as Organization;
use Restaurant\Booking\Repo\IikoProfileTable as Profile;
use RuntimeException;
use Throwable;

final class Webhook
{
    private const MODULE = 'restaurant.booking';
    public const MAX_BYTES = 1048576;
    private const UUID = '/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD';

    public static function receive(int $id, string $authorization, string $body): int
    {
        if ($id < 1 || $authorization === '') {
            return 403;
        }
        if (strlen($body) > self::MAX_BYTES) {
            return 413;
        }
        $token = Subscription::token($id);
        if ($token === '' || !hash_equals($token, $authorization)) {
            return 403;
        }
        $org = Organization::getById($id)->fetch();
        $profile = $org ? Profile::getById($org['PROFILE_ID'])->fetch() : null;
        if (!$org || $org['ACTIVE'] !== 'Y' || !$profile || $profile['ACTIVE'] !== 'Y') {
            return 403;
        }
        $policy = Policy::effective(Settings::defaults(), Json::decode($org['RULES']));
        if ($policy['webhooks'] !== 'Y' || $policy['receive'] === 'off') {
            return 403;
        }
        $batch = json_decode($body, true, 48);
        if (!is_array($batch) || !$batch || count($batch) > 500 || array_keys($batch) !== range(0, count($batch) - 1)) {
            return 400;
        }
        $events = self::normalize($batch, $org['EXTERNAL_ID']);
        if (!$events) {
            return 400;
        }
        self::store($id, $events);
        return 200;
    }

    public static function normalize(array $batch, string $organization): array
    {
        $events = [];
        foreach ($batch as $event) {
            $info = $event['eventInfo'] ?? [];
            if (($event['organizationId'] ?? null) !== $organization
                || ($info['organizationId'] ?? null) !== $organization
                || !in_array($event['eventType'] ?? null, ['ReserveUpdate', 'ReserveError'], true)
                || !is_string($info['id'] ?? null) || !preg_match(self::UUID, $info['id'])
                || !is_string($event['correlationId'] ?? null) || !preg_match(self::UUID, $event['correlationId'])
                || !is_string($event['eventTime'] ?? null)
                || !preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{3}$/D', $event['eventTime'])) {
                return [];
            }
            // Событие инициирует чтение актуального состояния. Контакты и тело запроса не сохраняем.
            $item = [
                'type' => $event['eventType'], 'id' => $info['id'],
                'time' => $event['eventTime'], 'command' => $event['correlationId'],
            ];
            $events[hash('sha256', $organization . Json::encode($item))] = $item;
        }
        return $events;
    }

    private static function store(int $id, array $events): void
    {
        $db = Application::getConnection();
        $lock = 'rb_iiko_inbox_' . $id;
        if (!$db->lock($lock, 0)) {
            throw new RuntimeException('IIKO_INBOX_BUSY');
        }
        try {
            $seen = Event::getList([
                'select' => ['EVENT_HASH'],
                'filter' => ['=ORGANIZATION_ID' => $id, '@EVENT_HASH' => array_keys($events)],
            ]);
            while ($row = $seen->fetch()) {
                unset($events[$row['EVENT_HASH']]);
            }
            if (!$events) {
                return;
            }
            $rows = [];
            foreach ($events as $hash => $event) {
                $rows[] = [
                    'ORGANIZATION_ID' => $id, 'EVENT_HASH' => $hash, 'STATE' => 'pending',
                    'PAYLOAD' => Vault::seal($hash, $event), 'CREATED_AT' => new DateTime(),
                    'EXPIRES_AT' => DateTime::createFromTimestamp(time() + 86400),
                ];
            }
            $db->startTransaction();
            try {
                if (!Event::addMulti($rows, true)->isSuccess()) {
                    throw new RuntimeException('IIKO_INBOX_WRITE');
                }
                $db->commitTransaction();
            } catch (Throwable $error) {
                $db->rollbackTransaction();
                throw $error;
            }
        } finally {
            $db->unlock($lock);
        }
    }

    public static function pending(int $id): array
    {
        $rows = Event::getList([
            'select' => ['ID', 'EVENT_HASH', 'PAYLOAD'],
            'filter' => ['=ORGANIZATION_ID' => $id, '=STATE' => 'pending', '>EXPIRES_AT' => new DateTime()],
            'order' => ['ID' => 'ASC'], 'limit' => 100,
        ]);
        $pending = [];
        while ($row = $rows->fetch()) {
            $pending[$row['ID']] = Vault::open($row['EVENT_HASH'], $row['PAYLOAD']);
        }
        return $pending;
    }

    public static function acknowledge(array $ids): void
    {
        if ($ids && !Event::updateMulti($ids, ['STATE' => 'processed', 'PAYLOAD' => null], true)->isSuccess()) {
            throw new RuntimeException('IIKO_INBOX_ACK');
        }
    }

    public static function purge(): void
    {
        $rows = Event::getList([
            'select' => ['ID'], 'filter' => ['<=EXPIRES_AT' => new DateTime()], 'limit' => 500,
        ]);
        while ($row = $rows->fetch()) {
            if (!Event::delete($row['ID'])->isSuccess()) {
                throw new RuntimeException('IIKO_INBOX_CLEANUP');
            }
        }
    }
}
