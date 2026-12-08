<?php
declare(strict_types=1);

namespace KD\Meta;

use KD\Core\Actor;
use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Crypto;
use KD\Core\Db;

/**
 * Write-only Meta secrets (META_INTEGRATION §7.2), in `meta_secret`, never in `setting` (Settings::put audits
 * values and GET /api/settings returns them). No endpoint ever returns a value: the API shows a hint ("…a9F2")
 * and the check result only.
 *
 * Their own encryption, bound to the key name and the instance: version byte 0x02, then
 *   sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(value, "kd-meta-secret:{key}:{sha256(app_url)}", nonce,
 *   subkey "enc:meta_secret" of keys.enc)
 * so a ciphertext pasted from another column or another key is refused, and a copied database on another
 * app_url can't use any Meta secret (instance_hash must match as well).
 */
final class Secrets
{
    private const VERSION_2 = "\x02";

    /** Every key the table may hold (Phase B/C keys are listed in the spec but not used by this build). */
    public const KEYS = ['app_secret', 'verify_token', 'system_user_token', 'page_token', 'capi_token'];
    /** Keys the owner pastes in Settings › Meta connection (PUT /api/meta/secrets/{key}). */
    public const PASTE_KEYS = ['app_secret', 'system_user_token', 'capi_token'];
    /** Phase B/C keys: refused with "coming later" until chats are built. */
    public const LATER_KEYS = ['app_secret_wa', 'wa_business_token', 'wa_bsp_key', 'partner_webhook_secret'];
    public const LABELS = [
        'app_secret' => 'App secret',
        'system_user_token' => 'System user token',
        'page_token' => 'Page token (made from the system user token)',
        'verify_token' => 'Webhook verify token',
        'capi_token' => 'Conversions API token',
    ];

    public static function instanceHash(): string
    {
        return hash('sha256', (string)Config::get('app_url', ''), true);
    }

    private static function ad(string $key): string
    {
        return 'kd-meta-secret:' . $key . ':' . hash('sha256', (string)Config::get('app_url', ''));
    }

    public static function encrypt(string $key, string $value): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        return self::VERSION_2 . $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($value, self::ad($key), $nonce, Crypto::encSubkey('enc:meta_secret'));
    }

    /** Null when the blob isn't a 0x02 secret for this key on this instance. */
    public static function decrypt(string $key, string $blob): ?string
    {
        $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (strlen($blob) < 1 + $n + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES || $blob[0] !== self::VERSION_2) {
            return null;
        }
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($blob, 1 + $n), self::ad($key), substr($blob, 1, $n), Crypto::encSubkey('enc:meta_secret'));
        return $plain === false ? null : $plain;
    }

    /** The stored value, or null if it isn't set, belongs to another instance or fails authentication. */
    public static function get(string $key): ?string
    {
        $r = Db::one('SELECT value_enc, instance_hash FROM meta_secret WHERE secret_key = :k', ['k' => $key]);
        if ($r === null || !hash_equals(self::instanceHash(), (string)$r['instance_hash'])) {
            return null;
        }
        return self::decrypt($key, (string)$r['value_enc']);
    }

    public static function has(string $key): bool
    {
        return self::get($key) !== null;
    }

    public static function hint(string $value): string
    {
        return '…' . (strlen($value) >= 8 ? substr($value, -4) : '');
    }

    /**
     * Store a secret (in the caller's transaction) and audit it with the key and hint only.
     * @param array{status?:string, detail?:?string, scopes?:?string, expires_at?:?string} $check
     * @return array<string,mixed> the row without its value
     */
    public static function put(string $key, string $value, string $source, array $check = [], bool $audit = true): array
    {
        $now = Clock::db();
        $hint = self::hint($value);
        Db::exec(
            'INSERT INTO meta_secret (secret_key, value_enc, instance_hash, hint, source, check_status, check_detail, scopes, expires_at, checked_at, set_at, set_by, version)
             VALUES (:k, :v, :i, :h, :s, :cs, :cd, :sc, :e, :ca, :t, :b, 1)
             ON DUPLICATE KEY UPDATE value_enc = VALUES(value_enc), instance_hash = VALUES(instance_hash), hint = VALUES(hint), source = VALUES(source),
               check_status = VALUES(check_status), check_detail = VALUES(check_detail), scopes = VALUES(scopes), expires_at = VALUES(expires_at),
               checked_at = VALUES(checked_at), set_at = VALUES(set_at), set_by = VALUES(set_by), version = version + 1',
            [
                'k' => $key, 'v' => self::encrypt($key, $value), 'i' => self::instanceHash(), 'h' => $hint, 's' => $source,
                'cs' => $check['status'] ?? 'unknown', 'cd' => isset($check['detail']) ? mb_substr((string)$check['detail'], 0, 190) : null,
                'sc' => isset($check['scopes']) ? mb_substr((string)$check['scopes'], 0, 512) : null, 'e' => $check['expires_at'] ?? null,
                'ca' => isset($check['status']) ? $now : null, 't' => $now, 'b' => Actor::current()->tag(),
            ]
        );
        if ($audit) {
            Audit::record('meta_secret_set', 'meta_secret', $key, null, ['key' => $key, 'hint' => $hint, 'source' => $source, 'check' => $check['status'] ?? 'unknown']);
        }
        return self::row($key) ?? [];
    }

    /** @param array{status:string, detail?:?string, scopes?:?string, expires_at?:?string} $check */
    public static function setCheck(string $key, array $check): void
    {
        Db::exec(
            'UPDATE meta_secret SET check_status = :cs, check_detail = :cd, scopes = COALESCE(:sc, scopes), expires_at = :e, checked_at = :t WHERE secret_key = :k',
            ['cs' => $check['status'], 'cd' => isset($check['detail']) ? mb_substr((string)$check['detail'], 0, 190) : null,
                'sc' => isset($check['scopes']) ? mb_substr((string)$check['scopes'], 0, 512) : null, 'e' => $check['expires_at'] ?? null, 't' => Clock::db(), 'k' => $key]
        );
    }

    public static function clear(string $key, bool $audit = true): bool
    {
        $row = self::row($key);
        if ($row === null) {
            return false;
        }
        Db::exec('DELETE FROM meta_secret WHERE secret_key = :k', ['k' => $key]);
        if ($audit) {
            Audit::record('meta_secret_cleared', 'meta_secret', $key, ['key' => $key, 'hint' => $row['hint']], null);
        }
        return true;
    }

    /** @return array<string,mixed>|null everything but the value */
    public static function row(string $key): ?array
    {
        $r = Db::one('SELECT secret_key, instance_hash, hint, source, check_status, check_detail, scopes, expires_at, checked_at, set_at, set_by, version FROM meta_secret WHERE secret_key = :k', ['k' => $key]);
        if ($r === null) {
            return null;
        }
        $r['usable'] = hash_equals(self::instanceHash(), (string)$r['instance_hash']);
        unset($r['instance_hash']);
        return $r;
    }
}
