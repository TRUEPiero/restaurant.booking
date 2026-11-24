<?php
namespace Restaurant\Booking;

use Restaurant\Booking\Repo\HallRepository;

class HallService {
    private static $repo = new HallRepository();

    public static function getWithTables() {
        $result = [];

        $res = self::$repo::getList([]);

        while($arItem = $res->fetch()) {
            $result[] = $arItem;
        }

        return $result;
    }
}
?>