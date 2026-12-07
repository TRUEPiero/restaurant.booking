<?php

namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;

class TableClosureRepositoryTable extends Entity\DataManager
{
    public static function getTableName()
    {
        return 'booking_table_closure';
    }

    public static function getMap()
    {
        return [
            new Entity\IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new Entity\IntegerField('TABLE_ID', ['required' => true]),
            new Entity\DatetimeField('START_AT', ['required' => true]),
            new Entity\DatetimeField('END_AT', ['required' => true]),
            new Entity\TextField('REASON'),
            new Entity\ReferenceField('TABLE', TableRepositoryTable::class, ['=this.TABLE_ID' => 'ref.ID']),
        ];
    }
}
