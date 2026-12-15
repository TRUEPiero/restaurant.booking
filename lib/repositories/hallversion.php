<?php
namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;

class HallVersionTable extends Entity\DataManager
{
    public static function getTableName()
    {
        return 'booking_hall_version';
    }

    public static function getMap()
    {
        return [
            new Entity\IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new Entity\IntegerField('HALL_ID'),
            new Entity\StringField('NAME'),
            new Entity\IntegerField('AUTHOR_ID'),
            new Entity\DatetimeField('CREATED_AT'),
            new Entity\TextField('MAP'),
        ];
    }
}
