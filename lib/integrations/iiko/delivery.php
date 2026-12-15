<?php

namespace Restaurant\Booking\Iiko;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use DateTimeImmutable;
use Restaurant\Booking\IntegrationJournal;
use Restaurant\Booking\ReservationService;
use Restaurant\Booking\Repo\IikoLinkTable as Link;
use Restaurant\Booking\Repo\IikoOrganizationTable as Organization;
use Restaurant\Booking\Repo\IikoProfileTable as Profile;
use Restaurant\Booking\Repo\IikoHallTable as Hall;
use Restaurant\Booking\Repo\IikoTableTable as Table;
use Restaurant\Booking\Repo\ReservationRepositoryTable as Visit;
use Restaurant\Booking\Repo\ReservationTableRepositoryTable as Assignment;
use RuntimeException;
use Throwable;

final class Delivery
{
    private const MAX_ATTEMPTS = 8;
    private const LEASE_SECONDS = 180;

    public static function run(): void
    {
        $items = Link::getList([
            'select' => ['RESERVATION_ID'],
            'filter' => [
                '@STATE' => [Queue::PENDING, Outbound::WAITING],
                '<=NEXT_RUN' => new DateTime(), '>RESERVATION_ID' => 0,
            ],
            'order' => ['NEXT_RUN' => 'ASC', 'ID' => 'ASC'], 'limit' => 5,
        ]);
        while ($item = $items->fetch()) {
            self::process((int)$item['RESERVATION_ID']);
        }
    }

    public static function process(int $id): void
    {
        $db = Application::getConnection();
        $lock = 'rb_iiko_link_' . $id;
        if (!$db->lock($lock, 0)) {
            return;
        }
        try {
            $link = Link::getList(['filter' => ['=RESERVATION_ID' => $id]])->fetch();
            if (!$link || !in_array($link['STATE'], [Queue::PENDING, Outbound::WAITING], true)
                || ($link['NEXT_RUN'] && $link['NEXT_RUN']->getTimestamp() > time())) {
                return;
            }
            $due = DateTime::createFromTimestamp(time() + self::LEASE_SECONDS);
            self::update($link, ['LEASE_UNTIL' => $due, 'NEXT_RUN' => $due]);
            $link['LEASE_UNTIL'] = $due;
        } finally {
            $db->unlock($lock);
        }
        self::attempt($link);
    }

    private static function attempt(array $link): void
    {
        $id = (int)$link['RESERVATION_ID'];
        $revision = (int)$link['TARGET_REVISION'];
        $attempt = (int)$link['ATTEMPTS'] + 1;
        $client = null;
        $error = null;
        $operation = 'check';
        $route = null;
        try {
            $visit = Visit::getById($id)->fetch();
            $org = Organization::getById($link['ORGANIZATION_ID'])->fetch();
            $profile = $org ? Profile::getById($org['PROFILE_ID'])->fetch() : null;
            if (!$visit || !$org || !$profile || $profile['ACTIVE'] !== 'Y' || $org['ACTIVE'] !== 'Y') {
                throw new \DomainException('IIKO_DISABLED');
            }
            $route = Json::decode($visit['SYNC_ROUTES'])[Queue::PROVIDER] ?? null;
            $policy = Policy::effective(Settings::defaults(), Json::decode($org['RULES']));
            if (!$route || $route['profile'] !== (int)$profile['ID'] || $route['organization'] !== (int)$org['ID']
                || $policy['send'] !== 'Y' || ($policy[$visit['SOURCE']] ?? 'N') !== 'Y') {
                throw new \DomainException('IIKO_DISABLED');
            }
            if ($revision !== $route['revision']) {
                throw new RuntimeException('IIKO_STALE_REVISION');
            }
            $routeMap = Json::decode(Option::get('restaurant.booking', 'iiko_routes', '{}'));
            $routeNow = $routeMap[$visit['HALL_ID']] ?? null;
            if (!$routeNow || $routeNow['organization'] !== $route['organization']
                || (!$link['EXTERNAL_ID'] && !in_array((int)$visit['STATUS'], $routeNow['statuses'], true))) {
                throw new \DomainException('IIKO_DISABLED');
            }
            [$tables, $supported] = self::tables($visit, $org);
            $client = Settings::client($profile);
            $info = self::lookup($client, $org['EXTERNAL_ID'], $link);
            $decision = Outbound::decide($visit, $tables, $policy, $org, $info, new DateTimeImmutable());
            $state = $decision['state'] ?? Outbound::WAITING;
            if (isset($decision['operation'])) {
                $operation = $decision['operation'];
                if (!in_array($operation, $supported, true)) {
                    throw new \DomainException('IIKO_UNSUPPORTED');
                }
                $current = Visit::getList(['select' => ['SYNC_REVISION'], 'filter' => ['=ID' => $id]])->fetch();
                $currentProfile = Profile::getById($profile['ID'])->fetch();
                if (!$current || (int)$current['SYNC_REVISION'] !== (int)$visit['SYNC_REVISION']
                    || !$currentProfile || (int)$currentProfile['REVISION'] !== (int)$profile['REVISION']) {
                    throw new RuntimeException('IIKO_STALE_REVISION');
                }
                $payload = $decision['payload'];
                if ($operation === ReserveRequest::CREATE) {
                    // Сначала зафиксировать ID. При потере ответа следующий проход только сверяет состояние.
                    $payload['id'] = self::uuid();
                    self::update($link, ['EXTERNAL_ID' => $payload['id'], 'OPERATION' => $operation]);
                } elseif ($link['OPERATION'] === $operation) {
                    // Статус команды может опережать обновление самого резерва.
                    throw new RuntimeException('IIKO_PENDING_CONFIRMATION');
                }
                if ($operation !== ReserveRequest::CREATE) {
                    self::update($link, ['OPERATION' => $operation, 'COMMAND_ID' => null]);
                }
                $response = $client->call('reserve/' . $operation, $payload);
                $command = $response['correlationId'] ?? null;
                if (!is_string($command) || strlen($command) !== 36
                    || (isset($response['reserveInfo']['id']) && $response['reserveInfo']['id'] !== ($payload['id'] ?? null))) {
                    throw new \DomainException('IIKO_AMBIGUOUS_RESULT');
                }
                self::update($link, ['COMMAND_ID' => $command, 'OPERATION' => $operation]);
            }
        } catch (\InvalidArgumentException | \DomainException $failure) {
            $error = $failure->getMessage();
            $state = in_array($error, ['IIKO_REVIEW_REQUIRED', 'IIKO_AMBIGUOUS_RESULT'], true)
                ? Queue::CONFLICT : Outbound::LOCAL;
        } catch (Throwable $failure) {
            $state = in_array($failure->getCode(), [400, 401, 402, 403], true) ? Queue::CONFLICT : Outbound::WAITING;
            $error = 'IIKO_REQUEST_ERROR';
        }
        if ($state === Outbound::WAITING && $attempt >= self::MAX_ATTEMPTS) {
            $state = Queue::CONFLICT;
        }
        if ($state === Queue::CONFLICT || $state === Outbound::REJECTED) {
            $error = 'IIKO_REVIEW_REQUIRED';
        }
        if ($state === Outbound::REJECTED && $link['OPERATION'] === ReserveRequest::CREATE
            && (int)$link['SENT_REVISION'] === 0 && ($route['confirmation'] ?? null) === Confirmation::POS) {
            try {
                ReservationService::changeStatus($id, Visit::STATUS_CANCELED, $revision);
            } catch (Throwable $failure) {
                $state = Queue::CONFLICT;
            }
        }
        self::finish($link, $state, $attempt, $client ? $client->retryAfter() : 0);
        IntegrationJournal::record($id, Queue::PROVIDER, substr($operation, 0, 16), $revision, $attempt, $error);
    }

    private static function lookup(Client $client, string $organization, array $link): ?array
    {
        if (!$link['EXTERNAL_ID']) {
            return null;
        }
        if ($link['COMMAND_ID']) {
            $result = $client->call('commands/status', [
                'organizationId' => $organization, 'correlationId' => $link['COMMAND_ID'],
            ]);
            if (($result['state'] ?? null) === 'Error' && $link['OPERATION'] !== ReserveRequest::CREATE) {
                throw new \DomainException('IIKO_REVIEW_REQUIRED');
            }
            if (!in_array($result['state'] ?? null, ['Success', 'Error'], true)) {
                throw new RuntimeException('IIKO_PENDING_CONFIRMATION');
            }
        }
        $result = $client->call('reserve/status_by_id', [
            'organizationId' => $organization, 'reserveIds' => [$link['EXTERNAL_ID']],
        ]);
        foreach ($result['reserves'] ?? [] as $info) {
            if ($info['id'] === $link['EXTERNAL_ID'] && $info['organizationId'] === $organization) {
                return $info;
            }
        }
        throw new RuntimeException('IIKO_AMBIGUOUS_RESULT');
    }

    private static function tables(array $visit, array $org): array
    {
        $hall = Hall::getList([
            'select' => ['ID', 'SECTION_UUID'],
            'filter' => ['=HALL_ID' => (int)$visit['HALL_ID'], '=ORGANIZATION_ID' => $org['ID'], '=ACTIVE' => 'Y'],
        ])->fetch();
        if (!$hall) {
            throw new \DomainException('IIKO_WRONG_SECTION');
        }
        $sections = Json::decode(Option::get('restaurant.booking', 'iiko_sections_' . $org['ID'], '{}'));
        $section = $sections[$hall['SECTION_UUID']] ?? null;
        if (!$section) {
            throw new \DomainException('IIKO_WRONG_SECTION');
        }
        $ids = array_column(Assignment::getList([
            'select' => ['TABLE_ID'], 'filter' => ['=RESERVATION_ID' => $visit['ID']],
        ])->fetchAll(), 'TABLE_ID');
        if (!$ids) {
            return [[], $section['operations']];
        }
        $tables = Table::getList([
            'select' => ['TABLE_UUID'],
            'filter' => ['=HALL_BINDING_ID' => $hall['ID'], '@TABLE_ID' => $ids, '=ACTIVE' => 'Y'],
        ])->fetchAll();
        if (count($ids) !== count($tables)) {
            throw new \DomainException('IIKO_WRONG_TABLE');
        }
        $external = array_column($tables, 'TABLE_UUID');
        if (array_diff($external, array_keys($section['tables']))) {
            throw new \DomainException('IIKO_WRONG_TABLE');
        }
        return [$external, $section['operations']];
    }

    private static function finish(array $link, string $state, int $attempt, int $delay): void
    {
        $db = Application::getConnection();
        $lock = 'rb_iiko_link_' . $link['RESERVATION_ID'];
        if (!$db->lock($lock, 3)) {
            throw new RuntimeException('IIKO_QUEUE_BUSY');
        }
        try {
            $current = Link::getById($link['ID'])->fetch();
            if (!$current || !$current['LEASE_UNTIL']
                || $current['LEASE_UNTIL']->getTimestamp() !== $link['LEASE_UNTIL']->getTimestamp()) {
                return;
            }
            $fields = ['LEASE_UNTIL' => null, 'ATTEMPTS' => $attempt, 'NEXT_RUN' => null];
            if ($state === Outbound::CONFIRMED) {
                $fields += ['SENT_REVISION' => (int)$link['TARGET_REVISION'], 'COMMAND_ID' => null, 'OPERATION' => null];
            }
            if ($state === Outbound::WAITING) {
                $fields['NEXT_RUN'] = DateTime::createFromTimestamp(time() + max($delay, min(300, 5 * 2 ** $attempt)));
            } elseif ((int)$current['TARGET_REVISION'] > (int)$link['TARGET_REVISION'] && $state !== Queue::CONFLICT) {
                $state = Queue::PENDING;
                $fields['ATTEMPTS'] = 0;
                $fields['NEXT_RUN'] = new DateTime();
            }
            self::update($link, ['STATE' => $state] + $fields);
        } finally {
            $db->unlock($lock);
        }
    }

    private static function update(array $link, array $fields): void
    {
        if (!Link::update($link['ID'], $fields)->isSuccess()) {
            throw new RuntimeException('IIKO_QUEUE_ERROR');
        }
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
        $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
