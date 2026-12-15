<?php

namespace Bitrix\Main {
    if (PHP_SAPI !== 'cli' || (int)ini_get('zend.assertions') !== 1) {
        exit(1);
    }

    class Loader
    {
        public static function includeModule(string $id): bool
        {
            return $id === 'pull';
        }
    }
}

namespace {
    use Restaurant\Booking\HostessUpdates;
    use Restaurant\Booking\ReservationService;
    use Restaurant\Booking\ReservationSyncService;
    use Restaurant\Booking\Repo\HallRepositoryTable as Hall;
    use Restaurant\Booking\Repo\TableRepositoryTable as DiningTable;
    use Restaurant\Booking\Repo\ReservationRepositoryTable as Visit;
    use Restaurant\Booking\Repo\ReservationTableRepositoryTable as Link;
    use Bitrix\Main\Entity\DataManager as Fixture;

    require __DIR__ . '/availabilityfixtures.php';

    class CPullOptions
    {
        public static bool $enabled = false;

        public static function GetQueueServerStatus(): bool
        {
            return self::$enabled;
        }
    }

    class CPullWatch
    {
        public static array $signals = [];
        public static string $tag;

        public static function Add(int $userId, string $tag, bool $immediate): bool
        {
            self::$tag = $tag;
            return $userId > 0 && $immediate;
        }

        public static function AddToStack(string $tag, array $signal): void
        {
            assert($tag === self::$tag);
            self::$signals[] = $signal;
        }
    }

    assert(!HostessUpdates::watch(1));
    HostessUpdates::changed();
    assert(CPullWatch::$signals === []);
    CPullOptions::$enabled = true;
    assert(HostessUpdates::watch(1));
    HostessUpdates::changed();
    assert(CPullWatch::$signals === [[
        'module_id' => 'restaurant.booking', 'command' => 'shiftChanged', 'params' => [],
    ]]);
    $start = new DateTimeImmutable('2090-05-01 19:03');
    $end = $start->modify('+1 hour');
    Fixture::$records[Visit::class] = [[
        'ID' => 7, 'HALL_ID' => 1, 'STATUS' => Visit::STATUS_NEW, 'GUEST_COUNT' => 2,
        'START_AT' => $start, 'END_AT' => $end,
    ]];
    Fixture::$records[Hall::class] = [['ID' => 1, 'ACTIVE' => 'Y']];
    Fixture::$records[DiningTable::class] = [['ID' => 2, 'ACTIVE' => 'Y', 'HALL_ID' => 1, 'CAPACITY' => 4]];
    Fixture::$records[Link::class] = [['TABLE_ID' => 1, 'RESERVATION_ID' => 7]];
    $file = tempnam(sys_get_temp_dir(), 'shift');
    try {
        \Bitrix\Main\Application::$connection = new \Bitrix\Main\TestConnection($file);
        $key = '7|1|' . Visit::STATUS_NEW . '|2|2090-05-01 19:03|2090-05-01 20:03|1';
        $interval = ReservationService::parseVisitInterval('2090-05-01T19:20', '2090-05-01T20:20');
        ReservationService::assignTables(7, 1, [2], true, $interval, $key);
        assert(array_column(Fixture::$records[Link::class], 'TABLE_ID') === [2]);
        assert(Fixture::$records[Visit::class][0]['START_AT']->format('H:i') === '19:20');
        try {
            ReservationService::assignTables(7, 1, [2], true, $interval, $key);
            assert(false);
        } catch (\Restaurant\Booking\BookingConflictException $error) {
            assert($error->reason() === 'VISIT_CHANGED');
        }
        assert(ReservationSyncService::$calls === [7]);
        assert(count(CPullWatch::$signals) === 2);
    } finally {
        \Bitrix\Main\Application::$connection = null;
        unlink($file);
    }
    echo "OK\n";
}
