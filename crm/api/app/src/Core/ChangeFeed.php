<?php
declare(strict_types=1);

namespace KD\Core;

/**
 * The change feed Claude reads (§6.10 change_log, §8.3 GET /changes).
 * Write a row in the same transaction as the change. fields_json holds
 * field NAMES and non-personal values only; Claude fetches details with
 * leads:read when it needs them.
 *
 *   ChangeFeed::record('lead', $publicId, 'stage', ['stage' => 'tocall']);
 *   ChangeFeed::record('stop', $publicId, 'set', ['channels' => ['all']]);
 */
final class ChangeFeed
{
    public const ENTITIES = ['lead', 'person', 'stop', 'outbox', 'erase'];

    /** @param array<string,mixed>|null $fields */
    public static function record(string $entity, string $publicId, string $op, ?array $fields = null): int
    {
        if (!in_array($entity, self::ENTITIES, true)) {
            throw new \InvalidArgumentException('entity');
        }
        return Db::insert('change_log', [
            'at' => Clock::db(),
            'entity' => $entity,
            'entity_id' => $publicId,
            'op' => $op,
            'fields_json' => $fields === null ? null : Json::encode($fields),
        ]);
    }

    /** Rows are kept for 30 days (§6.10). Called by cron daily. */
    public static function purge(): int
    {
        return Db::exec('DELETE FROM change_log WHERE at < :t', ['t' => Clock::db(Clock::now()->modify('-30 days'))]);
    }
}
