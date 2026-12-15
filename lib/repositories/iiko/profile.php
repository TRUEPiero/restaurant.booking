<?php

namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;

final class IikoProfileTable extends Entity\DataManager
{
    public static function getTableName()
    {
        return 'booking_iiko_profile';
    }

    public static function getMap()
    {
        return [
            new Entity\IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new Entity\StringField('NAME', ['required' => true]),
            new Entity\StringField('API_HOST', ['required' => true]),
            new Entity\StringField('SECRET_REF', ['required' => true]),
            new Entity\IntegerField('REVISION', ['required' => true]),
            new Entity\StringField('ACTIVE', ['required' => true]),
        ];
    }
}
