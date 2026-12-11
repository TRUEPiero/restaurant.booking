<?php

IncludeModuleLangFile(__FILE__);
if (class_exists("restaurant_booking"))
	return;

class restaurant_booking extends CModule
{
    /**
     * ID модуля
     *
     * @var string
     */
    public  $MODULE_ID;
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
        include_once(__DIR__ . '/version.php');

        $this->MODULE_VERSION = $arModuleVersion['VERSION'];
        $this->MODULE_VERSION_DATE = $arModuleVersion['VERSION_DATE'];
        $this->MODULE_ID = "restaurant.booking";
        
        $this->MODULE_NAME = GetMessage("MODULE_NAME");
        $this->MODULE_DESCRIPTION = GetMessage("MODULE_DESCRIPTION");

        $this->PARTNER_NAME = "True Piero";
        $this->PARTNER_URI = "https://piero.ru";
    }

    

	function GetModuleTasks()
	{
		return array();
	}

	function InstallDB()
	{
		global $DB, $APPLICATION, $DBType;
		$this->errors = $DB->RunSQLBatch(__DIR__ . "/db/".$DBType."/install.sql");
		if ($this->errors !== false)
		{
			$APPLICATION->ThrowException(implode("<br>", $this->errors));
			return false;
		}

        return true;
	}

	function UnInstallDB()
	{
		global $DB, $APPLICATION, $DBType;
		$this->errors = $DB->RunSQLBatch(__DIR__ . "/db/".$DBType."/uninstall.sql");
		if ($this->errors !== false)
		{
			$APPLICATION->ThrowException(implode("<br>", $this->errors));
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

	function InstallFiles()
	{
        CopyDirFiles(
            __DIR__ . "/admin",
            $_SERVER["DOCUMENT_ROOT"] . "/bitrix/admin",
            true,
            true
        );

		CopyDirFiles(
            __DIR__ . "/components",
            $_SERVER["DOCUMENT_ROOT"] . "/local/components/restaurant",
            true,
            true
        );

        CopyDirFiles(
            __DIR__ . "/../include/js",
            $_SERVER["DOCUMENT_ROOT"] . "/local/js/restaurant.booking",
            true,
            true
        );

        CopyDirFiles(
            __DIR__ . "/../include/css",
            $_SERVER["DOCUMENT_ROOT"] . "/local/css/restaurant.booking",
            true,
            true
        );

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
            'NAME' => GetMessage('RB_SEED_MAIN_HALL'),
            'ACTIVE' => 'Y',
        ], $map);

        $gardenMap = $this->loadStarterMap('starter-garden-hall.json');
        \Restaurant\Booking\HallService::save(0, [
            'CODE' => 'sample-garden-hall',
            'NAME' => GetMessage('RB_SEED_GARDEN_HALL'),
            'ACTIVE' => 'Y',
        ], $gardenMap);
    }

    private function loadStarterMap(string $fileName): string
    {
        $map = file_get_contents(__DIR__ . '/seed/' . $fileName);
        if ($map === false) {
            throw new \RuntimeException(GetMessage('RB_SEED_MAP_READ_FAILED'));
        }

        $labels = [
            '@MAIN_HALL_LABEL@' => GetMessage('RB_SEED_MAIN_HALL_LABEL'),
            '@GARDEN_HALL_LABEL@' => GetMessage('RB_SEED_GARDEN_HALL_LABEL'),
            '@LOUNGE_LABEL@' => GetMessage('RB_SEED_LOUNGE_LABEL'),
        ];
        for ($number = 1; $number <= 10; $number++) {
            $labels['@TABLE_' . $number . '@'] = GetMessage('RB_SEED_TABLE', ['#NUMBER#' => $number]);
        }
        $replacements = [];
        foreach ($labels as $token => $label) {
            $replacements['"' . $token . '"'] = \Bitrix\Main\Web\Json::encode($label, JSON_UNESCAPED_UNICODE);
        }

        return strtr($map, $replacements);
    }

	function UnInstallFiles()
	{

        DeleteDirFiles(
            __DIR__ . "/admin",
            $_SERVER["DOCUMENT_ROOT"] . "/bitrix/admin"
        );

        DeleteDirFilesEx('/local/components/restaurant/map');
        DeleteDirFilesEx('/local/components/restaurant/table.booking');

        DeleteDirFilesEx('/local/js/restaurant.booking');
        DeleteDirFilesEx('/local/css/restaurant.booking');

		return true;
	}

	function DoInstall()
	{
		global $USER;

		if ($USER->IsAdmin())
		{
			if ($this->InstallDB())
			{
		        RegisterModule($this->MODULE_ID);
				$this->InstallEvents();
				$this->InstallFiles();
				$this->installStarterHall();
			}
			$GLOBALS["errors"] = $this->errors;			
		}

        return true;
	}

	function DoUninstall()
	{	
		global $USER;
		if ($USER->IsAdmin())
		{			
			if($this->UnInstallDB()) {
        		UnRegisterModule($this->MODULE_ID);
                $this->UnInstallEvents();
                $this->UnInstallFiles();
            }
		}

        return true;
	}
}
