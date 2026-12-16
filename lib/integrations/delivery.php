<?php

namespace Restaurant\Booking;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime as BitrixDateTime;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\Repo\CrmSyncRepositoryTable;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\ReservationRepositoryTable;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable;

Loc::loadMessages(__DIR__ . '/bitrix24/sync.php');

abstract class CrmDelivery
{
    private const MAX_ATTEMPTS = 5;
    abstract protected static function settings(int $restaurantId): array;
    abstract protected static function host(array $settings, int $restaurantId): string;
    abstract protected static function validAccount(array $task, int $restaurantId): bool;
    abstract protected static function validMode(array $task): bool;
    abstract protected static function path(string $type, int $id): string;
    abstract protected static function fieldMap(array $settings, ?array $task = null): string;
    abstract protected static function deliver(array $task, int $restaurantId): void;

    protected static function requiresRoute(): bool
    {
        return false;
    }

    public static function deliveryRoute(?array $previous, int $restaurantId = 1): ?array
    {
        $settings = static::settings($restaurantId);
        if ($settings['ENABLED'] !== 'Y') {
            return null;
        }
        return $previous ?? array_intersect_key($settings, array_flip([
            'PORTAL_ID', 'MODE', 'RESPONSIBLE_ID', 'CATEGORY_ID', 'STAGE_ID',
        ]));
    }

    private static function route(array $row): ?array
    {
        if (empty($row['SYNC_ROUTES'])) {
            return null;
        }
        return Json::decode($row['SYNC_ROUTES'])[static::PROVIDER_CODE] ?? null;
    }

    public static function reservationChanged(int $reservationId): void
    {
        $taskId = self::enqueue($reservationId);
        if ($taskId !== null) {
            self::dispatchAfterResponse($taskId, $reservationId);
        }
    }

    public static function enqueue(int $reservationId): ?int
    {
        $connection = Application::getConnection();
        $lockName = self::lockName($reservationId);
        if (!$connection->lock($lockName, 5)) {
            throw new \RuntimeException('CRM_QUEUE_LOCK_ERROR');
        }
        try {
            $task = CrmSyncRepositoryTable::getList([
                'select' => ['ID', 'STATUS', 'REQUESTED_VERSION', 'MODE', 'PORTAL_ID', 'FIELD_MAP', 'SOURCE_REVISION'],
                'filter' => ['=RESERVATION_ID' => $reservationId, '=PROVIDER' => static::PROVIDER_CODE],
                'limit' => 1,
            ])->fetch();
            $reservation = ReservationRepositoryTable::getById($reservationId)->fetch();
            if (!$reservation) {
                return null;
            }
            $restaurantId = (int)($reservation['RESTAURANT_ID'] ?? 1);
            $settings = static::settings($restaurantId);
            if ($settings['ENABLED'] !== 'Y') {
                return null;
            }
            $route = self::route($reservation);
            if (!$route && static::requiresRoute()) {
                return null;
            }
            $revision = (int)($route['revision'] ?? 0);
            if ($revision && $task && (int)$task['SOURCE_REVISION'] >= $revision) {
                return null;
            }
            if (!$task && $route) {
                if ($route['PORTAL_ID'] !== $settings['PORTAL_ID']) {
                    return null;
                }
                $settings = $route + $settings;
            }
            if ($task) {
                $fields = [
                    'SOURCE_REVISION' => $revision,
                    'REQUESTED_VERSION' => (int)$task['REQUESTED_VERSION'] + 1,
                    'ATTEMPTS' => 0,
                    'ERROR_CODE' => null,
                    'NEXT_ATTEMPT_AT' => new BitrixDateTime(),
                    'FIELD_MAP' => static::fieldMap($settings, $task),
                ];
                if ($task['STATUS'] !== CrmSyncRepositoryTable::STATUS_SENDING) {
                    $fields['STATUS'] = CrmSyncRepositoryTable::STATUS_PENDING;
                }
                self::update((int)$task['ID'], $fields);
                return (int)$task['ID'];
            }
            $result = CrmSyncRepositoryTable::add([
                'RESERVATION_ID' => $reservationId,
                'PROVIDER' => static::PROVIDER_CODE,
                'PORTAL_ID' => $settings['PORTAL_ID'],
                'PORTAL_HOST' => static::host($settings, $restaurantId),
                'MODE' => $settings['MODE'],
                'RESPONSIBLE_ID' => $settings['RESPONSIBLE_ID'],
                'CATEGORY_ID' => $settings['CATEGORY_ID'],
                'STAGE_ID' => $settings['STAGE_ID'],
                'FIELD_MAP' => static::fieldMap($settings),
                'STATUS' => CrmSyncRepositoryTable::STATUS_PENDING,
                'ATTEMPTS' => 0,
                'REQUESTED_VERSION' => 1,
                'SOURCE_REVISION' => $revision,
                'SENT_VERSION' => 0,
                'NEXT_ATTEMPT_AT' => new BitrixDateTime(),
            ]);
            if (!$result->isSuccess()) {
                throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
            }
            return (int)$result->getId();
        } finally {
            $connection->unlock($lockName);
        }
    }

    protected static function lockName(int $reservationId): string
    {
        return 'restaurant_booking_crm_' . static::PROVIDER_CODE . '_' . $reservationId;
    }

    public static function dispatchAfterResponse(int $taskId, int $reservationId): void
    {
        register_shutdown_function(static function () use ($taskId, $reservationId): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }

            try {
                self::process($taskId);
            } catch (\Throwable $error) {
                \AddMessage2Log('CRM_INTERNAL_ERROR reservation #' . $reservationId, 'restaurant.booking');
            }
        });
    }

    private static function recoverMissing(array $enabled): void
    {
        $cursor = (int)Option::get('restaurant.booking', static::CURSOR, '0');
        $rows = ReservationRepositoryTable::getList([
            'select' => ['ID', 'SYNC_ROUTES'],
            'filter' => ['@RESTAURANT_ID' => array_values($enabled), '>ID' => $cursor, '>SYNC_REVISION' => 0],
            'order' => ['ID' => 'ASC'],
            'limit' => 100,
        ]);
        $missing = [];
        $last = 0;
        while ($row = $rows->fetch()) {
            $last = (int)$row['ID'];
            $route = self::route($row);
            if ($route) {
                $missing[$last] = (int)$route['revision'];
            }
        }
        if ($missing) {
            $tasks = CrmSyncRepositoryTable::getList([
                'select' => ['RESERVATION_ID', 'SOURCE_REVISION'],
                'filter' => ['=PROVIDER' => static::PROVIDER_CODE, '@RESERVATION_ID' => array_keys($missing)],
            ]);
            while ($task = $tasks->fetch()) {
                $id = (int)$task['RESERVATION_ID'];
                if ((int)$task['SOURCE_REVISION'] >= ($missing[$id] ?? 0)) {
                    unset($missing[$id]);
                }
            }
            foreach (array_keys($missing) as $id) {
                try {
                    self::enqueue($id);
                } catch (\Throwable $error) {
                    IntegrationJournal::record($id, static::PROVIDER_CODE, 'recover', $missing[$id], 1, 'CRM_RECOVERY_ERROR');
                    \AddMessage2Log('CRM_RECOVERY_ERROR reservation #' . $id, 'restaurant.booking');
                }
            }
        }
        if ($last !== $cursor) {
            Option::set('restaurant.booking', static::CURSOR, (string)$last);
        }
    }

    protected static function processQueue(array $enabled): void
    {
        if (!$enabled) {
            return;
        }
        try {
            self::recoverMissing($enabled);
        } catch (\Throwable $error) {
            \AddMessage2Log('CRM_RECOVERY_ERROR', 'restaurant.booking');
        }
        $now = new BitrixDateTime();
        $stale = BitrixDateTime::createFromTimestamp(time() - 600);
        $rows = CrmSyncRepositoryTable::getList([
            'select' => ['ID', 'RESERVATION_ID'],
            'filter' => [
                '=PROVIDER' => static::PROVIDER_CODE,
                '@RESERVATION.RESTAURANT_ID' => array_values($enabled),
                [
                    'LOGIC' => 'OR',
                    ['=STATUS' => CrmSyncRepositoryTable::STATUS_PENDING, '<=NEXT_ATTEMPT_AT' => $now],
                    ['=STATUS' => CrmSyncRepositoryTable::STATUS_SENDING, '<CLAIMED_AT' => $stale],
                ],
            ],
            'order' => ['ID' => 'ASC'],
            'limit' => 10,
        ]);
        while ($row = $rows->fetch()) {
            try {
                self::process((int)$row['ID']);
            } catch (\Throwable $error) {
                \AddMessage2Log('CRM_INTERNAL_ERROR reservation #' . (int)$row['RESERVATION_ID'], 'restaurant.booking');
            }
        }
    }

    public static function retry(int $reservationId): void
    {
        $task = CrmSyncRepositoryTable::getList([
            'select' => ['ID', 'STATUS'],
            'filter' => ['=RESERVATION_ID' => $reservationId, '=PROVIDER' => static::PROVIDER_CODE],
            'limit' => 1,
        ])->fetch();
        if (!$task || $task['STATUS'] !== CrmSyncRepositoryTable::STATUS_ERROR) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_CRM_SYNC_RETRY_UNAVAILABLE'));
        }
        $result = CrmSyncRepositoryTable::update((int)$task['ID'], [
            'STATUS' => CrmSyncRepositoryTable::STATUS_PENDING,
            'ATTEMPTS' => 0,
            'ERROR_CODE' => null,
            'NEXT_ATTEMPT_AT' => new BitrixDateTime(),
        ]);
        if (!$result->isSuccess()) {
            throw new \RuntimeException(Loc::getMessage('RB_CRM_SYNC_QUEUE_FAILED'));
        }
    }

    public static function summaries(array $reservationIds): array
    {
        if (!$reservationIds) {
            return [];
        }
        $rows = CrmSyncRepositoryTable::getList([
            'select' => ['RESERVATION_ID', 'PORTAL_HOST', 'STATUS', 'ERROR_CODE', 'CONTACT_ID', 'DEAL_ID', 'LEAD_ID', 'DELIVERY_PROGRESS', 'REQUESTED_VERSION', 'SENT_VERSION'],
            'filter' => ['@RESERVATION_ID' => array_map('intval', $reservationIds), '=PROVIDER' => static::PROVIDER_CODE],
        ]);
        $summaries = [];
        while ($row = $rows->fetch()) {
            $host = (string)$row['PORTAL_HOST'];
            $links = [];
            if (preg_match('/^[a-z0-9][a-z0-9.-]*[a-z0-9]$/', $host)) {
                foreach (['contact' => 'CONTACT_ID', 'deal' => 'DEAL_ID', 'lead' => 'LEAD_ID'] as $type => $field) {
                    if ((int)$row[$field] > 0) {
                        $links[$type] = 'https://' . $host . static::path($type, (int)$row[$field]);
                    }
                }
            }
            $progress = Json::decode($row['DELIVERY_PROGRESS'] ?? '{}');
            $summaries[(int)$row['RESERVATION_ID']] = [
                'status' => (int)$row['REQUESTED_VERSION'] > (int)$row['SENT_VERSION']
                    && $row['STATUS'] === CrmSyncRepositoryTable::STATUS_SENT
                    ? CrmSyncRepositoryTable::STATUS_PENDING : (string)$row['STATUS'],
                'error' => (string)$row['ERROR_CODE'],
                'links' => $links,
                'multiple' => !empty($progress['multiple']),
                'pending' => $progress['pending']['type'] ?? '',
            ];
        }
        return $summaries;
    }

    public static function process(int $id): void
    {
        $connection = Application::getConnection();
        $reference = CrmSyncRepositoryTable::getById($id)->fetch();
        if (!$reference || $reference['PROVIDER'] !== static::PROVIDER_CODE) {
            return;
        }
        $lockName = self::lockName((int)$reference['RESERVATION_ID']);
        if (!$connection->lock($lockName, 0)) {
            return;
        }
        $task = null;
        try {
            $task = CrmSyncRepositoryTable::getById($id)->fetch();
            if (!$task) {
                return;
            }
            $owner = ReservationRepositoryTable::getById((int)$task['RESERVATION_ID'])->fetch();
            if (!$owner) {
                return;
            }
            $restaurantId = (int)($owner['RESTAURANT_ID'] ?? 1);
            $settings = static::settings($restaurantId);
            if ($settings['ENABLED'] !== 'Y') {
                return;
            }
            $now = time();
            $isDue = $task['STATUS'] === CrmSyncRepositoryTable::STATUS_PENDING
                && $task['NEXT_ATTEMPT_AT'] !== null && $task['NEXT_ATTEMPT_AT']->getTimestamp() <= $now;
            $isStale = $task['STATUS'] === CrmSyncRepositoryTable::STATUS_SENDING
                && $task['CLAIMED_AT'] !== null && $task['CLAIMED_AT']->getTimestamp() < $now - 600;
            if (!$isDue && !$isStale) {
                return;
            }
            if (empty($task['PORTAL_ID']) || $task['PORTAL_ID'] !== $settings['PORTAL_ID']
                || !static::validAccount($task, $restaurantId)) {
                self::recordAttempt($task, 'CRM_PORTAL_CHANGED');
                self::update($id, ['STATUS' => CrmSyncRepositoryTable::STATUS_ERROR, 'ERROR_CODE' => 'CRM_PORTAL_CHANGED']);
                return;
            }
            if (!static::validMode($task)) {
                self::recordAttempt($task, 'CRM_INVALID_MODE');
                self::update($id, ['STATUS' => CrmSyncRepositoryTable::STATUS_ERROR, 'ERROR_CODE' => 'CRM_INVALID_MODE']);
                return;
            }
            $task['FIELD_MAP'] = static::fieldMap($settings, $task);
            self::update($id, [
                'FIELD_MAP' => $task['FIELD_MAP'],
                'STATUS' => CrmSyncRepositoryTable::STATUS_SENDING,
                'CLAIMED_AT' => new BitrixDateTime(),
                'ATTEMPTS' => (int)$task['ATTEMPTS'] + 1,
            ]);
        } finally {
            $connection->unlock($lockName);
        }

        $error = null;
        try {
            static::deliver($task, $restaurantId);
        } catch (\Throwable $caught) {
            $error = $caught;
        }
        self::recordAttempt($task, $error ? $error->getMessage() : null);

        if (!$connection->lock($lockName, 5)) {
            throw new \RuntimeException('CRM_QUEUE_LOCK_ERROR');
        }
        try {
            $current = CrmSyncRepositoryTable::getById($id)->fetch();
            if (!$current || $current['STATUS'] !== CrmSyncRepositoryTable::STATUS_SENDING) {
                return;
            }
            $claimedVersion = (int)$task['REQUESTED_VERSION'];
            if ((int)$current['REQUESTED_VERSION'] > $claimedVersion) {
                self::update($id, [
                    'STATUS' => CrmSyncRepositoryTable::STATUS_PENDING,
                    'SENT_VERSION' => $error === null ? $claimedVersion : (int)$current['SENT_VERSION'],
                    'ATTEMPTS' => 0,
                    'ERROR_CODE' => null,
                    'NEXT_ATTEMPT_AT' => new BitrixDateTime(),
                    'CLAIMED_AT' => null,
                ]);
                return;
            }
            if ($error === null) {
                self::update($id, [
                    'STATUS' => CrmSyncRepositoryTable::STATUS_SENT,
                    'SENT_VERSION' => $claimedVersion,
                    'ERROR_CODE' => null,
                    'NEXT_ATTEMPT_AT' => null,
                    'CLAIMED_AT' => null,
                ]);
                return;
            }
            $attempts = (int)$current['ATTEMPTS'];
            $code = IntegrationJournal::errorCode($error->getMessage());
            $terminal = $attempts >= self::MAX_ATTEMPTS || in_array($code, ['CRM_AMBIGUOUS_RESULT', 'AMO_PAYMENT_REQUIRED', 'AMO_FORBIDDEN', 'AMO_INVALID', 'AMO_AUTH', 'AMO_MISSING'], true);
            self::update($id, [
                'STATUS' => $terminal ? CrmSyncRepositoryTable::STATUS_ERROR : CrmSyncRepositoryTable::STATUS_PENDING,
                'ERROR_CODE' => $code,
                'NEXT_ATTEMPT_AT' => $terminal ? null : BitrixDateTime::createFromTimestamp(time() + 60 * (2 ** $attempts)),
                'CLAIMED_AT' => null,
            ]);
        } finally {
            $connection->unlock($lockName);
        }
    }

    private static function recordAttempt(array $task, ?string $error): void
    {
        $operation = !empty($task['LEAD_ID']) || !empty($task['DEAL_ID']) ? 'update' : 'create';
        IntegrationJournal::record(
            (int)$task['RESERVATION_ID'], static::PROVIDER_CODE, $operation,
            (int)$task['REQUESTED_VERSION'], (int)$task['ATTEMPTS'] + 1, $error
        );
    }

    protected static function reservationDetails(array $reservation): array
    {
        $hallName = '';
        if ((int)$reservation['HALL_ID'] > 0) {
            $hall = HallRepositoryTable::getById((int)$reservation['HALL_ID'])->fetch();
            $hallName = $hall ? (string)$hall['NAME'] : '';
        }
        $names = [];
        $tables = ReservationTableRepositoryTable::getList([
            'select' => ['TABLE_NAME' => 'TABLE.NAME'],
            'filter' => ['=RESERVATION_ID' => (int)$reservation['ID']],
        ]);
        while ($table = $tables->fetch()) {
            $names[] = (string)$table['TABLE_NAME'];
        }
        return ['HALL' => $hallName, 'TABLES' => implode(', ', $names)];
    }

    protected static function update(int $id, array $fields): void
    {
        $result = CrmSyncRepositoryTable::update($id, $fields);
        if (!$result->isSuccess()) {
            throw new \RuntimeException('CRM_STATE_ERROR');
        }
    }
}
