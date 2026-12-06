<?php
declare(strict_types=1);

namespace KD\Core;

/**
 * Field encryption and blind indexes (DESIGN.md §6 conventions).
 *
 * Encryption: libsodium secretbox (XSalsa20-Poly1305). Stored as
 *   0x01 (key version) || 24-byte nonce || ciphertext+MAC
 * in VARBINARY/BLOB columns named *_enc. The key is config keys.enc.
 *
 * Blind indexes: HMAC-SHA256 with a per-purpose subkey derived from
 * config keys.hmac. Exact-match indexes (email_hmac, phone_hmac, dob_hmac)
 * are 32 bytes. There is no index of number fragments: a search on any 4+
 * digits decrypts the stored numbers and checks them (ContactIndex::searchDigits;
 * the old phone_gram table was dropped in 0013, security hardening B3).
 *
 * Patient names (0016/0017, CONTRACT M39, docs/NAME_ENCRYPTION.md): their own format and key,
 *   0x04 || 24-byte nonce || XChaCha20-Poly1305-IETF(sodium_pad(name, 64), ad, nonce, encSubkey('enc:name'))
 * (0x03, the first format, had no padding; still read, rewritten by `cron.php backfill`) with ad = "kd-name-v1:{table}.{column}:{row public_id}" (KD\Domain\Names::ad), so a value only opens in the
 * row and column it was written for. decrypt() refuses 0x03/0x04: a name never opens through the notes path. Exact
 * matches use name_hmac = blindIndex('name', Text::nameKey(full name)) (nameIndex); there is no partial-name index.
 *
 * Purposes: blind email | phone | dob | recovery | activity | idem | name ...; enc subkeys enc:meta_secret | enc:name.
 */
final class Crypto
{
    private const VERSION_1 = "\x01";
    private const VERSION_NAME = "\x03";
    private const VERSION_NAME_PADDED = "\x04";
    /** Names are padded to a multiple of this many bytes before they are encrypted (0x04). */
    public const NAME_PAD = 64;
    /** @var array<string,string> */
    private static array $subkeys = [];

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
     * A patient name (format 0x04, its own subkey, bound to $ad). Null stays null. The name is padded (sodium_pad)
     * to a multiple of NAME_PAD bytes before it is encrypted, so the stored length does not give away the length of
     * the name (any name up to 64 bytes looks the same).
     */
    public static function encryptName(?string $plain, string $ad): ?string
    {
        if ($plain === null) {
            return null;
        }
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        return self::VERSION_NAME_PADDED . $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(sodium_pad($plain, self::NAME_PAD), $ad, $nonce, self::encSubkey('enc:name'));
    }

    /**
     * Opens a name with the $ad it was written for: format 0x04 (padded), or 0x03 (the first, unpadded format;
     * `cron.php backfill` rewrites those as 0x04). Throws CryptoError otherwise (never says what it holds).
     */
    public static function decryptName(?string $blob, string $ad): ?string
    {
        if ($blob === null) {
            return null;
        }
        $nlen = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (strlen($blob) < 1 + $nlen + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES || ($blob[0] !== self::VERSION_NAME && $blob[0] !== self::VERSION_NAME_PADDED)) {
            throw new CryptoError('Unreadable encrypted value');
        }
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($blob, 1 + $nlen), $ad, substr($blob, 1, $nlen), self::encSubkey('enc:name'));
        if ($plain === false) {
            throw new CryptoError('Encrypted value failed authentication');
        }
        if ($blob[0] === self::VERSION_NAME_PADDED) {
            try {
                $plain = sodium_unpad($plain, self::NAME_PAD);
            } catch (\SodiumException) {
                throw new CryptoError('Unreadable encrypted value');
            }
        }
        return $plain;
    }

    /** True when a stored name is in the first, unpadded format (0x03): the backfill rewrites it. */
    public static function isLegacyName(?string $blob): bool
    {
        return $blob !== null && $blob !== '' && $blob[0] === self::VERSION_NAME;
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
