<?php
namespace Restaurant\Booking\Repo;
use Bitrix\Main\Entity;
use Restaurant\Booking\AvailabilityService;

class TableRepositoryTable extends Entity\DataManager
{
    public static function getGroupedByHallIds(array $hallIds): array
    {
        if (!$hallIds) {
            return [];
        }

        $rows = self::getList([
            'filter' => ['@HALL_ID' => array_values(array_unique($hallIds))],
            'order' => ['ID' => 'ASC'],
        ]);
        $tables = [];
        while ($row = $rows->fetch()) {
            $tables[(int)$row['HALL_ID']][] = $row;
        }

        return $tables;
    }

    public static function getFilePath()
	{
		return __FILE__;
	}
    
    public static function getTableName () {
        return 'booking_table';
    } 

    public static function OnBeforeDelete(Entity\Event $event)
    {
        $primary = $event->getParameter('primary');
        AvailabilityService::removeTableClosures((int)$primary['ID']);
        return new Entity\EventResult();
    }

    public static function getMap() {
        return array(
            new Entity\IntegerField('ID', array(
                'primary' => true,
                'autocomplete' => true
            )),
            new Entity\StringField('CODE'),
            new Entity\StringField('NAME'),
            new Entity\IntegerField('HALL_ID', array('required' => true)),
            new Entity\IntegerField('CAPACITY'),
            new Entity\TextField('JOIN_IDS'),
            new Entity\ReferenceField(
                'HALL',
                HallRepositoryTable::class,
                array('=this.HALL_ID' => 'ref.ID')
            ),
            new Entity\BooleanField('ACTIVE', array('values' => array('N', 'Y'))),
        );
    }
}
?>
