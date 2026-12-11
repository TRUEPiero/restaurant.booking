<?php

namespace Restaurant\Booking;

use Bitrix\Main\Application;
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
    private const ORIGINATOR = 'restaurant.booking';
    public const PROVIDER_CODE = CrmSyncRepositoryTable::PROVIDER_BITRIX24;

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
                'select' => ['ID', 'STATUS', 'REQUESTED_VERSION'],
                'filter' => ['=RESERVATION_ID' => $reservationId, '=PROVIDER' => self::PROVIDER_CODE],
                'limit' => 1,
            ])->fetch();
            if ($task) {
                $fields = [
                    'REQUESTED_VERSION' => (int)$task['REQUESTED_VERSION'] + 1,
                    'ATTEMPTS' => 0,
                    'ERROR_CODE' => null,
                    'NEXT_ATTEMPT_AT' => new BitrixDateTime(),
                    'FIELD_MAP' => Json::encode([
                        'ENTITY' => $settings['MODE'] === CrmSettings::MODE_LEAD ? 'lead' : 'deal',
                        'FIELDS' => $settings['MODE'] === CrmSettings::MODE_LEAD
                            ? $settings['LEAD_FIELD_MAP'] : $settings['FIELD_MAP'],
                    ]),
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
                'FIELD_MAP' => Json::encode([
                    'ENTITY' => $settings['MODE'] === CrmSettings::MODE_LEAD ? 'lead' : 'deal',
                    'FIELDS' => $settings['MODE'] === CrmSettings::MODE_LEAD
                        ? $settings['LEAD_FIELD_MAP'] : $settings['FIELD_MAP'],
                ]),
                'STATUS' => CrmSyncRepositoryTable::STATUS_PENDING,
                'ATTEMPTS' => 0,
                'REQUESTED_VERSION' => 1,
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

    public static function runAgent(): string
    {
        $agent = '\\Restaurant\\Booking\\CrmSyncService::runAgent();';
        if (CrmSettings::get()['ENABLED'] !== 'Y') {
            return $agent;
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
            if ($task['PORTAL_ID'] !== $settings['PORTAL_ID']) {
                self::update($id, ['STATUS' => CrmSyncRepositoryTable::STATUS_ERROR, 'ERROR_CODE' => 'CRM_PORTAL_CHANGED']);
                return;
            }
            $webhook = CrmSettings::webhook();
            self::update($id, [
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
            $code = preg_replace('/[^A-Z0-9_]/', '', strtoupper($error->getMessage()));
            $terminal = $attempts >= self::MAX_ATTEMPTS || $code === 'CRM_AMBIGUOUS_RESULT';
            self::update($id, [
                'STATUS' => $terminal ? CrmSyncRepositoryTable::STATUS_ERROR : CrmSyncRepositoryTable::STATUS_PENDING,
                'ERROR_CODE' => substr($code ?: 'CRM_UNKNOWN_ERROR', 0, 100),
                'NEXT_ATTEMPT_AT' => $terminal ? null : BitrixDateTime::createFromTimestamp(time() + 60 * (2 ** $attempts)),
                'CLAIMED_AT' => null,
            ]);
        } finally {
            $connection->unlock($lockName);
        }
    }

    private static function send(array $task, CrmClient $client): void
    {
        $reservation = ReservationRepositoryTable::getById((int)$task['RESERVATION_ID'])->fetch();
        if (!$reservation) {
            throw new \RuntimeException('CRM_RESERVATION_MISSING');
        }
        $details = self::reservationDetails($reservation);
        $type = $task['MODE'] === CrmSettings::MODE_LEAD ? 'lead' : 'deal';
        $updateFields = ['COMMENTS' => self::dealComment($reservation, $details)]
            + self::mappedFields($reservation, $task, $details, true);
        if ((int)$task[strtoupper($type) . '_ID'] > 0) {
            self::syncEntity($task, $client, $type, [], $updateFields);
            return;
        }
        $origin = ['ORIGINATOR_ID' => self::ORIGINATOR, 'ORIGIN_ID' => (string)$reservation['ID']];
        $common = [
            'TITLE' => Loc::getMessage('RB_CRM_SYNC_RESERVATION_TITLE', ['#ID#' => $reservation['ID']]),
            'ASSIGNED_BY_ID' => (int)$task['RESPONSIBLE_ID'],
        ] + $origin;
        if ($task['MODE'] === CrmSettings::MODE_CONTACT_DEAL
            && trim((string)$reservation['CONTACT_PHONE']) !== '') {
            $contactId = (int)$task['CONTACT_ID'];
            if ($contactId <= 0) {
                $contactId = self::contact($client, $reservation);
                self::update((int)$task['ID'], ['CONTACT_ID' => $contactId]);
            }
            $common['CONTACT_ID'] = $contactId;
        }
        if ($task['MODE'] === CrmSettings::MODE_LEAD) {
            $fields = $common + [
                'STATUS_ID' => (string)$task['STAGE_ID'],
                'COMMENTS' => self::dealComment($reservation, $details),
            ];
            if (trim((string)$reservation['CONTACT_NAME']) !== '') {
                $fields['NAME'] = (string)$reservation['CONTACT_NAME'];
            }
            if (trim((string)$reservation['CONTACT_PHONE']) !== '') {
                $fields['PHONE'] = [['VALUE' => (string)$reservation['CONTACT_PHONE'], 'VALUE_TYPE' => 'WORK']];
            }
            $fields += self::mappedFields($reservation, $task, $details);
            self::syncEntity($task, $client, 'lead', $fields, $updateFields);
            return;
        }
        if ($task['MODE'] !== CrmSettings::MODE_CONTACT_DEAL && $task['MODE'] !== CrmSettings::MODE_DEAL) {
            throw new \RuntimeException('CRM_MODE_ERROR');
        }
        $fields = $common + [
            'CATEGORY_ID' => (int)$task['CATEGORY_ID'],
            'STAGE_ID' => (string)$task['STAGE_ID'],
            'COMMENTS' => self::dealComment($reservation, $details),
        ];
        $fields += self::mappedFields($reservation, $task, $details);
        self::syncEntity($task, $client, 'deal', $fields, $updateFields);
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

    private static function dealComment(array $reservation, array $details): string
    {
        $statuses = ReservationService::getStatuses();
        $lines = [
            Loc::getMessage('RB_CRM_SYNC_VISIT') . $reservation['START_AT']->format('d.m.Y H:i')
                . ' — ' . $reservation['END_AT']->format('d.m.Y H:i'),
            Loc::getMessage('RB_CRM_SYNC_GUESTS') . (int)$reservation['GUEST_COUNT'],
            Loc::getMessage('RB_CRM_SYNC_STATUS') . ($statuses[(int)$reservation['STATUS']] ?? (string)$reservation['STATUS']),
            Loc::getMessage('RB_CRM_SYNC_PLACE') . ($details['HALL'] !== '' ? $details['HALL'] : Loc::getMessage('RB_CRM_SYNC_UNASSIGNED')),
        ];
        if ($details['TABLES'] !== '') {
            $lines[] = Loc::getMessage('RB_CRM_SYNC_TABLES') . $details['TABLES'];
        }
        if (trim((string)$reservation['CONTACT_NAME']) !== '') {
            $lines[] = Loc::getMessage('RB_CRM_SYNC_GUEST') . $reservation['CONTACT_NAME'];
        }
        if (trim((string)$reservation['CONTACT_PHONE']) !== '') {
            $lines[] = Loc::getMessage('RB_CRM_SYNC_PHONE') . $reservation['CONTACT_PHONE'];
        }
        if (trim((string)$reservation['COMMENT_TEXT']) !== '') {
            $lines[] = Loc::getMessage('RB_CRM_SYNC_COMMENT') . $reservation['COMMENT_TEXT'];
        }
        return implode("\n", $lines);
    }

    private static function mappedFields(array $reservation, array $task, array $details, bool $clearMissing = false): array
    {
        try {
            $mapping = Json::decode((string)($task['FIELD_MAP'] ?? ''));
        } catch (\Throwable $error) {
            return [];
        }
        if (!is_array($mapping)) {
            return [];
        }
        $entity = $task['MODE'] === CrmSettings::MODE_LEAD ? 'lead' : 'deal';
        if (isset($mapping['ENTITY'])) {
            if ($mapping['ENTITY'] !== $entity || !is_array($mapping['FIELDS'] ?? null)) {
                return [];
            }
            $mapping = $mapping['FIELDS'];
        } elseif ($entity === 'lead') {
            // Старые задачи лида содержали сопоставление полей сделки.
            return [];
        }
        $values = [
            'VISIT_AT' => $reservation['START_AT']->format('c'),
            'VISIT_END_AT' => $reservation['END_AT']->format('c'),
            'GUEST_COUNT' => (int)$reservation['GUEST_COUNT'],
            'COMMENT' => (string)$reservation['COMMENT_TEXT'],
            'HALL' => $details['HALL'],
            'TABLES' => $details['TABLES'],
            'STATUS' => ReservationService::getStatuses()[(int)$reservation['STATUS']] ?? (string)$reservation['STATUS'],
        ];
        $fields = [];
        foreach (CrmSettings::FIELD_TYPES as $property => $types) {
            $code = $mapping[$property] ?? '';
            if ($code !== '' && isset($values[$property]) && ($clearMissing || $values[$property] !== '')) {
                $fields[$code] = $values[$property];
            }
        }
        return $fields;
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
                'filter' => ['=ORIGINATOR_ID' => self::ORIGINATOR, '=ORIGIN_ID' => (string)$task['RESERVATION_ID']],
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
