<?php

IncludeModuleLangFile(__FILE__);
if (class_exists("truepiero_booking"))
	return;

class truepiero_booking extends CModule
{
    /**
     * ID модуля
     *
     * @var string
     */
    public  $MODULE_ID;
    public $MODULE_GROUP_RIGHTS = 'Y';
    private $createdTables = [];
    /**
     * версия модуля
     *
     * @var string
     */
    public  $MODULE_VERSION;
    /**
     * дата релиза версии модуля
     *
     * @var string
     */
    public  $MODULE_VERSION_DATE;
    /**
     * название модуля
     *
     * @var string
     */
    public  $MODULE_NAME;
    /**
     * описание модуля
     *
     * @var string
     */
    public  $MODULE_DESCRIPTION;
    /**
     * имя партнера выпустившего модуль
     *
     * @var string
     */
    public  $PARTNER_NAME;
    /**
     * ссылка на рисурс партнера выпустившего модуль
     *
     * @var string
     */
    public  $PARTNER_URI;
    /**
     * в конструкторе заполняем свойства
     *
     * @return void
     */
    function __construct()
    {
        $arModuleVersion = array();
        include __DIR__ . '/version.php';

        $this->MODULE_VERSION = $arModuleVersion['VERSION'];
        $this->MODULE_VERSION_DATE = $arModuleVersion['VERSION_DATE'];
        $this->MODULE_ID = "truepiero.booking";
        
        $this->MODULE_NAME = GetMessage("MODULE_NAME");
        $this->MODULE_DESCRIPTION = GetMessage("MODULE_DESCRIPTION");

        $this->PARTNER_NAME = "Vladislav Akbashev";
        $this->PARTNER_URI = 'https://github.com/TRUEPiero';
    }

    

	function GetModuleTasks()
	{
		return array();
	}

	function InstallDB()
	{
        $connection = \Bitrix\Main\Application::getConnection();
        // MySQL фиксирует DDL отдельно. В откат попадают только успешные CREATE этого запуска.
        foreach ($this->schema() as $name => $statement) {
            $connection->queryExecute($statement);
            $this->createdTables[] = $name;
        }
        return true;
	}

	function UnInstallDB()
	{
		global $DB, $APPLICATION;
		if ($DB->RunSQLBatch(__DIR__ . '/db/mysql/uninstall.sql') !== false)
		{
			$APPLICATION->ThrowException(GetMessage('RB_REMOVE_FAILED'));
			return false;
		}
		return true;
	}

	function InstallEvents()
	{
		if (!\Bitrix\Main\Loader::includeModule($this->MODULE_ID)) {
			throw new \RuntimeException(GetMessage('RB_MAIL_MODULE_MISSING'));
		}
		\Restaurant\Booking\ManagerNotificationService::ensureMailTemplate();
		\Restaurant\Booking\SchemaMigrator::ensureAgent();

        RegisterModuleDependences(
            'main',
            'OnBuildGlobalMenu',
            $this->MODULE_ID,
            'Restaurant\\Booking\\EventHandler',
            'onBuildGlobalMenu'
        );
        RegisterModuleDependences(
            'main',
            'OnProlog',
            $this->MODULE_ID,
            'Restaurant\\Booking\\EventHandler',
            'onProlog'
        );
		return true;
	}

	function UnInstallEvents()
	{
        \CAgent::RemoveAgent('\\Restaurant\\Booking\\CrmSyncService::runAgent();', $this->MODULE_ID);
        UnRegisterModuleDependences(
            'main',
            'OnBuildGlobalMenu',
            $this->MODULE_ID,
            'Restaurant\\Booking\\EventHandler',
            'onBuildGlobalMenu'
        );
        UnRegisterModuleDependences(
            'main',
            'OnProlog',
            $this->MODULE_ID,
            'Restaurant\\Booking\\EventHandler',
            'onProlog'
        );
		return true;
	}

    private function schema(): array
    {
        $sql = file_get_contents(__DIR__ . '/db/mysql/install.sql');
        if (!$sql) {
            throw new RuntimeException('RB_INSTALL_FILES');
        }
        $schema = [];
        foreach (explode(';', rtrim($sql, "; \r\n\t")) as $statement) {
            $statement = trim($statement);
            if (!preg_match('/^CREATE TABLE (booking_\w+)\s*\(/i', $statement, $match) || isset($schema[$match[1]])) {
                throw new RuntimeException('RB_INSTALL_FILES');
            }
            $schema[$match[1]] = $statement;
        }
        return $schema;
    }

    private function hasSavedData(): bool
    {
        $connection = \Bitrix\Main\Application::getConnection();
        $tables = array_keys($this->schema());
        $existing = array_filter($tables, [$connection, 'isTableExists']);
        if (!$existing) {
            if (\Bitrix\Main\Config\Option::getForModule($this->MODULE_ID)) {
                throw new RuntimeException('RB_INSTALL_CONFLICT');
            }
            return false;
        }
        if (count($existing) !== count($tables)
            || \Bitrix\Main\Config\Option::get($this->MODULE_ID, 'retained_data', 'N') !== 'Y') {
            throw new RuntimeException('RB_INSTALL_CONFLICT');
        }
        return true;
    }

    private function installStarterHall(): void
    {
        if (\Restaurant\Booking\Repo\HallRepositoryTable::getCount() > 0) {
            return;
        }
        $existing = \Restaurant\Booking\Repo\HallRepositoryTable::getList([
            'select' => ['ID'],
            'filter' => ['=CODE' => 'sample-main-hall'],
            'limit' => 1,
        ])->fetch();
        if ($existing) {
            return;
        }

        $map = $this->loadStarterMap('starter-hall.json');
        \Restaurant\Booking\HallService::save(0, [
            'CODE' => 'sample-main-hall',
            'RESTAURANT_ID' => \Restaurant\Booking\Repo\RestaurantTable::PRIMARY_ID,
            'NAME' => GetMessage('RB_SEED_MAIN_HALL'),
            'ACTIVE' => 'Y',
        ], $map);

        $gardenMap = $this->loadStarterMap('starter-garden-hall.json');
        \Restaurant\Booking\HallService::save(0, [
            'CODE' => 'sample-garden-hall',
            'RESTAURANT_ID' => \Restaurant\Booking\Repo\RestaurantTable::PRIMARY_ID,
            'NAME' => GetMessage('RB_SEED_GARDEN_HALL'),
            'ACTIVE' => 'Y',
        ], $gardenMap);
    }

    private function loadStarterMap(string $fileName): string
    {
        return \Restaurant\Booking\HallLayouts::starter($fileName);
    }

    public function DoInstall()
    {
        global $USER, $APPLICATION;

        if (!$USER->IsAdmin() || !check_bitrix_sessid()) {
            return false;
        }
        if (PHP_VERSION_ID < 80100 || !extension_loaded('mbstring')
            || \Bitrix\Main\Application::getConnection()->getType() !== 'mysql') {
            $APPLICATION->ThrowException(GetMessage('RB_INSTALL_ENV'));
            return false;
        }
        require_once __DIR__ . '/files.php';
        $connection = \Bitrix\Main\Application::getConnection();
        if (!$connection->lock('truepiero_booking_install', 5)) {
            $APPLICATION->ThrowException(GetMessage('RB_INSTALL_CONFLICT'));
            return false;
        }
        $this->createdTables = [];
        $registered = false;
        $files = null;
        try {
            if (IsModuleInstalled('restaurant.booking') || IsModuleInstalled($this->MODULE_ID)) {
                throw new RuntimeException('RB_INSTALL_CONFLICT');
            }
            $retained = $this->hasSavedData();
            $files = new \Restaurant\Booking\Install\ModuleFiles($_SERVER['DOCUMENT_ROOT']);
            $files->install();
            if (!$retained && !$this->InstallDB()) {
                throw new RuntimeException('RB_INSTALL_FAILED');
            }
            RegisterModule($this->MODULE_ID);
            $registered = true;
            $this->InstallEvents();
            if (!$retained) {
                $this->installStarterHall();
            }
            \Bitrix\Main\Config\Option::set($this->MODULE_ID, 'retained_data', 'N');
            $this->createdTables = [];
            return true;
        } catch (\Throwable $error) {
            $key = $error->getMessage() === 'RB_INSTALL_CONFLICT' ? 'RB_INSTALL_CONFLICT' : 'RB_INSTALL_FAILED';
            try {
                if ($registered) {
                    $this->UnInstallEvents();
                    UnRegisterModule($this->MODULE_ID);
                }
                if ($this->createdTables) {
                    foreach (array_reverse($this->createdTables) as $table) {
                        $connection->queryExecute('DROP TABLE ' . $table);
                    }
                    if ($registered) {
                        \Bitrix\Main\Config\Option::delete($this->MODULE_ID);
                    }
                }
            } catch (\Throwable $rollbackError) {
                $key = 'RB_INSTALL_ROLLBACK';
            }
            try {
                if ($files) {
                    $files->rollback();
                }
            } catch (\Throwable $rollbackError) {
                $key = 'RB_INSTALL_ROLLBACK';
            }
            $APPLICATION->ThrowException(GetMessage($key));
            return false;
        } finally {
            $connection->unlock('truepiero_booking_install');
        }
    }

    public function DoUninstall()
    {
        global $USER, $APPLICATION;

        if (!$USER->IsAdmin() || !check_bitrix_sessid()) {
            return false;
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_POST['rb_confirm'] ?? '') !== 'Y') {
            $APPLICATION->IncludeAdminFile(GetMessage('RB_REMOVE_TITLE'), __DIR__ . '/remove.php');
            return;
        }

        require_once __DIR__ . '/files.php';
        $connection = \Bitrix\Main\Application::getConnection();
        if (!$connection->lock('truepiero_booking_install', 5)) {
            $APPLICATION->ThrowException(GetMessage('RB_INSTALL_CONFLICT'));
            return false;
        }
        try {
            if (!IsModuleInstalled($this->MODULE_ID) || IsModuleInstalled('restaurant.booking')) {
                throw new RuntimeException('RB_INSTALL_CONFLICT');
            }
            $files = new \Restaurant\Booking\Install\ModuleFiles($_SERVER['DOCUMENT_ROOT']);
            $this->UnInstallEvents();
            if (($_POST['rb_purge'] ?? '') === 'Y') {
                if (!$this->UnInstallDB()) {
                    return false;
                }
                $media = \Bitrix\Main\FileTable::getList([
                    'select' => ['ID'],
                    'filter' => ['=MODULE_ID' => $this->MODULE_ID],
                ]);
                while ($file = $media->fetch()) {
                    \CFile::Delete((int)$file['ID']);
                }
                if (\Bitrix\Main\FileTable::getCount(['=MODULE_ID' => $this->MODULE_ID])) {
                    throw new RuntimeException('RB_REMOVE_FAILED');
                }
                \Bitrix\Main\Config\Option::delete($this->MODULE_ID);
            } else {
                \Bitrix\Main\Config\Option::set($this->MODULE_ID, 'retained_data', 'Y');
            }
            $files->remove();
            UnRegisterModule($this->MODULE_ID);
            return true;
        } catch (\Throwable $error) {
            $APPLICATION->ThrowException(GetMessage('RB_REMOVE_FAILED'));
            return false;
        } finally {
            $connection->unlock('truepiero_booking_install');
        }
    }
}
