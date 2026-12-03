<?php

namespace Restaurant\Booking;

use Bitrix\Main\Mail\Event;
use Restaurant\Booking\Repo\HallRepositoryTable;
use Restaurant\Booking\Repo\ReservationRepositoryTable;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable;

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
                'NAME' => 'Новая бронь столика',
                'DESCRIPTION' => implode("\n", [
                    '#EMAIL_TO# - адреса менеджеров',
                    '#RESERVATION_ID# - номер брони',
                    '#CONTACT_NAME# - имя гостя',
                    '#CONTACT_PHONE# - телефон гостя',
                    '#GUEST_COUNT# - количество гостей',
                    '#START_AT# - начало визита',
                    '#END_AT# - окончание визита',
                    '#HALL# - зал',
                    '#TABLES# - столы',
                    '#COMMENT# - комментарий',
                ]),
            ]);
            if (!$typeId) {
                throw new \RuntimeException('Не удалось создать тип почтового события для брони.');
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
            throw new \RuntimeException('Не найден активный сайт для почтового шаблона.');
        }

        $message = new \CEventMessage();
        $messageId = $message->Add([
            'ACTIVE' => 'Y',
            'EVENT_NAME' => self::EVENT_NAME,
            'LID' => $siteIds,
            'EMAIL_FROM' => '#DEFAULT_EMAIL_FROM#',
            'EMAIL_TO' => '#EMAIL_TO#',
            'SUBJECT' => 'Новая бронь №#RESERVATION_ID#',
            'BODY_TYPE' => 'text',
            'MESSAGE' => "Новая заявка на бронирование №#RESERVATION_ID#\n\n"
                . "Гость: #CONTACT_NAME#\n"
                . "Телефон: #CONTACT_PHONE#\n"
                . "Количество гостей: #GUEST_COUNT#\n"
                . "Время визита: #START_AT# — #END_AT#\n"
                . "Зал: #HALL#\n"
                . "Столы: #TABLES#\n"
                . "Комментарий: #COMMENT#\n",
        ]);
        if (!$messageId) {
            throw new \RuntimeException('Не удалось создать почтовый шаблон для брони.');
        }
    }

    public static function notifyCreated(int $reservationId): void
    {
        try {
            $settings = BookingSettings::get();
            if ($settings['NOTIFY_MANAGER'] !== 'Y') {
                return;
            }

            $reservation = ReservationRepositoryTable::getList([
                'select' => [
                    'ID', 'HALL_ID', 'CONTACT_NAME', 'CONTACT_PHONE', 'GUEST_COUNT',
                    'START_AT', 'END_AT', 'COMMENT_TEXT',
                ],
                'filter' => ['=ID' => $reservationId],
                'limit' => 1,
            ])->fetch();
            if (!$reservation) {
                throw new \RuntimeException('Не найдена сохранённая бронь для уведомления.');
            }

            $hallName = 'Не назначено';
            if ((int)$reservation['HALL_ID'] > 0) {
                $hall = HallRepositoryTable::getList([
                    'select' => ['NAME'],
                    'filter' => ['=ID' => (int)$reservation['HALL_ID']],
                    'limit' => 1,
                ])->fetch();
                $hallName = $hall ? $hall['NAME'] : 'Не назначено';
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
                    'HALL' => $hallName,
                    'TABLES' => $tableNames ? implode(', ', $tableNames) : 'Не назначено',
                    'COMMENT' => trim((string)$reservation['COMMENT_TEXT']) ?: 'Нет',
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
