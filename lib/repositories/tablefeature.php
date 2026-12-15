<?php
namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;

class TableFeatureTable extends Entity\DataManager
{
    public static function getTableName()
    {
        return 'booking_table_feature';
    }

    public static function getMap()
    {
        return [
            new Entity\IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new Entity\IntegerField('TABLE_ID'),
            new Entity\IntegerField('FEATURE_ID'),
        ];
    }
}
