<?php
namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;

class HallMediaTable extends Entity\DataManager
{
    public static function getTableName()
    {
        return 'booking_hall_media';
    }

    public static function getMap()
    {
        return [
            new Entity\IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new Entity\IntegerField('HALL_ID'),
            new Entity\IntegerField('TABLE_ID'),
            new Entity\IntegerField('ZONE_ID'),
            new Entity\IntegerField('FILE_ID'),
            new Entity\IntegerField('SORT'),
            new Entity\StringField('KIND'),
            new Entity\DatetimeField('CREATED_AT'),
        ];
    }
}
