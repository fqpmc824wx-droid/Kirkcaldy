<?php
declare(strict_types=1);

namespace KD\Cron;

use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Schema;
use KD\Domain\Erase;
use KD\Domain\FreeText;
use KD\Domain\Names;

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
 *
 * Step "names" (S2 names, CONTRACT M39, docs/NAME_ENCRYPTION.md §6): lead.name / first_name and person.first_name /
 * last_name → their *_enc columns and name_hmac (added by 0016); every plain name column (name_norm too) set to NULL.
 *   - Picks rows where any plain name column IS NOT NULL, 500 at a time, one transaction per batch (rows locked).
 *   - An erased row (erased_at set, or the old "(erased)" tombstone) is cleared, never encrypted.
 *   - A row that already has its encrypted name (written by Lead Desk after 0016) keeps it and loses the plain copy.
 *   - Otherwise the name is encrypted and, before the plain copy goes, decrypted again and compared byte for byte
 *     (and the hash re-worked): any difference throws, the batch rolls back and nothing in it changes.
 *   - No version bump, audit row or change-feed row. Never logs or prints a name: counts and class names only.
 *   - Safe to re-run. 0017 drops the plain columns once remaining is 0 (and every live sign-up has its name).
 */
final class Backfill
{
    public const BATCH = 500;

    /**
     * Test-only hook (in-process tests; the cron never sets it): called with the columns about to be written for a
     * name, its return value is what gets verified and written. Lets a test prove that a bad round trip rolls back.
     * @var (\Closure(array<string,?string>):array<string,?string>)|null
     */
    public static ?\Closure $beforeVerify = null;

    /**
     * Both steps. The top-level encrypted/cleared are the free-text step's; 'names' has the names step's own counts.
     * status: done when a step could run (remaining = what is left in the steps that ran, so 0 means "run
     * migrate.php again": an install from before 0013 does free text first, then, once 0014–0016 have run, names);
     * waiting_for_migration when no step could run yet; nothing_to_do when 0014 and 0017 already dropped every
     * plain column.
     * @return array{status:string, encrypted:int, cleared:int, remaining:int, names:array{status:string, encrypted:int, cleared:int, remaining:int}}
     */
    public static function run(int $batch = self::BATCH): array
    {
        $ft = self::freeText($batch);
        $names = self::names($batch);
        $steps = [$ft, $names];
        $statuses = array_column($steps, 'status');
        if ($statuses === ['nothing_to_do', 'nothing_to_do']) {
            $status = 'nothing_to_do';
        } elseif (in_array('done', $statuses, true)) {
            $status = 'done';
        } else {
            $status = 'waiting_for_migration';
        }
        $remaining = 0;
        foreach ($steps as $s) {
            if ($s['status'] === $status) {
                $remaining += $s['remaining'];
            }
        }
        return ['status' => $status, 'encrypted' => $ft['encrypted'], 'cleared' => $ft['cleared'], 'remaining' => $remaining, 'names' => $names];
    }

    /**
     * Step "free_text".
     * @return array{status:string, encrypted:int, cleared:int, remaining:int}
     */
    public static function freeText(int $batch = self::BATCH): array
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
                    $n = Db::tx(static function () use ($t, $p, $e, $batch): int {
                        $rows = Db::all("SELECT id, $p AS v FROM $t WHERE $p IS NOT NULL AND $e IS NULL ORDER BY id LIMIT $batch FOR UPDATE");
                        foreach ($rows as $r) {
                            Db::exec("UPDATE $t SET $e = :e, $p = NULL WHERE id = :id", ['e' => Crypto::encrypt((string)$r['v']), 'id' => (int)$r['id']]);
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

    /**
     * Step "names".
     * @return array{status:string, encrypted:int, cleared:int, remaining:int}
     *   status: done | waiting_for_migration (0016 has not run) | nothing_to_do (0017 already dropped the plain columns)
     */
    public static function names(int $batch = self::BATCH): array
    {
        $out = ['status' => 'done', 'encrypted' => 0, 'cleared' => 0, 'remaining' => 0];
        if (!Schema::namesEncReady()) {
            return ['status' => 'waiting_for_migration', 'remaining' => self::namesRemaining()] + $out;
        }
        if (!Schema::namesPlainExists()) {
            return ['status' => 'nothing_to_do'] + $out;
        }
        $batch = max(1, min(5000, $batch));
        foreach (['lead', 'person'] as $table) {
            $plain = array_values(array_filter(Names::PLAIN[$table], static fn($c) => Schema::hasColumn($table, $c)));
            if ($plain === []) {
                continue;
            }
            $t = Db::ident($table);
            $where = implode(' OR ', array_map(static fn($c) => Db::ident($c) . ' IS NOT NULL', $plain));
            $cols = implode(', ', array_map([Db::class, 'ident'], array_merge(['id', 'public_id', 'erased_at'], $plain, Names::STORED[$table])));
            do {
                [$n, $enc, $clr] = Db::tx(static function () use ($t, $table, $where, $cols, $plain, $batch): array {
                    $rows = Db::all("SELECT $cols FROM $t WHERE $where ORDER BY id LIMIT $batch FOR UPDATE");
                    $enc = 0;
                    $clr = 0;
                    foreach ($rows as $r) {
                        $set = self::nameSet($table, $r, $plain);
                        if ($set === null) {
                            $set = array_fill_keys($plain, null);
                            $clr++;
                        } else {
                            $enc++;
                        }
                        $parts = [];
                        $p = ['id' => (int)$r['id']];
                        foreach ($set as $c => $v) {
                            $parts[] = Db::ident($c) . " = :v_$c";
                            $p["v_$c"] = $v;
                        }
                        Db::exec("UPDATE $t SET " . implode(', ', $parts) . ' WHERE id = :id', $p);
                    }
                    return [count($rows), $enc, $clr];
                });
                $out['encrypted'] += $enc;
                $out['cleared'] += $clr;
            } while ($n === $batch);
        }
        $out['remaining'] = self::namesRemaining();
        return $out;
    }

    /**
     * What to write for one row: the encrypted name and hash with every plain column NULL (verified), or null when the
     * row only needs its plain copies cleared. An erased row loses its encrypted name and hash too.
     * @param array<string,mixed> $r @param list<string> $plain
     * @return array<string,?string>|null
     */
    private static function nameSet(string $table, array $r, array $plain): ?array
    {
        $nulls = array_fill_keys($plain, null);
        $erased = $r['erased_at'] !== null || ($table === 'lead' && ($r['name'] ?? null) === Erase::TOMBSTONE);
        if ($erased) {
            return $nulls + array_fill_keys(Names::STORED[$table], null);
        }
        $pub = (string)$r['public_id'];
        if ($table === 'lead') {
            if ($r['name_enc'] !== null) {
                return null; // written encrypted after 0016: only the plain copy goes
            }
            $name = (string)($r['name'] ?? '');
            $first = ($r['first_name'] ?? null) === null || $r['first_name'] === '' ? null : (string)$r['first_name'];
            $cols = Names::leadColumns($name, $pub, $first);
            $want = ['name_enc' => $name, 'first_name_enc' => $first ?? \KD\Domain\Leads::splitName($name)[0]];
            $full = $name;
        } else {
            if ($r['first_name_enc'] !== null || $r['last_name_enc'] !== null || $r['name_hmac'] !== null) {
                return null;
            }
            $first = $r['first_name'] === null ? null : (string)$r['first_name'];
            $last = $r['last_name'] === null ? null : (string)$r['last_name'];
            if ($first === null && $last === null) {
                return null; // no name, only the old empty search copy ('') to clear
            }
            $cols = Names::personColumns($first, $last, $pub);
            $want = ['first_name_enc' => $first, 'last_name_enc' => $last];
            $full = trim(($first ?? '') . ' ' . ($last ?? ''));
        }
        if (self::$beforeVerify !== null) {
            $cols = (self::$beforeVerify)($cols);
        }
        foreach ($want as $c => $plainValue) {
            $back = ($cols[$c] ?? null) === null ? null : Crypto::decryptName((string)$cols[$c], Names::ad($table, $c, $pub));
            if ($back !== $plainValue) {
                throw new \RuntimeException("Backfill check failed for $table row " . (int)$r['id'] . " ($c): nothing in this batch was changed.");
            }
        }
        if (($cols['name_hmac'] ?? null) !== Crypto::nameIndex($full)) {
            throw new \RuntimeException("Backfill check failed for $table row " . (int)$r['id'] . ' (name_hmac): nothing in this batch was changed.');
        }
        return $nulls + $cols;
    }

    /** How many rows still hold a plain name (0 once 0017 has dropped the columns). */
    public static function namesRemaining(): int
    {
        $n = 0;
        foreach (Names::PLAIN as $table => $cols) {
            $present = array_values(array_filter($cols, static fn($c) => Schema::hasColumn($table, $c)));
            if ($present !== []) {
                $n += (int)Db::val('SELECT COUNT(*) FROM ' . Db::ident($table) . ' WHERE ' . implode(' OR ', array_map(static fn($c) => Db::ident($c) . ' IS NOT NULL', $present)));
            }
        }
        return $n;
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
