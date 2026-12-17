<?php

namespace Restaurant\Booking;

use Bitrix\Main\Application;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\Repo\AmoStorageTable as Store;

final class IntegrationSecrets
{
    private const KEY_HEADER = "<?php exit; __halt_compiler();\n";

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
                if (Store::getCount(['=EXPIRES' => 0])
                    || (class_exists(\Restaurant\Booking\Repo\RKeeperTable::class)
                        && \Restaurant\Booking\Repo\RKeeperTable::getCount(['=%CODE' => 'restaurant:%', '!=PAYLOAD' => '[]']))) {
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

    public static function seal(array $data, string $context): string
    {
        $key = self::key($context);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox(Json::encode($data), $nonce, $key));
    }

    public static function open(string $blob, string $context): array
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

    public static function initialize(): void
    {
        self::key('check', true);
    }

    public static function encryptToken(string $token, string $scope): string
    {
        self::key('token:' . $scope, true);
        return self::seal(['token' => $token], 'token:' . $scope);
    }

    public static function decryptToken(string $blob, string $scope): string
    {
        return self::open($blob, 'token:' . $scope)['token'];
    }
}
