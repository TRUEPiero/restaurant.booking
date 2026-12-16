<?php

namespace Restaurant\Booking;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\Repo\CrmSyncRepositoryTable as Queue;

Loc::loadMessages(__FILE__);

final class AmoSender
{
    private array $progress;

    public function __construct(private AmoClient $api, private array $task)
    {
        $this->progress = Json::decode($task['DELIVERY_PROGRESS'] ?? '{}');
    }

    private function save(array $fields = []): void
    {
        $fields['DELIVERY_PROGRESS'] = Json::encode($this->progress);
        if (!Queue::update($this->task['ID'], $fields)->isSuccess()) {
            throw new \RuntimeException('CRM_STATE_ERROR');
        }
        $this->task = $fields + $this->task;
    }

    public function verification(string $answer): array
    {
        $pending = $this->progress['pending'] ?? null;
        if (!$pending) {
            return [];
        }
        $fields = [];
        if ($answer !== 'absent') {
            if (!ctype_digit($answer) || (int)$answer < 1) {
                throw new \RuntimeException('CRM_AMBIGUOUS_RESULT');
            }
            $type = $pending['type'];
            $object = $this->api->call('GET', $pending['path'] . '/' . $answer);
            if ((int)($object['id'] ?? 0) !== (int)$answer) {
                throw new \RuntimeException('AMO_INVALID');
            }
            if ($type === 'leads') {
                $owner = Queue::getList([
                    'select' => ['ID'],
                    'filter' => [
                        '=PROVIDER' => AmoSync::PROVIDER_CODE, '=PORTAL_ID' => $this->task['PORTAL_ID'],
                        '=DEAL_ID' => (int)$answer, '!=ID' => $this->task['ID'],
                    ],
                    'limit' => 1,
                ])->fetch();
                if ($owner) {
                    throw new \RuntimeException('AMO_INVALID');
                }
            }
            if ($type === 'notes') {
                if (!str_contains($object['params']['text'] ?? '', $pending['marker'])) {
                    throw new \RuntimeException('AMO_INVALID');
                }
                $this->progress['status'] = $pending['status'];
                $this->progress['visit'] = $pending['visit'] ?? null;
            } else {
                $fields[$type === 'contacts' ? 'CONTACT_ID' : 'DEAL_ID'] = (int)$answer;
            }
        }
        unset($this->progress['pending']);
        return $fields + ['DELIVERY_PROGRESS' => Json::encode($this->progress)];
    }

    private function create(string $type, array $fields, ?int $status = null, ?string $visit = null): void
    {
        $path = $type === 'notes' ? 'leads/' . (int)$this->task['DEAL_ID'] . '/notes' : $type;
        $marker = 'RB-' . $this->task['ID'] . '-' . $this->task['REQUESTED_VERSION'] . '-' . $type;
        if ($type === 'notes') {
            $fields['params']['text'] .= ' [' . $marker . ']';
        }
        $this->progress['pending'] = compact('type', 'path', 'marker', 'status', 'visit');
        $this->save();
        try {
            $response = $this->api->call('POST', $path, [$fields + ['request_id' => $marker]]);
            $id = (int)($response['_embedded'][$type][0]['id'] ?? 0);
            if (!$id) {
                throw new \RuntimeException('CRM_AMBIGUOUS_RESULT');
            }
        } catch (\Throwable $error) {
            if (in_array($error->getMessage(), ['AMO_LIMIT', 'AMO_PAYMENT_REQUIRED', 'AMO_FORBIDDEN', 'AMO_INVALID', 'AMO_AUTH', 'AMO_MISSING'], true)) {
                unset($this->progress['pending']);
                $this->save();
                throw $error;
            }
            throw new \RuntimeException('CRM_AMBIGUOUS_RESULT');
        }
        unset($this->progress['pending']);
        if ($type === 'notes') {
            $this->progress['status'] = $status;
            $this->progress['visit'] = $visit;
            $this->save();
        } else {
            $this->save([$type === 'contacts' ? 'CONTACT_ID' : 'DEAL_ID' => $id]);
        }
    }

    public static function phone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);
        return strlen($digits) === 11 && $digits[0] === '8' ? '7' . substr($digits, 1) : $digits;
    }

    private function contact(array $reservation): void
    {
        $phone = self::phone((string)$reservation['CONTACT_PHONE']);
        if (!$phone || $this->task['MODE'] !== 'contact_deal' || !empty($this->task['CONTACT_ID'])) {
            return;
        }
        AmoConnection::locked('phone:' . $this->task['PORTAL_ID'] . ':' . $phone, function () use ($phone, $reservation) {
            $matches = [];
            foreach ($this->api->pages('contacts', 'contacts', ['query' => $phone]) as $contact) {
                foreach ($contact['custom_fields_values'] ?? [] as $field) {
                    if (($field['field_code'] ?? '') !== 'PHONE') {
                        continue;
                    }
                    foreach ($field['values'] as $value) {
                        if (self::phone($value['value']) === $phone) {
                            $matches[$contact['id']] = true;
                        }
                    }
                }
            }
            if (count($matches) > 1) {
                $this->progress['multiple'] = true;
                $this->save();
            } elseif ($matches) {
                $this->save(['CONTACT_ID' => array_key_first($matches)]);
            } else {
                $this->create('contacts', [
                    'name' => trim((string)$reservation['CONTACT_NAME']) ?: Loc::getMessage('RB_AMO_GUEST'),
                    'custom_fields_values' => [['field_code' => 'PHONE', 'values' => [['value' => '+' . $phone]]]],
                ]);
            }
        });
    }

    public function send(array $reservation, array $restaurant, array $details): void
    {
        $pending = $this->progress['pending'] ?? null;
        if ($pending && $pending['type'] === 'notes') {
            foreach ($this->api->pages($pending['path'], 'notes') as $note) {
                if (str_contains($note['params']['text'] ?? '', $pending['marker'])) {
                    $this->progress['status'] = $pending['status'];
                    $this->progress['visit'] = $pending['visit'] ?? null;
                    unset($this->progress['pending']);
                    $this->save();
                    break;
                }
            }
        }
        if (isset($this->progress['pending'])) {
            throw new \RuntimeException('CRM_AMBIGUOUS_RESULT');
        }
        $status = (int)$reservation['STATUS'];
        $label = ReservationService::getStatuses()[$status] ?? (string)$status;
        $values = $details + [
            'STATUS' => $label, 'RESTAURANT' => $restaurant['NAME'],
            'GUEST_COUNT' => (int)$reservation['GUEST_COUNT'], 'COMMENT' => (string)$reservation['COMMENT_TEXT'],
        ];
        foreach (['START_AT', 'END_AT'] as $key) {
            $date = new \DateTimeImmutable($reservation[$key]->format('Y-m-d H:i:s'), new \DateTimeZone($restaurant['TIMEZONE']));
            $values[$key] = $date->getTimestamp();
        }
        $custom = [];
        foreach (Json::decode($this->task['FIELD_MAP']) as $key => $id) {
            $custom[] = ['field_id' => (int)$id, 'values' => $values[$key] === '' ? null : [['value' => $values[$key]]]];
        }
        $fields = $custom ? ['custom_fields_values' => $custom] : [];
        if (empty($this->task['DEAL_ID'])) {
            $this->contact($reservation);
            $fields += [
                'name' => Loc::getMessage('RB_AMO_TITLE', ['#ID#' => $reservation['ID'], '#NAME#' => $restaurant['NAME']]),
                'responsible_user_id' => (int)$this->task['RESPONSIBLE_ID'],
                'pipeline_id' => (int)$this->task['CATEGORY_ID'], 'status_id' => (int)$this->task['STAGE_ID'],
            ];
            if (!empty($this->task['CONTACT_ID'])) {
                $fields['_embedded']['contacts'] = [['id' => (int)$this->task['CONTACT_ID']]];
            }
            $this->create('leads', $fields);
        } elseif ($custom) {
            $this->api->call('PATCH', 'leads/' . (int)$this->task['DEAL_ID'], $fields);
        }
        $summary = [
            '#START#' => $reservation['START_AT']->format('d.m.Y H:i'),
            '#END#' => $reservation['END_AT']->format('d.m.Y H:i'),
            '#COUNT#' => $values['GUEST_COUNT'],
            '#PLACE#' => implode(' · ', array_filter([$restaurant['NAME'], $details['HALL'] ?? '', $details['TABLES'] ?? ''])),
        ];
        $fingerprint = hash('sha256', Json::encode($summary));
        if (($this->progress['status'] ?? null) !== $status
            || (!$custom && ($this->progress['visit'] ?? '') !== $fingerprint)) {
            $text = Loc::getMessage('RB_AMO_NOTE', ['#ID#' => $reservation['ID'], '#STATUS#' => $label]);
            $text .= "\n" . Loc::getMessage('RB_AMO_VISIT', $summary);
            $this->create('notes', ['note_type' => 'common', 'params' => ['text' => $text]], $status, $fingerprint);
        }
    }
}
