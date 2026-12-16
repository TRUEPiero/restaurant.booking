<?php

namespace Restaurant\Booking;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Mail\Event;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\ReservationRepositoryTable;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable;

Loc::loadMessages(__FILE__);

class ManagerNotificationService
{
    private const EVENT_NAME = 'RESTAURANT_BOOKING_NEW_RESERVATION';

    public static function ensureMailTemplate(): void
    {
        $type = \CEventType::GetList([
            'EVENT_NAME' => self::EVENT_NAME,
            'LID' => 'ru',
        ]);
        if (!$type->Fetch()) {
            $typeId = \CEventType::Add([
                'LID' => 'ru',
                'EVENT_NAME' => self::EVENT_NAME,
                'EVENT_TYPE' => 'email',
                'NAME' => Loc::getMessage('RB_NOTIFY_EVENT_NAME'),
                'DESCRIPTION' => implode("\n", [
                    Loc::getMessage('RB_NOTIFY_EVENT_EMAIL_TO'),
                    Loc::getMessage('RB_NOTIFY_EVENT_RESERVATION_ID'),
                    Loc::getMessage('RB_NOTIFY_EVENT_CONTACT_NAME'),
                    Loc::getMessage('RB_NOTIFY_EVENT_CONTACT_PHONE'),
                    Loc::getMessage('RB_NOTIFY_EVENT_GUEST_COUNT'),
                    Loc::getMessage('RB_NOTIFY_EVENT_START_AT'),
                    Loc::getMessage('RB_NOTIFY_EVENT_END_AT'),
                    Loc::getMessage('RB_NOTIFY_EVENT_HALL'),
                    Loc::getMessage('RB_NOTIFY_EVENT_TABLES'),
                    Loc::getMessage('RB_NOTIFY_EVENT_COMMENT'),
                ]),
            ]);
            if (!$typeId) {
                throw new \RuntimeException(Loc::getMessage('RB_NOTIFY_EVENT_CREATE_FAILED'));
            }
        }

        $by = 'id';
        $order = 'asc';
        $templates = \CEventMessage::GetList($by, $order, ['EVENT_NAME' => self::EVENT_NAME]);
        if ($templates->Fetch()) {
            return;
        }

        $siteIds = [];
        $sites = \CSite::GetList($by, $order, ['ACTIVE' => 'Y']);
        while ($site = $sites->Fetch()) {
            $siteIds[] = $site['LID'];
        }
        if (!$siteIds) {
            throw new \RuntimeException(Loc::getMessage('RB_NOTIFY_SITE_NOT_FOUND'));
        }

        $message = new \CEventMessage();
        $messageId = $message->Add([
            'ACTIVE' => 'Y',
            'EVENT_NAME' => self::EVENT_NAME,
            'LID' => $siteIds,
            'EMAIL_FROM' => '#DEFAULT_EMAIL_FROM#',
            'EMAIL_TO' => '#EMAIL_TO#',
            'SUBJECT' => Loc::getMessage('RB_NOTIFY_MAIL_SUBJECT'),
            'BODY_TYPE' => 'text',
            'MESSAGE' => Loc::getMessage('RB_NOTIFY_MAIL_BODY'),
        ]);
        if (!$messageId) {
            throw new \RuntimeException(Loc::getMessage('RB_NOTIFY_TEMPLATE_CREATE_FAILED'));
        }
    }

    public static function notifyCreated(int $reservationId): void
    {
        try {
            $reservation = ReservationRepositoryTable::getList([
                'select' => [
                    'ID', 'RESTAURANT_ID', 'HALL_ID', 'CONTACT_NAME', 'CONTACT_PHONE', 'GUEST_COUNT',
                    'START_AT', 'END_AT', 'COMMENT_TEXT',
                ],
                'filter' => ['=ID' => $reservationId],
                'limit' => 1,
            ])->fetch();
            if (!$reservation) {
                throw new \RuntimeException(Loc::getMessage('RB_NOTIFY_RESERVATION_NOT_FOUND'));
            }

            $restaurantId = (int)$reservation['RESTAURANT_ID'];
            $settings = BookingSettings::get($restaurantId);
            if ($settings['NOTIFY_MANAGER'] !== 'Y') {
                return;
            }
            $restaurant = RestaurantService::find($restaurantId);
            $hallName = Loc::getMessage('RB_NOTIFY_UNASSIGNED');
            if ((int)$reservation['HALL_ID'] > 0) {
                $hall = HallRepositoryTable::getList([
                    'select' => ['NAME'],
                    'filter' => ['=ID' => (int)$reservation['HALL_ID']],
                    'limit' => 1,
                ])->fetch();
                $hallName = $hall ? $hall['NAME'] : Loc::getMessage('RB_NOTIFY_UNASSIGNED');
            }

            $tableNames = [];
            $tables = ReservationTableRepositoryTable::getList([
                'select' => ['TABLE_NAME' => 'TABLE.NAME'],
                'filter' => ['=RESERVATION_ID' => $reservationId],
            ]);
            while ($table = $tables->fetch()) {
                $tableNames[] = $table['TABLE_NAME'];
            }

            $result = Event::send([
                'EVENT_NAME' => self::EVENT_NAME,
                'LID' => SITE_ID,
                'C_FIELDS' => [
                    'EMAIL_TO' => $settings['MANAGER_EMAILS'],
                    'RESERVATION_ID' => (string)$reservationId,
                    'CONTACT_NAME' => $reservation['CONTACT_NAME'],
                    'CONTACT_PHONE' => $reservation['CONTACT_PHONE'],
                    'GUEST_COUNT' => (string)$reservation['GUEST_COUNT'],
                    'START_AT' => $reservation['START_AT']->format('d.m.Y H:i'),
                    'END_AT' => $reservation['END_AT']->format('d.m.Y H:i'),
                    'RESTAURANT' => $restaurant['LABEL'],
                    'HALL' => $restaurant['LABEL'] . ' / ' . $hallName,
                    'TABLES' => $tableNames ? implode(', ', $tableNames) : Loc::getMessage('RB_NOTIFY_UNASSIGNED'),
                    'COMMENT' => trim((string)$reservation['COMMENT_TEXT']) ?: Loc::getMessage('RB_NOTIFY_NO_COMMENT'),
                ],
            ]);
            if (!$result->isSuccess()) {
                throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
            }
        } catch (\Throwable $error) {
            try {
                $logId = \CEventLog::Add([
                    'SEVERITY' => 'ERROR',
                    'AUDIT_TYPE_ID' => 'RESTAURANT_BOOKING_MAIL_ERROR',
                    'MODULE_ID' => 'restaurant.booking',
                    'ITEM_ID' => (string)$reservationId,
                    'DESCRIPTION' => $error->getMessage(),
                ]);
                if (!$logId) {
                    error_log('Restaurant Booking mail notification: ' . $error->getMessage());
                }
            } catch (\Throwable $logError) {
                error_log('Restaurant Booking mail notification: ' . $error->getMessage());
            }
        }
    }
}
