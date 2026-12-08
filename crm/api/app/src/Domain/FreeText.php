<?php
declare(strict_types=1);

namespace KD\Domain;

use KD\Core\Crypto;
use KD\Core\Schema;

/**
 * The short notes staff type (security hardening B2, V10; CONTRACT M32): stored only encrypted, in *_enc.
 *
 *   lead.alt_contact_name, next_step_note, callback_said, stop_reason, lost_note   → *_enc
 *   flag.resolution_note                                                          → resolution_note_enc
 *
 * Callers keep using the plain names: Leads::update()/create() and Flags::resolve() turn them into the stored
 * columns (columns()), and readers call get(), which decrypts *_enc and, for a row written before migration 0013
 * or not yet backfilled, falls back to the old plain column. The three states of an update:
 *   before 0013   only the plain columns exist: written plain, read plain (the minute before migrate.php runs);
 *   0013          both exist: written to *_enc with the plain column set to NULL; `php app/cron.php backfill`
 *                 encrypts what is left (KD\Cron\Backfill);
 *   0014          the plain columns are gone (the migration waits until no plain value is left).
 * None of these fields is searched or sorted in SQL.
 */
final class FreeText
{
    /** lead column => what it is called on screen (for the "(unreadable)" flag). */
    public const LEAD = [
        'alt_contact_name' => 'other contact name',
        'next_step_note' => 'next-step note',
        'callback_said' => 'call-back note',
        'stop_reason' => 'stop note',
        'lost_note' => 'not-going-ahead note',
    ];
    public const FLAG = ['resolution_note' => 'flag note'];

    /** table => list of plain column names whose value lives in "<name>_enc". */
    public const COLUMNS = ['lead' => ['alt_contact_name', 'next_step_note', 'callback_said', 'stop_reason', 'lost_note'], 'flag' => ['resolution_note']];

    public static function isLeadField(string $k): bool
    {
        return isset(self::LEAD[$k]);
    }

    /**
     * The plain value of one field of a lead or flag row: decrypted from <field>_enc, else the old plain column.
     * A value that won't decrypt shows as "(unreadable)" and raises one owner flag (Views::open, V17).
     */
    public static function get(array $row, string $field, ?int $leadId = null): ?string
    {
        $enc = $row[$field . '_enc'] ?? null;
        if ($enc !== null) {
            if ($leadId === null) {
                $leadId = array_key_exists('lead_id', $row) ? ($row['lead_id'] === null ? null : (int)$row['lead_id']) : (isset($row['id']) ? (int)$row['id'] : null);
            }
            if (isset(self::LEAD[$field])) {
                // A lead's notes are bound to that lead (red-team R3): one copied from another row doesn't open.
                return Views::safely(static fn() => Crypto::openRow('lead', $field . '_enc', $row), self::LEAD[$field], $leadId);
            }
            return Views::open((string)$enc, self::FLAG[$field] ?? 'note', $leadId);
        }
        $v = $row[$field] ?? null;
        return $v === null ? null : (string)$v;
    }

    /**
     * The columns to write for plain values ($values: field => ?string), in whatever state the schema is in.
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    public static function columns(array $values): array
    {
        $enc = Schema::freeTextEncReady();
        $plain = !$enc || Schema::freeTextPlainExists();
        $out = [];
        foreach ($values as $f => $v) {
            $v = $v === null ? null : (string)$v;
            if ($enc) {
                // Sealed by Db/Leads for the row it is written to (bound for a lead, plain 0x01 for a flag).
                $out[$f . '_enc'] = Crypto::field($v);
                if ($plain) {
                    $out[$f] = null; // the old plain copy is never kept next to the encrypted one
                }
            } else {
                $out[$f] = $v;
            }
        }
        return $out;
    }

    /** Every stored column of a table's fields, set to NULL (a reset). @return array<string,null> */
    public static function cleared(string $table): array
    {
        return self::columns(array_fill_keys(self::COLUMNS[$table], null));
    }

    /**
     * A row about to be inserted or set directly: its plain free-text keys replaced by the stored columns.
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function row(string $table, array $row): array
    {
        $values = [];
        foreach (self::COLUMNS[$table] as $f) {
            if (array_key_exists($f, $row)) {
                $values[$f] = $row[$f];
                unset($row[$f]);
            }
        }
        return $values === [] ? $row : $row + self::columns($values);
    }
}
