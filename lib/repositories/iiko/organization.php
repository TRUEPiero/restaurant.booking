<?php

namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;

final class IikoOrganizationTable extends Entity\DataManager
{
    public static function getTableName()
    {
        return 'booking_iiko_organization';
    }

    public static function getMap()
    {
        return [
            new Entity\IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new Entity\IntegerField('PROFILE_ID', ['required' => true]),
            new Entity\StringField('API_HOST', ['required' => true]),
            new Entity\StringField('EXTERNAL_ID', ['required' => true]),
            new Entity\StringField('TIMEZONE', ['required' => true]),
            new Entity\TextField('RULES', ['required' => true]),
            new Entity\IntegerField('REVISION', ['required' => true]),
            new Entity\StringField('ACTIVE', ['required' => true]),
            new Entity\TextField('CURSOR_DATA'),
            new Entity\DatetimeField('LAST_SYNC'),
        ];
    }
}
