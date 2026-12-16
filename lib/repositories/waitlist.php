<?php

namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;

class WaitlistRepositoryTable extends Entity\DataManager
{
    const STATUS_WAITING = 'waiting';
    const STATUS_BOOKED = 'booked';
    const STATUS_CLOSED = 'closed';

    public static function getTableName()
    {
        return 'booking_waitlist';
    }

    public static function getMap()
    {
        return [
            new Entity\IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new Entity\DatetimeField('REQUESTED_AT', ['required' => true]),
            new Entity\DatetimeField('END_AT', ['required' => true]),
            new Entity\IntegerField('GUEST_COUNT', ['required' => true]),
            new Entity\StringField('CONTACT_NAME'),
            new Entity\StringField('CONTACT_PHONE'),
            new Entity\TextField('COMMENT_TEXT'),
            new Entity\IntegerField('RESTAURANT_ID'),
            new Entity\IntegerField('HALL_ID'),
            new Entity\IntegerField('TABLE_ID'),
            new Entity\EnumField('STATUS', [
                'values' => [self::STATUS_WAITING, self::STATUS_BOOKED, self::STATUS_CLOSED],
                'default_value' => self::STATUS_WAITING,
            ]),
            new Entity\IntegerField('RESERVATION_ID'),
            new Entity\DatetimeField('CREATED_AT', ['required' => true]),
            new Entity\ReferenceField('RESERVATION', ReservationRepositoryTable::class, ['=this.RESERVATION_ID' => 'ref.ID']),
            new Entity\ReferenceField('TABLE', TableRepositoryTable::class, ['=this.TABLE_ID' => 'ref.ID']),
        ];
    }
}
