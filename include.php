<?php

use Bitrix\Main\Loader;

Loader::registerAutoLoadClasses('restaurant.booking', array(
    'Restaurant\\Booking\\Repo\\HallRepositoryTable' => 'lib/repositories/hall.php',
    'Restaurant\\Booking\\Repo\\TableRepositoryTable' => 'lib/repositories/table.php',
    'Restaurant\\Booking\\Repo\\ReservationRepositoryTable' => 'lib/repositories/reservation.php',
    'Restaurant\\Booking\\Repo\\ReservationTableRepositoryTable' => 'lib/repositories/reservationtable.php',
    'Restaurant\\Booking\\Repo\\TableClosureRepositoryTable' => 'lib/repositories/tableclosure.php',
    'Restaurant\\Booking\\Repo\\CrmSyncRepositoryTable' => 'lib/repositories/crmsync.php',
    'Restaurant\\Booking\\Repo\\WaitlistRepositoryTable' => 'lib/repositories/waitlist.php',
    'Restaurant\\Booking\\HallService' => 'lib/services/hall.php',
    'Restaurant\\Booking\\HallMap' => 'lib/services/hallmap.php',
    'Restaurant\\Booking\\HallGroupService' => 'lib/services/hallgroup.php',
    'Restaurant\\Booking\\TableService' => 'lib/services/table.php',
    'Restaurant\\Booking\\ReservationService' => 'lib/services/reservation.php',
    'Restaurant\\Booking\\ReservationTableService' => 'lib/services/reservationtable.php',
    'Restaurant\\Booking\\BookingSettings' => 'lib/settings.php',
    'Restaurant\\Booking\\AvailabilityService' => 'lib/services/availability.php',
    'Restaurant\\Booking\\EventHandler' => 'lib/eventhandler.php',
    'Restaurant\\Booking\\ManagerNotificationService' => 'lib/services/managernotification.php',
    'Restaurant\\Booking\\SchemaMigrator' => 'lib/schema.php',
    'Restaurant\\Booking\\AdminReservationReadService' => 'lib/services/adminreservationread.php',
    'Restaurant\\Booking\\CrmSettings' => 'lib/services/crmsettings.php',
    'Restaurant\\Booking\\CrmClient' => 'lib/services/crmclient.php',
    'Restaurant\\Booking\\CrmCatalog' => 'lib/services/crmcatalog.php',
    'Restaurant\\Booking\\CrmSyncService' => 'lib/services/crmsync.php',
    'Restaurant\\Booking\\ReservationSyncService' => 'lib/services/reservationsync.php',
    'Restaurant\\Booking\\WaitlistService' => 'lib/services/waitlist.php',
));

\Restaurant\Booking\SchemaMigrator::upgrade();
