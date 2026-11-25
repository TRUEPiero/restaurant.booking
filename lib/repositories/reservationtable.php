<?php
namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;

class ReservationTableRepositoryTable extends Entity\DataManager
{
    public static function getTableName()
    {
        return 'booking_reservation_table';
    }

    public static function getMap()
    {
        return array(
            new Entity\IntegerField('RESERVATION_ID', array('primary' => true, 'required' => true)),
            new Entity\IntegerField('TABLE_ID', array('primary' => true, 'required' => true)),
            new Entity\ReferenceField(
                'RESERVATION', 
                ReservationRepositoryTable::class, 
                array('=this.RESERVATION_ID' => 'ref.ID')
            ),
            new Entity\ReferenceField(
                'TABLE', 
                TableRepositoryTable::class, 
                array('=this.TABLE_ID' => 'ref.ID')
            ),
        );
    }
}
