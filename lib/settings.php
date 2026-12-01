<?php

namespace Restaurant\Booking;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Web\Json;

class BookingSettings
{
    private const MODULE_ID = 'restaurant.booking';
    private const OPTION_NAME = 'booking_settings';
    private const TIME_STEPS = [1, 5, 10, 15, 30, 60];

    public static function getTimeSteps(): array
    {
        return self::TIME_STEPS;
    }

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
        Option::set(self::MODULE_ID, self::OPTION_NAME, Json::encode(self::validate($values)));
    }

    public static function validate($values): array
    {
        if (!is_array($values)) {
            throw new \InvalidArgumentException('Некорректные настройки бронирования.');
        }

        $allDay = $values['ALL_DAY'] ?? null;
        $open = $values['OPEN_TIME'] ?? null;
        $close = $values['CLOSE_TIME'] ?? null;
        $step = $values['TIME_STEP'] ?? null;

        if ($allDay !== 'Y' && $allDay !== 'N') {
            throw new \InvalidArgumentException('Выберите режим работы.');
        }
        if (!is_scalar($step) || !ctype_digit((string)$step)
            || !in_array((int)$step, self::TIME_STEPS, true)) {
            throw new \InvalidArgumentException('Выберите допустимый шаг времени.');
        }
        if ($allDay === 'N' && (!self::isTime($open) || !self::isTime($close) || $open === $close)) {
            throw new \InvalidArgumentException('Укажите разные часы открытия и закрытия в формате ЧЧ:ММ.');
        }

        return [
            'ALL_DAY' => $allDay,
            'OPEN_TIME' => self::isTime($open) ? $open : '09:00',
            'CLOSE_TIME' => self::isTime($close) ? $close : '23:00',
            'TIME_STEP' => (int)$step,
        ];
    }

    public static function validateInterval(\DateTimeImmutable $start, \DateTimeImmutable $end): void
    {
        $settings = self::get();
        if ((int)$start->format('s') !== 0
            || (int)$start->format('i') % $settings['TIME_STEP'] !== 0) {
            throw new \InvalidArgumentException('Время начала должно соответствовать шагу ' . $settings['TIME_STEP'] . ' мин.');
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
            'TIME_STEP' => 1,
        ];
    }

    private static function isTime($value): bool
    {
        return is_string($value)
            && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value) === 1;
    }
}
