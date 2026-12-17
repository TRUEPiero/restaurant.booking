<?php

use Bitrix\Main\Application;
use Restaurant\Booking\AmoConnection;
use Restaurant\Booking\Install\ModuleFiles;

if (PHP_SAPI !== 'cli') {
    exit;
}

final class BookingTransfer
{
    private const OLD = 'restaurant.booking';
    private const NEW = 'truepiero.booking';
    private const LOCK = 'truepiero_booking_install';
    private const REFERENCES = [
        'b_module' => 'ID',
        'b_option' => 'MODULE_ID',
        'b_option_site' => 'MODULE_ID',
        'b_module_group' => 'MODULE_ID',
        'b_module_to_module' => 'TO_MODULE_ID',
        'b_agent' => 'MODULE_ID',
        'b_file' => 'MODULE_ID',
    ];

    public function __construct(private object $db, private string $root)
    {
    }

    private function moduleDir(string $id): string
    {
        $paths = array_filter([
            $this->root . '/local/modules/' . $id,
            $this->root . '/bitrix/modules/' . $id,
        ], 'is_dir');
        if (count($paths) !== 1 || is_link(reset($paths))) {
            throw new RuntimeException('MODULE_PATH');
        }
        return reset($paths);
    }

    private function references(): array
    {
        $result = [];
        foreach (self::REFERENCES as $table => $column) {
            if ($table === 'b_option_site' && !$this->db->isTableExists($table)) {
                continue;
            }
            $counts = [self::OLD => 0, self::NEW => 0];
            $rows = $this->db->query("SELECT $column AS MID, COUNT(*) AS CNT FROM $table
                WHERE $column IN ('restaurant.booking','truepiero.booking') GROUP BY $column");
            while ($row = $rows->fetch()) {
                $counts[$row['MID']] = (int)$row['CNT'];
            }
            $result[$table] = $counts;
        }
        return $result;
    }

    public static function source(array $refs): string
    {
        $modules = $refs['b_module'];
        if ($modules[self::OLD] + $modules[self::NEW] !== 1) {
            throw new RuntimeException('REGISTRATION');
        }
        $source = $modules[self::OLD] ? self::OLD : self::NEW;
        foreach ($refs as $counts) {
            if ($counts[$source === self::OLD ? self::NEW : self::OLD] !== 0) {
                throw new RuntimeException('TARGET_CONFLICT');
            }
        }
        return $source;
    }

    private function checkSchema(string $id, string $module): void
    {
        $version = $this->db->query("SELECT VALUE FROM b_option WHERE MODULE_ID = '$id' AND NAME = 'schema_version'")->fetch();
        $number = (string)($version['VALUE'] ?? '');
        // На нашем стенде шаг 21 добавлял только отдельную таблицу r_keeper.
        // Сохраняем номер миграции и проверяем общие таблицы ниже.
        if ($number === '21' && $this->db->isTableExists('booking_rkeeper')) {
            $fields = array_change_key_case($this->db->getTableFields('booking_rkeeper'), CASE_UPPER);
            if (array_diff(['CODE', 'PAYLOAD', 'SNAPSHOT'], array_keys($fields))) {
                throw new RuntimeException('SCHEMA_COLUMNS');
            }
        } elseif ($number !== '20') {
            throw new RuntimeException('SCHEMA_VERSION');
        }
        $sql = file_get_contents($module . '/install/db/mysql/install.sql');
        preg_match_all('/^CREATE TABLE (booking_\w+) \((.+)\) ENGINE=/mi', (string)$sql, $tables, PREG_SET_ORDER);
        if (count($tables) !== 17) {
            throw new RuntimeException('SCHEMA_MANIFEST');
        }
        foreach ($tables as [, $name, $definition]) {
            preg_match_all('/(?:^|, )([A-Z_]+) (?:int|varchar|mediumtext|text|datetime|char)\b/i', $definition, $fields);
            $actual = array_change_key_case($this->db->getTableFields($name), CASE_UPPER);
            if (array_diff($fields[1], array_keys($actual))) {
                throw new RuntimeException('SCHEMA_COLUMNS');
            }
        }
        require_once $module . '/lib/integrations/amocrm/connection.php';
        $open = new ReflectionMethod(AmoConnection::class, 'open');
        $accounts = $this->db->query("SELECT CODE, PAYLOAD FROM booking_amo_storage WHERE EXPIRES = 0 AND CODE LIKE 'account:%'");
        while ($account = $accounts->fetch()) {
            $row = json_decode($account['PAYLOAD'], true, 512, JSON_THROW_ON_ERROR);
            if (!empty($row['revoked']) && empty($row['secret'])) {
                continue;
            }
            $open->invoke(null, $row['secret'], substr($account['CODE'], 8) . ':' . $row['account']);
        }
    }

    public function run(bool $apply): array
    {
        if (!$this->db->lock(self::LOCK, 5)) {
            throw new RuntimeException('LOCK');
        }
        try {
            $before = $this->references();
            $id = self::source($before);
            $module = $this->moduleDir(self::NEW);
            $this->checkSchema($id, $module);
            if ($id === self::NEW) {
                return ['status' => 'already-transferred'];
            }
            $old = $this->moduleDir(self::OLD);
            require_once $module . '/install/files.php';
            $files = new ModuleFiles($this->root);
            $files->check($old);
            foreach (array_keys($before) as $table) {
                $engine = $this->db->query("SELECT ENGINE FROM information_schema.TABLES
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'")->fetch();
                if (strtolower($engine['ENGINE'] ?? '') !== 'innodb') {
                    throw new RuntimeException('TRANSACTION_REQUIRED');
                }
            }
            if (!$apply) {
                return ['status' => 'preflight', 'counts' => array_map(static fn($row) => $row[self::OLD], $before)];
            }
            $this->db->startTransaction();
            try {
                $files->install($old);
                // Однократная смена первичного ключа регистрации и составных ключей без удаления модуля.
                // Все имена и значения заданы константами, пользовательские данные не участвуют.
                foreach ($before as $table => $counts) {
                    $column = self::REFERENCES[$table];
                    $this->db->queryExecute("UPDATE $table SET $column = 'truepiero.booking' WHERE $column = 'restaurant.booking'");
                }
                $after = $this->references();
                if (self::source($after) !== self::NEW
                    || array_column($before, self::OLD) !== array_column($after, self::NEW)) {
                    throw new RuntimeException('COUNT_MISMATCH');
                }
                $this->db->commitTransaction();
            } catch (Throwable $error) {
                try {
                    $this->db->rollbackTransaction();
                } finally {
                    $files->rollback();
                }
                throw $error;
            }
            return ['status' => 'transferred-clear-cache-before-restart'];
        } finally {
            $this->db->unlock(self::LOCK);
        }
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}
ini_set('display_errors', '0');
$root = realpath($argv[1] ?? '');
$mode = $argv[2] ?? '--check';
if (empty($argv[1]) || !$root || !is_file($root . '/bitrix/modules/main/include/prolog_before.php')
    || !in_array($mode, ['--check', '--apply-offline'], true)) {
    exit(2);
}
$_SERVER['DOCUMENT_ROOT'] = $root;
// Утилита доступна только из CLI. Пролог не должен выводить веб-форму входа.
define('NOT_CHECK_PERMISSIONS', true);
define('NO_AGENT_CHECK', true);
define('NO_KEEP_STATISTIC', true);
define('DisableEventsCheck', true);
try {
    require $root . '/bitrix/modules/main/include/prolog_before.php';
    $transfer = new BookingTransfer(Application::getConnection(), $_SERVER['DOCUMENT_ROOT']);
    echo json_encode($transfer->run($mode === '--apply-offline'), JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $error) {
    $reason = $error->getFile() === __FILE__ && preg_match('/^[A-Z_]{3,30}$/D', $error->getMessage())
        ? $error->getMessage() : 'CHECK_BACKUP';
    fwrite(STDERR, "TRANSFER_FAILED $reason\n");
    exit(1);
}
