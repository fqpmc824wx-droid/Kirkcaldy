<?php
declare(strict_types=1);

namespace KD\Core;

/**
 * Field encryption and blind indexes (DESIGN.md §6 conventions).
 *
 * Encryption: libsodium secretbox (XSalsa20-Poly1305). Stored as
 *   0x01 (key version) || 24-byte nonce || ciphertext+MAC
 * in VARBINARY/BLOB columns named *_enc. The key is config keys.enc.
 * The personal columns in BOUND use 0x03 instead (since 0016, red-team R3):
 *   0x03 || 24-byte nonce || XChaCha20-Poly1305 ciphertext+tag, key = encSubkey('enc:field-v3'),
 *   associated data = "kd-field-v3" \0 table \0 column \0 row public_id
 * so a value moved to another row or column fails authentication. Write with field() (sealed by Db for its row),
 * read with openRow()/openField().
 *
 * Keys: keys.hmac protects as much as keys.enc. The blind indexes below are deterministic keyed hashes of
 * low-entropy values (a DOB is one of ~46,000 dates, a UK mobile one of ~10^9 numbers): anyone holding keys.hmac
 * and a database copy can recover them by trying every value, without keys.enc. Equal values also have equal
 * indexes, so a database copy shows which records share a phone, email or DOB (who is related to whom), without
 * the values themselves. Main and other-contact numbers share the 'phone' subkey on purpose (duplicate checks
 * match one against the other). Accepted residual risk: both keys live only in config/secret.php, outside the
 * database and public_html, and are protected and rotated together (DESIGN.md §6.1).
 *
 * Blind indexes: HMAC-SHA256 with a per-purpose subkey derived from
 * config keys.hmac. Exact-match indexes (email_hmac, phone_hmac, dob_hmac)
 * are 32 bytes. There is no index of number fragments: a search on any 4+
 * digits decrypts the stored numbers and checks them (ContactIndex::searchDigits;
 * the old phone_gram table was dropped in 0013, security hardening B3).
 *
 * Patient names (0017/0018, CONTRACT M40, docs/NAME_ENCRYPTION.md) are bound values too: lead.name_enc,
 * lead.first_name_enc, person.first_name_enc and person.last_name_enc are in BOUND (same 0x03 format, key and
 * associated data as the other personal columns), padded with sodium_pad to NAME_PAD bytes first (NAMES), so the
 * stored length does not give away a name's length. A name column never accepts the old 0x01 format (no name was
 * ever stored that way) and decrypt() refuses 0x03, so a name never opens through the generic notes path. Exact
 * matches use name_hmac = blindIndex('name', Text::nameKey(full name)) (nameIndex); there is no partial-name index.
 *
 * Purposes: blind email | phone | dob | recovery | activity | idem | name ...; enc subkeys enc:meta_secret | enc:field-v3.
 */
final class Crypto
{
    private const VERSION_1 = "\x01";
    /** Bound field values: XChaCha20-Poly1305 (IETF AEAD) with the table, column and row as associated data. */
    private const VERSION_3 = "\x03";
    /** Names (NAMES) are padded to a multiple of this many bytes before they are sealed. */
    public const NAME_PAD = 64;
    /** @var array<string,string> */
    private static array $subkeys = [];
    private static ?bool $legacyFields = null;

    /**
     * The personal columns whose ciphertext is bound to its place (red-team R3): table => *_enc columns. A value
     * copied into another row or another column (by someone with database write access but no key) no longer
     * decrypts, so Lead Desk can't be made to show one patient's number, email, DOB, address or note as another's.
     * Row = the row's public_id (a ULID, set before the insert). The names (0017, NAMES), the family member's own
     * phone (person.phone_enc, 0020) and the staff-only "also a patient at" line (lead.other_practice_enc, 0022) were
     * bound from the start: they never held a 0x01 value. The details waiting to be confirmed (person.proposed_enc: a
     * JSON of new names, DOB, address and postcode) and what Dentally said (person.dentally_error_enc, it can name the
     * patient) are bound too since the integration review: an older 0x01 value in them is re-sealed by 0016 like the
     * rest, so a proposal copied onto another person can no longer be confirmed into that person's record (or Dentally).
     */
    public const BOUND = [
        'lead' => ['phone_enc', 'email_enc', 'alt_contact_phone_enc', 'background_notes_enc', 'alt_contact_name_enc',
            'next_step_note_enc', 'callback_said_enc', 'stop_reason_enc', 'lost_note_enc', 'name_enc', 'first_name_enc',
            'other_practice_enc', 'told_us_enc', 'tracker_checks_enc', 'hold_reason_enc',
            'form_answers_enc', 'family_hints_enc'],
        'person' => ['dob_enc', 'address_line1_enc', 'first_name_enc', 'last_name_enc', 'phone_enc', 'proposed_enc',
            'dentally_error_enc'],
    ];

    /**
     * The bound columns that hold a patient's name (0017, CONTRACT M40): padded to NAME_PAD bytes before they are
     * sealed, never in the 0x01 format (refused even before the re-seal migration), and skipped by that migration.
     */
    public const NAMES = [
        'lead' => ['name_enc', 'first_name_enc'],
        'person' => ['first_name_enc', 'last_name_enc'],
    ];

    /** Migration that re-sealed every bound value written by an older version (0x01) as 0x03. */
    public const RESEAL_MIGRATION = '0016_bind_field_encryption';

    public static function isBound(string $table, string $column): bool
    {
        return in_array($column, self::BOUND[$table] ?? [], true);
    }

    public static function isName(string $table, string $column): bool
    {
        return in_array($column, self::NAMES[$table] ?? [], true);
    }

    /** A value for a *_enc column, sealed by Db::insert/update for its row (see FieldSeal). Null stays null. */
    public static function field(?string $plain): ?FieldSeal
    {
        return $plain === null ? null : new FieldSeal($plain);
    }

    /** Encrypt for one place: table, column and the row's public_id are authenticated with the value. */
    public static function sealField(string $table, string $column, string $rowKey, ?string $plain): ?string
    {
        if ($plain === null) {
            return null;
        }
        if (!self::isBound($table, $column) || $rowKey === '') {
            throw new \LogicException("Not a bound column: $table.$column");
        }
        if (self::isName($table, $column)) {
            $plain = sodium_pad($plain, self::NAME_PAD);
        }
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        return self::VERSION_3 . $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, self::fieldAd($table, $column, $rowKey), $nonce, self::encSubkey('enc:field-v3'));
    }

    /**
     * Decrypt a bound value read from $table.$column of the row whose public_id is $rowKey. A 0x03 value sealed for
     * another place fails authentication (CryptoError). A 0x01 value (before 0016) is read only until the re-seal
     * migration has run (legacyFieldsAllowed()); after it, a 0x01 value in a bound column was put there from outside.
     */
    public static function openField(string $table, string $column, string $rowKey, ?string $blob): ?string
    {
        if ($blob === null) {
            return null;
        }
        if (!self::isBound($table, $column)) {
            throw new \LogicException("Not a bound column: $table.$column");
        }
        if ($blob !== '' && $blob[0] === self::VERSION_1) {
            if (self::isName($table, $column) || !self::legacyFieldsAllowed()) {
                throw new CryptoError('Unbound value in a bound column');
            }
            return self::decrypt($blob);
        }
        $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($rowKey === '' || strlen($blob) < 1 + $n + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES || $blob[0] !== self::VERSION_3) {
            throw new CryptoError('Unreadable encrypted value');
        }
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($blob, 1 + $n), self::fieldAd($table, $column, $rowKey), substr($blob, 1, $n), self::encSubkey('enc:field-v3'));
        if ($plain === false) {
            throw new CryptoError('Encrypted value failed authentication (or belongs to another row or column)');
        }
        if (self::isName($table, $column)) {
            try {
                $plain = sodium_unpad($plain, self::NAME_PAD);
            } catch (\SodiumException) {
                throw new CryptoError('Unreadable encrypted value');
            }
        }
        return $plain;
    }

    /** openField() for a row as read from the database (needs its public_id). */
    public static function openRow(string $table, string $column, array $row): ?string
    {
        $blob = $row[$column] ?? null;
        if ($blob === null) {
            return null;
        }
        if (!isset($row['public_id']) || !is_string($row['public_id'])) {
            throw new \LogicException("openRow($table.$column) needs the row's public_id");
        }
        return self::openField($table, $column, $row['public_id'], (string)$blob);
    }

    /**
     * Replace the FieldSeal values of a row about to be written to $table with stored blobs: sealed for $rowKey in a
     * bound column, plain-encrypted (0x01) in any other *_enc column. @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function resolveSeals(string $table, array $row, ?string $rowKey): array
    {
        foreach ($row as $col => $v) {
            if (!$v instanceof FieldSeal) {
                continue;
            }
            if (self::isBound($table, (string)$col)) {
                if ($rowKey === null || $rowKey === '') {
                    throw new \LogicException("A bound value for $table.$col needs the row's public_id");
                }
                $row[$col] = self::sealField($table, (string)$col, $rowKey, $v->plain);
            } else {
                $row[$col] = self::encrypt($v->plain);
            }
        }
        return $row;
    }

    public static function hasSeals(array $row): bool
    {
        foreach ($row as $v) {
            if ($v instanceof FieldSeal) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a bound column may still hold an old 0x01 value: only until the re-seal migration has run. Both the
     * database record of that migration AND a marker file in the storage folder say it has; a database-only attacker
     * can't remove the file, so deleting the migration row doesn't bring the old format back. Memoised per request.
     */
    public static function legacyFieldsAllowed(): bool
    {
        if (self::$legacyFields === null) {
            $marker = is_file(self::resealMarkerPath());
            $applied = false;
            if (!$marker) {
                try {
                    $applied = Db::val('SELECT 1 FROM schema_migration WHERE version = :v', ['v' => self::RESEAL_MIGRATION]) !== null;
                } catch (\Throwable) {
                    $applied = false;
                }
            }
            self::$legacyFields = !$marker && !$applied;
        }
        return self::$legacyFields;
    }

    /** The storage-folder marker written by migration 0016 (one per database). */
    public static function resealMarkerPath(): string
    {
        $db = Config::get('db');
        $id = is_array($db) ? ($db['host'] ?? '') . '|' . ($db['port'] ?? '') . '|' . ($db['socket'] ?? '') . '|' . ($db['name'] ?? '') : '';
        return Config::storageDir() . '/fields-bound-' . substr(hash('sha256', $id), 0, 16) . '.json';
    }

    private static function fieldAd(string $table, string $column, string $rowKey): string
    {
        return "kd-field-v3\0$table\0$column\0$rowKey";
    }

    public static function encrypt(?string $plain): ?string
    {
        if ($plain === null) {
            return null;
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return self::VERSION_1 . $nonce . sodium_crypto_secretbox($plain, $nonce, Config::key('enc'));
    }

    public static function decrypt(?string $blob): ?string
    {
        if ($blob === null) {
            return null;
        }
        $nlen = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if (strlen($blob) < 1 + $nlen + SODIUM_CRYPTO_SECRETBOX_MACBYTES || $blob[0] !== self::VERSION_1) {
            throw new CryptoError('Unreadable encrypted value');
        }
        $plain = sodium_crypto_secretbox_open(substr($blob, 1 + $nlen), substr($blob, 1, $nlen), Config::key('enc'));
        if ($plain === false) {
            throw new CryptoError('Encrypted value failed authentication');
        }
        return $plain;
    }

    /**
     * Exact-match index of a full name: Text::nameKey (case, accents, ß/æ/ł/ø, apostrophes, hyphens and spacing
     * aside; the same in every PHP build, intl or not); null for no name.
     */
    public static function nameIndex(?string $full): ?string
    {
        $n = \KD\Domain\Text::nameKey($full);
        return $n === '' ? null : self::blindIndex('name', $n);
    }

    /** 32-byte keyed hash for exact-match search. $purpose: email | phone | dob | alt_phone | ... */
    public static function blindIndex(string $purpose, string $value): string
    {
        return hash_hmac('sha256', $value, self::subkey('blind:' . $purpose), true);
    }

    /** Email blind index: trimmed, lower-cased. */
    public static function emailIndex(?string $email): ?string
    {
        if ($email === null || trim($email) === '') {
            return null;
        }
        return self::blindIndex('email', mb_strtolower(trim($email)));
    }

    /** Keyed hash used for audit value references (not reversible without the key). */
    public static function valueHash(string $data): string
    {
        return hash_hmac('sha256', $data, self::subkey('audit:value'));
    }

    /** Keyed hash for the audit chain (§10.4): without the key, a rewritten history can't be re-chained. */
    public static function chainMac(string $data): string
    {
        return hash_hmac('sha256', $data, self::subkey('audit:chain'));
    }

    /** Random URL-safe token (base64url, no padding). */
    public static function token(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    public static function sha256(string $v): string
    {
        return hash('sha256', $v);
    }

    public static function resetCache(): void
    {
        self::$subkeys = [];
        self::$legacyFields = null;
    }

    /**
     * A 32-byte encryption subkey derived from keys.enc, for a format with its own binding
     * (the Meta secrets' 0x02 AEAD, KD\Meta\Secrets, META_INTEGRATION §7.2). $purpose e.g. "enc:meta_secret".
     */
    public static function encSubkey(string $purpose): string
    {
        return self::$subkeys['encsub:' . $purpose] ??= hash_hmac('sha256', 'kd-v1:' . $purpose, Config::key('enc'), true);
    }

    private static function subkey(string $purpose): string
    {
        return self::$subkeys[$purpose] ??= hash_hmac('sha256', 'kd-v1:' . $purpose, Config::key('hmac'), true);
    }
}
