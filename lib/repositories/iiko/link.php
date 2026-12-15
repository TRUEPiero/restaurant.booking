<?php

namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;

final class IikoLinkTable extends Entity\DataManager
{
    public static function getTableName()
    {
        return 'booking_iiko_link';
    }

    public static function getMap()
    {
        return [
            new Entity\IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new Entity\IntegerField('ORGANIZATION_ID', ['required' => true]),
            new Entity\IntegerField('RESERVATION_ID'),
            new Entity\StringField('EXTERNAL_ID'),
            new Entity\StringField('STATE', ['required' => true]),
            new Entity\StringField('RECEIVED_REVISION'),
            new Entity\IntegerField('SENT_REVISION', ['required' => true]),
            new Entity\IntegerField('TARGET_REVISION', ['required' => true]),
            new Entity\StringField('COMMAND_ID'),
            new Entity\StringField('OPERATION'),
            new Entity\IntegerField('ATTEMPTS', ['required' => true]),
            new Entity\DatetimeField('LEASE_UNTIL'),
            new Entity\DatetimeField('NEXT_RUN'),
            new Entity\TextField('SNAPSHOT'),
        ];
    }
}
