<?php
namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;

final class RestaurantTable extends Entity\DataManager
{
    public const PRIMARY_ID = 1;

    public static function getTableName(): string
    {
        return 'booking_restaurant';
    }

    public static function getMap(): array
    {
        return [
            new Entity\IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new Entity\StringField('NAME', ['required' => true]),
            new Entity\StringField('ADDRESS'),
            new Entity\StringField('TIMEZONE', ['required' => true]),
            new Entity\StringField('ACTIVE', ['default_value' => 'N']),
        ];
    }
}
