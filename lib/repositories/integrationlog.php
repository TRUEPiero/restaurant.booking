<?php

namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;

final class IntegrationLogTable extends Entity\DataManager
{
    public static function getTableName()
    {
        return 'booking_integration_log';
    }

    public static function getMap()
    {
        return [
            new Entity\IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new Entity\IntegerField('RESERVATION_ID', ['required' => true]),
            new Entity\DatetimeField('CREATED_AT', ['required' => true]),
            new Entity\StringField('PROVIDER', ['required' => true]),
            new Entity\StringField('OPERATION', ['required' => true]),
            new Entity\IntegerField('REVISION', ['required' => true]),
            new Entity\IntegerField('ATTEMPT', ['required' => true]),
            new Entity\StringField('OUTCOME', ['required' => true]),
            new Entity\StringField('ERROR_CODE'),
        ];
    }
}
