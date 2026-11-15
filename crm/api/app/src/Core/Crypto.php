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
 * are 32 bytes; the phone 4-digit-window index (phone_gram) is truncated to
 * 8 bytes. Search on any 4+ digits = all of the query's windows present,
 * then the candidate's decrypted number is checked for the real substring.
 */
final class Crypto
{
    private const VERSION_1 = "\x01";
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

    /**
     * 8-byte HMACs of every 4-digit window of a normalised digit string, de-duplicated.
     * @return list<string>
     */
    public static function digitGrams(string $digits): array
    {
        $digits = preg_replace('/\D+/', '', $digits) ?? '';
        $out = [];
        $key = self::subkey('blind:phone_gram');
        for ($i = 0, $n = strlen($digits) - 3; $i < $n; $i++) {
            $g = substr(hash_hmac('sha256', substr($digits, $i, 4), $key, true), 0, 8);
            $out[bin2hex($g)] = $g;
        }
        return array_values($out);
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
