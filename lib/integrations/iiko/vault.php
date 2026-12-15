<?php

namespace Restaurant\Booking\Iiko;

use RuntimeException;

final class Vault
{
    private static function masterKey(): string
    {
        $encoded = getenv('RB_IIKO_KEY');
        if ($encoded === false && !empty($_SERVER['DOCUMENT_ROOT'])) {
            $root = realpath($_SERVER['DOCUMENT_ROOT']);
            if ($root && dirname($root) !== $root) {
                $path = dirname($root) . '/.restaurant-booking-iiko.key';
                if (is_readable($path) && is_file($path) && !is_link($path) && (fileperms($path) & 0077) === 0) {
                    $encoded = trim((string)file_get_contents($path));
                }
            }
        }
        return (string)base64_decode((string)$encoded, true);
    }

    public static function ready(): bool
    {
        return function_exists('sodium_crypto_secretbox') && strlen(self::masterKey()) === 32;
    }

    private static function key(string $scope): string
    {
        $master = self::masterKey();
        if (!function_exists('sodium_crypto_secretbox') || strlen($master) !== 32) {
            throw new RuntimeException('IIKO_KEY_UNAVAILABLE');
        }
        return hash_hmac('sha256', $scope, $master, true);
    }

    public static function seal(string $scope, array $data): string
    {
        $key = self::key($scope);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $payload = json_encode($data, JSON_THROW_ON_ERROR);
        return base64_encode($nonce . sodium_crypto_secretbox($payload, $nonce, $key));
    }

    public static function open(string $scope, string $value): array
    {
        $key = self::key($scope);
        $raw = base64_decode($value, true);
        $length = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if ($raw === false || strlen($raw) < $length + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new RuntimeException('IIKO_INVALID_SECRET');
        }
        $json = sodium_crypto_secretbox_open(substr($raw, $length), substr($raw, 0, $length), $key);
        if ($json === false) {
            throw new RuntimeException('IIKO_INVALID_SECRET');
        }
        return json_decode($json, true, 32, JSON_THROW_ON_ERROR);
    }
}
