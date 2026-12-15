<?php

namespace Bitrix\Main {
    class Loader
    {
        public static function includeModule($id) { return true; }
    }
}

namespace Restaurant\Booking {
    class BookingSettings
    {
        public const CAPACITY_WARN = 'warn';
        public static function get()
        {
            return ['ALL_DAY' => 'Y', 'OPEN_TIME' => '', 'CLOSE_TIME' => '', 'CLOSED_WEEKDAYS' => [], 'DATE_EXCEPTIONS' => []];
        }
        public static function validate($values) { return self::get(); }
        public static function save($settings) { $GLOBALS['writes'][] = 'booking'; }
    }
    class CrmSettings
    {
        public static function get() { return []; }
        public static function webhook() { return ''; }
        public static function prepareSave($settings, $webhook)
        {
            return static function () { $GLOBALS['writes'][] = 'crm'; };
        }
    }
    class AvailabilityLocks
    {
        public static function catalog() { return new self(); }
        public function release() {}
    }
}

namespace Restaurant\Booking\Iiko {
    class Settings
    {
        public static function prepare($values)
        {
            assert($values === ['test']);
            return ['prepared'];
        }
        public static function save($changes, $write)
        {
            assert($changes === ['prepared']);
            $GLOBALS['writes'][] = 'iiko';
            $write();
        }
    }
}

namespace {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
    define('B_PROLOG_INCLUDED', true);
    function IncludeModuleLangFile($file) {}
    function GetMessage($key) { return $key; }
    function check_bitrix_sessid() { return $GLOBALS['valid']; }

    class CAdminTabControl {}
    class CAdminMessage
    {
        public function __construct(private array $values) {}
        public function Show() { throw new LogicException($this->values['TYPE']); }
    }

    function submit(bool $admin, bool $session, bool $integrations, bool $complete): array
    {
        $GLOBALS['writes'] = [];
        $GLOBALS['valid'] = $session;
        $USER = new class($admin) {
            public function __construct(private bool $admin) {}
            public function IsAdmin() { return $this->admin; }
        };
        $APPLICATION = new class {
            public function AuthForm($message) { throw new LogicException('DENIED'); }
            public function SetAdditionalCSS($file) {}
        };
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['IIKO' => ['test'], 'apply' => 'Y'];
        if ($complete) {
            $_POST['IIKO_COMPLETE'] = 'Y';
        }
        if ($integrations) {
            $_POST['CRM_SAVE'] = 'Y';
        }
        try {
            require dirname(__DIR__) . '/options.php';
        } catch (LogicException $message) {
            return [$message->getMessage(), $GLOBALS['writes']];
        }
        throw new RuntimeException('Expected admin message');
    }

    $cases = [
        [false, true, true, ['DENIED', []]],
        [true, false, true, ['ERROR', []]],
        [true, true, false, ['ERROR', []]],
        [true, true, true, ['OK', ['iiko', 'booking']]],
    ];
    $crm = (int)$argv[1] >= count($cases);
    [$admin, $session, $complete, $expected] = $cases[(int)$argv[1] % count($cases)];
    if ($crm && $expected[0] === 'OK') {
        $expected[1][1] = 'crm';
    }
    assert(submit($admin, $session, $crm, $complete) === $expected);
    echo "OK\n";
}
