<?php

namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;

final class IikoTableTable extends Entity\DataManager
{
    public static function getTableName()
    {
        return 'booking_iiko_table';
    }

    public static function getMap()
    {
        return [
            new Entity\IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new Entity\IntegerField('ORGANIZATION_ID', ['required' => true]),
            new Entity\IntegerField('HALL_BINDING_ID', ['required' => true]),
            new Entity\IntegerField('TABLE_ID', ['required' => true]),
            new Entity\StringField('TABLE_UUID', ['required' => true]),
            new Entity\StringField('ACTIVE', ['required' => true]),
        ];
    }
}
