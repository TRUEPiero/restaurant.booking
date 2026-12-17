<?php

namespace Restaurant\Booking;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\Repo\RKeeperTable as Store;
use Restaurant\Booking\Repo\TableRepositoryTable;

final class RKeeperService
{
    public const MODES = ['off', 'show', 'block'];
    private const AGENT = '\\Restaurant\\Booking\\RKeeperService::runAgent();';
    private const INTERVAL = 60;
    private const TTL = 3 * self::INTERVAL;
    private const MODULE = 'restaurant.booking';

    public static function settings(int $id): array
    {
        $config = Store::read('restaurant:' . $id);
        unset($config['secret']);
        return $config;
    }

    public static function tables(int $id): array
    {
        $rows = TableRepositoryTable::getList([
            'select' => ['ID', 'NAME', 'ROOM' => 'HALL.NAME'],
            'filter' => ['=HALL.RESTAURANT_ID' => $id, '=HALL.ACTIVE' => 'Y', '=ACTIVE' => 'Y'],
            'order' => ['HALL_ID' => 'ASC', 'ID' => 'ASC'],
        ]);
        $tables = [];
        while ($row = $rows->fetch()) {
            $tables[$row['ID']] = $row['ROOM'] . ' / ' . $row['NAME'];
        }
        return $tables;
    }

    public static function mapping(array $input, array $local, array $remote): array
    {
        $map = [];
        $used = [];
        foreach ($input as $id => $code) {
            if ($code === '') {
                continue;
            }
            if (!is_scalar($code) || !isset($local[$id], $remote[$code]) || isset($used[$code])) {
                throw new \InvalidArgumentException('RK_MAP');
            }
            $used[$code] = true;
            $map[$id] = (int)$code;
        }
        return $map;
    }

    public static function save(int $id, array $input): void
    {
        $key = 'restaurant:' . $id;
        IntegrationSecrets::locked($key, static function () use ($key, $id, $input) {
            $old = Store::read($key);
            if (($input['version'] ?? '') !== ($old['version'] ?? '')) {
                throw new \RuntimeException('RK_CHANGED');
            }
            if (!empty($input['forget'])) {
                self::publish($id, []);
                return;
            }
            $object = (int)($input['object'] ?? 0);
            $token = trim((string)($input['token'] ?? ''));
            $replace = $object !== ($old['object'] ?? null) || $token !== '';
            $config = $replace ? [] : $old;
            if ($replace || isset($input['refresh'])) {
                if ($token === '') {
                    if (empty($config['secret'])) {
                        throw new \InvalidArgumentException('RK_CREDENTIALS');
                    }
                    $token = IntegrationSecrets::decryptToken($config['secret'], $key);
                }
                $config['catalog'] = (new RKeeperClient($token, $object))->tables();
                if (!$replace) {
                    $input['map'] = array_intersect($input['map'] ?? [], array_keys($config['catalog']));
                }
                $config['secret'] = IntegrationSecrets::encryptToken($token, $key);
                $config['object'] = $object;
            }
            $config['version'] = bin2hex(random_bytes(16));
            $config['enabled'] = !$replace && isset($input['enabled']);
            $config['mode'] = $replace ? 'off' : ($input['mode'] ?? 'off');
            if (!in_array($config['mode'], self::MODES, true)) {
                throw new \InvalidArgumentException('RK_MAP');
            }
            $config['map'] = $replace ? [] : self::mapping($input['map'] ?? [], self::tables($id), $config['catalog']);
            if (isset($input['refresh']) && !$config['map']) {
                $config['enabled'] = false;
            }
            unset($config['error'], $config['failed'], $config['next'], $config['at'], $config['busy'], $config['pending'], $config['requested']);
            if ($config['enabled'] && $config['mode'] !== 'off') {
                if (!$config['map']) {
                    throw new \InvalidArgumentException('RK_MAP');
                }
                Option::set(self::MODULE, 'rk_configured', 'Y');
                if (!\CAgent::GetList([], ['MODULE_ID' => self::MODULE, 'NAME' => self::AGENT])->Fetch()
                    && !\CAgent::AddAgent(self::AGENT, self::MODULE, 'N', self::INTERVAL, '', 'Y')) {
                    throw new \RuntimeException('RK_STORAGE');
                }
            }
            self::publish($id, $config);
        });
    }

    private static function publish(int $id, array $config): void
    {
        $locks = AvailabilityLocks::catalog();
        try {
            Store::write('restaurant:' . $id, $config);
        } finally {
            $locks->release();
        }
        HostessUpdates::changed($id);
    }

    public static function runAgent(): string
    {
        $active = RestaurantService::list(true);
        $start = microtime(true);
        $queue = iterator_to_array(self::connections());
        uasort($queue, static fn($a, $b) => ($a['next'] ?? 0) <=> ($b['next'] ?? 0));
        foreach ($queue as $id => $config) {
            if (!isset($active[$id]) || ($config['next'] ?? 0) > time() || ($config['error'] ?? '') === 'RK_ACCESS') {
                continue;
            }
            if (microtime(true) - $start > 15) {
                break;
            }
            try {
                IntegrationSecrets::locked('restaurant:' . $id, static function () use ($id) {
                    self::poll($id);
                });
            } catch (\Throwable $error) {
                error_log('restaurant.booking: RK_AGENT ' . $id . ' ' . get_class($error));
            }
        }
        return self::AGENT;
    }

    private static function poll(int $id): void
    {
        $key = 'restaurant:' . $id;
        $config = Store::read($key);
        if (empty($config['enabled']) || $config['mode'] === 'off'
            || ($config['next'] ?? 0) > time() || ($config['error'] ?? '') === 'RK_ACCESS') {
            return;
        }
        try {
            $token = IntegrationSecrets::decryptToken($config['secret'], $key);
            if (($config['requested'] ?? 0) <= time() - self::TTL) {
                unset($config['pending'], $config['requested']);
            }
            $client = new RKeeperClient($token, $config['object']);
            $codes = $client->occupiedCodes($config['pending'] ?? null);
            if ($codes === null) {
                $config['pending'] = $client->pendingTask();
                $config['requested'] ??= time();
                $config['next'] = time() + self::INTERVAL;
                Store::write($key, $config);
                return;
            }
            $config['busy'] = array_keys(array_intersect($config['map'], $codes));
            $config['at'] = $config['requested'] ?? time();
            unset($config['pending'], $config['requested']);
            $config['next'] = time() + self::INTERVAL;
            unset($config['error'], $config['failed']);
        } catch (\Throwable $error) {
            $config['failed'] = min(5, ($config['failed'] ?? 0) + 1);
            $config['next'] = time() + self::INTERVAL * (2 ** ($config['failed'] - 1));
            $config['error'] = self::errorKey($error);
        }
        $config['history'][] = ['time' => time(), 'result' => $config['error'] ?? 'RK_OK'];
        $config['history'] = array_slice($config['history'], -10);
        self::publish($id, $config);
    }

    public static function errorKey(\Throwable $error): string
    {
        $known = ['RK_MAP', 'RK_ACCESS', 'RK_NETWORK', 'RK_LIMIT', 'RK_OBJECT', 'RK_CHANGED', 'RK_CREDENTIALS'];
        return in_array($error->getMessage(), $known, true) ? $error->getMessage() : 'RK_RESPONSE';
    }

    private static function connections(): iterable
    {
        $rows = Store::getList(['select' => ['CODE', 'SNAPSHOT'], 'filter' => ['!=SNAPSHOT' => null]]);
        while ($row = $rows->fetch()) {
            $config = Json::decode($row['SNAPSHOT']);
            if (!empty($config['enabled']) && $config['mode'] !== 'off') {
                yield (int)substr($row['CODE'], strlen('restaurant:')) => $config;
            }
        }
    }

    public static function status(int $id): array
    {
        if (Option::get(self::MODULE, 'rk_configured', 'N') !== 'Y') {
            return [];
        }
        $config = self::settings($id);
        if (empty($config['enabled']) || $config['mode'] === 'off') {
            return [];
        }
        $at = $config['at'] ?? 0;
        $stale = $at <= time() - self::TTL;
        $checked = $stale ? 'stale' : RestaurantService::now($id)->setTimestamp($at)->format('H:i');
        $status = [];
        foreach ($config['map'] as $table => $code) {
            if ($stale || in_array($table, $config['busy'], true)) {
                $status[$table] = $checked;
            }
        }
        return $status;
    }

    public static function closures(array $ids, ReservationInterval $range): array
    {
        if (Option::get(self::MODULE, 'rk_configured', 'N') !== 'Y') {
            return [];
        }
        $result = [];
        foreach (self::connections() as $id => $config) {
            if ($config['mode'] !== 'block' || ($config['at'] ?? 0) <= time() - self::TTL) {
                continue;
            }
            $tables = array_intersect($ids, $config['busy']);
            if (!$tables) {
                continue;
            }
            $now = RestaurantService::wallNow($id);
            $start = $now->setTime((int)$now->format('H'), (int)$now->format('i'));
            $end = $start->modify('+1 minute');
            if ($start >= $range->getEnd() || $end <= $range->getStart()) {
                continue;
            }
            foreach (array_intersect($tables, array_keys(self::tables($id))) as $table) {
                $result[$table][] = new ReservationInterval($start, $end);
            }
        }
        return $result;
    }
}
