<?php

namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;

class CrmSyncRepositoryTable extends Entity\DataManager
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_SENDING = 'sending';
    public const STATUS_SENT = 'sent';
    public const STATUS_ERROR = 'error';
    public const PROVIDER_BITRIX24 = 'bitrix24';

    public static function getTableName()
    {
        return 'booking_crm_sync';
    }

    public static function getMap()
    {
        return [
            new Entity\IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new Entity\IntegerField('RESERVATION_ID', ['required' => true]),
            new Entity\StringField('PROVIDER', ['required' => true]),
            new Entity\StringField('PORTAL_ID', ['required' => true]),
            new Entity\StringField('PORTAL_HOST', ['required' => true]),
            new Entity\StringField('MODE', ['required' => true]),
            new Entity\IntegerField('RESPONSIBLE_ID', ['required' => true]),
            new Entity\IntegerField('CATEGORY_ID', ['required' => true]),
            new Entity\StringField('STAGE_ID', ['required' => true]),
            new Entity\TextField('FIELD_MAP'),
            new Entity\StringField('STATUS', ['required' => true]),
            new Entity\IntegerField('ATTEMPTS', ['required' => true]),
            new Entity\IntegerField('REQUESTED_VERSION', ['required' => true]),
            new Entity\TextField('DELIVERY_PROGRESS'),
            new Entity\IntegerField('SOURCE_REVISION', ['default_value' => 0]),
            new Entity\IntegerField('SENT_VERSION', ['required' => true]),
            new Entity\DatetimeField('NEXT_ATTEMPT_AT'),
            new Entity\DatetimeField('CLAIMED_AT'),
            new Entity\StringField('ERROR_CODE'),
            new Entity\IntegerField('CONTACT_ID'),
            new Entity\IntegerField('DEAL_ID'),
            new Entity\IntegerField('LEAD_ID'),
            new Entity\ReferenceField('RESERVATION', ReservationRepositoryTable::class, ['=this.RESERVATION_ID' => 'ref.ID']),
        ];
    }
}
