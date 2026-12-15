<?php

namespace Bitrix\Main\Data {
    class Cache
    {
        public static array $entries = [];
        private string $key;

        public static function createInstance() { return new self(); }
        public function clean($key, $dir) { unset(self::$entries[$key]); }
        public function initCache($ttl, $key, $dir) { $this->key = $key; return isset(self::$entries[$key]); }
        public function getVars() { return self::$entries[$this->key]; }
        public function startDataCache($ttl, $key, $dir) { $this->key = $key; return true; }
        public function endDataCache($value) { self::$entries[$this->key] = $value; }
    }
}

namespace Bitrix\Main\Web {
    class HttpClient
    {
        public static array $responses = [];
        public static array $requests = [];
        private int $status;
        public function setRedirect($value) { assert(!$value); }
        public function setPrivateIp($value) { assert(!$value); }
        public function setHeader($name, $value) {}
        public function getStatus() { return $this->status; }
        public function getHeaders() { return $this; }
        public function get($name) { return '74'; }
        public function post($url, $body)
        {
            assert(str_starts_with($url, 'https://api-ru.iiko.services/api/'));
            self::$requests[] = basename($url);
            [$this->status, $response] = array_shift(self::$responses);
            return $this->status ? json_encode($response) : false;
        }
    }
}

namespace {
    use Bitrix\Main\Data\Cache;
    use Bitrix\Main\Web\HttpClient;
    use Restaurant\Booking\Iiko\Client;
    use Restaurant\Booking\Iiko\Catalog;
    use Restaurant\Booking\Iiko\Vault;
    use Restaurant\Booking\Iiko\Delivery;

    if (PHP_SAPI !== 'cli') {
        exit;
    }
    foreach (['vault', 'client', 'catalog', 'reserverequest', 'delivery'] as $name) {
        require dirname(__DIR__) . '/lib/integrations/iiko/' . $name . '.php';
    }
    putenv('RB_IIKO_KEY=' . base64_encode(random_bytes(32)));
    $key = ['appId' => 'app', 'clientSecret' => 'secret', 'apiKey' => 'key'];
    $encrypted = Vault::seal('a', $key);
    assert(Vault::open('a', $encrypted) === $key);
    try {
        Vault::open('b', $encrypted);
        assert(false);
    } catch (RuntimeException $error) {
        assert($error->getMessage() === 'IIKO_INVALID_SECRET');
    }
    $auth = [200, ['token' => 'private-token']];
    $orgs = [200, ['organizations' => [['id' => 'a'], ['id' => 'b']]]];
    $client = new Client(1, 1, $key);
    $catalog = new Catalog($client);
    HttpClient::$responses = [$auth, [401, []], $auth, $orgs, $orgs];
    assert(count($catalog->organizations()) === 2);
    assert(count($catalog->organizations()) === 2);
    assert(count(HttpClient::$requests) === 5);
    foreach ([new Client(2, 1, $key), new Client(1, 2, ['apiKey' => 'rotated'] + $key)] as $other) {
        HttpClient::$responses = [$auth, $orgs];
        assert(count((new Catalog($other))->organizations()) === 2);
    }
    assert(count(Cache::$entries) === 3);
    assert(!str_contains(json_encode(Cache::$entries), 'private-token'));
    foreach ([402, 429, 0, 403] as $status) {
        HttpClient::$responses = [[$status, ['error' => 'secret']]];
        try {
            $catalog->groups('b');
            assert(false);
        } catch (RuntimeException $error) {
            assert($error->getCode() === $status && !str_contains($error->getMessage(), 'secret'));
            assert($client->retryAfter() === ($status === 429 ? 74 : 0));
        }
    }
    $groups = [['id' => 'g', 'organizationId' => 'a'], ['id' => 'h', 'organizationId' => 'a']];
    $tables = [['id' => '1'], ['id' => '2', 'isDeleted' => true]];
    HttpClient::$responses = [
        [200, ['terminalGroups' => [['organizationId' => 'a', 'items' => $groups]]]],
        [200, ['restaurantSections' => [['id' => 's', 'terminalGroupId' => 'h', 'tables' => $tables]]]],
    ];
    $items = $catalog->groups('a');
    assert(count($items) === 2 && count($catalog->sections($items)['s']['tables']) === 1);
    assert(Catalog::supportedOperations([['posVersion' => null]]) === []);
    assert(Catalog::supportedOperations([['posVersion' => '8.2.6'], ['posVersion' => '9.0.5']]) === ['create', 'cancel']);
    assert(count(Catalog::supportedOperations([['posVersion' => '9.0.5.0']])) === 4);
    $lookup = new ReflectionMethod(Delivery::class, 'lookup');
    $link = ['EXTERNAL_ID' => 'known', 'COMMAND_ID' => null, 'OPERATION' => 'create'];
    $incoming = ['organizationId' => 'a', 'id' => 'known', 'creationStatus' => 'Success'];
    HttpClient::$requests = [];
    HttpClient::$responses = [
        [200, ['reserves' => [['organizationId' => 'b'] + $incoming]]],
        [200, ['reserves' => [$incoming]]],
    ];
    try {
        $lookup->invoke(null, $client, 'a', $link);
        assert(false);
    } catch (RuntimeException $error) {
        assert($error->getMessage() === 'IIKO_AMBIGUOUS_RESULT');
    }
    assert($lookup->invoke(null, $client, 'a', $link) === $incoming);
    assert(HttpClient::$requests === ['status_by_id', 'status_by_id']);
    $link['COMMAND_ID'] = 'command';
    HttpClient::$responses = [[200, ['state' => 'InProgress']]];
    try {
        $lookup->invoke(null, $client, 'a', $link);
        assert(false);
    } catch (RuntimeException $error) {
        assert($error->getMessage() === 'IIKO_PENDING_CONFIRMATION');
    }
    $failed = ['creationStatus' => 'Error'] + $incoming;
    HttpClient::$responses = [[200, ['state' => 'Error']], [200, ['reserves' => [$failed]]]];
    assert($lookup->invoke(null, $client, 'a', $link) === $failed);
    echo "OK\n";
}
