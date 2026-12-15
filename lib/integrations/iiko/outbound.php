<?php

namespace Restaurant\Booking\Iiko;

use DateTimeImmutable;
use DateTimeZone;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Visit;
use RuntimeException;

final class Outbound
{
    public const WAITING = 'waiting';
    public const LOCAL = 'local';
    public const CONFIRMED = 'confirmed';
    public const REJECTED = 'rejected';

    public static function decide(
        array $visit,
        array $tableIds,
        array $policy,
        array $organization,
        ?array $info,
        DateTimeImmutable $now
    ): array {
        $status = (int)$visit['STATUS'];
        $cancel = in_array($status, [Visit::STATUS_CANCELED, Visit::STATUS_FAILED], true);
        $zone = new DateTimeZone($organization['TIMEZONE']);
        $start = $now->setTimestamp($visit['START_AT']->getTimestamp());
        $orgId = $organization['EXTERNAL_ID'];
        $id = $info['id'] ?? null;
        if ($info === null) {
            if ($cancel || $status === Visit::STATUS_SUCCESS || !$tableIds || $start <= $now) {
                return ['state' => self::LOCAL];
            }
            $operation = ReserveRequest::CREATE;
            $values = [
                'customer' => ['name' => $visit['CONTACT_NAME']],
                'phone' => preg_replace('/[()\s-]/', '', (string)$visit['CONTACT_PHONE']),
                'durationInMinutes' => intdiv($visit['END_AT']->getTimestamp() - $start->getTimestamp(), 60),
                'shouldRemind' => $policy['remind'] === 'Y',
                'tableIds' => $tableIds,
                'estimatedStartTime' => $start,
                'guestsCount' => (int)$visit['GUEST_COUNT'],
                'comment' => $visit['COMMENT_TEXT'],
            ];
        } else {
            if (!$id || ($info['organizationId'] ?? null) !== $orgId) {
                throw new RuntimeException('IIKO_INVALID_ROUTE');
            }
            if (!empty($info['isDeleted']) || in_array($info['creationStatus'], ['Error', 'Cancelled'], true)) {
                return ['state' => $cancel && $info['creationStatus'] !== 'Error' ? self::CONFIRMED : self::REJECTED];
            }
            if ($info['creationStatus'] !== 'Success' || empty($info['reserve'])) {
                return ['state' => self::WAITING];
            }
            $remote = $info['reserve'];
            if ($cancel && !empty($remote['cancelReason'])) {
                return ['state' => self::CONFIRMED];
            }
            if ($remote['status'] !== 'New') {
                return ['state' => Queue::CONFLICT];
            }
            if ($cancel) {
                $operation = ReserveRequest::CANCEL;
                $values = ['cancelReason' => $policy[$status === Visit::STATUS_FAILED ? 'missed' : 'refused']];
            } elseif (!$tableIds) {
                return ['state' => Queue::CONFLICT];
            } elseif (self::differentTables($tableIds, $remote['tableIds'])) {
                $operation = ReserveRequest::TABLES;
                $values = ['tableIds' => $tableIds];
            } elseif ($start->setTimezone($zone)->format('Y-m-d H:i:s') !== substr($remote['estimatedStartTime'], 0, 19)) {
                $operation = ReserveRequest::START;
                $values = ['newEstimatedStartTime' => $start];
            } else {
                $duration = intdiv($visit['END_AT']->getTimestamp() - $start->getTimestamp(), 60);
                return ['state' => $duration === (int)$remote['durationInMinutes'] ? self::CONFIRMED : Queue::CONFLICT];
            }
        }

        $allowed = Policy::fields($operation, $policy);
        if (!$allowed) {
            return ['state' => self::LOCAL];
        }
        $payload = ReserveRequest::build($operation, $orgId, $id, $values, $allowed, $zone, $now);
        return ['operation' => $operation, 'payload' => $payload];
    }

    private static function differentTables(array $local, array $remote): bool
    {
        sort($local);
        sort($remote);
        return $local !== $remote;
    }
}
