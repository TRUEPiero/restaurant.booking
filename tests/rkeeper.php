<?php

namespace {
    class CAgent
    {
        public static function GetList($order, $filter) { return new self(); }
        public function Fetch() { return false; }
        public static function AddAgent(...$args) { return 1; }
    }
}

namespace Bitrix\Main\Config {
    class Option
    {
        public static function set($module, $key, $value) {}
        public static function get($module, $key, $default) { return 'Y'; }
    }
}

namespace Bitrix\Main\Web {
    class Json
    {
        public static function encode($data) { return json_encode($data, JSON_THROW_ON_ERROR); }
        public static function decode($data) { return json_decode($data, true, 512, JSON_THROW_ON_ERROR); }
    }

    class HttpClient
    {
        public static array $responses = [];
        public static $duringRequest;
        private int $status;
        public function setHeader($name, $value) {}
        public function setPrivateIp($value) { assert(!$value); }
        public function setRedirect($value) { assert(!$value); }
        public function getStatus() { return $this->status; }
        public function getHeaders() { return $this; }
        public function get($name) { return '120'; }
        public function post($url, $body)
        {
            if (self::$duringRequest) {
                $during = self::$duringRequest;
                self::$duringRequest = null;
                $during();
            }
            $request = Json::decode($body);
            [$this->status, $type, $response] = array_shift(self::$responses);
            assert($type === $request['taskType']);
            if ($type === 'GetTaskResponse') {
                assert($request['params']['taskGuid'] === '00000000-1111-2222-3333-444444444444');
            }
            if ($type === 'GetOrderList') {
                assert($request['params']['withClosed'] === false && $request['params']['tableCode'] === null);
            }
            return Json::encode($response + ['responseCommon' => ['taskType' => $type, 'objectId' => 17]]);
        }
    }
}

namespace Restaurant\Booking\Repo {
    class RKeeperTable
    {
        public static array $data = [];
        public static function read($key) { return self::$data[$key] ?? []; }
        public static function write($key, $data) { self::$data[$key] = $data; }
        public static function getList($query)
        {
            return new class {
                private int $i = 0;
                public function fetch()
                {
                    if ($this->i++) {
                        return false;
                    }
                    return ['CODE' => 'restaurant:1', 'SNAPSHOT' => json_encode(RKeeperTable::read('restaurant:1'))];
                }
            };
        }
    }

    class TableRepositoryTable
    {
        public static function getList($query)
        {
            assert($query['filter']['=HALL.RESTAURANT_ID'] === 1);
            return new class {
                private int $i = 0;
                public function fetch() { return $this->i++ ? false : ['ID' => 7, 'ROOM' => 'A', 'NAME' => 'B']; }
            };
        }
    }
}

namespace Restaurant\Booking {
    use Bitrix\Main\Web\HttpClient;
    use Restaurant\Booking\Repo\RKeeperTable as Store;

    class IntegrationSecrets
    {
        public static function encryptToken($token, $key) { return base64_encode($token); }
        public static function decryptToken($token, $key) { return base64_decode($token); }
        public static function locked($key, $work) { return $work(); }
    }

    class AvailabilityLocks
    {
        public static function catalog() { return new self(); }
        public function release() {}
    }

    class HostessUpdates
    {
        public static function changed($id) { assert($id === 1); }
    }

    class RestaurantService
    {
        public static function list($active) { return [1 => []]; }
        public static function wallNow($id) { return new \DateTimeImmutable('2026-01-01 10:03:43'); }
        public static function now($id) { return self::wallNow($id); }
    }

    require __DIR__ . '/../lib/integrations/rkeeper/client.php';
    require __DIR__ . '/../lib/integrations/rkeeper/service.php';
    require __DIR__ . '/../lib/services/reservationinterval.php';

    function failure(callable $work, string $reason): void
    {
        try {
            $work();
        } catch (\Exception $error) {
            assert($error->getMessage() === $reason);
            return;
        }
        throw new \LogicException($reason);
    }

    $order = ['tableCode' => 3, 'isFinished' => false, 'isReserve' => false, 'isReturn' => false];
    HttpClient::$responses = [
        [200, 'GetAgentList', ['taskResponse' => ['agents' => [['objectId' => 17, 'isOnline' => true]]]]],
        [200, 'GetTableList', ['taskResponse' => ['tables' => [['code' => 3, 'name' => '3', 'hallName' => 'A']]]]],
        [200, 'GetOrderList', ['taskResponse' => ['orders' => [
            $order, $order, ['tableCode' => 4, 'isReserve' => true] + $order,
            ['tableCode' => 5, 'isReturn' => true] + $order, ['tableCode' => 6, 'isFinished' => true] + $order,
        ]]]],
        [200, 'GetOrderList', ['error' => ['wsError' => ['code' => 'Request is restricted']]]],
        [200, 'GetOrderList', ['taskResponse' => ['orders' => [$order, []]]]],
        [429, 'GetOrderList', []],
    ];
    $client = new RKeeperClient('fixture', 17);
    $catalog = $client->tables();
    assert($catalog === [3 => 'A / 3']);
    assert(RKeeperService::mapping([7 => '3'], [7 => 'B'], $catalog) === [7 => 3]);
    failure(fn() => RKeeperService::mapping([7 => '3', 8 => '3'], [7 => 'B', 8 => 'C'], $catalog), 'RK_MAP');
    assert($client->occupiedCodes() === [3]);
    failure(fn() => $client->occupiedCodes(), 'RK_ACCESS');
    failure(fn() => $client->occupiedCodes(), 'RK_RESPONSE');
    failure(fn() => (new RKeeperClient('fixture', 17))->occupiedCodes(), 'RK_LIMIT');
    $limited = new RKeeperClient('other', 17);
    failure(fn() => $limited->occupiedCodes(), 'RK_LIMIT');
    failure(fn() => $limited->occupiedCodes(), 'RK_LIMIT');
    assert(!HttpClient::$responses);
    $guid = '00000000-1111-2222-3333-444444444444';
    $meta = ['taskType' => 'GetOrderList', 'objectId' => 17, 'taskGuid' => $guid];
    HttpClient::$responses = [
        [200, 'GetOrderList', ['responseCommon' => $meta]],
        [200, 'GetTaskResponse', ['error' => ['wsError' => ['code' => 'AwaitingAnswer']]]],
        [200, 'GetTaskResponse', ['responseCommon' => $meta, 'taskResponse' => ['orders' => []]]],
    ];
    $async = new RKeeperClient('async', 17);
    assert($async->occupiedCodes() === null && $async->pendingTask() === $guid);
    assert($async->occupiedCodes($guid) === null);
    assert($async->occupiedCodes($guid) === [] && !$async->pendingTask());

    // Пятый запрос ещё не получил ответ, когда второй обработчик пробует отправить шестой.
    $parallel = new RKeeperClient('parallel', 17);
    HttpClient::$responses = array_fill(0, 5, [200, 'GetOrderList', ['taskResponse' => ['orders' => []]]]);
    for ($i = 0; $i < 4; $i++) {
        assert($parallel->occupiedCodes() === []);
    }
    HttpClient::$duringRequest = static function () {
        failure(fn() => (new RKeeperClient('parallel', 17))->occupiedCodes(), 'RK_LIMIT');
    };
    assert($parallel->occupiedCodes() === [] && !HttpClient::$duringRequest);

    $config = ['enabled' => true, 'mode' => 'block', 'map' => [7 => 3], 'at' => time(), 'busy' => [7]];
    Store::write('restaurant:1', $config);
    $visit = ReservationInterval::fromDuration(new \DateTimeImmutable('2026-01-01 10:03'), 120);
    assert(isset(RKeeperService::closures([7, 8], $visit)[7]));
    assert(!RKeeperService::closures([8], $visit));
    assert(!RKeeperService::closures([7], ReservationInterval::fromDuration($visit->getStart()->modify('+1 minute'), 30)));
    Store::write('restaurant:1', ['mode' => 'show'] + $config);
    assert(!RKeeperService::closures([7], $visit) && isset(RKeeperService::status(1)[7]));
    Store::write('restaurant:1', ['at' => time() - 181] + $config);
    assert(!RKeeperService::closures([7], $visit) && RKeeperService::status(1)[7] === 'stale');
    Store::write('restaurant:1', ['enabled' => false] + $config);
    assert(!RKeeperService::closures([7], $visit) && !RKeeperService::status(1));
    Store::$data = [];
    HttpClient::$responses = [
        [200, 'GetAgentList', ['taskResponse' => ['agents' => [['objectId' => 17, 'isOnline' => true]]]]],
        [200, 'GetTableList', ['taskResponse' => ['tables' => [['code' => 3, 'name' => '3']]]]],
        [200, 'GetOrderList', ['taskResponse' => ['orders' => [$order]]]],
    ];
    RKeeperService::save(1, ['object' => 17, 'token' => 'fixture']);
    $settings = RKeeperService::settings(1);
    assert(!$settings['enabled'] && !isset($settings['secret']) && !RKeeperService::settings(2));
    $input = ['version' => $settings['version'], 'object' => 17, 'enabled' => 'Y', 'mode' => 'block', 'map' => [7 => '3']];
    RKeeperService::save(1, $input);
    failure(fn() => RKeeperService::save(1, $input), 'RK_CHANGED');
    RKeeperService::runAgent();
    assert(!HttpClient::$responses && isset(RKeeperService::closures([7], $visit)[7]));
    unset($input['enabled']);
    $input['version'] = RKeeperService::settings(1)['version'];
    RKeeperService::save(1, $input);
    RKeeperService::runAgent();
    assert(!RKeeperService::closures([7], $visit) && !RKeeperService::status(1));
    echo "OK\n";
}
