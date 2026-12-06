<?php
declare(strict_types=1);

namespace KD\Cron;

use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Schema;
use KD\Domain\FreeText;

/**
 * `php app/cron.php backfill` (security hardening, the plan's general rules; CONTRACT M32): encrypts what an older
 * version stored in plain, so a later migration can drop the plain column.
 *
 * Step "free_text" (B2): lead.alt_contact_name, next_step_note, callback_said, stop_reason, lost_note and
 * flag.resolution_note → their *_enc column (added by 0013), plain set to NULL.
 *   - Picks rows WHERE plain IS NOT NULL AND enc IS NULL, 500 at a time, one transaction per batch (rows locked).
 *   - A row that somehow has both keeps the encrypted value (Lead Desk never writes plain once 0013 has run) and
 *     loses the plain copy.
 *   - Never bumps a version, writes no audit row and no change-feed row: the value itself does not change.
 *   - Safe to re-run: a second run finds nothing. It reports how many plain values remain (0 = 0014 may run).
 */
final class Backfill
{
    public const BATCH = 500;

    /**
     * @return array{status:string, encrypted:int, cleared:int, remaining:int}
     *   status: done | waiting_for_migration (0013 has not run) | nothing_to_do (0014 already dropped the plain columns)
     */
    public static function run(int $batch = self::BATCH): array
    {
        $out = ['status' => 'done', 'encrypted' => 0, 'cleared' => 0, 'remaining' => 0];
        if (!Schema::freeTextEncReady()) {
            return ['status' => 'waiting_for_migration', 'remaining' => self::remaining()] + $out;
        }
        if (!Schema::freeTextPlainExists()) {
            return ['status' => 'nothing_to_do'] + $out;
        }
        $batch = max(1, min(5000, $batch));
        foreach (FreeText::COLUMNS as $table => $cols) {
            foreach ($cols as $c) {
                if (!Schema::hasColumn($table, $c) || !Schema::hasColumn($table, $c . '_enc')) {
                    continue;
                }
                $t = Db::ident($table);
                $p = Db::ident($c);
                $e = Db::ident($c . '_enc');
                do {
                    $bound = Crypto::isBound($table, $c . '_enc');
                    $n = Db::tx(static function () use ($t, $p, $e, $batch, $bound, $table, $c): int {
                        $rows = Db::all("SELECT id, " . ($bound ? 'public_id, ' : '') . "$p AS v FROM $t WHERE $p IS NOT NULL AND $e IS NULL ORDER BY id LIMIT $batch FOR UPDATE");
                        foreach ($rows as $r) {
                            // A lead's note is sealed for that lead (Crypto::BOUND, red-team R3); a flag's note as before.
                            $blob = $bound ? Crypto::sealField($table, $c . '_enc', (string)$r['public_id'], (string)$r['v']) : Crypto::encrypt((string)$r['v']);
                            Db::exec("UPDATE $t SET $e = :e, $p = NULL WHERE id = :id", ['e' => $blob, 'id' => (int)$r['id']]);
                        }
                        return count($rows);
                    });
                    $out['encrypted'] += $n;
                } while ($n === $batch);
                $out['cleared'] += Db::exec("UPDATE $t SET $p = NULL WHERE $p IS NOT NULL AND $e IS NOT NULL");
            }
        }
        $out['remaining'] = self::remaining();
        return $out;
    }

    /** How many plain free-text values are still stored (0 once 0014 has dropped the columns). */
    public static function remaining(): int
    {
        $n = 0;
        foreach (FreeText::COLUMNS as $table => $cols) {
            foreach ($cols as $c) {
                if (Schema::hasColumn($table, $c)) {
                    $n += (int)Db::val('SELECT COUNT(*) FROM ' . Db::ident($table) . ' WHERE ' . Db::ident($c) . ' IS NOT NULL');
                }
            }
        }
        return $n;
    }
}
