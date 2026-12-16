<?php

namespace Restaurant\Booking;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Json;

Loc::loadMessages(__FILE__);

class BookingSettings
{
    public const CAPACITY_WARN = 'warn';
    public const CAPACITY_STRICT = 'strict';
    public const CAPACITY_OFF = 'off';
    private const MODULE_ID = 'restaurant.booking';
    private const OPTION_NAME = 'booking_settings';
    private const TIME_STEP_MINUTES = 10;

    public static function get(int $restaurantId = 1): array
    {
        $stored = Option::get(self::MODULE_ID, self::OPTION_NAME . '_' . $restaurantId, '');
        if ($stored === '') {
            return self::defaults();
        }

        try {
            return self::validate(Json::decode($stored));
        } catch (\Throwable $error) {
            throw new \RuntimeException(Loc::getMessage('RB_BOOKING_SETTINGS_INVALID_SETTINGS'), 0, $error);
        }
    }

    public static function save(array $values, int $restaurantId = 1): void
    {
        $settings = self::validate($values);
        if ($settings['NOTIFY_MANAGER'] === 'Y') {
            ManagerNotificationService::ensureMailTemplate();
        }
        unset($settings['TIME_STEP']);
        Option::set(self::MODULE_ID, self::OPTION_NAME . '_' . $restaurantId, Json::encode($settings));
    }

    public static function validate($values): array
    {
        if (!is_array($values)) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_BOOKING_SETTINGS_INVALID_SETTINGS'));
        }

        $allDay = $values['ALL_DAY'] ?? null;
        $open = $values['OPEN_TIME'] ?? null;
        $close = $values['CLOSE_TIME'] ?? null;
        $notifyManager = $values['NOTIFY_MANAGER'] ?? 'N';
        $combineHalls = $values['COMBINE_HALLS'] ?? 'N';
        $emailValue = $values['MANAGER_EMAILS'] ?? '';
        $weekdays = $values['CLOSED_WEEKDAYS'] ?? [];
        $exceptions = $values['DATE_EXCEPTIONS'] ?? [];
        if (!is_array($weekdays) || !is_array($exceptions)) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_BOOKING_SETTINGS_INVALID_CALENDAR'));
        }
        $closedWeekdays = [];
        foreach ($weekdays as $weekday) {
            if (!is_scalar($weekday) || !ctype_digit((string)$weekday) || (int)$weekday < 1 || (int)$weekday > 7) {
                throw new \InvalidArgumentException(Loc::getMessage('RB_BOOKING_SETTINGS_INVALID_WEEKDAY'));
            }
            $closedWeekdays[(int)$weekday] = (int)$weekday;
        }
        sort($closedWeekdays);
        $dateExceptions = [];
        foreach ($exceptions as $exception) {
            if (!is_array($exception)) {
                throw new \InvalidArgumentException(Loc::getMessage('RB_BOOKING_SETTINGS_INVALID_EXCEPTION'));
            }
            $date = (string)($exception['DATE'] ?? '');
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            $mode = (string)($exception['MODE'] ?? '');
            if (!$parsed || $parsed->format('Y-m-d') !== $date || isset($dateExceptions[$date])
                || !in_array($mode, ['closed', 'regular', 'all_day', 'hours'], true)) {
                throw new \InvalidArgumentException(Loc::getMessage('RB_BOOKING_SETTINGS_CHECK_EXCEPTIONS'));
            }
            $exceptionOpen = (string)($exception['OPEN_TIME'] ?? '');
            $exceptionClose = (string)($exception['CLOSE_TIME'] ?? '');
            if ($mode === 'hours' && (!self::isTime($exceptionOpen) || !self::isTime($exceptionClose)
                || $exceptionOpen === $exceptionClose)) {
                throw new \InvalidArgumentException(Loc::getMessage('RB_BOOKING_SETTINGS_DIFFERENT_EXCEPTION_HOURS'));
            }
            $dateExceptions[$date] = ['DATE' => $date, 'MODE' => $mode,
                'OPEN_TIME' => $mode === 'hours' ? $exceptionOpen : '',
                'CLOSE_TIME' => $mode === 'hours' ? $exceptionClose : ''];
        }
        ksort($dateExceptions);

        if ($allDay !== 'Y' && $allDay !== 'N') {
            throw new \InvalidArgumentException(Loc::getMessage('RB_BOOKING_SETTINGS_SELECT_WORK_MODE'));
        }
        if ($allDay === 'N' && (!self::isTime($open) || !self::isTime($close) || $open === $close)) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_BOOKING_SETTINGS_DIFFERENT_HOURS'));
        }
        if ($notifyManager !== 'Y' && $notifyManager !== 'N') {
            throw new \InvalidArgumentException(Loc::getMessage('RB_BOOKING_SETTINGS_SELECT_NOTIFICATION_MODE'));
        }
        if ($combineHalls !== 'Y' && $combineHalls !== 'N') {
            throw new \InvalidArgumentException(Loc::getMessage('RB_BOOKING_SETTINGS_INVALID_COMBINE_HALLS'));
        }
        if (!is_string($emailValue) && !is_array($emailValue)) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_BOOKING_SETTINGS_INVALID_EMAILS'));
        }

        $emails = [];
        $emailRows = is_array($emailValue) ? $emailValue : preg_split('/[,;\r\n]+/', $emailValue);
        foreach ($emailRows as $email) {
            if (!is_string($email)) {
                throw new \InvalidArgumentException(Loc::getMessage('RB_BOOKING_SETTINGS_INVALID_EMAILS'));
            }
            $email = trim($email);
            if ($email === '') {
                continue;
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException(Loc::getMessage('RB_BOOKING_SETTINGS_INVALID_EMAILS'));
            }
            $emails[strtolower($email)] = $email;
        }
        if ($notifyManager === 'Y' && !$emails) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_BOOKING_SETTINGS_EMAIL_REQUIRED'));
        }

        return [
            'ALL_DAY' => $allDay,
            'OPEN_TIME' => self::isTime($open) ? $open : '09:00',
            'CLOSE_TIME' => self::isTime($close) ? $close : '23:00',
            'TIME_STEP' => self::TIME_STEP_MINUTES,
            'NOTIFY_MANAGER' => $notifyManager,
            'COMBINE_HALLS' => $combineHalls,
            'CAPACITY_MODE' => in_array($values['CAPACITY_MODE'] ?? null, [self::CAPACITY_STRICT, self::CAPACITY_OFF], true)
                ? $values['CAPACITY_MODE'] : self::CAPACITY_WARN,
            'MANAGER_EMAILS' => implode(', ', $emails),
            'CLOSED_WEEKDAYS' => array_values($closedWeekdays),
            'DATE_EXCEPTIONS' => array_values($dateExceptions),
        ];
    }

    public static function validateInterval(\DateTimeImmutable $start, \DateTimeImmutable $end, ?array $settings = null): void
    {
        $settings = $settings === null ? self::get() : self::validate($settings);
        if ((int)$start->format('s') !== 0
            || (int)$start->format('i') % self::TIME_STEP_MINUTES !== 0) {
            throw new BookingValidationException(
                BookingFailure::INVALID_TIME_STEP,
                Loc::getMessage('RB_BOOKING_SETTINGS_TIME_STEP', ['#MINUTES#' => self::TIME_STEP_MINUTES])
            );
        }

        if (self::isOpenInterval($start, $end, $settings)) {
            return;
        }

        throw new BookingValidationException(
            BookingFailure::OUTSIDE_WORKING_HOURS,
            Loc::getMessage('RB_BOOKING_SETTINGS_WORKING_HOURS')
        );
    }

    public static function isOpenInterval(\DateTimeImmutable $start, \DateTimeImmutable $end, array $settings): bool
    {
        if ($end <= $start) {
            return false;
        }
        $exceptions = array_column($settings['DATE_EXCEPTIONS'] ?? [], null, 'DATE');
        $closedDays = $settings['CLOSED_WEEKDAYS'] ?? [];
        $intervals = [];
        $first = $start->setTime(0, 0)->modify('-1 day');
        $last = $end->setTime(0, 0);
        for ($day = $first; $day <= $last; $day = $day->modify('+1 day')) {
            $date = $day->format('Y-m-d');
            $exception = $exceptions[$date] ?? null;
            $mode = $exception['MODE'] ?? (in_array((int)$day->format('N'), $closedDays, true) ? 'closed' : 'regular');
            if ($mode === 'closed') {
                continue;
            }
            if ($mode === 'all_day' || ($mode === 'regular' && $settings['ALL_DAY'] === 'Y')) {
                $intervals[] = [$day, $day->modify('+1 day')];
                continue;
            }
            $openTime = $mode === 'hours' ? $exception['OPEN_TIME'] : $settings['OPEN_TIME'];
            $closeTime = $mode === 'hours' ? $exception['CLOSE_TIME'] : $settings['CLOSE_TIME'];
            [$openHour, $openMinute] = array_map('intval', explode(':', $openTime));
            [$closeHour, $closeMinute] = array_map('intval', explode(':', $closeTime));
            $open = $day->setTime($openHour, $openMinute);
            $close = $day->setTime($closeHour, $closeMinute);
            $intervals[] = [$open, $close <= $open ? $close->modify('+1 day') : $close];
        }
        // Закрытый календарный день перекрывает часы предыдущего дня после полуночи.
        foreach ($intervals as &$interval) {
            for ($day = $first; $day <= $last; $day = $day->modify('+1 day')) {
                $date = $day->format('Y-m-d');
                $mode = $exceptions[$date]['MODE'] ?? (in_array((int)$day->format('N'), $closedDays, true) ? 'closed' : 'regular');
                if ($mode === 'closed' && $interval[0] < $day && $interval[1] > $day) {
                    $interval[1] = $day;
                }
            }
        }
        unset($interval);
        usort($intervals, static function ($a, $b) { return $a[0] <=> $b[0]; });
        $coveredUntil = null;
        foreach ($intervals as [$open, $close]) {
            if ($open > $start || $close <= $start) {
                if ($coveredUntil !== null && $open > $coveredUntil) {
                    break;
                }
                continue;
            }
            $coveredUntil = $close;
            if ($coveredUntil >= $end) {
                return true;
            }
        }
        if ($coveredUntil !== null) {
            foreach ($intervals as [$open, $close]) {
                if ($open <= $coveredUntil && $close > $coveredUntil) {
                    $coveredUntil = $close;
                    if ($coveredUntil >= $end) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    private static function defaults(): array
    {
        return [
            'ALL_DAY' => 'Y',
            'OPEN_TIME' => '09:00',
            'CLOSE_TIME' => '23:00',
            'TIME_STEP' => self::TIME_STEP_MINUTES,
            'NOTIFY_MANAGER' => 'N',
            'COMBINE_HALLS' => 'N',
            'CAPACITY_MODE' => self::CAPACITY_WARN,
            'MANAGER_EMAILS' => '',
            'CLOSED_WEEKDAYS' => [],
            'DATE_EXCEPTIONS' => [],
        ];
    }

    private static function isTime($value): bool
    {
        return is_string($value)
            && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value) === 1;
    }
}
