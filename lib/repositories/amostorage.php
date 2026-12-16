<?php

namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;
use Bitrix\Main\Web\Json;

class AmoStorageTable extends Entity\DataManager
{
    public static function getTableName(): string
    {
        return 'booking_amo_storage';
    }

    public static function getMap(): array
    {
        return [
            new Entity\StringField('CODE', ['primary' => true]),
            new Entity\TextField('PAYLOAD'),
            new Entity\IntegerField('EXPIRES'),
        ];
    }

    public static function read(string $code): array
    {
        $row = self::getById($code)->fetch();
        if (!$row || ($row['EXPIRES'] && $row['EXPIRES'] <= time())) {
            return [];
        }
        return Json::decode($row['PAYLOAD']);
    }

    public static function write(string $code, array $data, int $expires = 0): void
    {
        $fields = ['PAYLOAD' => Json::encode($data), 'EXPIRES' => $expires];
        $result = self::getById($code)->fetch()
            ? self::update($code, $fields)
            : self::add(['CODE' => $code] + $fields);
        if (!$result->isSuccess()) {
            throw new \RuntimeException('CRM_STATE_ERROR');
        }
    }

    public static function remove(string $code): void
    {
        if (!self::delete($code)->isSuccess()) {
            throw new \RuntimeException('CRM_STATE_ERROR');
        }
    }

    public static function purge(): void
    {
        $rows = self::getList(['select' => ['CODE'], 'filter' => ['>EXPIRES' => 0, '<=EXPIRES' => time()], 'limit' => 100]);
        while ($row = $rows->fetch()) {
            self::remove($row['CODE']);
        }
    }
}
