<?php

namespace Restaurant\Booking\Iiko;

use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\AvailabilityLocks;
use Restaurant\Booking\ManagerNotificationService;
use Restaurant\Booking\Repo\IikoIntervalTable as Interval;
use Restaurant\Booking\Repo\IikoLinkTable as Link;
use Restaurant\Booking\Repo\IikoOrganizationTable as Organization;
use Restaurant\Booking\Repo\IikoProfileTable as Profile;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Visit;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable as Assignment;
use Restaurant\Booking\ReservationInput;
use Restaurant\Booking\ReservationService;
use Restaurant\Booking\ReservationSyncService;
use RuntimeException;
use Throwable;

final class VisitWriter
{
    public const IMPORTED = 'imported';

    public static function save(
        ?ReservationInput $input,
        int $organizationId,
        string $externalId,
        int $status,
        string $generation,
        array $policy,
        ?string $choice = null
    ): void {
        $db = Application::getConnection();
        $known = Link::getList([
            'select' => ['RESERVATION_ID'],
            'filter' => ['=ORGANIZATION_ID' => $organizationId, '=EXTERNAL_ID' => $externalId],
        ])->fetch();
        $locks = AvailabilityLocks::acquire($input ? $input->hallId : null, (int)($known['RESERVATION_ID'] ?? 0));
        try {
            $org = Organization::getById($organizationId)->fetch();
            $profile = $org ? Profile::getById($org['PROFILE_ID'])->fetch() : null;
            if (!$profile || $profile['ACTIVE'] !== 'Y' || $org['ACTIVE'] !== 'Y'
                || (Json::decode($org['CURSOR_DATA'] ?: '{}')['generation'] ?? null) !== $generation
                || Policy::effective(Settings::defaults(), Json::decode($org['RULES'])) !== $policy) {
                throw new RuntimeException('IIKO_STALE_IMPORT');
            }
            if (!$known && !$input) {
                return;
            }
            $db->startTransaction();
            try {
                [$id, $created] = self::write($input, $organizationId, $externalId, $status, $policy, $choice);
                $db->commitTransaction();
            } catch (Throwable $error) {
                $db->rollbackTransaction();
                throw $error;
            }
        } finally {
            $locks->release();
        }
        if ($id) {
            ReservationSyncService::reservationChanged($id);
            if ($created) {
                ManagerNotificationService::notifyCreated($id);
            }
        }
    }

    private static function write(?ReservationInput $input, int $orgId, string $externalId, int $status, array $policy, ?string $choice = null): array
    {
        $key = ['ORGANIZATION_ID' => $orgId, 'EXTERNAL_ID' => $externalId];
        $filter = ['=ORGANIZATION_ID' => $orgId, '=EXTERNAL_ID' => $externalId];
        $link = Link::getList(['filter' => $filter, 'limit' => 1])->fetch();
        $id = (int)($link['RESERVATION_ID'] ?? 0);
        $local = $id ? Visit::getById($id)->fetch() : null;
        if (($link && (!$local || $local['SOURCE'] !== Visit::SOURCE_IIKO)) || (!$link && !$input)) {
            return [0, false];
        }
        if ($choice !== null && (!$link || $link['STATE'] !== Queue::CONFLICT)) {
            throw new RuntimeException('IIKO_STALE_REVISION');
        }
        $fields = ['STATUS' => $status];
        if ($input) {
            $fields += [
                'HALL_ID' => $input->hallId,
                'START_AT' => DateTime::createFromTimestamp($input->visit->getStart()->getTimestamp()),
                'END_AT' => DateTime::createFromTimestamp($input->visit->getEnd()->getTimestamp()),
                'GUEST_COUNT' => $input->guestCount,
                'CONTACT_NAME' => $input->name, 'CONTACT_PHONE' => $input->phone, 'COMMENT_TEXT' => $input->comment,
            ];
        }
        $existing = [];
        if ($local) {
            $existing = array_column(Assignment::getList([
                'select' => ['TABLE_ID'], 'filter' => ['=RESERVATION_ID' => $id],
            ])->fetchAll(), 'TABLE_ID');
            foreach (['customer' => 'CONTACT_NAME', 'phone' => 'CONTACT_PHONE', 'comment' => 'COMMENT_TEXT', 'status' => 'STATUS'] as $rule => $keyName) {
                if ($policy['import_' . $rule] !== 'Y') {
                    unset($fields[$keyName]);
                }
            }
        }
        $snapshot = VisitImport::snapshot($fields + ($local ?: []), $input ? $input->tableIds : $existing);
        $changePlace = true;
        if ($local) {
            $current = VisitImport::snapshot($local, $existing);
            [$take, $conflict] = VisitImport::resolve(Json::decode($link['SNAPSHOT']), $current, $snapshot, $policy);
            if ($choice === 'module') {
                self::check(Link::update($link['ID'], ['STATE' => self::IMPORTED, 'SNAPSHOT' => Json::encode($snapshot)]));
                return [0, false];
            }
            if ($choice === 'iiko') {
                $take = array_keys(array_diff_assoc($snapshot, $current));
                $conflict = false;
            }
            $changePlace = in_array('place', $take, true);
            if ($conflict || ($changePlace && !in_array($current['state'], Visit::OCCUPYING_STATUSES, true))
                || (in_array('state', $take, true) && !in_array($status, ReservationService::getAllowedTransitions($current['state']), true))) {
                self::check(Link::update($link['ID'], ['STATE' => Queue::CONFLICT]));
                return [0, false];
            }
            $fields = self::changedFields($fields, $take);
        }
        // Замена внешней занятости локальной выполняется в одной транзакции.
        if ($changePlace || $snapshot['place'] === $current['place'] || !$input) {
            $rows = Interval::getList(['select' => ['ID'], 'filter' => $filter]);
            while ($row = $rows->fetch()) {
                self::check(Interval::delete($row['ID']));
            }
        }
        if (!$fields) {
            if ($choice === 'iiko' || ($snapshot === $current && $link['STATE'] === Queue::CONFLICT)) {
                self::check(Link::update($link['ID'], ['STATE' => self::IMPORTED, 'SNAPSHOT' => Json::encode($snapshot)]));
            }
            return [0, false];
        }
        if ($input && ($changePlace || isset($fields['GUEST_COUNT']))) {
            if (!$changePlace && $snapshot['place'] !== $current['place']) {
                self::check(Link::update($link['ID'], ['STATE' => Queue::CONFLICT]));
                return [0, false];
            }
            ReservationService::validateImportedVisit($input, $id);
        }
        $fields += ReservationSyncService::deliveryFields($fields + ($local ?: ['SOURCE' => Visit::SOURCE_IIKO]));
        if ($local) {
            self::check(Visit::update($id, $fields));
        } else {
            $result = Visit::add($fields + ['SOURCE' => Visit::SOURCE_IIKO, 'CREATED_AT' => new DateTime()]);
            self::check($result);
            $id = (int)$result->getId();
        }
        if ($changePlace) {
            foreach (array_diff($existing, $input->tableIds) as $tableId) {
                self::check(Assignment::delete(['RESERVATION_ID' => $id, 'TABLE_ID' => $tableId]));
            }
            foreach (array_diff($input->tableIds, $existing) as $tableId) {
                self::check(Assignment::add(['RESERVATION_ID' => $id, 'TABLE_ID' => $tableId]));
            }
        }
        $data = ['STATE' => self::IMPORTED, 'SNAPSHOT' => Json::encode($snapshot)];
        self::check($link ? Link::update($link['ID'], $data) : Link::add($key + $data + [
            'RESERVATION_ID' => $id, 'SENT_REVISION' => 0, 'TARGET_REVISION' => 0, 'ATTEMPTS' => 0,
        ]));
        return [$id, !$local];
    }

    private static function changedFields(array $fields, array $groups): array
    {
        $keys = [
            'place' => ['HALL_ID', 'START_AT', 'END_AT'],
            'guest' => ['CONTACT_NAME', 'CONTACT_PHONE', 'COMMENT_TEXT', 'GUEST_COUNT'],
            'state' => ['STATUS'],
        ];
        $changes = [];
        foreach ($groups as $group) {
            $changes += array_intersect_key($fields, array_flip($keys[$group]));
        }
        return $changes;
    }

    private static function check($result): void
    {
        if (!$result->isSuccess()) {
            throw new RuntimeException('IIKO_IMPORT_WRITE');
        }
    }
}
