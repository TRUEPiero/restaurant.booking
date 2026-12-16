<?php

namespace Restaurant\Booking;

use Bitrix\Main\Web\Json;
use Restaurant\Booking\Repo\CrmSyncRepositoryTable;
use Restaurant\Booking\Repo\ReservationRepositoryTable;

require_once dirname(__DIR__) . '/delivery.php';

class CrmSyncService extends CrmDelivery
{
    public const PROVIDER_CODE = CrmSyncRepositoryTable::PROVIDER_BITRIX24;
    protected const CURSOR = 'crm_recovery_cursor';

    public static function runAgent(): string
    {
        IntegrationJournal::purge();
        try {
            if (class_exists(AmoSync::class)) {
                AmoSync::runAgent();
            }
        } catch (\Throwable $error) {
            \AddMessage2Log('AMO_AGENT_ERROR', 'restaurant.booking');
        }
        $enabled = array_filter(array_keys(RestaurantService::list()), static function (int $id): bool {
            return self::settings($id)['ENABLED'] === 'Y';
        });
        self::processQueue($enabled);
        return '\\Restaurant\\Booking\\CrmSyncService::runAgent();';
    }

    protected static function settings(int $restaurantId): array
    {
        return CrmSettings::get($restaurantId);
    }

    protected static function host(array $settings, int $restaurantId): string
    {
        return (string)parse_url(CrmSettings::webhook($restaurantId), PHP_URL_HOST);
    }

    protected static function validAccount(array $task, int $restaurantId): bool
    {
        return $task['PORTAL_ID'] === CrmSettings::portalId(CrmSettings::webhook($restaurantId));
    }

    protected static function validMode(array $task): bool
    {
        return in_array($task['MODE'], [CrmSettings::MODE_CONTACT_DEAL, CrmSettings::MODE_DEAL, CrmSettings::MODE_LEAD], true)
            && (empty($task['LEAD_ID']) || $task['MODE'] === CrmSettings::MODE_LEAD)
            && (empty($task['DEAL_ID']) || $task['MODE'] !== CrmSettings::MODE_LEAD);
    }

    protected static function path(string $type, int $id): string
    {
        return '/crm/' . $type . '/details/' . $id . '/';
    }

    protected static function fieldMap(array $settings, ?array $task = null): string
    {
        $lead = ($task['MODE'] ?? $settings['MODE']) === CrmSettings::MODE_LEAD;
        $key = $lead ? 'LEAD_FIELD_MAP' : 'FIELD_MAP';
        if ($task && ($task['PORTAL_ID'] !== $settings['PORTAL_ID']
            || !in_array($key, $settings['MAPPED_KEYS'] ?? [], true))) {
            return (string)$task['FIELD_MAP'];
        }
        return Json::encode(['ENTITY' => $lead ? 'lead' : 'deal', 'FIELDS' => $settings[$key]]);
    }

    protected static function deliver(array $task, int $restaurantId): void
    {
        $client = new CrmClient(CrmSettings::webhook($restaurantId));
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
}
