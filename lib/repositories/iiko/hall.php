<?php

namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;

final class IikoHallTable extends Entity\DataManager
{
    public static function getTableName()
    {
        return 'booking_iiko_hall';
    }

    public static function getMap()
    {
        return [
            new Entity\IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new Entity\IntegerField('ORGANIZATION_ID', ['required' => true]),
            new Entity\StringField('GROUP_UUID', ['required' => true]),
            new Entity\StringField('SECTION_UUID', ['required' => true]),
            new Entity\IntegerField('HALL_ID', ['required' => true]),
            new Entity\StringField('ACTIVE', ['required' => true]),
        ];
    }
}
