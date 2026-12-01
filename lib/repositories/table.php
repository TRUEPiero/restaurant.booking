<?php
namespace Restaurant\Booking\Repo;
use Bitrix\Main\Entity;
use Restaurant\Booking\ReservationTableService;

class TableRepositoryTable extends Entity\DataManager
{
    public static function getFilePath()
	{
		return __FILE__;
	}
    
    public static function getTableName () {
        return 'booking_table';
    } 

    // public static function OnBeforeDelete(Entity\Event $event) {
    //     $result = new Entity\EventResult;
    //     $data = $event->getParameter("primary");

    //     ReservationTableService::deleteByTableId($data['ID']);

    //     return $result;
    // }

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
