<?php
namespace Restaurant\Booking\Repo;
use Bitrix\Main\Entity;

class TableRepositoryTable extends Entity\DataManager
{
    public static function getFilePath()
	{
		return __FILE__;
	}
    
    public static function getTableName () {
        return 'booking_table';
    } 

    public static function getMap() {
        return array(
            new Entity\IntegerField('ID', array(
                'primary' => true,
                'autocomplete' => true
            )),
            new Entity\StringField('CODE'),
            new Entity\StringField('NAME'),
            new Entity\IntegerField('HALL_ID'),
            new Entity\IntegerField('CAPACITY'),
            new Entity\IntegerField('POS_X'),
            new Entity\IntegerField('POS_Y'),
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
