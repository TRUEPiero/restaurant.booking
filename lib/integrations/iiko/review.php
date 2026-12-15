<?php

namespace Restaurant\Booking\Iiko;

use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Restaurant\Booking\IntegrationJournal;
use Restaurant\Booking\Repo\IikoLinkTable as Link;
use Restaurant\Booking\Repo\IikoOrganizationTable as Organization;
use Restaurant\Booking\Repo\IikoProfileTable as Profile;
use RuntimeException;

final class Review
{
    public static function detail(int $id, bool $canWrite): ?array
    {
        $link = self::link($id);
        if (!$link) {
            return null;
        }
        $actions = [];
        if ($canWrite && !$link['LEASE_UNTIL']) {
            if ($link['TARGET_REVISION'] > 0) {
                $actions = ['retry'];
            } elseif ($link['STATE'] === Queue::CONFLICT) {
                $actions = ['module', 'iiko'];
            }
        }
        return ['state' => $link['STATE'], 'actions' => $actions];
    }

    public static function apply(int $id, string $choice): void
    {
        $link = self::link($id);
        if (!$link || $id <= 0 || !in_array($choice, self::detail($id, true)['actions'] ?? [], true)) {
            throw new RuntimeException('IIKO_REVIEW_REQUIRED');
        }
        $org = Organization::getById($link['ORGANIZATION_ID'])->fetch();
        $profile = $org ? Profile::getById($org['PROFILE_ID'])->fetch() : null;
        if (!$profile || $profile['ACTIVE'] !== 'Y' || $org['ACTIVE'] !== 'Y') {
            throw new RuntimeException('IIKO_DISABLED');
        }
        $policy = Policy::effective(Settings::defaults(), Json::decode($org['RULES']));
        if ($choice === 'retry') {
            if ($policy['send'] !== 'Y') {
                throw new RuntimeException('IIKO_DISABLED');
            }
            self::retry($id, $link);
        } else {
            if ($policy['receive'] !== 'visit' || !$link['EXTERNAL_ID']) {
                throw new RuntimeException('IIKO_DISABLED');
            }
            $cursor = Json::decode($org['CURSOR_DATA'] ?: '{}');
            VisitImport::sync(
                Settings::client($profile), $org, $policy, Mapping::bindings(), [$link['EXTERNAL_ID']],
                $cursor['generation'] ?? '', $choice
            );
            if (self::link($id)['STATE'] !== VisitWriter::IMPORTED) {
                throw new RuntimeException('IIKO_REVIEW_REQUIRED');
            }
        }
        IntegrationJournal::record($id, Queue::PROVIDER, $choice, (int)$link['TARGET_REVISION'], 1, null);
    }

    private static function link(int $id): ?array
    {
        return Link::getList(['filter' => ['=RESERVATION_ID' => $id], 'limit' => 1])->fetch() ?: null;
    }

    private static function retry(int $id, array $link): void
    {
        $db = Application::getConnection();
        $key = 'rb_iiko_link_' . $id;
        if (!$db->lock($key, 3)) {
            throw new RuntimeException('IIKO_QUEUE_BUSY');
        }
        try {
            $current = self::link($id);
            if (!$current || $current['LEASE_UNTIL'] || $current['ID'] !== $link['ID']
                || $current['TARGET_REVISION'] !== $link['TARGET_REVISION']) {
                throw new RuntimeException('IIKO_STALE_REVISION');
            }
            // Сохраняем ID и команду для сверки после неоднозначного ответа.
            $result = Link::update($link['ID'], [
                'STATE' => Queue::PENDING, 'NEXT_RUN' => new DateTime(), 'ATTEMPTS' => 0,
            ]);
            if (!$result->isSuccess()) {
                throw new RuntimeException('IIKO_QUEUE_ERROR');
            }
        } finally {
            $db->unlock($key);
        }
    }
}
