<?php

namespace Restaurant\Booking\Iiko;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Web\Json;
use RuntimeException;

final class Subscription
{
    private const MODULE = 'restaurant.booking';

    public static function url(int $id): string
    {
        $domain = trim(Option::get('main', 'server_name', ''));
        if (!preg_match('/^[a-z0-9.-]+\.[a-z0-9-]+$/iD', $domain)) {
            return '';
        }
        return 'https://' . $domain . '/local/modules/restaurant.booking/iiko-webhook.php?organization=' . $id;
    }

    private static function read(int $id): array
    {
        $key = 'iiko_hook_' . $id;
        $value = Option::get(self::MODULE, $key, '');
        return $value === '' ? [] : Vault::open($key, $value);
    }

    public static function token(int $id): string
    {
        return self::read($id)['installed']['authToken'] ?? '';
    }

    public static function plan(array $current, string $url, array $saved, bool $restore): array
    {
        $values = [
            'webHooksUri' => $current['webHooksUri'] ?? '',
            'authToken' => $current['authToken'] ?? null,
            'webHooksFilter' => $current['webHooksFilter'] ?? null,
        ];
        if ($saved && $values == $saved['installed']) {
            return $restore ? $saved['previous'] : $values;
        }
        if ($restore || $url === '' || $values['webHooksUri'] !== '' || !empty($values['authToken'])) {
            throw new RuntimeException('IIKO_FOREIGN_HOOK');
        }
        if ($saved) {
            if ($values != $saved['previous'] || $url !== $saved['installed']['webHooksUri']) {
                throw new RuntimeException('IIKO_FOREIGN_HOOK');
            }
            return $saved['installed'];
        }
        $values['webHooksUri'] = $url;
        $values['authToken'] = bin2hex(random_bytes(32));
        $values['webHooksFilter']['reserveFilter'] = ['updates' => true, 'errors' => true];
        return $values;
    }

    public static function apply(int $id, bool $restore): void
    {
        $db = Application::getConnection();
        $lock = 'rb_iiko_hook_' . $id;
        if (!$db->lock($lock, 0)) {
            throw new RuntimeException('IIKO_HOOK_BUSY');
        }
        try {
            $org = \Restaurant\Booking\Repo\IikoOrganizationTable::getById($id)->fetch();
            $profile = $org ? Settings::profiles()[$org['PROFILE_ID']] ?? null : null;
            if (!$profile) {
                throw new RuntimeException('IIKO_INVALID_PROFILE');
            }
            $policy = Policy::effective(Settings::defaults(), Json::decode($org['RULES']));
            if (!$restore && ($org['ACTIVE'] !== 'Y' || $profile['ACTIVE'] !== 'Y'
                || $policy['webhooks'] !== 'Y' || $policy['receive'] === 'off')) {
                throw new RuntimeException('IIKO_DISABLED');
            }
            $client = Settings::client($profile);
            $scope = ['organizationId' => $org['EXTERNAL_ID']];
            $response = $client->call('webhooks/settings', $scope);
            if (!array_key_exists('webHooksUri', $response)) {
                throw new RuntimeException('IIKO_INCOMPLETE_HOOK');
            }
            $current = array_intersect_key($response, array_flip(['webHooksUri', 'authToken', 'webHooksFilter']))
                + ['authToken' => null, 'webHooksFilter' => null];
            $saved = self::read($id);
            $target = self::plan($current, self::url($id), $saved, $restore);
            $key = 'iiko_hook_' . $id;
            if (!$restore && !$saved) {
                Option::set(self::MODULE, 'iiko_inbox', 'Y');
                Option::set(self::MODULE, $key, Vault::seal($key, ['previous' => $current, 'installed' => $target]));
            }
            if ($current != $target) {
                $client->call('webhooks/update_settings', $scope + $target);
            }
            if ($restore) {
                Option::set(self::MODULE, $key, '');
            }
        } finally {
            $db->unlock($lock);
        }
    }
}
