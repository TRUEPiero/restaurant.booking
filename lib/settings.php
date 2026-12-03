<?php

namespace Restaurant\Booking;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Web\Json;

class BookingSettings
{
    private const MODULE_ID = 'restaurant.booking';
    private const OPTION_NAME = 'booking_settings';
    private const TIME_STEP_MINUTES = 10;

    public static function get(): array
    {
        $stored = Option::get(self::MODULE_ID, self::OPTION_NAME, '');
        if ($stored === '') {
            return self::defaults();
        }

        try {
            return self::validate(Json::decode($stored));
        } catch (\Throwable $error) {
            throw new \RuntimeException('Некорректные настройки бронирования.', 0, $error);
        }
    }

    public static function save(array $values): void
    {
        $settings = self::validate($values);
        if ($settings['NOTIFY_MANAGER'] === 'Y') {
            ManagerNotificationService::ensureMailTemplate();
        }
        unset($settings['TIME_STEP']);
        Option::set(self::MODULE_ID, self::OPTION_NAME, Json::encode($settings));
    }

    public static function validate($values): array
    {
        if (!is_array($values)) {
            throw new \InvalidArgumentException('Некорректные настройки бронирования.');
        }

        $allDay = $values['ALL_DAY'] ?? null;
        $open = $values['OPEN_TIME'] ?? null;
        $close = $values['CLOSE_TIME'] ?? null;
        $notifyManager = $values['NOTIFY_MANAGER'] ?? 'N';
        $emailValue = $values['MANAGER_EMAILS'] ?? '';

        if ($allDay !== 'Y' && $allDay !== 'N') {
            throw new \InvalidArgumentException('Выберите режим работы.');
        }
        if ($allDay === 'N' && (!self::isTime($open) || !self::isTime($close) || $open === $close)) {
            throw new \InvalidArgumentException('Укажите разные часы открытия и закрытия в формате ЧЧ:ММ.');
        }
        if ($notifyManager !== 'Y' && $notifyManager !== 'N') {
            throw new \InvalidArgumentException('Выберите режим уведомлений менеджера.');
        }
        if (!is_string($emailValue) && !is_array($emailValue)) {
            throw new \InvalidArgumentException('Укажите корректные адреса менеджеров.');
        }

        $emails = [];
        $emailRows = is_array($emailValue) ? $emailValue : preg_split('/[,;\r\n]+/', $emailValue);
        foreach ($emailRows as $email) {
            if (!is_string($email)) {
                throw new \InvalidArgumentException('Укажите корректные адреса менеджеров.');
            }
            $email = trim($email);
            if ($email === '') {
                continue;
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException('Укажите корректные адреса менеджеров.');
            }
            $emails[strtolower($email)] = $email;
        }
        if ($notifyManager === 'Y' && !$emails) {
            throw new \InvalidArgumentException('Укажите хотя бы один адрес менеджера.');
        }

        return [
            'ALL_DAY' => $allDay,
            'OPEN_TIME' => self::isTime($open) ? $open : '09:00',
            'CLOSE_TIME' => self::isTime($close) ? $close : '23:00',
            'TIME_STEP' => self::TIME_STEP_MINUTES,
            'NOTIFY_MANAGER' => $notifyManager,
            'MANAGER_EMAILS' => implode(', ', $emails),
        ];
    }

    public static function validateInterval(\DateTimeImmutable $start, \DateTimeImmutable $end): void
    {
        $settings = self::get();
        if ((int)$start->format('s') !== 0
            || (int)$start->format('i') % self::TIME_STEP_MINUTES !== 0) {
            throw new \InvalidArgumentException('Время начала должно соответствовать шагу ' . self::TIME_STEP_MINUTES . ' мин.');
        }

        if ($settings['ALL_DAY'] === 'Y') {
            return;
        }

        $day = $start->setTime(0, 0);
        foreach ([$day->modify('-1 day'), $day] as $workDay) {
            [$openHour, $openMinute] = array_map('intval', explode(':', $settings['OPEN_TIME']));
            [$closeHour, $closeMinute] = array_map('intval', explode(':', $settings['CLOSE_TIME']));
            $open = $workDay->setTime($openHour, $openMinute);
            $close = $workDay->setTime($closeHour, $closeMinute);
            if ($close <= $open) {
                $close = $close->modify('+1 day');
            }
            if ($start >= $open && $end <= $close) {
                return;
            }
        }

        throw new \InvalidArgumentException('Весь визит должен проходить в рабочее время ресторана.');
    }

    private static function defaults(): array
    {
        return [
            'ALL_DAY' => 'Y',
            'OPEN_TIME' => '09:00',
            'CLOSE_TIME' => '23:00',
            'TIME_STEP' => self::TIME_STEP_MINUTES,
            'NOTIFY_MANAGER' => 'N',
            'MANAGER_EMAILS' => '',
        ];
    }

    private static function isTime($value): bool
    {
        return is_string($value)
            && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value) === 1;
    }
}
