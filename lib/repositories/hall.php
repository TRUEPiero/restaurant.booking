<?php
namespace Restaurant\Booking\Repo;
use Bitrix\Main\Entity;

class HallRepositoryTable extends Entity\DataManager
{
    public static function getFilePath()
	{
		return __FILE__;
	}
    
    public static function getTableName () {
        return 'booking_hall';
    } 

    public static function getMap() {
        return array(
            new Entity\IntegerField('ID', array(
                'primary' => true,
                'autocomplete' => true
            )),
            new Entity\IntegerField('RESTAURANT_ID'),
            new Entity\StringField('CODE'),
            new Entity\StringField('NAME'),
            new Entity\TextField('MAP'),
            new Entity\BooleanField('ACTIVE', array('values' => array('N', 'Y'))),
        );
    }
}
?>
