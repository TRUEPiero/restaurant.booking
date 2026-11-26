<?php

use Bitrix\Main\Loader;

Loader::registerAutoLoadClasses('restaurant.booking', array(
    'Restaurant\\Booking\\Repo\\HallRepositoryTable' => 'lib/repositories/hall.php',
    'Restaurant\\Booking\\Repo\\TableRepositoryTable' => 'lib/repositories/table.php',
    'Restaurant\\Booking\\Repo\\ReservationRepositoryTable' => 'lib/repositories/reservation.php',
    'Restaurant\\Booking\\Repo\\ReservationTableRepositoryTable' => 'lib/repositories/reservationtable.php',
    'Restaurant\\Booking\\HallService' => 'lib/services/hall.php',
    'Restaurant\\Booking\\TableService' => 'lib/services/table.php',
    'Restaurant\\Booking\\ReservationService' => 'lib/services/reservation.php',
    'Restaurant\\Booking\\ReservationTableService' => 'lib/services/reservationtable.php',
    'Restaurant\\Booking\\SchemaMigrator' => 'lib/schema.php',
    'Restaurant\\Booking\\HallMapDocument' => 'lib/services/hallmapdocument.php',
    'Restaurant\\Booking\\HallMapService' => 'lib/services/hallmap.php',
));

\Restaurant\Booking\SchemaMigrator::upgrade();
