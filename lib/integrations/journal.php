<?php

namespace Restaurant\Booking;

use Bitrix\Main\Type\DateTime;
use Restaurant\Booking\Repo\IntegrationLogTable;

final class IntegrationJournal
{
    private const RETENTION_DAYS = 90;
    private const SAFE_ERRORS = [
        'IIKO_QUEUE_ERROR', 'IIKO_REQUEST_ERROR', 'IIKO_REVIEW_REQUIRED', 'IIKO_WRONG_SECTION',
        'IIKO_WRONG_TABLE', 'IIKO_DISABLED', 'IIKO_UNSUPPORTED', 'IIKO_AMBIGUOUS_RESULT',
        'IIKO_INVALID_CONTACT', 'IIKO_INVALID_VISIT', 'IIKO_INVALID_START', 'IIKO_REQUIRED_FIELD',
        'CRM_PORTAL_CHANGED', 'CRM_INVALID_MODE', 'CRM_HTTP_ERROR', 'CRM_RESPONSE_ERROR',
        'CRM_CONTACT_ERROR', 'CRM_ENTITY_ERROR', 'CRM_UPDATE_ERROR', 'CRM_AMBIGUOUS_RESULT',
        'CRM_RESERVATION_MISSING', 'CRM_QUEUE_ERROR', 'CRM_RECOVERY_ERROR', 'CRM_STATE_ERROR',
    ];

    public static function errorCode(string $code): string
    {
        return in_array($code, self::SAFE_ERRORS, true) ? $code : 'CRM_UNKNOWN_ERROR';
    }

    public static function record(int $id, string $provider, string $operation, int $revision,
        int $attempt, ?string $error): void
    {
        try {
            $result = IntegrationLogTable::add([
                'RESERVATION_ID' => $id,
                'CREATED_AT' => new DateTime(),
                'PROVIDER' => $provider,
                'OPERATION' => $operation,
                'REVISION' => $revision,
                'ATTEMPT' => $attempt,
                'OUTCOME' => $error === null ? 'success' : 'error',
                'ERROR_CODE' => $error === null ? null : self::errorCode($error),
            ]);
            if (!$result->isSuccess()) {
                throw new \RuntimeException('JOURNAL_WRITE_FAILED');
            }
        } catch (\Throwable $error) {
            // Сбой журнала не должен приводить к повторному созданию сделки.
            \AddMessage2Log('JOURNAL_WRITE_FAILED', 'restaurant.booking');
        }
    }

    private static function cutoff(): DateTime
    {
        return DateTime::createFromTimestamp(time() - self::RETENTION_DAYS * 86400);
    }

    public static function forReservation(int $id): array
    {
        try {
            $rows = IntegrationLogTable::getList([
                'select' => ['ID', 'CREATED_AT', 'PROVIDER', 'OPERATION', 'REVISION', 'ATTEMPT', 'OUTCOME', 'ERROR_CODE'],
                'filter' => ['=RESERVATION_ID' => $id, '>CREATED_AT' => self::cutoff()],
                'order' => ['CREATED_AT' => 'DESC', 'ID' => 'DESC'],
            ]);
            $entries = [];
            while ($row = $rows->fetch()) {
                $row['CREATED_AT'] = $row['CREATED_AT']->format('Y-m-d H:i:s');
                $entries[] = $row;
            }
            return $entries;
        } catch (\Throwable $error) {
            \AddMessage2Log('JOURNAL_READ_FAILED', 'restaurant.booking');
            return [];
        }
    }

    public static function purge(): void
    {
        try {
            $rows = IntegrationLogTable::getList([
                'select' => ['ID'], 'filter' => ['<=CREATED_AT' => self::cutoff()],
                'order' => ['CREATED_AT' => 'ASC'], 'limit' => 100,
            ]);
            while ($row = $rows->fetch()) {
                if (!IntegrationLogTable::delete((int)$row['ID'])->isSuccess()) {
                    throw new \RuntimeException('JOURNAL_DELETE_FAILED');
                }
            }
        } catch (\Throwable $error) {
            \AddMessage2Log('JOURNAL_PURGE_FAILED', 'restaurant.booking');
        }
    }
}
