<?php
declare(strict_types=1);

namespace KD\Meta;

use KD\Core\Clock;
use KD\Core\Db;

/**
 * The Meta steps of erasing someone (META_INTEGRATION §7.6). The erase flow itself is week 3 (DESIGN §10.5);
 * it must call forLead() in its transaction. Until then the minute cron's sweep() does the same for any lead
 * whose erased_at is set, so nothing Meta-related outlives an erasure by more than a minute:
 *  1. her meta_lead_intake rows are kept as `erased` (ids only, at least 90 days; the daily purge keeps them
 *     120), so the webhook, the poll and Claude's upsert by meta_lead_id answer `erased` and never recreate her;
 *     a Meta lead id she had but no intake row for gets one, for the same reason;
 *  2. her meta_event receipts are deleted;
 *  3. her Conversions API events are deleted, queued or sent: nothing more about her goes to Meta.
 */
final class Erasure
{
    /** @return array{intake:int, events:int, capi:int} */
    public static function forLead(array $lead): array
    {
        $now = Clock::db();
        $ids = [];
        if (is_string($lead['meta_lead_id'] ?? null) && $lead['meta_lead_id'] !== '') {
            $ids[] = (string)$lead['meta_lead_id'];
        }
        foreach (Db::all("SELECT key_value FROM lead_key WHERE lead_id = :l AND kind = 'meta_lead_id'", ['l' => (int)$lead['id']]) as $k) {
            $ids[] = (string)$k['key_value'];
        }
        foreach (Db::all('SELECT leadgen_id FROM meta_lead_intake WHERE lead_id = :l', ['l' => (int)$lead['id']]) as $r) {
            $ids[] = (string)$r['leadgen_id'];
        }
        $ids = array_values(array_unique(array_filter($ids, static fn($i) => strlen($i) <= 32)));
        $intake = 0;
        $events = 0;
        foreach ($ids as $id) {
            $intake += Db::exec(
                "INSERT INTO meta_lead_intake (leadgen_id, form_id, via, status, attempts, next_try_at, first_seen_at, lead_id)
                 VALUES (:g, '', 'webhook', 'erased', 0, :n, :f, :l)
                 ON DUPLICATE KEY UPDATE status = 'erased', mapped_fields = NULL, last_error = NULL",
                ['g' => $id, 'n' => $now, 'f' => $now, 'l' => (int)$lead['id']]
            ) > 0 ? 1 : 0;
            $events += Db::exec('DELETE FROM meta_event WHERE dedupe_key = :d', ['d' => Webhook::dedupeKey('lg', $id)]);
        }
        $capi = Capi::forgetLead((int)$lead['id']);
        return ['intake' => $intake, 'events' => $events, 'capi' => $capi];
    }

    /** Leads erased by any path whose Meta rows haven't been dealt with yet. @return int leads handled */
    public static function sweep(): int
    {
        // Erased, and something Meta-related is left: a CAPI row, an intake row not yet marked erased, or a Meta
        // lead id of hers (on the lead or in lead_key) with no `erased` intake row yet. Converges: forLead()
        // writes that row for each id. (If the 120-day purge removes one while her tombstone still holds the
        // id, the sweep writes it again: ids only.)
        $rows = Db::all(
            "SELECT l.* FROM `lead` l
              WHERE l.erased_at IS NOT NULL AND (
                    EXISTS (SELECT 1 FROM meta_capi_event c WHERE c.lead_id = l.id)
                 OR EXISTS (SELECT 1 FROM meta_lead_intake i WHERE (i.lead_id = l.id OR i.leadgen_id = l.meta_lead_id) AND i.status <> 'erased')
                 OR (l.meta_lead_id IS NOT NULL AND CHAR_LENGTH(l.meta_lead_id) <= 32
                     AND NOT EXISTS (SELECT 1 FROM meta_lead_intake i WHERE i.leadgen_id = l.meta_lead_id AND i.status = 'erased'))
                 OR EXISTS (SELECT 1 FROM lead_key k WHERE k.lead_id = l.id AND k.kind = 'meta_lead_id' AND CHAR_LENGTH(k.key_value) <= 32
                     AND NOT EXISTS (SELECT 1 FROM meta_lead_intake i WHERE i.leadgen_id = k.key_value AND i.status = 'erased')))
              LIMIT 100"
        );
        foreach ($rows as $l) {
            Db::tx(static fn() => self::forLead($l));
        }
        return count($rows);
    }
}
