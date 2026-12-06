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
 * Step "names" (S2 names, CONTRACT M40, docs/NAME_ENCRYPTION.md §6): lead.name / first_name and person.first_name /
 * last_name → their *_enc columns and name_hmac (added by 0017); every plain name column (name_norm too) set to NULL.
 *   - Picks rows where any plain name column IS NOT NULL, 500 at a time (by id), one transaction per batch (locked).
 *   - An erased row (erased_at set, or the old "(erased)" tombstone) is cleared, never encrypted (counted as cleared).
 *   - A row that already has its encrypted name (written by Lead Desk after 0017) loses the plain copy only when the
 *     plain copy says the same. A different plain name is a conflict (old code renamed it after the update): the row
 *     is kept as it is, counted, flagged to the owner (ids only), and 0018 waits; see nameSet().
 *   - Otherwise the name is encrypted and, before the plain copy goes, decrypted again and compared byte for byte
 *     (and the hash re-worked): any difference throws, the batch rolls back and nothing in it changes.
 *   - name_hmac is Text::nameKey's hash, which does not depend on intl, so this CLI and the web always agree.
 *   - Then every encrypted name whose name_hmac is stale (not Text::nameKey's hash of the decrypted name) gets its
 *     hash worked out again (and the name re-sealed), with the same checks; this part also runs after 0018.
 *   - No version bump, audit row or change-feed row. Never logs or prints a name: counts and class names only.
 *   - Safe to re-run. 0018 drops the plain columns once remaining is 0 (and every live sign-up has its name).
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
     * migrate.php again": an install from before 0013 does free text first, then, once 0014–0017 have run, names);
     * waiting_for_migration when no step could run yet; nothing_to_do when 0014 and 0018 already dropped every
     * plain column.
     * @return array{status:string, encrypted:int, cleared:int, remaining:int, names:array{status:string, encrypted:int, cleared:int, conflicts:int, adopted:int, upgraded:int, remaining:int}}
     */
    public static function run(int $batch = self::BATCH, bool $adoptPlainNames = false): array
    {
        $ft = self::freeText($batch);
        $names = self::names($batch, $adoptPlainNames);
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

    /**
     * Step "names".
     * @return array{status:string, encrypted:int, cleared:int, conflicts:int, adopted:int, upgraded:int, remaining:int}
     *   status: done | waiting_for_migration (0017 has not run) | nothing_to_do (0018 already dropped the plain columns
     *   and no stored name needed rewriting)
     *   encrypted: plain names encrypted (adopted ones included); cleared: rows whose plain copy was removed without
     *   encrypting it (erased rows, a copy equal to the encrypted name, an empty search copy); conflicts: rows that
     *   hold a plain name different from their encrypted one (kept as they are, see conflict()); adopted: conflicts
     *   settled with $adoptPlain; upgraded: encrypted names rewritten with a
     *   name_hmac worked out again (Text::nameKey).
     */
    public static function names(int $batch = self::BATCH, bool $adoptPlain = false): array
    {
        $out = ['status' => 'done', 'encrypted' => 0, 'cleared' => 0, 'conflicts' => 0, 'adopted' => 0, 'upgraded' => 0, 'remaining' => 0];
        if (!Schema::namesEncReady()) {
            return ['status' => 'waiting_for_migration', 'remaining' => self::namesRemaining()] + $out;
        }
        $batch = max(1, min(5000, $batch));
        $plainExists = Schema::namesPlainExists();
        if ($plainExists) {
            foreach (['lead', 'person'] as $table) {
                $plain = array_values(array_filter(Names::PLAIN[$table], static fn($c) => Schema::hasColumn($table, $c)));
                if ($plain === []) {
                    continue;
                }
                $t = Db::ident($table);
                $where = implode(' OR ', array_map(static fn($c) => Db::ident($c) . ' IS NOT NULL', $plain));
                $base = $table === 'lead' ? ['id', 'public_id', 'erased_at'] : ['id', 'public_id', 'lead_id', 'erased_at'];
                $cols = implode(', ', array_map([Db::class, 'ident'], array_merge($base, $plain, Names::STORED[$table])));
                $after = 0;
                do {
                    // Keyset by id: a conflict row keeps its plain copy, so "WHERE plain IS NOT NULL" alone would
                    // pick it again forever.
                    [$n, $last, $c] = Db::tx(static function () use ($t, $table, $where, $cols, $plain, $batch, $after, $adoptPlain): array {
                        $rows = Db::all("SELECT $cols FROM $t WHERE ($where) AND id > :after ORDER BY id LIMIT $batch FOR UPDATE", ['after' => $after]);
                        $c = ['encrypted' => 0, 'cleared' => 0, 'conflicts' => 0, 'adopted' => 0];
                        $last = $after;
                        foreach ($rows as $r) {
                            $last = (int)$r['id'];
                            [$kind, $set] = self::nameSet($table, $r, $plain, $adoptPlain);
                            match ($kind) {
                                'encrypted' => $c['encrypted']++,
                                'adopted' => [$c['encrypted']++, $c['adopted']++],
                                'conflict' => $c['conflicts']++,
                                default => $c['cleared']++, // 'erased', 'cleared'
                            };
                            if ($kind === 'conflict') {
                                self::conflict($table, $r);
                                continue;
                            }
                            self::writeRow($t, (int)$r['id'], $set);
                        }
                        return [count($rows), $last, $c];
                    });
                    foreach ($c as $k => $v) {
                        $out[$k] += $v;
                    }
                    $after = $last;
                } while ($n === $batch);
            }
        }
        $out['upgraded'] = self::upgradeNames($batch);
        if (!$plainExists && $out['upgraded'] === 0) {
            $out['status'] = 'nothing_to_do';
        }
        $out['remaining'] = self::namesRemaining();
        return $out;
    }

    /** @param array<string,?string> $set */
    private static function writeRow(string $t, int $id, array $set): void
    {
        $parts = [];
        $p = ['id' => $id];
        foreach ($set as $c => $v) {
            $parts[] = Db::ident($c) . " = :v_$c";
            $p["v_$c"] = $v;
        }
        Db::exec("UPDATE $t SET " . implode(', ', $parts) . ' WHERE id = :id', $p);
    }

    /**
     * What to do with one row that still holds a plain name column: [kind, columns to write].
     *   erased     the row is erased: every name column (plain, encrypted, hash) NULL; never encrypted.
     *   cleared    the plain copy goes and nothing else changes: the row already has its encrypted name and the plain
     *              copy says the same (or holds only the old search copy), or a person row with no name at all.
     *   encrypted  the plain name, encrypted and hashed (verified by decrypting it again), plain columns NULL.
     *   conflict   the row has an encrypted name AND a different plain one. Lead Desk never leaves a plain copy next to
     *              an encrypted name, so the plain one was written later by old code (a stale opcache, a half-unpacked
     *              zip, old files put back): it is the newer edit, and the screens show it. The row is left as it is,
     *              counted, and an owner flag names the sign-up (never the name); 0018 waits while it holds a plain
     *              name. Settled by editing the name in Lead Desk (a different value), or by `cron.php backfill --adopt-plain-names`.
     *   adopted    a conflict settled with $adoptPlain: the plain name (the newer edit) is encrypted as above.
     * @param array<string,mixed> $r @param list<string> $plain
     * @return array{0:string, 1:array<string,?string>|null}
     */
    private static function nameSet(string $table, array $r, array $plain, bool $adoptPlain): array
    {
        $nulls = array_fill_keys($plain, null);
        $erased = $r['erased_at'] !== null || ($table === 'lead' && ($r['name'] ?? null) === Erase::TOMBSTONE);
        if ($erased) {
            return ['erased', $nulls + array_fill_keys(Names::STORED[$table], null)];
        }
        $pub = (string)$r['public_id'];
        $str = static fn(mixed $v): ?string => $v === null ? null : (string)$v;
        $adopted = false;
        if ($table === 'lead') {
            $pName = $str($r['name'] ?? null);
            $pFirst = ($r['first_name'] ?? null) === null || $r['first_name'] === '' ? null : (string)$r['first_name'];
            if ($r['name_enc'] !== null || $r['first_name_enc'] !== null) {
                $dec = self::openStored($table, $r, $pub);
                $same = $dec !== null
                    && ($pName === null || $pName === $dec['name_enc'])
                    && ($pFirst === null || $pFirst === ($dec['first_name_enc'] ?? \KD\Domain\Leads::splitName((string)$dec['name_enc'])[0]));
                if ($same) {
                    return ['cleared', $nulls];
                }
                if (!$adoptPlain || ($pName === null && $dec === null)) {
                    return ['conflict', null];
                }
                // The newer edit: the plain parts, the encrypted ones where old code left no plain value.
                $adopted = true;
                $name = $pName ?? (string)$dec['name_enc'];
                $first = $pFirst ?? ($pName === null ? $dec['first_name_enc'] : null);
            } else {
                if ($pName === null) {
                    return ['cleared', $nulls]; // only an old search copy
                }
                $name = $pName;
                $first = $pFirst;
            }
            $cols = Names::leadColumns($name, $pub, $first);
            $want = ['name_enc' => $name, 'first_name_enc' => $first ?? \KD\Domain\Leads::splitName($name)[0]];
            $full = $name;
        } else {
            $pFirst = $str($r['first_name'] ?? null);
            $pLast = $str($r['last_name'] ?? null);
            if ($r['first_name_enc'] !== null || $r['last_name_enc'] !== null || $r['name_hmac'] !== null) {
                $dec = self::openStored($table, $r, $pub);
                $same = $dec !== null
                    && ($pFirst === null || $pFirst === $dec['first_name_enc'])
                    && ($pLast === null || $pLast === $dec['last_name_enc']);
                if ($same) {
                    return ['cleared', $nulls];
                }
                // Adopting needs each part: from the plain copy, else from a stored value that opens (or is empty).
                $partOk = static fn(?string $p, string $c): bool => $p !== null || $r[$c] === null || $dec !== null;
                if (!$adoptPlain || !$partOk($pFirst, 'first_name_enc') || !$partOk($pLast, 'last_name_enc')) {
                    return ['conflict', null];
                }
                $adopted = true;
                $first = $pFirst ?? ($dec['first_name_enc'] ?? null);
                $last = $pLast ?? ($dec['last_name_enc'] ?? null);
            } else {
                $first = $pFirst;
                $last = $pLast;
                if ($first === null && $last === null) {
                    return ['cleared', $nulls]; // no name, only the old empty search copy ('') to clear
                }
            }
            $cols = Names::personColumns($first, $last, $pub);
            $want = ['first_name_enc' => $first, 'last_name_enc' => $last];
            $full = trim(($first ?? '') . ' ' . ($last ?? ''));
        }
        return [$adopted ? 'adopted' : 'encrypted', $nulls + self::verified($table, (int)$r['id'], $pub, $cols, $want, $full)];
    }

    /**
     * The decrypted stored name columns of a row ([column_enc => plain]), or null when one of them won't decrypt.
     * @param array<string,mixed> $r
     * @return array<string,?string>|null
     */
    private static function openStored(string $table, array $r, string $pub): ?array
    {
        $out = [];
        foreach (array_slice(Names::STORED[$table], 0, 2) as $c) {
            try {
                $out[$c] = Crypto::openField($table, $c, $pub, $r[$c] === null ? null : (string)$r[$c]);
            } catch (\KD\Core\CryptoError) {
                return null;
            }
        }
        return $out;
    }

    /**
     * $cols (the encrypted columns about to be written) after checking that each decrypts back to $want and that the
     * hash is the one for $full; any difference throws, so the batch rolls back.
     * @param array<string,?string> $cols @param array<string,?string> $want
     * @return array<string,?string>
     */
    private static function verified(string $table, int $id, string $pub, array $cols, array $want, string $full): array
    {
        if (self::$beforeVerify !== null) {
            $cols = (self::$beforeVerify)($cols);
        }
        foreach ($want as $c => $plainValue) {
            $back = ($cols[$c] ?? null) === null ? null : Crypto::openField($table, $c, $pub, (string)$cols[$c]);
            if ($back !== $plainValue) {
                throw new \RuntimeException("Backfill check failed for $table row $id ($c): nothing in this batch was changed.");
            }
        }
        if (($cols['name_hmac'] ?? null) !== Crypto::nameIndex($full)) {
            throw new \RuntimeException("Backfill check failed for $table row $id (name_hmac): nothing in this batch was changed.");
        }
        return $cols;
    }

    /** One owner flag per sign-up with a name conflict: ids only, never the name. */
    private static function conflict(string $table, array $r): void
    {
        $leadId = $table === 'lead' ? (int)$r['id'] : (int)$r['lead_id'];
        \KD\Domain\Flags::raise('details_differ', [
            'lead_id' => $leadId,
            'person_id' => $table === 'person' ? (int)$r['id'] : null,
            'assignee' => 'owner',
            'dedupe_key' => 'name_conflict:' . $table . ':' . (int)$r['id'],
            'text' => 'This sign-up has two saved versions of a name: an older Lead Desk changed it after the update, and the screens show the newer one. Check it; to keep it, run php app/cron.php backfill --adopt-plain-names (to use another name, edit it here). Then run php app/migrate.php.',
        ]);
    }

    /**
     * Encrypted names whose name_hmac is not the one Text::nameKey gives now, re-sealed with the hash worked out
     * again. Rows that still hold a plain name (a conflict, or not
     * backfilled yet), erased rows and values that won't decrypt are left alone. Same checks as the names step.
     */
    private static function upgradeNames(int $batch): int
    {
        $done = 0;
        foreach (['lead', 'person'] as $table) {
            $t = Db::ident($table);
            $plain = array_values(array_filter(Names::PLAIN[$table], static fn($c) => Schema::hasColumn($table, $c)));
            $noPlain = $plain === [] ? '' : ' AND ' . implode(' AND ', array_map(static fn($c) => Db::ident($c) . ' IS NULL', $plain));
            $enc = Names::STORED[$table];
            $cols = implode(', ', array_map([Db::class, 'ident'], array_merge(['id', 'public_id'], $enc)));
            $after = 0;
            do {
                [$n, $last, $k] = Db::tx(static function () use ($t, $table, $cols, $enc, $noPlain, $batch, $after): array {
                    $rows = Db::all("SELECT $cols FROM $t WHERE erased_at IS NULL AND (`$enc[0]` IS NOT NULL OR `$enc[1]` IS NOT NULL)$noPlain AND id > :after ORDER BY id LIMIT $batch FOR UPDATE", ['after' => $after]);
                    $k = 0;
                    $last = $after;
                    foreach ($rows as $r) {
                        $last = (int)$r['id'];
                        $pub = (string)$r['public_id'];
                        $dec = self::openStored($table, $r, $pub);
                        if ($dec === null) {
                            continue; // unreadable: the owner flag (V17) covers it; never rewritten blind
                        }
                        if ($table === 'lead') {
                            $name = (string)$dec['name_enc'];
                            $first = $dec['first_name_enc'];
                            $full = $name;
                        } else {
                            $full = trim(($dec['first_name_enc'] ?? '') . ' ' . ($dec['last_name_enc'] ?? ''));
                        }
                        $hash = $r['name_hmac'] === null ? null : (string)$r['name_hmac'];
                        if ($hash === Crypto::nameIndex($full)) {
                            continue;
                        }
                        if ($table === 'lead') {
                            $set = Names::leadColumns($name, $pub, $first);
                            $want = ['name_enc' => $name, 'first_name_enc' => $first ?? \KD\Domain\Leads::splitName($name)[0]];
                        } else {
                            $set = Names::personColumns($dec['first_name_enc'], $dec['last_name_enc'], $pub);
                            $want = ['first_name_enc' => $dec['first_name_enc'], 'last_name_enc' => $dec['last_name_enc']];
                        }
                        self::writeRow($t, (int)$r['id'], self::verified($table, (int)$r['id'], $pub, array_intersect_key($set, array_flip($enc)), $want, $full));
                        $k++;
                    }
                    return [count($rows), $last, $k];
                });
                $done += $k;
                $after = $last;
            } while ($n === $batch);
        }
        return $done;
    }

    /** How many rows still hold a plain name (0 once 0018 has dropped the columns). */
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
