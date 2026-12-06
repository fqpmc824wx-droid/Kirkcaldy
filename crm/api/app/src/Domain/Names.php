<?php
declare(strict_types=1);

namespace KD\Domain;

use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Schema;

/**
 * Patient names, stored only encrypted (security hardening S2, names; CONTRACT M39; docs/NAME_ENCRYPTION.md).
 *
 *   lead.name, lead.first_name        → lead.name_enc, lead.first_name_enc      (+ lead.name_hmac)
 *   person.first_name, person.last_name → person.first_name_enc, person.last_name_enc (+ person.name_hmac)
 *
 * Format 0x04 (Crypto::encryptName; padded, 0x03 still read): XChaCha20-Poly1305 with its own subkey, bound to
 * "table.column:public_id" (ad()), so a value moved to another row or column no longer opens. name_hmac is a keyed
 * hash of Text::nameKey(full name) (no intl), for exact matches only (R18 "same name and postcode", the name +
 * date-of-birth duplicate check).
 *
 * Callers keep using the plain keys: lead() / person() fill in name, first_name, last_name and name_norm on a
 * loaded row (name_norm is worked out here and never stored), and leadColumns() / personColumns() / leadRow() /
 * personRow() turn plain values into the stored columns. The three states of the update, as FreeText:
 *   before 0016   only the plain columns exist: written plain, read plain (the minute before migrate.php runs);
 *   0016          both exist: written encrypted with the plain columns set to NULL in the same statement; read
 *                 from the plain column when it holds a value (not backfilled yet, or a newer edit by old code: open()),
 *                 else encrypted; `php app/cron.php backfill` encrypts the rest;
 *   0017          the plain columns are gone (the migration waits until no plain name is left).
 *
 * Search (search()) has no index of name fragments: the names of live sign-ups and their people are decrypted and
 * checked in PHP, as ContactIndex::searchDigits does for numbers (B3). Never logs a name.
 */
final class Names
{
    /** Rows scanned per table by search(), at most (the waiting list stays well under this). */
    public const SCAN_CAP = 20000;

    /** table => the old plain columns (gone after 0017). */
    public const PLAIN = ['lead' => ['name', 'first_name', 'name_norm'], 'person' => ['first_name', 'last_name', 'name_norm']];
    /** table => the stored columns (0016). */
    public const STORED = ['lead' => ['name_enc', 'first_name_enc', 'name_hmac'], 'person' => ['first_name_enc', 'last_name_enc', 'name_hmac']];
    /** Lead keys callers may set through Leads::update(). */
    private const LEAD_FIELDS = ['name', 'first_name', 'name_norm'];

    public static function ad(string $table, string $column, string $publicId): string
    {
        return "kd-name-v1:$table.$column:$publicId";
    }

    public static function isLeadField(string $k): bool
    {
        return in_array($k, self::LEAD_FIELDS, true);
    }

    // ------------------------------------------------------------------ reading

    /**
     * A lead row with plain name, first_name and name_norm filled in (and the *_enc keys taken out, so a second call
     * returns it as it is). An erased sign-up reads "(erased)"; a value that won't decrypt reads "(unreadable)" and
     * raises one owner flag (V17).
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function lead(array $row): array
    {
        if (($row['erased_at'] ?? null) !== null) {
            $name = Erase::TOMBSTONE;
            $first = Erase::TOMBSTONE;
        } else {
            $lid = isset($row['id']) ? (int)$row['id'] : null;
            $pub = (string)($row['public_id'] ?? '');
            $name = self::open($row, 'lead', 'name', $pub, 'name', $lid) ?? '';
            $first = self::open($row, 'lead', 'first_name', $pub, 'first name', $lid);
            if ($first === null || $first === '') {
                $first = $name === Views::UNREADABLE ? $name : Leads::splitName($name)[0];
            }
        }
        unset($row['name_enc'], $row['first_name_enc']);
        $row['name'] = $name;
        $row['first_name'] = $first;
        $row['name_norm'] = $name === Erase::TOMBSTONE && ($row['erased_at'] ?? null) !== null ? '' : Text::nameNorm($name);
        return $row;
    }

    /** @param list<array<string,mixed>> $rows @return list<array<string,mixed>> */
    public static function leads(array $rows): array
    {
        return array_map([self::class, 'lead'], $rows);
    }

    /** One lead row or null (Db::one's result). */
    public static function leadOrNull(?array $row): ?array
    {
        return $row === null ? null : self::lead($row);
    }

    /**
     * A person row with plain first_name, last_name and name_norm filled in (idempotent, as lead()). An erased person
     * has no name.
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function person(array $row): array
    {
        if (($row['erased_at'] ?? null) !== null) {
            $first = null;
            $last = null;
        } else {
            $lid = isset($row['lead_id']) ? (int)$row['lead_id'] : null;
            $pub = (string)($row['public_id'] ?? '');
            $first = self::open($row, 'person', 'first_name', $pub, 'first name', $lid);
            $last = self::open($row, 'person', 'last_name', $pub, 'last name', $lid);
        }
        unset($row['first_name_enc'], $row['last_name_enc']);
        $row['first_name'] = $first;
        $row['last_name'] = $last;
        $row['name_norm'] = Text::nameNorm(trim(($first ?? '') . ' ' . ($last ?? '')));
        return $row;
    }

    /** @param list<array<string,mixed>> $rows @return list<array<string,mixed>> */
    public static function persons(array $rows): array
    {
        return array_map([self::class, 'person'], $rows);
    }

    public static function personOrNull(?array $row): ?array
    {
        return $row === null ? null : self::person($row);
    }

    /**
     * $field's value: the plain column when it holds one, else decrypted from <field>_enc. Lead Desk never leaves a
     * plain value next to an encrypted one (it writes NULL to the plain column in the same statement), so a row with
     * both was renamed by old code after 0016 (a stale opcache, old files put back): the plain one is the newer edit
     * and is shown, and `cron.php backfill` reports it as a conflict instead of throwing it away. Before the backfill
     * the plain column is all there is.
     */
    private static function open(array $row, string $table, string $field, string $pub, string $what, ?int $leadId): ?string
    {
        $v = $row[$field] ?? null;
        if ($v !== null && !($table === 'lead' && $v === '' && $field === 'first_name')) {
            return (string)$v;
        }
        $enc = $row[$field . '_enc'] ?? null;
        if ($enc !== null) {
            $ad = self::ad($table, $field . '_enc', $pub);
            return Views::safely(static fn() => Crypto::decryptName((string)$enc, $ad), $what, $leadId);
        }
        return $v === null ? null : (string)$v;
    }

    // ------------------------------------------------------------------ writing

    /**
     * The columns to write for a lead's name in the current schema state. $first defaults to the first word.
     * @return array<string,?string>
     */
    public static function leadColumns(string $name, string $publicId, ?string $first = null): array
    {
        $first ??= Leads::splitName($name)[0];
        if (!Schema::namesEncReady()) {
            return ['name' => $name, 'first_name' => $first, 'name_norm' => Text::nameNorm($name)];
        }
        $out = [
            'name_enc' => Crypto::encryptName($name, self::ad('lead', 'name_enc', $publicId)),
            'first_name_enc' => Crypto::encryptName($first, self::ad('lead', 'first_name_enc', $publicId)),
            'name_hmac' => Crypto::nameIndex($name),
        ];
        if (Schema::namesPlainExists()) {
            $out += ['name' => null, 'first_name' => null, 'name_norm' => null]; // never a plain copy next to the encrypted one
        }
        return $out;
    }

    /**
     * The columns to write for a person's name: pass both parts (the current one for a part that does not change).
     * @return array<string,?string>
     */
    public static function personColumns(?string $first, ?string $last, string $publicId): array
    {
        $full = trim(($first ?? '') . ' ' . ($last ?? ''));
        if (!Schema::namesEncReady()) {
            return ['first_name' => $first, 'last_name' => $last, 'name_norm' => Text::nameNorm($full)];
        }
        $out = [
            'first_name_enc' => Crypto::encryptName($first, self::ad('person', 'first_name_enc', $publicId)),
            'last_name_enc' => Crypto::encryptName($last, self::ad('person', 'last_name_enc', $publicId)),
            'name_hmac' => Crypto::nameIndex($full),
        ];
        if (Schema::namesPlainExists()) {
            $out += ['first_name' => null, 'last_name' => null, 'name_norm' => null];
        }
        return $out;
    }

    /**
     * A lead row about to be inserted: its plain name keys (name, and optionally first_name / name_norm) replaced
     * by the stored columns. Needs public_id.
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function leadRow(array $row): array
    {
        if (!array_key_exists('name', $row)) {
            return $row;
        }
        $name = (string)$row['name'];
        $first = isset($row['first_name']) ? (string)$row['first_name'] : null;
        unset($row['name'], $row['first_name'], $row['name_norm']);
        return $row + self::leadColumns($name, (string)$row['public_id'], $first);
    }

    /**
     * A person row about to be inserted: first_name / last_name replaced by the stored columns. Needs public_id.
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function personRow(array $row): array
    {
        $first = $row['first_name'] ?? null;
        $last = $row['last_name'] ?? null;
        unset($row['first_name'], $row['last_name'], $row['name_norm']);
        return $row + self::personColumns($first === null ? null : (string)$first, $last === null ? null : (string)$last, (string)$row['public_id']);
    }

    // ------------------------------------------------------------------ SQL helpers

    /** Select list for a partial lead query that needs the name (hydrate with lead()). */
    public static function leadCols(string $alias = ''): string
    {
        return self::cols('lead', $alias, ['id', 'public_id', 'erased_at']);
    }

    /** Select list for a partial person query that needs the name (hydrate with person()). */
    public static function personCols(string $alias = ''): string
    {
        return self::cols('person', $alias, ['id', 'public_id', 'lead_id', 'erased_at']);
    }

    /** @param list<string> $base */
    private static function cols(string $table, string $alias, array $base): string
    {
        $a = $alias === '' ? '' : $alias . '.';
        $cols = $base;
        if (Schema::namesEncReady()) {
            $cols = array_merge($cols, array_slice(self::STORED[$table], 0, 2));
        }
        if (!Schema::namesEncReady() || Schema::namesPlainExists()) {
            $cols = array_merge($cols, array_slice(self::PLAIN[$table], 0, 2));
        }
        return implode(', ', array_map(static fn($c) => $a . $c, $cols));
    }

    /**
     * SQL for "this row's full name is exactly $full" (normalised) in the current schema state, or null when $full
     * has no name to match. Param names are prefixed by $p.
     * @return array{0:string, 1:array<string,string>}|null
     */
    public static function matchSql(string $alias, string $full, string $p = 'nm'): ?array
    {
        $norm = Text::nameNorm($full);
        if ($norm === '') {
            return null;
        }
        $a = $alias === '' ? '' : $alias . '.';
        if (!Schema::namesEncReady()) {
            return ["{$a}name_norm = :{$p}_n", ["{$p}_n" => $norm]];
        }
        $h = (string)Crypto::nameIndex($full);
        if (Schema::namesPlainExists()) {
            // A row written before 0016 and not backfilled yet has no hash: match its plain copy.
            return ["({$a}name_hmac = :{$p}_h OR ({$a}name_hmac IS NULL AND {$a}name_norm = :{$p}_n))", ["{$p}_h" => $h, "{$p}_n" => $norm]];
        }
        return ["{$a}name_hmac = :{$p}_h", ["{$p}_h" => $h]];
    }

    // ------------------------------------------------------------------ search

    /**
     * Live sign-up ids (not the Practice Patient, not merged, not erased) whose name, or the name of a person on it
     * who is not erased, matches $q (nameMatches()), newest first. Fewer than 2 letters finds nothing. Decrypts and
     * checks in PHP, up to SCAN_CAP rows a table (no index of name fragments: M39), so the looser matching costs no
     * stored index.
     * @return list<int>
     */
    public static function search(string $q, int $limit): array
    {
        $qk = Text::nameKey($q);
        if (mb_strlen(str_replace(' ', '', $qk)) < 2 || $limit < 1) {
            return [];
        }
        $hit = static fn(array $r, string $full): bool => self::nameMatches(Text::nameKey($full), $qk);
        $live = 'l.is_practice = 0 AND l.merged_into_id IS NULL AND l.erased_at IS NULL';
        $leads = Db::all('SELECT ' . self::leadCols('l') . ", l.signed_up_at FROM `lead` l WHERE $live ORDER BY l.signed_up_at DESC, l.id DESC LIMIT " . self::SCAN_CAP);
        $order = [];
        $found = [];
        foreach ($leads as $i => $l) {
            $order[(int)$l['id']] = $i;
            if ($hit($l, (string)self::lead($l)['name'])) {
                $found[(int)$l['id']] = true;
            }
        }
        $persons = Db::all('SELECT ' . self::personCols('p') . " FROM person p JOIN `lead` l ON l.id = p.lead_id WHERE p.erased_at IS NULL AND $live ORDER BY p.id DESC LIMIT " . self::SCAN_CAP);
        foreach ($persons as $p) {
            if (!isset($found[(int)$p['lead_id']])) {
                $p = self::person($p);
                if (!$hit($p, trim(($p['first_name'] ?? '') . ' ' . ($p['last_name'] ?? '')))) {
                    continue;
                }
                $found[(int)$p['lead_id']] = true;
            }
        }
        $ids = array_keys($found);
        usort($ids, static fn($a, $b) => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));
        return array_slice($ids, 0, $limit);
    }

    /**
     * Does a name match a search, both as Text::nameKey (lower-case, accents and ß/ł/ø folded, apostrophes removed,
     * hyphens as spaces: "o'neil", "O’Neil", "ONeil" all find Siobhan O’Neil; "Jones" finds Ruth Smith-Jones)?
     *   - the name starts with the query, or a later word does ("Sarah Mur", "Mur", "sar" find Sarah Murray);
     *   - the same, ignoring the query's spaces ("Mc Donald" finds McDonald, "O Neil" finds O'Neil);
     *   - a word after its Mc/Mac ("Donald" finds Angus McDonald, "kenzie" finds MacKenzie);
     *   - each word of the query starts a word of the name, in order ("Mary Grey" finds Mary Anne Grey).
     */
    public static function nameMatches(string $nameKey, string $qk): bool
    {
        if ($nameKey === '' || $qk === '') {
            return false;
        }
        $words = explode(' ', $nameKey);
        $compactQ = str_replace(' ', '', $qk);
        $starts = []; // every place a word starts: the rest of the name from there
        foreach ($words as $i => $w) {
            $rest = implode(' ', array_slice($words, $i));
            $starts[] = $rest;
            if (preg_match('/^ma?c(.{3,})$/u', $w, $m)) {
                $starts[] = $m[1] . substr($rest, strlen($w));
            }
        }
        foreach ($starts as $rest) {
            if (str_starts_with($rest, $qk) || str_starts_with(str_replace(' ', '', $rest), $compactQ)) {
                return true;
            }
        }
        $qWords = explode(' ', $qk);
        if (count($qWords) < 2) {
            return false;
        }
        $i = 0;
        foreach ($words as $w) {
            $alt = preg_match('/^ma?c(.{3,})$/u', $w, $m) ? $m[1] : null;
            if ($i < count($qWords) && (str_starts_with($w, $qWords[$i]) || ($alt !== null && str_starts_with($alt, $qWords[$i])))) {
                $i++;
            }
        }
        return $i === count($qWords);
    }
}
