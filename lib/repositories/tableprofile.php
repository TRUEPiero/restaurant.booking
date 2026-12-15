<?php
namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;

class TableProfileTable extends Entity\DataManager
{
    public static function getTableName()
    {
        return 'booking_table_profile';
    }

    public static function getMap()
    {
        return [
            new Entity\IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new Entity\IntegerField('TABLE_ID'),
            new Entity\IntegerField('ZONE_ID'),
        ];
    }
}
