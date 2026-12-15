<?php

namespace Restaurant\Booking\Iiko;

use Bitrix\Main\Data\Cache;
use Bitrix\Main\Web\HttpClient;
use RuntimeException;

final class Client
{
    public const HOST = 'https://api-ru.iiko.services';
    private const AUTH = 'v2/access_token';
    private const CACHE_DIR = '/restaurant.booking/iiko/';
    private const METHODS = [
        'reserve/available_organizations', 'reserve/available_terminal_groups',
        'reserve/available_restaurant_sections', 'reserve/restaurant_sections_workload',
        'reserve/status_by_id', 'reserve/create', 'reserve/change_tables',
        'reserve/change_estimated_start_time', 'reserve/cancel', 'commands/status',
        'webhooks/settings', 'webhooks/update_settings',
    ];

    private string $scope;
    private array $credentials = [];
    private int $retryAfter = 0;

    public function __construct(int $profileId, int $revision, array $credentials)
    {
        foreach (['appId', 'apiKey', 'clientSecret'] as $name) {
            if (!is_string($credentials[$name] ?? null) || trim($credentials[$name]) === '') {
                throw new RuntimeException('IIKO_MISSING_KEY');
            }
            $this->credentials[$name] = trim($credentials[$name]);
        }
        $this->scope = hash('sha256', $profileId . ':' . $revision . ':' . json_encode($this->credentials, JSON_THROW_ON_ERROR));
    }

    public function retryAfter(): int
    {
        return $this->retryAfter;
    }

    public function call(string $method, array $data): array
    {
        if (!in_array($method, self::METHODS, true)) {
            throw new RuntimeException('IIKO_UNKNOWN_METHOD');
        }
        $this->retryAfter = 0;
        $token = $this->token(false);
        try {
            return $this->send('1/' . $method, $data, $token);
        } catch (RuntimeException $error) {
            if ($error->getCode() !== 401) {
                throw $error;
            }
        }
        return $this->send('1/' . $method, $data, $this->token(true));
    }

    private function token(bool $refresh): string
    {
        $cache = Cache::createInstance();
        if ($refresh) {
            $cache->clean($this->scope, self::CACHE_DIR);
        } elseif ($cache->initCache(3600, $this->scope, self::CACHE_DIR)) {
            $entry = Vault::open($this->scope, $cache->getVars()['encrypted']);
            if ($entry['expires'] > time()) {
                return $entry['token'];
            }
            $cache->clean($this->scope, self::CACHE_DIR);
        }

        $token = $this->send(self::AUTH, $this->credentials)['token'] ?? null;
        if (!is_string($token) || $token === '' || preg_match('/\s/', $token)) {
            throw new RuntimeException('IIKO_INVALID_TOKEN');
        }
        $part = explode('.', $token)[1] ?? '';
        $claims = json_decode((string)base64_decode(strtr($part, '-_', '+/'), true), true);
        $expires = min(time() + 3600, (int)($claims['exp'] ?? time() + 300)) - 60;
        $ttl = $expires - time();
        if ($ttl > 0) {
            $encrypted = Vault::seal($this->scope, compact('token', 'expires'));
            if ($cache->startDataCache($ttl, $this->scope, self::CACHE_DIR)) {
                $cache->endDataCache(compact('encrypted'));
            }
        }
        return $token;
    }

    private function send(string $method, array $data, ?string $token = null): array
    {
        $client = new HttpClient(['socketTimeout' => 5, 'streamTimeout' => 15]);
        $client->setRedirect(false);
        $client->setPrivateIp(false);
        $client->setHeader('Content-Type', 'application/json');
        if ($token !== null) {
            $client->setHeader('Authorization', 'Bearer ' . $token);
        }
        try {
            $body = $client->post(self::HOST . '/api/' . $method, json_encode((object)$data, JSON_THROW_ON_ERROR));
        } catch (\Throwable $error) {
            throw new RuntimeException('IIKO_HTTP_ERROR');
        }
        $status = (int)$client->getStatus();
        if ($status === 429) {
            $header = (string)$client->getHeaders()->get('Retry-After');
            $seconds = ctype_digit($header) ? (int)$header : (strtotime($header) ?: time() + 60) - time();
            $this->retryAfter = max(1, $seconds);
        }
        if ($status < 200 || $status >= 300 || $body === false) {
            throw new RuntimeException('IIKO_HTTP_ERROR', $status);
        }
        $result = json_decode($body, true);
        if (!is_array($result) || isset($result['errorCode'])) {
            throw new RuntimeException('IIKO_INVALID_RESPONSE');
        }
        return $result;
    }
}
