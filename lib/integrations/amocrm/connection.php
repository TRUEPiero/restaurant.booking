<?php

namespace Restaurant\Booking;

use Restaurant\Booking\Repo\AmoStorageTable as Store;

final class AmoConnection
{
    public const ENDPOINT = '/local/components/restaurant/table.booking/amo.php';
    private const TTL = 600;

    public static function messageKey(\Throwable $error): string
    {
        $code = $error->getMessage();
        $known = ['AMO_KEY', 'AMO_SODIUM', 'AMO_HOST', 'AMO_PAYMENT_REQUIRED', 'AMO_FORBIDDEN', 'AMO_STATE', 'AMO_LIMIT'];
        return 'RB_' . (in_array($code, $known, true) ? $code : 'AMO_FAILED');
    }

    public static function allowsBrowserRequest(string $method): bool
    {
        global $USER;
        return $USER->IsAdmin() && ($method === 'GET' || ($method === 'POST' && check_bitrix_sessid()));
    }

    public static function locked(string $name, callable $work)
    {
        return IntegrationSecrets::locked($name, $work);
    }

    public static function origin(): string
    {
        $host = strtolower((string)(getenv('RB_AMO_HOST') ?: \Bitrix\Main\Config\Option::get('main', 'server_name', '')));
        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || !str_contains($host, '.')
            || !\Bitrix\Main\Context::getCurrent()->getRequest()->isHttps()
            || strtolower($_SERVER['HTTP_HOST'] ?? '') !== $host) {
            throw new \RuntimeException('AMO_HOST');
        }
        return 'https://' . $host;
    }

    private static function owner(int $restaurant): string
    {
        global $USER;
        return hash('sha256', self::origin() . ':' . $restaurant . ':' . $USER->GetID() . ':' . session_id());
    }

    public static function start(int $restaurant): string
    {
        global $USER;
        RestaurantService::find($restaurant);
        $owner = self::owner($restaurant);
        IntegrationSecrets::initialize();
        $state = bin2hex(random_bytes(32));
        $hash = hash('sha256', $state);
        $slot = 'start:' . $restaurant . ':' . $USER->GetID();
        self::locked($slot, static function () use ($restaurant, $owner, $hash, $slot) {
            $expires = time() + self::TTL;
            $previous = Store::read($slot);
            if ($previous) {
                Store::remove('flow:' . $previous['hash']);
            }
            Store::write($slot, ['hash' => $hash], $expires);
            Store::write('flow:' . $hash, compact('restaurant', 'owner', 'slot', 'expires'), $expires);
        });
        return $state;
    }

    private static function flow(string $state, callable $work)
    {
        $hash = hash('sha256', $state);
        $key = 'flow:' . $hash;
        $first = Store::read($key);
        if (!$first) {
            throw new \RuntimeException('AMO_STATE');
        }
        return self::locked($first['slot'], static function () use ($key, $hash, $work) {
            $flow = Store::read($key);
            if (!$flow || (Store::read($flow['slot'])['hash'] ?? '') !== $hash) {
                throw new \RuntimeException('AMO_STATE');
            }
            return $work($key, $flow);
        });
    }

    public static function secrets(array $input): void
    {
        self::flow((string)($input['state'] ?? ''), static function ($key, $flow) use ($input) {
            if (isset($flow['secret']) || empty($input['client_id']) || empty($input['client_secret'])
                || !is_string($input['client_id']) || !is_string($input['client_secret'])) {
                throw new \RuntimeException('AMO_STATE');
            }
            $flow['secret'] = IntegrationSecrets::seal(array_intersect_key($input, array_flip(['client_id', 'client_secret'])), $key);
            Store::write($key, $flow, $flow['expires']);
        });
    }

    public static function finish(array $query): int
    {
        return self::flow((string)($query['state'] ?? ''), static function ($key, $flow) use ($query) {
            $id = $flow['restaurant'];
            if (!hash_equals($flow['owner'], self::owner($id))) {
                throw new \RuntimeException('AMO_STATE');
            }
            Store::remove($key);
            if (empty($flow['secret']) || empty($query['code']) || isset($query['error'])) {
                throw new \RuntimeException('AMO_STATE');
            }
            $secret = IntegrationSecrets::open($flow['secret'], $key);
            // При отсутствии client_id в редиректе привязку к клиенту проверяет обмен кода.
            if (isset($query['client_id']) && $secret['client_id'] !== $query['client_id']) {
                throw new \RuntimeException('AMO_STATE');
            }
            $host = strtolower((string)($query['referer'] ?? ''));
            $secret['redirect_uri'] = self::origin() . self::ENDPOINT;
            $secret = AmoClient::exchange($host, $secret, $query['code']);
            $identity = AmoClient::identify($host, $secret['access_token']);
            $account = $identity['id'];
            $nonce = bin2hex(random_bytes(16));
            $catalog = AmoSettings::catalog($id, [
                'PORTAL_ID' => $account, 'HOST' => $host, 'VERSION' => $nonce,
            ], true, $secret['access_token']);
            $settings = AmoSettings::defaults($catalog, $identity['user']);
            $encrypted = IntegrationSecrets::seal($secret, $id . ':' . $account);
            self::locked('account:' . $id, static function () use ($id, $account, $host, $nonce, $encrypted, $settings, $catalog) {
                $current = Store::read('account:' . $id);
                if (($current['account'] ?? '') === $account && !empty($current['settings']['STAGE_ID'])) {
                    $settings = AmoSettings::validate($current['settings'], $catalog);
                }
                Store::write('account:' . $id, [
                    'host' => $host, 'account' => $account, 'nonce' => $nonce,
                    'secret' => $encrypted, 'settings' => $settings,
                ]);
            });
            return $id;
        });
    }

    public static function token(int $id, string $account, ?string $failed = null): string
    {
        $key = 'account:' . $id;
        return self::locked($key, static function () use ($id, $key, $account, $failed) {
            $row = Store::read($key);
            if (($row['account'] ?? '') !== $account || !empty($row['revoked'])) {
                throw new \RuntimeException('AMO_AUTH');
            }
            $context = $id . ':' . $account;
            $secret = IntegrationSecrets::open($row['secret'], $context);
            if ($failed === $secret['access_token'] || $secret['expires'] <= time() + 1800) {
                try {
                    $secret = AmoClient::exchange($row['host'], $secret);
                    $row['secret'] = IntegrationSecrets::seal($secret, $context);
                    Store::write($key, $row);
                } catch (\Throwable $error) {
                    if (in_array($error->getMessage(), ['AMO_INVALID', 'AMO_AUTH', 'CRM_STATE_ERROR'], true)) {
                        $row['revoked'] = true;
                        Store::write($key, $row);
                        throw new \RuntimeException('AMO_AUTH');
                    }
                    throw $error;
                }
            }
            return $secret['access_token'];
        });
    }
}
