<?php
namespace Restaurant\Booking;

use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;
use Restaurant\Booking\Repo\RestaurantTable;
use Restaurant\Booking\Repo\HallRepositoryTable;

Loc::loadMessages(__FILE__);

final class RestaurantService
{
    public static function list(bool $activeOnly = false): array
    {
        $rows = RestaurantTable::getList([
            'filter' => $activeOnly ? ['=ACTIVE' => 'Y'] : [],
            'order' => ['ID' => 'ASC'],
        ])->fetchAll();
        $result = [];
        foreach ($rows as $row) {
            $row['LABEL'] = implode(' · ', array_filter([$row['NAME'], $row['ADDRESS']]));
            $result[(int)$row['ID']] = $row;
        }
        return $result;
    }

    public static function find(int $id, bool $activeOnly = false): array
    {
        $row = $id > 0 ? RestaurantTable::getById($id)->fetch() : false;
        if (!$row || ($activeOnly && $row['ACTIVE'] !== 'Y')) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_RESTAURANT_UNAVAILABLE'));
        }
        $row['LABEL'] = implode(' · ', array_filter([$row['NAME'], $row['ADDRESS']]));
        return $row;
    }

    public static function forHall(int $id): int
    {
        $row = HallRepositoryTable::getList([
            'select' => ['RESTAURANT_ID'], 'filter' => ['=ID' => $id], 'limit' => 1,
        ])->fetch();
        if (!$row) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_RESTAURANT_UNAVAILABLE'));
        }
        return (int)$row['RESTAURANT_ID'];
    }

    public static function now(int $id): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone(self::find($id)['TIMEZONE']));
    }

    // Плановые даты в БД представлены местными часами без смещения.
    public static function wallNow(int $id): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::now($id)->format('Y-m-d H:i:s'));
    }

    public static function save(int $id, array $input): int
    {
        $fields = [
            'NAME' => trim((string)($input['NAME'] ?? '')),
            'ADDRESS' => trim((string)($input['ADDRESS'] ?? '')),
            'TIMEZONE' => (string)($input['TIMEZONE'] ?? ''),
            'ACTIVE' => ($input['ACTIVE'] ?? '') === 'Y' ? 'Y' : 'N',
        ];
        if ($id < 0 || $fields['NAME'] === '' || mb_strlen($fields['NAME']) > 255
            || ($fields['ADDRESS'] === '' && $id !== RestaurantTable::PRIMARY_ID)
            || mb_strlen($fields['ADDRESS']) > 500
            || !in_array($fields['TIMEZONE'], \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            throw new \InvalidArgumentException(Loc::getMessage('RB_RESTAURANT_INVALID'));
        }

        $connection = Application::getConnection();
        $locks = AvailabilityLocks::catalog();
        try {
            if ($id && self::find($id)['ACTIVE'] === 'Y' && $fields['ACTIVE'] === 'N'
                && ($input['CONFIRM_DISABLE'] ?? '') !== 'Y') {
                throw new \InvalidArgumentException(Loc::getMessage('RB_RESTAURANT_CONFIRM'));
            }
            $connection->startTransaction();
            try {
                $result = $id ? RestaurantTable::update($id, $fields) : RestaurantTable::add($fields);
                if (!$result->isSuccess()) {
                    throw new \RuntimeException(Loc::getMessage('RB_RESTAURANT_INVALID'));
                }
                if (!$id) {
                    $id = (int)$result->getId();
                    SchemaMigrator::seedFeatures($id);
                }
                if (array_key_exists('staff', $input)) {
                    StaffAccess::replace($id, $input['staff']);
                }
                $connection->commitTransaction();
                return $id;
            } catch (\Throwable $error) {
                $connection->rollbackTransaction();
                throw $error;
            }
        } finally {
            $locks->release();
        }
    }
}
