<?php
namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;
use Restaurant\Booking\ReservationTableService;

class ReservationRepositoryTable extends Entity\DataManager
{
    const STATUS_NEW = 1;
    const STATUS_CANCELED = 2;
    const STATUS_APPROVED = 3;
    const STATUS_SUCCESS = 4;
    const STATUS_FAILED = 5;
    const STATUS_ARRIVED = 6;
    const SOURCE_PUBLIC = 'public';
    const SOURCE_PHONE = 'phone';
    const SOURCE_WALK_IN = 'walk_in';
    const SOURCE_WAITLIST = 'waitlist';
    const OCCUPYING_STATUSES = [self::STATUS_NEW, self::STATUS_APPROVED, self::STATUS_ARRIVED];

    public static function countMatching(array $filter, array $runtime): int
    {
        if (!$runtime) {
            return (int)self::getCount($filter);
        }

        $runtime[] = new Entity\ExpressionField('TOTAL', 'COUNT(DISTINCT %s)', ['ID']);
        $row = self::getList([
            'select' => ['TOTAL'],
            'filter' => $filter,
            'runtime' => $runtime,
        ])->fetch();

        return (int)$row['TOTAL'];
    }

    public static function getTableName()
    {
        return 'booking_reservation';
    }

    public static function OnBeforeDelete(Entity\Event $event) {
        $result = new Entity\EventResult;
        $data = $event->getParameter("primary");

        ReservationTableService::deleteByReservationId($data['ID']);

        return $result;
    }

    public static function getMap()
    {
        return array(
            new Entity\IntegerField('ID', array('primary' => true, 'autocomplete' => true)),
            new Entity\IntegerField('RESTAURANT_ID'),
            new Entity\ReferenceField('RESTAURANT', RestaurantTable::class, ['=this.RESTAURANT_ID' => 'ref.ID']),
            new Entity\IntegerField('USER_ID'),
            new Entity\ReferenceField(
                'USER',
                'Bitrix\Main\User',
                array('=this.USER_ID' => 'ref.ID')
            ),
            new Entity\IntegerField('HALL_ID'),
            new Entity\StringField('CONTACT_NAME'),
            new Entity\StringField('CONTACT_PHONE'),
            new Entity\EnumField('SOURCE', ['values' => [self::SOURCE_PUBLIC, self::SOURCE_PHONE, self::SOURCE_WALK_IN, self::SOURCE_WAITLIST], 'default_value' => self::SOURCE_PUBLIC]),
            new Entity\IntegerField('SYNC_REVISION', ['default_value' => 0]),
            new Entity\TextField('SYNC_ROUTES'),
            new Entity\IntegerField('GUEST_COUNT'),
            new Entity\ReferenceField(
                'HALL',
                HallRepositoryTable::class,
                array('=this.HALL_ID' => 'ref.ID')
            ),
            new Entity\DatetimeField('START_AT', array('required' => true)),
            new Entity\DatetimeField('ARRIVED_AT'),
            new Entity\DatetimeField('COMPLETED_AT'),
            new Entity\DatetimeField('END_AT', array('required' => true)),
            new Entity\EnumField(
                'STATUS', 
                array(
                    'values' => array(
                        self::STATUS_NEW, 
                        self::STATUS_CANCELED, 
                        self::STATUS_APPROVED,
                        self::STATUS_SUCCESS,
                        self::STATUS_FAILED,
                        self::STATUS_ARRIVED,
                    ), 
                    'default_value' => self::STATUS_NEW
                )
            ),


            new Entity\TextField('COMMENT_TEXT'),
            new Entity\DatetimeField('CREATED_AT', array('required' => true)),
        );
    }
}
