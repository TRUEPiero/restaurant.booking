<?php

namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;

final class IikoIntervalTable extends Entity\DataManager
{
    public static function getTableName()
    {
        return 'booking_iiko_interval';
    }

    public static function getMap()
    {
        return [
            new Entity\IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new Entity\IntegerField('ORGANIZATION_ID', ['required' => true]),
            new Entity\StringField('EXTERNAL_ID', ['required' => true]),
            new Entity\IntegerField('TABLE_ID', ['required' => true]),
            new Entity\ReferenceField('TABLE', TableRepositoryTable::class, ['=this.TABLE_ID' => 'ref.ID']),
            new Entity\DatetimeField('START_AT', ['required' => true]),
            new Entity\DatetimeField('END_AT', ['required' => true]),
            new Entity\StringField('GENERATION', ['required' => true]),
        ];
    }
}
