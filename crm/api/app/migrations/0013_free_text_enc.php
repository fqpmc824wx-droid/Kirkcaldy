<?php
declare(strict_types=1);

/**
 * 0013 (17 Nov): the short notes staff type are stored encrypted, and the phone-fragment index goes
 * (security hardening B2 and B3, docs/SECURITY-HARDENING-PLAN-2026-11-17.md; CONTRACT M32, M33).
 *
 * - lead.alt_contact_name_enc, next_step_note_enc, callback_said_enc, stop_reason_enc, lost_note_enc and
 *   flag.resolution_note_enc: each next to its old plain column. From now on Lead Desk writes only the encrypted
 *   column and sets the plain one to NULL (KD\Domain\FreeText). Values saved before this migration are encrypted by
 *   `php app/cron.php backfill` (a PHP job: a migration only returns SQL, so it cannot encrypt). 0014 then drops
 *   the plain columns, and only once none of them holds a value.
 * - phone_gram: dropped. It held 8-byte hashes of every 4-digit window of each number, and with only 10,000
 *   possible windows the hashes could be turned back into numbers (V13). A search on part of a number now
 *   decrypts the stored numbers and checks them (ContactIndex::searchDigits); phone_hmac stays for exact matches.
 *
 * Each step checks information_schema first, so a re-run is a no-op. SQL only.
 */

return (static function (): array {
    $has = static function (string $table, string $column): bool {
        return KD\Core\Db::val(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
            ['t' => $table, 'c' => $column]
        ) > 0;
    };
    $sql = [];
    foreach (['lead' => ['alt_contact_name', 'next_step_note', 'callback_said', 'stop_reason', 'lost_note'], 'flag' => ['resolution_note']] as $table => $cols) {
        $add = [];
        foreach ($cols as $c) {
            if (!$has($table, $c . '_enc')) {
                $add[] = "ADD COLUMN {$c}_enc BLOB NULL" . ($has($table, $c) ? " AFTER $c" : '');
            }
        }
        if ($add !== []) {
            $sql[] = "ALTER TABLE `$table` " . implode(', ', $add);
        }
    }
    $sql[] = 'DROP TABLE IF EXISTS phone_gram';
    return $sql;
})();
