<?php

namespace Restaurant\Booking;

use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\Repo\RKeeperTable as Store;

final class RKeeperClient
{
    private const URL = 'https://ws.ucs.ru/wsserverlp/api/v2/aggregators/Create';
    private const LIMIT = 5;

    private ?string $pending = null;

    public function pendingTask(): ?string
    {
        return $this->pending;
    }

    public function __construct(private string $token, private int $objectId)
    {
        if ($objectId < 1 || !preg_match('/^[!-~]{1,2048}$/D', $token)) {
            throw new \InvalidArgumentException('RK_CREDENTIALS');
        }
    }

    public function tables(): array
    {
        $agents = $this->request('GetAgentList', 'agents');
        if (count($agents) !== 1 || ($agents[0]['objectId'] ?? null) !== $this->objectId
            || ($agents[0]['isOnline'] ?? false) !== true) {
            throw new \RuntimeException('RK_OBJECT');
        }
        $tables = [];
        foreach ($this->request('GetTableList', 'tables') as $table) {
            $code = $table['code'] ?? null;
            if (!is_int($code) || isset($tables[$code]) || !is_string($table['name'] ?? null)) {
                throw new \RuntimeException('RK_RESPONSE');
            }
            $tables[$code] = trim(($table['hallName'] ?? '') . ' / ' . $table['name'], ' /');
        }
        return $tables;
    }

    public function occupiedCodes(?string $pending = null): ?array
    {
        $this->pending = $pending;
        $orders = $this->request('GetOrderList', 'orders', ['tableCode' => null, 'withClosed' => false]);
        if ($this->pending !== null) {
            return null;
        }
        $busy = [];
        foreach ($orders as $order) {
            if (!is_int($order['tableCode'] ?? null) || !is_bool($order['isFinished'] ?? null)
                || !is_bool($order['isReserve'] ?? null) || !is_bool($order['isReturn'] ?? false)) {
                throw new \RuntimeException('RK_RESPONSE');
            }
            if (!$order['isFinished'] && !$order['isReserve'] && empty($order['isReturn'])) {
                $busy[$order['tableCode']] = true;
            }
        }
        return array_keys($busy);
    }

    private function request(string $type, string $field, array $params = []): array
    {
        $body = ['taskType' => $type];
        if ($this->pending !== null) {
            $body = ['taskType' => 'GetTaskResponse', 'params' => ['taskGuid' => $this->pending]];
        } elseif ($type !== 'GetAgentList') {
            $body['params'] = ['sync' => ['objectId' => $this->objectId, 'timeout' => 5]] + $params;
        }
        $http = new HttpClient(['socketTimeout' => 4, 'streamTimeout' => 7]);
        $http->setRedirect(false);
        $http->setPrivateIp(false);
        $http->setHeader('Content-Type', 'application/json');
        $http->setHeader('AggregatorAuthentication', $this->token);
        $this->quota();
        $raw = $http->post(self::URL, Json::encode($body));
        $status = (int)$http->getStatus();
        if ($status === 429) {
            $retry = (string)$http->getHeaders()->get('Retry-After');
            $until = ctype_digit($retry) ? time() + (int)$retry : (int)strtotime($retry);
            $this->quota(max(time() + 60, $until));
        }
        if ($status !== 200 || !$raw) {
            throw new \RuntimeException(in_array($status, [401, 403], true) ? 'RK_ACCESS' : 'RK_NETWORK');
        }
        $result = Json::decode($raw);
        $error = $result['error']['wsError']['code'] ?? null;
        if (in_array($error, ['AuthFailed', 'License', 'Request is restricted'], true)) {
            throw new \RuntimeException('RK_ACCESS');
        }
        $common = $result['responseCommon'] ?? [];
        $items = $result['taskResponse'][$field] ?? null;
        if ($this->pending && $error === 'AwaitingAnswer') {
            return [];
        }
        if ($type === 'GetOrderList'
            && !isset($result['error']) && !isset($result['taskResponse']) && !$this->pending) {
            $guid = $common['taskGuid'] ?? $result['taskGuid'] ?? '';
            if (is_string($guid) && preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $guid)) {
                $this->pending = $guid;
                return [];
            }
        }
        if (isset($result['error']) || ($this->pending && ($common['taskGuid'] ?? '') !== $this->pending)
            || ($common['taskType'] ?? '') !== $type
            || ($type !== 'GetAgentList' && ($common['objectId'] ?? null) !== $this->objectId)
            || !is_array($items) || array_values($items) !== $items) {
            throw new \RuntimeException('RK_RESPONSE');
        }
        $this->pending = null;
        return $items;
    }

    private function quota(int $until = 0): void
    {
        $key = 'quota:' . hash('sha256', $this->token);
        IntegrationSecrets::locked($key, static function () use ($key, $until) {
            $quota = Store::read($key);
            $now = time();
            if ($until) {
                $quota['until'] = max($until, $quota['until'] ?? 0);
                Store::write($key, $quota);
                throw new \RuntimeException('RK_LIMIT');
            }
            $times = array_values(array_filter($quota['times'] ?? [], static fn($at) => $at > $now - 60));
            if (($quota['until'] ?? 0) > $now || count($times) >= self::LIMIT) {
                throw new \RuntimeException('RK_LIMIT');
            }
            $times[] = $now;
            Store::write($key, ['times' => $times]);
        });
    }
}
