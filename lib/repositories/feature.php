<?php
namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;

class FeatureTable extends Entity\DataManager
{
    public static function getTableName()
    {
        return 'booking_feature';
    }

    public static function getMap()
    {
        return [
            new Entity\IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new Entity\IntegerField('RESTAURANT_ID'),
            new Entity\StringField('CODE'),
            new Entity\StringField('NAME_RU'),
            new Entity\StringField('NAME_EN'),
            new Entity\StringField('ACTIVE'),
        ];
    }
}
