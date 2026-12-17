<?php

namespace Bitrix\Main {
    class Context
    {
        public static function getCurrent() { return new self(); }
        public function getRequest() { return new Application(); }
    }
}

namespace Restaurant\Booking\Repo {
    class AmoStorageTable
    {
        public static array $rows = [];
        public static function getCount($filter) { return count(self::$rows); }
        public static function read($key) { return self::$rows[$key] ?? []; }
        public static function write($key, $data, $expires = 0) { self::$rows[$key] = $data; }
        public static function remove($key) { unset(self::$rows[$key]); }
    }
}

namespace Bitrix\Main\Web {
    class HttpClient
    {
        public static array $responses = [];
        private array $response;
        public function setHeader(...$args) {}
        public function setRedirect($value) { assert(!$value); }
        public function setPrivateIp($value) { assert(!$value); }
        public function query($method, $url, $body)
        {
            assert(str_starts_with($url, 'https://test.amocrm.ru/'));
            $this->response = array_shift(self::$responses);
            return true;
        }
        public function getStatus() { return $this->response[0]; }
        public function getResult() { return json_encode($this->response[1]); }
    }
}

namespace {
    use Restaurant\Booking\AmoClient;
    use Restaurant\Booking\AmoConnection;
    use Restaurant\Booking\AmoSender;
    use Restaurant\Booking\AmoSettings;
    use Restaurant\Booking\AmoSync;
    use Restaurant\Booking\Repo\CrmSyncRepositoryTable as Queue;
    use Restaurant\Booking\Repo\AmoStorageTable as Store;
    use Bitrix\Main\Web\HttpClient;

    require __DIR__ . '/integrationfixtures.php';
    foreach (['options.php', 'admin/booking_reservation_board.php', 'lib/integrations/amocrm/sender.php'] as $file) {
        foreach (['ru', 'en'] as $lang) {
            $MESS = [];
            require __DIR__ . '/../lang/' . $lang . '/' . $file;
            $keys[$lang] = array_keys(array_filter($MESS));
            sort($keys[$lang]);
        }
        assert($keys['ru'] === $keys['en'], $file);
    }
    define('LANGUAGE_ID', 'ru');
    require __DIR__ . '/../lib/integrations/delivery.php';
    require __DIR__ . '/../lib/integrations/secrets.php';
    foreach (['connection', 'client', 'sender', 'settings', 'sync'] as $name) {
        require __DIR__ . '/../lib/integrations/amocrm/' . $name . '.php';
    }

    function rejected(callable $fn, string $code): void
    {
        try {
            $fn();
        } catch (RuntimeException | InvalidArgumentException $error) {
            assert($error->getMessage() === $code);
            return;
        }
        assert(false, $code);
    }

    foreach (['evil.test', 'test.amocrm.ru/path', 'test.amocrm.ru:443', 'test.amocrm.ru.evil.test'] as $host) {
        rejected(fn() => AmoClient::identify($host, 'test'), 'AMO_HOST');
    }
    foreach ([402 => 'AMO_PAYMENT_REQUIRED', 403 => 'AMO_FORBIDDEN'] as $status => $code) {
        HttpClient::$responses = [[$status]];
        rejected(fn() => AmoClient::identify('test.amocrm.ru', 'test'), $code);
    }
    $catalog = ['RESPONSIBLE_ID' => [1 => 'A'], 'STAGE_ID' => [2 => [3 => 'B']], 'fields' => ['text' => [4 => 'C']]];
    $input = ['MODE' => 'deal', 'RESPONSIBLE_ID' => 1, 'CATEGORY_ID' => 2, 'STAGE_ID' => 3, 'FIELD_MAP' => ['STATUS' => 4]];
    assert(AmoSettings::validate($input, $catalog)['ENABLED'] === 'Y');
    rejected(fn() => AmoSettings::validate(['CATEGORY_ID' => 7] + $input, $catalog), 'AMO_INVALID');
    foreach (['COMMENT', 'GUEST_COUNT'] as $field) {
        $invalid = $input;
        $invalid['FIELD_MAP'][$field] = 4;
        rejected(fn() => AmoSettings::validate($invalid, $catalog), 'AMO_INVALID');
    }

    putenv('RB_AMO_HOST=test.example');
    $_SERVER['HTTP_HOST'] = 'test.example';
    $USER = new class {
        public int $id = 4;
        public string $role = 'admin';
        public function IsAdmin() { return $this->role === 'admin'; }
        public function GetID() { return $this->id; }
    };
    function check_bitrix_sessid() { return $GLOBALS['validSession']; }
    $validSession = true;
    foreach (['guest', 'hostess', 'manager', 'director', 'admin'] as $role) {
        $USER->role = $role;
        assert(AmoConnection::allowsBrowserRequest('GET') === ($role === 'admin'));
        assert(AmoConnection::allowsBrowserRequest('POST') === ($role === 'admin'));
        assert(!AmoConnection::allowsBrowserRequest('DELETE'));
    }
    $validSession = false;
    assert(!AmoConnection::allowsBrowserRequest('POST'));
    putenv('RB_AMO_KEY=');
    if (extension_loaded('sodium')) {
        $base = sys_get_temp_dir() . '/rb-amo-' . bin2hex(random_bytes(8));
        $_SERVER['DOCUMENT_ROOT'] = $base . '/public_html';
        mkdir($_SERVER['DOCUMENT_ROOT'], 0700, true);
        mkdir($_SERVER['DOCUMENT_ROOT'] . '/bitrix', 0700);
        $private = $_SERVER['DOCUMENT_ROOT'] . '/bitrix/.restaurant-booking';
        $path = $private . '/amo.php';
        try {
            AmoConnection::start(1);
            $key = file_get_contents($path);
            assert(str_starts_with($key, '<?php exit;'));
            assert(strlen(base64_decode(explode("\n", $key)[1], true)) === 32);
            AmoConnection::start(1);
            assert(file_get_contents($path) === $key);
            file_put_contents($path, 'invalid');
            rejected(fn() => AmoConnection::start(1), 'AMO_KEY');
            assert(file_get_contents($path) === 'invalid');
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
            unlink($private . '/.htaccess');
            rmdir($private);
            rmdir($_SERVER['DOCUMENT_ROOT'] . '/bitrix');
            rmdir($_SERVER['DOCUMENT_ROOT']);
            rmdir($base);
            Store::$rows = [];
        }
        putenv('RB_AMO_KEY=' . base64_encode(random_bytes(32)));
        $state = AmoConnection::start(1);
        $query = ['state' => $state, 'referer' => 'test.amocrm.ru', 'code' => 'sample', 'client_id' => 'test'];
        rejected(fn() => AmoConnection::finish($query), 'AMO_STATE');
        $query['state'] = AmoConnection::start(1);
        $hook = $query + ['client_secret' => 'private-test'];
        AmoConnection::secrets($hook);
        rejected(fn() => AmoConnection::secrets($hook), 'AMO_STATE');
        $USER->id++;
        rejected(fn() => AmoConnection::finish($query), 'AMO_STATE');
        $USER->id--;
        unset($query['client_id']);
        $tokens = ['access_token' => 'access-test', 'refresh_token' => 'refresh-test', 'expires_in' => 86400];
        HttpClient::$responses = [[200, $tokens], [200, ['id' => 55, 'subdomain' => 'test', 'current_user_id' => 2]],
            [200, ['_embedded' => ['users' => [
                ['id' => 1, 'name' => 'A', 'rights' => ['is_active' => true]],
                ['id' => 2, 'name' => 'B', 'rights' => ['is_active' => true]],
            ]]]],
            [200, ['_embedded' => ['pipelines' => [[
                'id' => 4, 'name' => 'Main', 'is_main' => true, '_embedded' => ['statuses' => [
                    ['id' => 6, 'name' => 'Second', 'sort' => 20], ['id' => 5, 'name' => 'First', 'sort' => 10],
                ]],
            ]]]]],
            [204],
        ];
        assert(AmoConnection::finish($query) === 1);
        rejected(fn() => AmoConnection::finish($query), 'AMO_STATE');
        $connected = AmoSettings::get(1);
        assert($connected['ENABLED'] === 'Y' && $connected['RESPONSIBLE_ID'] === 2);
        assert($connected['STAGE_ID'] === '5' && $connected['FIELD_MAP'] === []);
        assert(!isset($connected['secret']) && !AmoSettings::get(2)['PORTAL_ID']);
        assert(!str_contains(json_encode(Store::$rows), 'private-test'));
        assert(!str_contains(json_encode(Store::$rows), 'access-test'));
        assert(AmoConnection::token(1, '55') === 'access-test');
        rejected(fn() => AmoConnection::token(1, '54'), 'AMO_AUTH');
        HttpClient::$responses = [[401], [200, ['access_token' => 'new-test'] + $tokens], [200, ['ok' => true]]];
        assert((new AmoClient(1, '55', 'test.amocrm.ru'))->call('GET', 'account')['ok']);
        assert(AmoConnection::token(1, '55', 'access-test') === 'new-test');
        Store::$rows['account:1']['settings'] = AmoSettings::validate($input, $catalog);
        $route = AmoSync::deliveryRoute(null, 1);
        assert($route['PORTAL_ID'] === '55' && !isset($route['secret']) && !AmoSync::deliveryRoute(null, 2));
        AmoSettings::save(1, ['DISCONNECT' => 'Y', 'VERSION' => $connected['VERSION']]);
        assert(!Store::read('account:1'));
    } else {
        rejected(fn() => AmoConnection::start(1), 'AMO_SODIUM');
        echo "SKIP sodium\n";
    }

    class FakeAmo extends AmoClient
    {
        public array $calls = [];
        public array $contacts = [];
        public bool $fail = false;
        public function __construct() {}
        public function pages(string $path, string $key, array $query = []): Generator
        {
            yield from $this->contacts;
        }
        public function call(string $method, string $path, array $data = []): array
        {
            $this->calls[] = [$method, $path, $data];
            if ($this->fail) {
                throw new RuntimeException('CRM_HTTP_ERROR');
            }
            return ['_embedded' => [basename($path) => [['id' => 42]]]];
        }
    }

    $api = new FakeAmo();
    $task = ['ID' => 1, 'REQUESTED_VERSION' => 1, 'MODE' => 'contact_deal', 'DELIVERY_PROGRESS' => null,
        'PORTAL_ID' => '55', 'FIELD_MAP' => '{"STATUS":4,"TABLES":5,"START_AT":6}'] + $input;
    $visit = ['STATUS' => 1, 'ID' => 10, 'CONTACT_PHONE' => '8 (999) 123-45-67', 'CONTACT_NAME' => '',
        'GUEST_COUNT' => 4, 'COMMENT_TEXT' => '', 'START_AT' => new DateTimeImmutable('2026-12-01 10:00'),
        'END_AT' => new DateTimeImmutable('2026-12-01 12:00')];
    $send = static function () use ($api, &$visit) {
        (new AmoSender($api, Queue::$task))->send($visit, Restaurant\Booking\RestaurantService::find(1), ['TABLES' => '']);
    };
    Queue::$task = $task;
    $send();
    assert(array_column($api->calls, 1) === ['contacts', 'leads', 'leads/42/notes']);
    assert($api->calls[1][2][0]['_embedded']['contacts'][0]['id'] === 42);
    $send();
    assert(count($api->calls) === 4 && $api->calls[3][0] === 'PATCH');
    assert(array_keys($api->calls[3][2]) === ['custom_fields_values']);
    $values = $api->calls[3][2]['custom_fields_values'];
    assert($values[1]['values'] === null && $values[2]['values'][0]['value'] === strtotime('2026-12-01 05:00 UTC'));
    $visit['STATUS'] = 2;
    $send();
    assert(count($api->calls) === 6);
    $match = ['id' => 23, 'custom_fields_values' => [['field_code' => 'PHONE', 'values' => [['value' => '+79991234567']]]]];
    $api->contacts = [$match];
    Queue::$task = $task;
    $send();
    assert(Queue::$task['CONTACT_ID'] === 23);
    $api->contacts[] = ['id' => 24] + $match;
    Queue::$task = $task;
    $send();
    assert(empty(Queue::$task['CONTACT_ID']) && json_decode(Queue::$task['DELIVERY_PROGRESS'], true)['multiple']);
    Queue::$task = ['MODE' => 'deal'] + $task;
    Queue::$task = ['FIELD_MAP' => '[]', 'MODE' => 'deal'] + $task;
    $api->calls = [];
    $send();
    $send();
    assert(array_column($api->calls, 1) === ['leads', 'leads/42/notes']);
    assert(!isset($api->calls[0][2][0]['custom_fields_values']));
    assert(str_contains($api->calls[1][2][0]['params']['text'], '01.12.2026'));
    $visit['GUEST_COUNT']++;
    $send();
    assert(count($api->calls) === 3);
    Queue::$task = ['MODE' => 'deal'] + $task;
    $api->fail = true;
    rejected($send, 'CRM_AMBIGUOUS_RESULT');
    $count = count($api->calls);
    rejected($send, 'CRM_AMBIGUOUS_RESULT');
    assert(count($api->calls) === $count);
    echo "OK\n";
}
