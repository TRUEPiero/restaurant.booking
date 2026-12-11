<?php

namespace Restaurant\Booking;

use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

class CrmCatalog
{
    private $client;

    public function __construct(CrmClient $client)
    {
        $this->client = $client;
    }

    public function get(): array
    {
        $mode = (int)$this->client->call('crm.settings.mode.get')['result'];
        $users = [];
        $start = 0;
        do {
            $page = $this->client->call('user.get', [
                'FILTER' => ['ACTIVE' => true],
                'select' => ['ID', 'NAME', 'LAST_NAME', 'LOGIN', 'EMAIL'],
                'start' => $start,
            ])['result'];
            if (!is_array($page)) {
                throw new \RuntimeException('CRM_CATALOG_ERROR');
            }
            $users = array_merge($users, $page);
            $start += count($page);
        } while (count($page) === 50 && $start < 5000);
        $categories = $this->client->call('crm.category.list', ['entityTypeId' => 2])['result']['categories'] ?? [];
        if (!is_array($users) || !is_array($categories)) {
            throw new \RuntimeException('CRM_CATALOG_ERROR');
        }
        $stages = [];
        foreach ($categories as $category) {
            $id = (int)($category['id'] ?? -1);
            if ($id < 0) {
                continue;
            }
            $entity = $id === 0 ? 'DEAL_STAGE' : 'DEAL_STAGE_' . $id;
            $stages[$id] = $this->client->call('crm.status.list', ['filter' => ['ENTITY_ID' => $entity]])['result'];
        }
        $leadStages = $mode === 1
            ? $this->client->call('crm.status.list', ['filter' => ['ENTITY_ID' => 'STATUS']])['result']
            : [];
        $dealFields = $this->client->call('crm.deal.fields')['result'];
        if (!is_array($dealFields)) {
            throw new \RuntimeException('CRM_CATALOG_ERROR');
        }
        $leadFields = $mode === 1 ? $this->client->call('crm.lead.fields')['result'] : [];
        if (!is_array($leadFields)) {
            throw new \RuntimeException('CRM_CATALOG_ERROR');
        }
        return [
            'mode' => $mode,
            'users' => $users,
            'categories' => $categories,
            'stages' => $stages,
            'leadStages' => $leadStages,
            'dealFields' => self::selectableFields($dealFields),
            'leadFields' => self::selectableFields($leadFields),
        ];
    }

    public function validateSelection(string $mode, int $responsibleId, int $categoryId, string $stageId, ?array $catalog = null): void
    {
        $catalog = $catalog ?? $this->get();
        if ($mode === CrmSettings::MODE_LEAD && $catalog['mode'] !== 1) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_CRM_CATALOG_LEADS_UNAVAILABLE'));
        }
        $userIds = array_map(static function ($user) { return (int)($user['ID'] ?? 0); }, $catalog['users']);
        if (!in_array($responsibleId, $userIds, true)) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_CRM_CATALOG_EMPLOYEE_UNAVAILABLE'));
        }
        if ($mode === CrmSettings::MODE_LEAD) {
            $stages = $catalog['leadStages'];
        } else {
            $categoryIds = array_map(static function ($category) { return (int)($category['id'] ?? -1); }, $catalog['categories']);
            if (!in_array($categoryId, $categoryIds, true)) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_CRM_CATALOG_PIPELINE_UNAVAILABLE'));
            }
            $stages = $catalog['stages'][$categoryId] ?? [];
        }
        $stageIds = array_map(static function ($stage) { return (string)($stage['STATUS_ID'] ?? ''); }, $stages);
        if (!in_array($stageId, $stageIds, true)) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_CRM_CATALOG_STAGE_MISMATCH'));
        }
    }

    public function validateFieldMappings(array $mappings, array $catalog, string $entity): void
    {
        $fields = $entity === 'lead' ? $catalog['leadFields'] : $catalog['dealFields'];
        $used = [];
        foreach (CrmSettings::FIELD_TYPES as $property => $types) {
            $code = $mappings[$property] ?? '';
            if ($code === '') {
                continue;
            }
            $field = $fields[$code] ?? null;
            if (!$field || !in_array($field['type'], $types, true) || isset($used[$code])) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_CRM_CATALOG_DUPLICATE_FIELDS'));
            }
            $used[$code] = true;
        }
    }

    private static function selectableFields(array $fields): array
    {
        $reserved = ['TITLE', 'COMMENTS', 'CATEGORY_ID', 'STAGE_ID', 'ASSIGNED_BY_ID',
            'CONTACT_ID', 'CONTACT_IDS', 'ORIGINATOR_ID', 'ORIGIN_ID',
            'NAME', 'LAST_NAME', 'SECOND_NAME', 'PHONE', 'STATUS_ID'];
        $available = [];
        foreach ($fields as $code => $field) {
            if (!is_array($field)
                || in_array($field['isReadOnly'] ?? false, [true, 'Y', 1], true)
                || in_array($field['isMultiple'] ?? false, [true, 'Y', 1], true)
                || in_array($code, $reserved, true)) {
                continue;
            }
            $type = (string)($field['type'] ?? '');
            if (!in_array($type, ['string', 'text', 'integer', 'double', 'number', 'datetime'], true)) {
                continue;
            }
            $name = trim((string)($field['formLabel'] ?? ''));
            if ($name === '') {
                $name = trim((string)($field['title'] ?? ''));
            }
            $available[$code] = [
                'code' => (string)$code,
                'name' => $name !== '' ? $name : (string)$code,
                'type' => $type,
            ];
        }
        return $available;
    }
}
