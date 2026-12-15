<?php
namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;

class ZoneTable extends Entity\DataManager
{
    public static function getTableName()
    {
        return 'booking_zone';
    }

    public static function getMap()
    {
        return [
            new Entity\IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new Entity\IntegerField('HALL_ID'),
            new Entity\StringField('NAME'),
        ];
    }
}
