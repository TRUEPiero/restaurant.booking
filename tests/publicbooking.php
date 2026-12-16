<?php
// php tests/publicbooking.php <empty-directory> — локальная копия публичных форм для браузера.
if (PHP_SAPI !== 'cli' || !isset($argv[1]) || file_exists($argv[1])) {
    exit(1);
}

define('B_PROLOG_INCLUDED', true);
$_SERVER['DOCUMENT_ROOT'] = $argv[1];
$source = dirname(__DIR__) . '/install/components/table.booking';

function copyAssets(string $from, string $to): void
{
    mkdir($to, 0755, true);
    foreach (new DirectoryIterator($from) as $entry) {
        if ($entry->isDot()) {
            continue;
        }
        $target = $to . '/' . $entry->getFilename();
        if ($entry->isDir()) {
            copyAssets($entry->getPathname(), $target);
        } elseif (in_array($entry->getExtension(), ['css', 'js'], true)) {
            copy($entry->getPathname(), $target);
        }
    }
}

function htmlspecialcharsbx($text) { return htmlspecialchars($text, ENT_QUOTES); }
function bitrix_sessid() { return 'fixture'; }
function GetMessage($key) { return $GLOBALS['messages'][$key] ?? ''; }
function IncludeModuleLangFile($file)
{
    include dirname($file) . '/lang/' . LANGUAGE_ID . '/' . basename($file);
    $GLOBALS['messages'] = array_replace($GLOBALS['messages'], $MESS);
}

class CJSCore
{
    public static $extensions = [];
    public static $scripts = [];

    public static function RegisterExt($name, $definition)
    {
        self::$extensions[$name] = $definition;
    }

    public static function Init($names)
    {
        foreach ($names as $name) {
            $extension = self::$extensions[$name];
            self::Init($extension['rel'] ?? []);
            foreach ((array)$extension['js'] as $url) {
                self::$scripts[$url] = $url;
            }
        }
    }
}

class Fixture
{
    public $css = [];

    public function getComponent() { return $this; }
    public function getPath() { return '/booking'; }
    public function SetAdditionalCSS($url) { $this->css[] = $url; }

    public function render($template, $guest)
    {
        global $APPLICATION, $source;
        $tables = [];
        foreach ([1, 2, 3, 4] as $id) {
            $tables[] = ['ID' => $id, 'ACTIVE' => 'Y', 'HALL_ID' => 1, 'CAPACITY' => 4, 'NAME' => "#$id"];
        }
        $arResult = [
            'HALLS' => [['ID' => 1, 'NAME' => 'A', 'TABLES' => $tables], ['ID' => 2, 'NAME' => 'B', 'TABLES' => []]],
            'USER_NAME' => $guest ? '' : 'A "B" <C> & D',
            'USER_PHONE' => $guest ? '' : '12345678901',
            'OFFSET' => 0, 'INSTANCE' => 1, 'RESTAURANTS' => [1 => 'A'], 'RESTAURANT_ID' => 1, 'CONTEXT' => 'signed',
            'BOOKING_SETTINGS' => ['ALL_DAY' => 'Y', 'TIME_STEP' => 10, 'OPEN_TIME' => '09:00', 'CLOSE_TIME' => '23:00'],
        ];
        $path = $source . '/templates/' . $template;
        $GLOBALS['messages'] = [];
        IncludeModuleLangFile($path . '/template.php');
        ob_start();
        include $path . '/template.php';
        $html = ob_get_clean();
        $head = '<!doctype html><meta charset="utf-8"><script src="/checks.js"></script>';
        if (is_file($path . '/style.css')) {
            $this->css[] = "/booking/templates/$template/style.css";
        }
        foreach ($this->css as $url) {
            $head .= '<link rel="stylesheet" href="' . $url . '">';
        }
        if (is_file($path . '/script.js')) {
            CJSCore::$scripts[] = "/booking/templates/$template/script.js";
        }
        foreach (CJSCore::$scripts as $url) {
            $head .= '<script src="' . $url . '"></script>';
        }
        return $head . '<body>' . $html;
    }
}

copyAssets($source, $argv[1] . '/booking');
foreach (['css', 'js'] as $dir) {
    copyAssets(dirname(__DIR__) . '/include/' . $dir, $argv[1] . "/local/$dir/restaurant.booking");
}
copy(__DIR__ . '/publicbooking.js', $argv[1] . '/checks.js');
define('LANGUAGE_ID', $argv[2] ?? 'ru');
foreach (['.default', 'one-screen', 'map-modal'] as $index => $template) {
    CJSCore::$scripts = [];
    $APPLICATION = new Fixture();
    $html = $APPLICATION->render($template, LANGUAGE_ID === 'en');
    preg_match('/data-config="([^"]+)"/', $html, $match);
    $config = json_decode(html_entity_decode($match[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
    $specific = [
        [],
        ['GO_TO_PLACE', 'GO_TO_FORM', 'NO_PLACE_SELECTED', 'SELECTED_TABLES', 'LOADING'],
        ['LOADING', 'TABLE_REQUIRED', 'MODAL_BOOKING', 'CHOOSE_TABLE', 'BOOK_TABLE', 'NO_BOOKINGS'],
    ];
    $messages = $config['messages'];
    if (count($messages) !== [75, 80, 72][$index] || in_array('', $messages, true)
        || array_diff(['FEATURES', 'CLEAR_FILTER', 'FILTER_RESET', 'NO_MATCHES'], array_keys($messages))
        || array_diff($specific[$index], array_keys($messages))
        || ($config['mapModal'] ?? false) !== ($index === 2)
        || ($config['defaultHallId'] ?? 0) !== ($index ? 1 : 0)
        || $config['userName'] !== (LANGUAGE_ID === 'en' ? '' : 'A "B" <C> & D')) {
        throw new RuntimeException($template . ' ' . LANGUAGE_ID);
    }
    file_put_contents($argv[1] . "/$index.html", $html);
}
