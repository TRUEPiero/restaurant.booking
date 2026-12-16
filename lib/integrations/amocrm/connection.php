<?php

namespace Restaurant\Booking;

use Bitrix\Main\Application;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\Repo\AmoStorageTable as Store;

final class AmoConnection
{
    public const ENDPOINT = '/local/components/restaurant/table.booking/amo.php';
    private const TTL = 600;
    private const KEY_HEADER = "<?php exit; __halt_compiler();\n";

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
        $db = Application::getConnection();
        $key = 'rb_amo_' . substr(hash('sha256', $name), 0, 48);
        if (!$db->lock($key, 8)) {
            throw new \RuntimeException('CRM_QUEUE_LOCK_ERROR');
        }
        try {
            return $work();
        } finally {
            $db->unlock($key);
        }
    }

    private static function fileKey(bool $initialize): string
    {
        $root = empty($_SERVER['DOCUMENT_ROOT']) ? false : realpath($_SERVER['DOCUMENT_ROOT']);
        if (!$root || dirname($root) === $root) {
            throw new \RuntimeException('AMO_KEY');
        }
        $directory = $root . '/bitrix/.restaurant-booking';
        $local = $directory . '/amo.php';
        $external = dirname($root) . '/.rb-amo-' . hash('sha256', basename($root)) . '.key';
        // На некоторых хостингах веб-PHP видит права родительского каталога,
        // но не может открывать в нём файлы. CLI должен использовать тот же ключ.
        $path = is_file($local) || (!file_exists($external) && is_dir($root . '/bitrix')) ? $local : $external;
        if ($initialize && !file_exists($path)) {
            self::locked('installation-key', static function () use ($path, $local, $directory) {
                clearstatcache(true, $path);
                if (file_exists($path)) {
                    return;
                }
                // Если подключения уже есть, нужен исходный ключ из резервной копии.
                if (Store::getCount(['=EXPIRES' => 0])) {
                    throw new \RuntimeException('AMO_KEY');
                }
                if ($path === $local) {
                    if (is_link($directory) || (!is_dir($directory) && !mkdir($directory, 0700))) {
                        throw new \RuntimeException('AMO_KEY');
                    }
                    $deny = $directory . '/.htaccess';
                    if (is_link($deny) || file_put_contents($deny, "Require all denied\n") === false) {
                        throw new \RuntimeException('AMO_KEY');
                    }
                }
                $mask = umask(0077);
                try {
                    $file = fopen($path, 'xb');
                } finally {
                    umask($mask);
                }
                if (!$file) {
                    throw new \RuntimeException('AMO_KEY');
                }
                try {
                    $encoded = ($path === $local ? self::KEY_HEADER : '') . base64_encode(random_bytes(32));
                    if (fwrite($file, $encoded) !== strlen($encoded) || !fflush($file)) {
                        throw new \RuntimeException('AMO_KEY');
                    }
                } finally {
                    fclose($file);
                }
            });
        }
        if (is_link($path) || !is_file($path) || !is_readable($path)
            || (PHP_OS_FAMILY !== 'Windows' && (fileperms($path) & 0077) !== 0)) {
            throw new \RuntimeException('AMO_KEY');
        }
        $contents = (string)file_get_contents($path);
        if ($path === $local) {
            if (!str_starts_with($contents, self::KEY_HEADER)) {
                throw new \RuntimeException('AMO_KEY');
            }
            $contents = substr($contents, strlen(self::KEY_HEADER));
        }
        return trim($contents);
    }

    private static function key(string $context, bool $initialize = false): string
    {
        if (!function_exists('sodium_crypto_secretbox')) {
            throw new \RuntimeException('AMO_SODIUM');
        }
        $encoded = (string)getenv('RB_AMO_KEY');
        $key = base64_decode($encoded === '' ? self::fileKey($initialize) : $encoded, true);
        if (strlen((string)$key) !== 32) {
            throw new \RuntimeException('AMO_KEY');
        }
        return hash_hmac('sha256', $context, $key, true);
    }

    private static function seal(array $data, string $context): string
    {
        $key = self::key($context);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox(Json::encode($data), $nonce, $key));
    }

    private static function open(string $blob, string $context): array
    {
        $key = self::key($context);
        $raw = base64_decode($blob, true);
        $size = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if (!$raw || strlen($raw) <= $size) {
            throw new \RuntimeException('AMO_KEY');
        }
        $json = sodium_crypto_secretbox_open(substr($raw, $size), substr($raw, 0, $size), $key);
        if ($json === false) {
            throw new \RuntimeException('AMO_KEY');
        }
        return Json::decode($json);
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
        self::key('check', true);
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
            $flow['secret'] = self::seal(array_intersect_key($input, array_flip(['client_id', 'client_secret'])), $key);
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
            $secret = self::open($flow['secret'], $key);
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
            $encrypted = self::seal($secret, $id . ':' . $account);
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
            $secret = self::open($row['secret'], $context);
            if ($failed === $secret['access_token'] || $secret['expires'] <= time() + 1800) {
                try {
                    $secret = AmoClient::exchange($row['host'], $secret);
                    $row['secret'] = self::seal($secret, $context);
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
