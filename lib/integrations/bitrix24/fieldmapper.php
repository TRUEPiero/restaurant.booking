<?php

namespace Restaurant\Booking;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Json;

Loc::loadMessages(__FILE__);

final class Bitrix24FieldMapper
{
    public const ORIGINATOR = 'restaurant.booking';

    private array $reservation;
    private array $task;
    private string $comment;
    private array $createMapping = [];
    private array $updateMapping = [];

    public function __construct(array $reservation, array $task, array $details)
    {
        $this->reservation = $reservation;
        $this->task = $task;
        $this->comment = self::dealComment($reservation, $details);
        $this->mapFields($reservation, $task, $details);
    }

    public function updateFields(): array
    {
        return ['COMMENTS' => $this->comment] + $this->updateMapping;
    }

    public function createFields(?int $contactId): array
    {
        $task = $this->task;
        $reservation = $this->reservation;
        $fields = [
            'TITLE' => Loc::getMessage('RB_CRM_SYNC_RESERVATION_TITLE', ['#ID#' => $reservation['ID']]),
            'ASSIGNED_BY_ID' => (int)$task['RESPONSIBLE_ID'],
            'ORIGINATOR_ID' => self::ORIGINATOR,
            'ORIGIN_ID' => (string)$reservation['ID'],
        ];
        if ($contactId !== null) {
            $fields['CONTACT_ID'] = $contactId;
        }

        if ($task['MODE'] === CrmSettings::MODE_LEAD) {
            $fields['STATUS_ID'] = (string)$task['STAGE_ID'];
            $fields['COMMENTS'] = $this->comment;
            if (trim((string)$reservation['CONTACT_NAME']) !== '') {
                $fields['NAME'] = (string)$reservation['CONTACT_NAME'];
            }
            if (trim((string)$reservation['CONTACT_PHONE']) !== '') {
                $fields['PHONE'] = [['VALUE' => (string)$reservation['CONTACT_PHONE'], 'VALUE_TYPE' => 'WORK']];
            }
        } elseif (in_array($task['MODE'], [CrmSettings::MODE_CONTACT_DEAL, CrmSettings::MODE_DEAL], true)) {
            $fields['CATEGORY_ID'] = (int)$task['CATEGORY_ID'];
            $fields['STAGE_ID'] = (string)$task['STAGE_ID'];
            $fields['COMMENTS'] = $this->comment;
        } else {
            throw new \RuntimeException('CRM_MODE_ERROR');
        }

        // При обновлении пустое значение очищает прежнее поле, при создании его пропускаем.
        return $fields + $this->createMapping;
    }

    private static function dealComment(array $reservation, array $details): string
    {
        $statuses = ReservationService::getStatuses();
        $lines = [
            Loc::getMessage('RB_CRM_SYNC_VISIT') . $reservation['START_AT']->format('d.m.Y H:i')
                . ' — ' . $reservation['END_AT']->format('d.m.Y H:i'),
            Loc::getMessage('RB_CRM_SYNC_GUESTS') . (int)$reservation['GUEST_COUNT'],
            Loc::getMessage('RB_CRM_SYNC_STATUS') . ($statuses[(int)$reservation['STATUS']] ?? (string)$reservation['STATUS']),
            Loc::getMessage('RB_CRM_SYNC_PLACE') . ($details['HALL'] !== '' ? $details['HALL'] : Loc::getMessage('RB_CRM_SYNC_UNASSIGNED')),
        ];
        if ($details['TABLES'] !== '') {
            $lines[] = Loc::getMessage('RB_CRM_SYNC_TABLES') . $details['TABLES'];
        }
        if (trim((string)$reservation['CONTACT_NAME']) !== '') {
            $lines[] = Loc::getMessage('RB_CRM_SYNC_GUEST') . $reservation['CONTACT_NAME'];
        }
        if (trim((string)$reservation['CONTACT_PHONE']) !== '') {
            $lines[] = Loc::getMessage('RB_CRM_SYNC_PHONE') . $reservation['CONTACT_PHONE'];
        }
        if (trim((string)$reservation['COMMENT_TEXT']) !== '') {
            $lines[] = Loc::getMessage('RB_CRM_SYNC_COMMENT') . $reservation['COMMENT_TEXT'];
        }
        return implode("\n", $lines);
    }

    private function mapFields(array $reservation, array $task, array $details): void
    {
        try {
            $mapping = Json::decode((string)($task['FIELD_MAP'] ?? ''));
        } catch (\Throwable $error) {
            return;
        }
        if (!is_array($mapping)) {
            return;
        }
        $entity = $task['MODE'] === CrmSettings::MODE_LEAD ? 'lead' : 'deal';
        if (isset($mapping['ENTITY'])) {
            if ($mapping['ENTITY'] !== $entity || !is_array($mapping['FIELDS'] ?? null)) {
                return;
            }
            $mapping = $mapping['FIELDS'];
        } elseif ($entity === 'lead') {
            // Старые задачи лида содержали сопоставление полей сделки.
            return;
        }
        $values = [
            'VISIT_AT' => $reservation['START_AT']->format('c'),
            'VISIT_END_AT' => $reservation['END_AT']->format('c'),
            'GUEST_COUNT' => (int)$reservation['GUEST_COUNT'],
            'COMMENT' => (string)$reservation['COMMENT_TEXT'],
            'HALL' => $details['HALL'],
            'TABLES' => $details['TABLES'],
            'STATUS' => ReservationService::getStatuses()[(int)$reservation['STATUS']] ?? (string)$reservation['STATUS'],
        ];
        foreach (CrmSettings::FIELD_TYPES as $property => $types) {
            $code = $mapping[$property] ?? '';
            if ($code === '' || !isset($values[$property])) {
                continue;
            }

            $this->updateMapping[$code] = $values[$property];
            if ($values[$property] !== '') {
                $this->createMapping[$code] = $values[$property];
            }
        }
    }
}
