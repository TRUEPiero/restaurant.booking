<?php

namespace Restaurant\Booking;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Json;

Loc::loadMessages(__FILE__);

class CrmSettings
{
    private const MODULE_ID = 'restaurant.booking';
    private const OPTION_NAME = 'crm_integration';
    private const WEBHOOK_OPTION = 'crm_webhook';
    public const MODE_CONTACT_DEAL = 'contact_deal';
    public const MODE_DEAL = 'deal';
    public const MODE_LEAD = 'lead';
    public const FIELD_TYPES = [
        'VISIT_AT' => ['datetime'],
        'VISIT_END_AT' => ['datetime'],
        'GUEST_COUNT' => ['integer', 'double', 'number'],
        'HALL' => ['string', 'text'],
        'TABLES' => ['string', 'text'],
        'COMMENT' => ['string', 'text'],
        'STATUS' => ['string', 'text'],
    ];

    public static function get(): array
    {
        $stored = Option::get(self::MODULE_ID, self::OPTION_NAME, '');
        if ($stored === '') {
            return self::defaults();
        }
        try {
            $values = Json::decode($stored);
        } catch (\Throwable $error) {
            return self::defaults();
        }
        if (!is_array($values)) {
            return self::defaults();
        }
        // Отсутствие карты в старой установке отличается от явной очистки полей.
        $values['MAPPED_KEYS'] = $values['MAPPED_KEYS'] ?? array_values(array_intersect(
            ['FIELD_MAP', 'LEAD_FIELD_MAP'], array_keys($values)
        ));
        return array_merge(self::defaults(), $values);
    }

    public static function webhook(): string
    {
        return Option::get(self::MODULE_ID, self::WEBHOOK_OPTION, '');
    }

    public static function portalId(string $webhook): string
    {
        return hash('sha256', strtolower((string)parse_url($webhook, PHP_URL_HOST)));
    }

    public static function validateWebhook(string $webhook): string
    {
        $webhook = trim($webhook);
        $parts = parse_url($webhook);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || !empty($parts['user']) || !empty($parts['pass']) || !empty($parts['query'])
            || !empty($parts['fragment']) || isset($parts['port'])
            || !preg_match('~^/rest/[1-9][0-9]*/[A-Za-z0-9_-]+/?$~', $parts['path'] ?? '')) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_CRM_SETTINGS_WEBHOOK_HTTPS'));
        }
        $host = strtolower($parts['host'] ?? '');
        if (!preg_match('/^(?=.{4,253}$)[a-z0-9][a-z0-9.-]*[a-z0-9]$/', $host)
            || strpos($host, '..') !== false || filter_var($host, FILTER_VALIDATE_IP)
            || substr($host, -6) === '.local') {
            throw new \InvalidArgumentException(Loc::getMessage('RB_CRM_SETTINGS_PORTAL_PUBLIC_REQUIRED'));
        }
        $addresses = gethostbynamel($host);
        if (!$addresses) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_CRM_SETTINGS_PORTAL_NOT_FOUND'));
        }
        foreach ($addresses as $address) {
            if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new \InvalidArgumentException(Loc::getMessage('RB_CRM_SETTINGS_PORTAL_MUST_BE_PUBLIC'));
            }
        }
        return 'https://' . $host . $parts['path'] . (substr($parts['path'], -1) === '/' ? '' : '/');
    }

    public static function save(array $values, string $replacementWebhook = ''): void
    {
        $write = self::prepareSave($values, $replacementWebhook);
        $write();
    }

    public static function prepareSave(array $values, string $replacementWebhook = ''): \Closure
    {
        $webhook = $replacementWebhook !== '' ? self::validateWebhook($replacementWebhook) : self::webhook();
        $enabled = ($values['ENABLED'] ?? 'N') === 'Y' ? 'Y' : 'N';
        $mode = (string)($values['MODE'] ?? self::MODE_CONTACT_DEAL);
        if (!in_array($mode, [self::MODE_CONTACT_DEAL, self::MODE_DEAL, self::MODE_LEAD], true)) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_CRM_SETTINGS_SELECT_MODE'));
        }
        $responsible = (int)($values['RESPONSIBLE_ID'] ?? 0);
        $category = (int)($values['CATEGORY_ID'] ?? 0);
        $stage = trim((string)($values['STAGE_ID'] ?? ''));
        $fieldMap = self::normalizeFieldMap($values['FIELD_MAP'] ?? []);
        $leadFieldMap = self::normalizeFieldMap($values['LEAD_FIELD_MAP'] ?? []);
        if ($enabled === 'Y') {
            if ($webhook === '') {
                throw new \InvalidArgumentException(Loc::getMessage('RB_CRM_SETTINGS_WEBHOOK_REQUIRED'));
            }
            if ($responsible <= 0) {
                throw new \InvalidArgumentException(Loc::getMessage('RB_CRM_SETTINGS_SELECT_EMPLOYEE'));
            }
            if ($stage === '') {
                throw new \InvalidArgumentException($mode === self::MODE_LEAD
                    ? Loc::getMessage('RB_CRM_SETTINGS_SELECT_LEAD_STAGE') : Loc::getMessage('RB_CRM_SETTINGS_SELECT_DEAL_STAGE'));
            }
            if ($mode !== self::MODE_LEAD && $category < 0) {
                throw new \InvalidArgumentException(Loc::getMessage('RB_CRM_SETTINGS_SELECT_PIPELINE'));
            }
            $catalogService = new CrmCatalog(new CrmClient($webhook));
            $catalog = $catalogService->get();
            $catalogService->validateSelection($mode, $responsible, $category, $stage, $catalog);
            $catalogService->validateFieldMappings(
                $mode === self::MODE_LEAD ? $leadFieldMap : $fieldMap,
                $catalog,
                $mode === self::MODE_LEAD ? 'lead' : 'deal'
            );
        }
        $portalId = $webhook === '' ? '' : self::portalId($webhook);
        $previous = self::get();
        $samePortal = $portalId === $previous['PORTAL_ID'];
        $mappedKeys = $samePortal ? ($previous['MAPPED_KEYS'] ?? []) : [];
        $activeKey = $mode === self::MODE_LEAD ? 'LEAD_FIELD_MAP' : 'FIELD_MAP';
        $defaults = self::defaults();
        $settings = [
            'ENABLED' => $enabled,
            'MODE' => $mode,
            'RESPONSIBLE_ID' => $responsible,
            'CATEGORY_ID' => $mode === self::MODE_LEAD ? 0 : $category,
            'STAGE_ID' => $stage,
            'FIELD_MAP' => $samePortal ? $previous['FIELD_MAP'] : $defaults['FIELD_MAP'],
            'LEAD_FIELD_MAP' => $samePortal ? $previous['LEAD_FIELD_MAP'] : $defaults['LEAD_FIELD_MAP'],
            'PORTAL_ID' => $portalId,
        ];
        if (isset($values[$activeKey])) {
            $settings[$activeKey] = $mode === self::MODE_LEAD ? $leadFieldMap : $fieldMap;
            $mappedKeys[] = $activeKey;
        }
        $settings['MAPPED_KEYS'] = array_values(array_unique($mappedKeys));
        return static function () use ($replacementWebhook, $webhook, $settings): void {
            if ($replacementWebhook !== '') {
                Option::set(self::MODULE_ID, self::WEBHOOK_OPTION, $webhook);
            }
            Option::set(self::MODULE_ID, self::OPTION_NAME, Json::encode($settings));
        };
    }

    private static function defaults(): array
    {
        return [
            'ENABLED' => 'N', 'MODE' => self::MODE_CONTACT_DEAL, 'RESPONSIBLE_ID' => 0,
            'CATEGORY_ID' => 0, 'STAGE_ID' => '', 'PORTAL_ID' => '',
            'FIELD_MAP' => array_fill_keys(array_keys(self::FIELD_TYPES), ''),
            'LEAD_FIELD_MAP' => array_fill_keys(array_keys(self::FIELD_TYPES), ''),
        ];
    }

    private static function normalizeFieldMap($values): array
    {
        if (!is_array($values)) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_CRM_SETTINGS_INVALID_FIELD_MAP'));
        }
        $mapping = [];
        foreach (self::FIELD_TYPES as $property => $types) {
            $code = $values[$property] ?? '';
            if (!is_string($code) || ($code !== '' && !preg_match('/^[A-Z][A-Z0-9_]{0,99}$/', $code))) {
                throw new \InvalidArgumentException(Loc::getMessage('RB_CRM_SETTINGS_INVALID_FIELD_CODE'));
            }
            $mapping[$property] = $code;
        }
        return $mapping;
    }
}
