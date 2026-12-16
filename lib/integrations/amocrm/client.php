<?php

namespace Restaurant\Booking;

use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\Repo\AmoStorageTable as Store;

class AmoClient
{
    public function __construct(private int $restaurant, private string $account, private string $host, private ?string $initialToken = null)
    {
    }

    private static function request(string $host, string $method, string $path, array $data, string $token = ''): array
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,61}[a-z0-9]?\.amocrm\.ru$/D', $host)) {
            throw new \RuntimeException('AMO_HOST');
        }
        $http = new HttpClient(['socketTimeout' => 5, 'streamTimeout' => 10]);
        $http->setRedirect(false);
        $http->setPrivateIp(false);
        $http->setHeader('Content-Type', 'application/json');
        if ($token !== '') {
            $http->setHeader('Authorization', 'Bearer ' . $token);
        }
        $body = $method === 'GET' ? null : Json::encode($data);
        $ok = $http->query($method, 'https://' . $host . $path, $body);
        $status = (int)$http->getStatus();
        if ($status === 401) {
            throw new \RuntimeException('AMO_AUTH');
        }
        if ($status === 402) {
            throw new \RuntimeException('AMO_PAYMENT_REQUIRED');
        }
        if ($status === 403) {
            throw new \RuntimeException('AMO_FORBIDDEN');
        }
        if ($status === 429) {
            throw new \RuntimeException('AMO_LIMIT');
        }
        if ($status === 404) {
            throw new \RuntimeException('AMO_MISSING');
        }
        if ($status >= 400 && $status < 500 && $status !== 408) {
            throw new \RuntimeException('AMO_INVALID');
        }
        if (!$ok || $status < 200 || $status >= 300) {
            throw new \RuntimeException('CRM_HTTP_ERROR');
        }
        return $status === 204 ? [] : Json::decode($http->getResult());
    }

    public static function exchange(string $host, array $secret, ?string $code = null): array
    {
        $body = array_intersect_key($secret, array_flip(['client_id', 'client_secret', 'redirect_uri']));
        $body += $code === null
            ? ['grant_type' => 'refresh_token', 'refresh_token' => $secret['refresh_token']]
            : ['grant_type' => 'authorization_code', 'code' => $code];
        $pair = self::request($host, 'POST', '/oauth2/access_token', $body);
        if (empty($pair['access_token']) || empty($pair['refresh_token']) || empty($pair['expires_in'])) {
            throw new \RuntimeException('AMO_AUTH');
        }
        $secret['access_token'] = $pair['access_token'];
        $secret['refresh_token'] = $pair['refresh_token'];
        $secret['expires'] = time() + (int)$pair['expires_in'];
        return $secret;
    }

    public static function identify(string $host, string $token): array
    {
        $row = self::request($host, 'GET', '/api/v4/account', [], $token);
        if (empty($row['id']) || ($row['subdomain'] ?? '') . '.amocrm.ru' !== $host) {
            throw new \RuntimeException('AMO_INVALID');
        }
        return ['id' => (string)$row['id'], 'user' => (int)($row['current_user_id'] ?? 0)];
    }

    private function throttle(int $pause = 0): void
    {
        // Один общий лимит для всех подключений этого аккаунта на сайте.
        $key = 'rate:' . $this->account;
        AmoConnection::locked($key, static function () use ($key, $pause) {
            $wait = (Store::read($key)['next'] ?? 0) - microtime(true);
            if ($wait > 1) {
                throw new \RuntimeException('AMO_LIMIT');
            }
            if ($wait > 0) {
                usleep((int)ceil($wait * 1000000));
            }
            Store::write($key, ['next' => microtime(true) + max(0.16, $pause)], time() + 120);
        });
    }

    public function call(string $method, string $path, array $data = []): array
    {
        $failed = null;
        while (true) {
            $token = $this->initialToken ?? AmoConnection::token($this->restaurant, $this->account, $failed);
            $this->throttle();
            try {
                return self::request($this->host, $method, '/api/v4/' . $path, $data, $token);
            } catch (\RuntimeException $error) {
                if ($error->getMessage() === 'AMO_LIMIT') {
                    $this->throttle(60);
                }
                if ($this->initialToken !== null || $error->getMessage() !== 'AMO_AUTH' || $failed !== null) {
                    throw $error;
                }
                $failed = $token;
            }
        }
    }

    public function pages(string $path, string $key, array $query = []): \Generator
    {
        for ($page = 1; $page <= 500; $page++) {
            $url = $path . '?' . http_build_query($query + ['page' => $page, 'limit' => 250]);
            $result = $this->call('GET', $url);
            yield from $result['_embedded'][$key] ?? [];
            if (empty($result['_links']['next'])) {
                return;
            }
        }
        throw new \RuntimeException('AMO_LIMIT');
    }
}
