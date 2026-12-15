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

Loc::loadMessages(__FILE__);

class CrmSyncService
{
    private const MAX_ATTEMPTS = 5;
    public const PROVIDER_CODE = CrmSyncRepositoryTable::PROVIDER_BITRIX24;

    public static function deliveryRoute(?array $previous): ?array
    {
        $settings = CrmSettings::get();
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
        return Json::decode($row['SYNC_ROUTES'])[self::PROVIDER_CODE] ?? null;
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
        $settings = CrmSettings::get();
        if ($settings['ENABLED'] !== 'Y') {
            return null;
        }
        $connection = Application::getConnection();
        $lockName = self::lockName($reservationId);
        if (!$connection->lock($lockName, 5)) {
            throw new \RuntimeException('CRM_QUEUE_LOCK_ERROR');
        }
        try {
            $task = CrmSyncRepositoryTable::getList([
                'select' => ['ID', 'STATUS', 'REQUESTED_VERSION', 'MODE', 'PORTAL_ID', 'FIELD_MAP', 'SOURCE_REVISION'],
                'filter' => ['=RESERVATION_ID' => $reservationId, '=PROVIDER' => self::PROVIDER_CODE],
                'limit' => 1,
            ])->fetch();
            $reservation = ReservationRepositoryTable::getById($reservationId)->fetch();
            if (!$reservation) {
                return null;
            }
            $route = self::route($reservation);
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
                    'FIELD_MAP' => self::fieldMap($settings, $task),
                ];
                if ($task['STATUS'] !== CrmSyncRepositoryTable::STATUS_SENDING) {
                    $fields['STATUS'] = CrmSyncRepositoryTable::STATUS_PENDING;
                }
                self::update((int)$task['ID'], $fields);
                return (int)$task['ID'];
            }
            $result = CrmSyncRepositoryTable::add([
                'RESERVATION_ID' => $reservationId,
                'PROVIDER' => self::PROVIDER_CODE,
                'PORTAL_ID' => $settings['PORTAL_ID'],
                'PORTAL_HOST' => (string)parse_url(CrmSettings::webhook(), PHP_URL_HOST),
                'MODE' => $settings['MODE'],
                'RESPONSIBLE_ID' => $settings['RESPONSIBLE_ID'],
                'CATEGORY_ID' => $settings['CATEGORY_ID'],
                'STAGE_ID' => $settings['STAGE_ID'],
                'FIELD_MAP' => self::fieldMap($settings),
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

    private static function fieldMap(array $settings, ?array $task = null): string
    {
        $lead = ($task['MODE'] ?? $settings['MODE']) === CrmSettings::MODE_LEAD;
        $key = $lead ? 'LEAD_FIELD_MAP' : 'FIELD_MAP';
        if ($task && ($task['PORTAL_ID'] !== $settings['PORTAL_ID']
            || !in_array($key, $settings['MAPPED_KEYS'] ?? [], true))) {
            return (string)$task['FIELD_MAP'];
        }
        return Json::encode(['ENTITY' => $lead ? 'lead' : 'deal', 'FIELDS' => $settings[$key]]);
    }

    private static function lockName(int $reservationId): string
    {
        return 'restaurant_booking_crm_' . self::PROVIDER_CODE . '_' . $reservationId;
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

    private static function recoverMissing(): void
    {
        $cursor = (int)Option::get('restaurant.booking', 'crm_recovery_cursor', '0');
        $rows = ReservationRepositoryTable::getList([
            'select' => ['ID', 'SYNC_ROUTES'],
            'filter' => ['>ID' => $cursor, '>SYNC_REVISION' => 0],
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
                'filter' => ['=PROVIDER' => self::PROVIDER_CODE, '@RESERVATION_ID' => array_keys($missing)],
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
                    IntegrationJournal::record($id, self::PROVIDER_CODE, 'recover', $missing[$id], 1, 'CRM_RECOVERY_ERROR');
                    \AddMessage2Log('CRM_RECOVERY_ERROR reservation #' . $id, 'restaurant.booking');
                }
            }
        }
        if ($last !== $cursor) {
            Option::set('restaurant.booking', 'crm_recovery_cursor', (string)$last);
        }
    }

    public static function runAgent(): string
    {
        IntegrationJournal::purge();
        if (Option::get('restaurant.booking', 'iiko_inbox', 'N') === 'Y') {
            try {
                Iiko\Webhook::purge();
            } catch (\Throwable $error) {
                \AddMessage2Log('IIKO_INBOX_CLEANUP', 'restaurant.booking');
            }
        }
        if (Option::get('restaurant.booking', 'iiko_poll', 'N') === 'Y') {
            try {
                Iiko\Workload::run();
            } catch (\Throwable $error) {
                \AddMessage2Log('IIKO_WORKLOAD_ERROR', 'restaurant.booking');
            }
        }
        if (Option::get('restaurant.booking', 'iiko_outbound', 'N') === 'Y') {
            try {
                Iiko\Queue::recover();
                Iiko\Delivery::run();
            } catch (\Throwable $error) {
                \AddMessage2Log('IIKO_RECOVERY_ERROR', 'restaurant.booking');
            }
        }
        $agent = '\\Restaurant\\Booking\\CrmSyncService::runAgent();';
        if (CrmSettings::get()['ENABLED'] !== 'Y') {
            return $agent;
        }
        try {
            self::recoverMissing();
        } catch (\Throwable $error) {
            \AddMessage2Log('CRM_RECOVERY_ERROR', 'restaurant.booking');
        }
        $now = new BitrixDateTime();
        $stale = BitrixDateTime::createFromTimestamp(time() - 600);
        $rows = CrmSyncRepositoryTable::getList([
            'select' => ['ID', 'RESERVATION_ID'],
            'filter' => [
                '=PROVIDER' => self::PROVIDER_CODE,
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
        return $agent;
    }

    public static function retry(int $reservationId): void
    {
        $task = CrmSyncRepositoryTable::getList([
            'select' => ['ID', 'STATUS'],
            'filter' => ['=RESERVATION_ID' => $reservationId, '=PROVIDER' => self::PROVIDER_CODE],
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
            'select' => ['RESERVATION_ID', 'PORTAL_HOST', 'STATUS', 'ERROR_CODE', 'CONTACT_ID', 'DEAL_ID', 'LEAD_ID', 'REQUESTED_VERSION', 'SENT_VERSION'],
            'filter' => ['@RESERVATION_ID' => array_map('intval', $reservationIds), '=PROVIDER' => self::PROVIDER_CODE],
        ]);
        $summaries = [];
        while ($row = $rows->fetch()) {
            $host = (string)$row['PORTAL_HOST'];
            $links = [];
            if (preg_match('/^[a-z0-9][a-z0-9.-]*[a-z0-9]$/', $host)) {
                foreach (['contact' => 'CONTACT_ID', 'deal' => 'DEAL_ID', 'lead' => 'LEAD_ID'] as $type => $field) {
                    if ((int)$row[$field] > 0) {
                        $links[$type] = 'https://' . $host . '/crm/' . $type . '/details/' . (int)$row[$field] . '/';
                    }
                }
            }
            $summaries[(int)$row['RESERVATION_ID']] = [
                'status' => (int)$row['REQUESTED_VERSION'] > (int)$row['SENT_VERSION']
                    && $row['STATUS'] === CrmSyncRepositoryTable::STATUS_SENT
                    ? CrmSyncRepositoryTable::STATUS_PENDING : (string)$row['STATUS'],
                'error' => (string)$row['ERROR_CODE'],
                'links' => $links,
            ];
        }
        return $summaries;
    }

    public static function process(int $id): void
    {
        $connection = Application::getConnection();
        $reference = CrmSyncRepositoryTable::getById($id)->fetch();
        if (!$reference || $reference['PROVIDER'] !== self::PROVIDER_CODE) {
            return;
        }
        $lockName = self::lockName((int)$reference['RESERVATION_ID']);
        if (!$connection->lock($lockName, 0)) {
            return;
        }
        $task = null;
        $webhook = '';
        try {
            $task = CrmSyncRepositoryTable::getById($id)->fetch();
            if (!$task || CrmSettings::get()['ENABLED'] !== 'Y') {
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
            $settings = CrmSettings::get();
            $webhook = CrmSettings::webhook();
            if (empty($task['PORTAL_ID']) || $task['PORTAL_ID'] !== $settings['PORTAL_ID']
                || $task['PORTAL_ID'] !== CrmSettings::portalId($webhook)) {
                self::recordAttempt($task, 'CRM_PORTAL_CHANGED');
                self::update($id, ['STATUS' => CrmSyncRepositoryTable::STATUS_ERROR, 'ERROR_CODE' => 'CRM_PORTAL_CHANGED']);
                return;
            }
            if (!in_array($task['MODE'], [CrmSettings::MODE_CONTACT_DEAL, CrmSettings::MODE_DEAL, CrmSettings::MODE_LEAD], true)
                || (!empty($task['LEAD_ID']) && $task['MODE'] !== CrmSettings::MODE_LEAD)
                || (!empty($task['DEAL_ID']) && $task['MODE'] === CrmSettings::MODE_LEAD)) {
                self::recordAttempt($task, 'CRM_INVALID_MODE');
                self::update($id, ['STATUS' => CrmSyncRepositoryTable::STATUS_ERROR, 'ERROR_CODE' => 'CRM_INVALID_MODE']);
                return;
            }
            $task['FIELD_MAP'] = self::fieldMap($settings, $task);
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
            self::send($task, new CrmClient($webhook));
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
            $terminal = $attempts >= self::MAX_ATTEMPTS || $code === 'CRM_AMBIGUOUS_RESULT';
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
            (int)$task['RESERVATION_ID'], self::PROVIDER_CODE, $operation,
            (int)$task['REQUESTED_VERSION'], (int)$task['ATTEMPTS'] + 1, $error
        );
    }

    private static function send(array $task, CrmClient $client): void
    {
        $reservation = ReservationRepositoryTable::getById((int)$task['RESERVATION_ID'])->fetch();
        if (!$reservation) {
            throw new \RuntimeException('CRM_RESERVATION_MISSING');
        }
        $details = self::reservationDetails($reservation);
        $type = $task['MODE'] === CrmSettings::MODE_LEAD ? 'lead' : 'deal';
        $mapper = new Bitrix24FieldMapper($reservation, $task, $details);
        $updateFields = $mapper->updateFields();
        if ((int)$task[strtoupper($type) . '_ID'] > 0) {
            self::syncEntity($task, $client, $type, [], $updateFields);
            return;
        }
        $contactId = null;
        if ($task['MODE'] === CrmSettings::MODE_CONTACT_DEAL
            && trim((string)$reservation['CONTACT_PHONE']) !== '') {
            $contactId = (int)$task['CONTACT_ID'];
            if ($contactId <= 0) {
                $contactId = self::contact($client, $reservation);
                self::update((int)$task['ID'], ['CONTACT_ID' => $contactId]);
            }
        }
        self::syncEntity($task, $client, $type, $mapper->createFields($contactId), $updateFields);
    }

    private static function reservationDetails(array $reservation): array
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

    private static function contact(CrmClient $client, array $reservation): int
    {
        $phone = preg_replace('/\D+/', '', (string)$reservation['CONTACT_PHONE']);
        $found = $client->call('crm.duplicate.findbycomm', [
            'entity_type' => 'CONTACT', 'type' => 'PHONE', 'values' => [$phone],
        ])['result'];
        $ids = is_array($found) ? ($found['CONTACT'] ?? []) : [];
        if ($ids) {
            return (int)$ids[0];
        }
        $fields = ['PHONE' => [['VALUE' => (string)$reservation['CONTACT_PHONE'], 'VALUE_TYPE' => 'WORK']]];
        if (trim((string)$reservation['CONTACT_NAME']) !== '') {
            $fields['NAME'] = (string)$reservation['CONTACT_NAME'];
        }
        $result = $client->call('crm.contact.add', ['fields' => $fields])['result'];
        if ((int)$result <= 0) {
            throw new \RuntimeException('CRM_CONTACT_ERROR');
        }
        return (int)$result;
    }

    private static function syncEntity(array $task, CrmClient $client, string $type, array $createFields, array $updateFields): void
    {
        $column = strtoupper($type) . '_ID';
        $id = (int)$task[$column];
        if ($id <= 0) {
            $found = $client->call('crm.' . $type . '.list', [
                'filter' => ['=ORIGINATOR_ID' => Bitrix24FieldMapper::ORIGINATOR, '=ORIGIN_ID' => (string)$task['RESERVATION_ID']],
                'select' => ['ID'],
            ])['result'];
            if (!is_array($found) || count($found) > 1) {
                throw new \RuntimeException('CRM_AMBIGUOUS_RESULT');
            }
            if ($found) {
                $id = (int)$found[0]['ID'];
            } else {
                $id = (int)$client->call('crm.' . $type . '.add', ['fields' => $createFields])['result'];
                if ($id <= 0) {
                    throw new \RuntimeException('CRM_ENTITY_ERROR');
                }
                self::update((int)$task['ID'], [$column => $id]);
                return;
            }
            self::update((int)$task['ID'], [$column => $id]);
        }
        if ($id <= 0) {
            throw new \RuntimeException('CRM_ENTITY_ERROR');
        }
        $result = $client->call('crm.' . $type . '.update', ['id' => $id, 'fields' => $updateFields])['result'];
        if ($result !== true && $result !== 1) {
            throw new \RuntimeException('CRM_UPDATE_ERROR');
        }
    }

    private static function update(int $id, array $fields): void
    {
        $result = CrmSyncRepositoryTable::update($id, $fields);
        if (!$result->isSuccess()) {
            throw new \RuntimeException('CRM_STATE_ERROR');
        }
    }
}
