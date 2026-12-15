<?php

namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;

final class IikoEventTable extends Entity\DataManager
{
    public static function getTableName()
    {
        return 'booking_iiko_event';
    }

    public static function getMap()
    {
        return [
            new Entity\IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new Entity\IntegerField('ORGANIZATION_ID', ['required' => true]),
            new Entity\StringField('EVENT_HASH', ['required' => true]),
            new Entity\StringField('STATE', ['required' => true]),
            new Entity\TextField('PAYLOAD'),
            new Entity\DatetimeField('CREATED_AT', ['required' => true]),
            new Entity\DatetimeField('EXPIRES_AT', ['required' => true]),
            new Entity\DatetimeField('LEASE_UNTIL'),
        ];
    }
}
