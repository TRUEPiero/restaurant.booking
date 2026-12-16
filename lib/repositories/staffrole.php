<?php
namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;

final class StaffRoleTable extends Entity\DataManager
{
    public static function getTableName(): string
    {
        return 'booking_staff_role';
    }

    public static function getMap(): array
    {
        return [
            new Entity\IntegerField('RESTAURANT_ID', ['primary' => true]),
            new Entity\IntegerField('GROUP_ID', ['primary' => true]),
            new Entity\StringField('ROLE', ['required' => true]),
        ];
    }
}
