<?php

namespace Restaurant\Booking\Repo;

use Bitrix\Main\Entity;
use Bitrix\Main\Web\Json;

final class RKeeperTable extends Entity\DataManager
{
    public static function getTableName(): string
    {
        return 'booking_rkeeper';
    }

    public static function getMap(): array
    {
        return [
            new Entity\StringField('CODE', ['primary' => true]),
            new Entity\TextField('PAYLOAD', ['required' => true]),
            new Entity\TextField('SNAPSHOT'),
        ];
    }

    public static function read(string $code): array
    {
        $row = self::getById($code)->fetch();
        return $row ? Json::decode($row['PAYLOAD']) : [];
    }

    public static function write(string $code, array $data): void
    {
        $snapshot = null;
        if (!empty($data['enabled']) && $data['mode'] !== 'off') {
            $snapshot = Json::encode(array_intersect_key($data, array_flip(['enabled', 'mode', 'at', 'busy', 'next', 'error'])));
        }
        $fields = ['PAYLOAD' => Json::encode($data), 'SNAPSHOT' => $snapshot];
        $result = self::getById($code)->fetch()
            ? self::update($code, $fields)
            : self::add(['CODE' => $code] + $fields);
        if (!$result->isSuccess()) {
            throw new \RuntimeException('RK_STORAGE');
        }
    }
}
