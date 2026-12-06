<?php
declare(strict_types=1);

/**
 * 0016 (6 Dec, red-team R3): binds the personal encrypted values to their place.
 *
 * Every value in a Crypto::BOUND column (lead phone, email, other-contact number and name, notes, earlier notes;
 * person DOB and first line of the address) that an older version stored as 0x01 (secretbox, the same for every
 * row) is re-sealed as 0x03: XChaCha20-Poly1305 with "table, column, row public_id" as associated data. From then
 * on a value copied into another row or column by someone with database access but no key fails to open, and an
 * old-format value in a bound column is refused (Crypto::openField).
 *
 * Lead Desk works in every state: new code writes 0x03 at once and reads both formats until this has run. After it,
 * a marker file in the storage folder (Crypto::resealMarkerPath) records it outside the database too, so deleting
 * this migration's row can't bring the old format back. The name columns (Crypto::NAMES, added by 0017) are
 * skipped: names were only ever written bound. A value that no longer decrypts is left as it is (it shows
 * "(unreadable)" and flags the owner, as before). Safe to re-run; on a fresh install there is nothing to re-seal.
 */

use KD\Core\Crypto;
use KD\Core\Db;

return static function (): void {
    foreach (Crypto::BOUND as $table => $cols) {
        foreach ($cols as $col) {
            if (Crypto::isName($table, $col)) {
                continue; // names (0017) were never stored as 0x01: nothing to re-seal, and a 0x01 one is refused
            }
            $exists = Db::val(
                'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
                ['t' => $table, 'c' => $col]
            ) > 0;
            if (!$exists) {
                continue;
            }
            $t = Db::ident($table);
            $c = Db::ident($col);
            $last = 0;
            do {
                $rows = Db::all("SELECT id, public_id, $c AS v FROM $t WHERE id > :last AND $c IS NOT NULL AND LEFT($c, 1) = 0x01 ORDER BY id LIMIT 500", ['last' => $last]);
                foreach ($rows as $r) {
                    $last = (int)$r['id'];
                    try {
                        $plain = Crypto::decrypt((string)$r['v']);
                    } catch (\Throwable) {
                        continue; // damaged or another key: left alone, still "(unreadable)"
                    }
                    Db::exec("UPDATE $t SET $c = :v WHERE id = :id", ['v' => Crypto::sealField($table, $col, (string)$r['public_id'], $plain), 'id' => $last]);
                }
            } while (count($rows) === 500);
        }
    }
    $marker = Crypto::resealMarkerPath();
    if (@file_put_contents($marker, json_encode(['migration' => Crypto::RESEAL_MIGRATION, 'at' => gmdate('c')])) === false) {
        // The database record alone then says it has run (legacyFieldsAllowed checks both).
        KD\Core\Log::write('warn', 'reseal_marker_unwritable', ['dir' => basename(dirname($marker))]);
    } else {
        @chmod($marker, 0600);
    }
    Crypto::resetCache();
};
