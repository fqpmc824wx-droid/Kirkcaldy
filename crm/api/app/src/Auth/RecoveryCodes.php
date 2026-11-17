<?php
declare(strict_types=1);

namespace KD\Auth;

use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Schema;

/**
 * 2FA recovery codes (security hardening B5, V35; CONTRACT M35).
 *
 * Ten single-use codes of 12 digits ("1234 5678 9012"), made when the 6-digit code is turned on (or made again from
 * My account) and shown once. Only an HMAC of each is stored (Crypto::blindIndex 'recovery': without the file key a
 * database reader cannot try the 10^12 codes). One works once in place of the 6-digit code at sign-in and at a
 * re-auth (so someone who lost the phone can sign in and move the code to a new one). Using one is audited and tells
 * the owner. Turning the code off, an owner's "Reset 2FA" and the CLI recovery script delete them.
 */
final class RecoveryCodes
{
    public const COUNT = 10;

    /** "1234 5678 9012", "123456789012" or "1234-5678-9012" → the 12 digits, else null. */
    public static function normalise(string $code): ?string
    {
        $d = preg_replace('/[\s-]+/', '', $code) ?? '';
        return preg_match('/^\d{12}$/', $d) ? $d : null;
    }

    /** True for something shaped like a recovery code (not a 6-digit authenticator code). */
    public static function looksLike(string $code): bool
    {
        return self::normalise($code) !== null;
    }

    /**
     * Replace the person's codes with ten new ones (in the caller's transaction). Returns them, formatted, once.
     * @return list<string>
     */
    public static function generate(int $userId): array
    {
        if (!Schema::accessReady()) {
            return [];
        }
        Db::exec('DELETE FROM recovery_code WHERE user_id = :u', ['u' => $userId]);
        $out = [];
        $now = Clock::db();
        while (count($out) < self::COUNT) {
            $d = '';
            for ($i = 0; $i < 12; $i++) {
                $d .= (string)random_int(0, 9);
            }
            if (isset($out[$d])) {
                continue;
            }
            Db::insert('recovery_code', ['user_id' => $userId, 'code_hmac' => self::hmac($d), 'created_at' => $now]);
            $out[$d] = implode(' ', str_split($d, 4));
        }
        return array_values($out);
    }

    /** Use one code up. True only the first time a valid unused code is given (the UPDATE is atomic). */
    public static function consume(int $userId, string $code): bool
    {
        $d = self::normalise($code);
        if ($d === null || !Schema::accessReady()) {
            return false;
        }
        return Db::exec(
            'UPDATE recovery_code SET used_at = :t WHERE user_id = :u AND code_hmac = :h AND used_at IS NULL',
            ['t' => Clock::db(), 'u' => $userId, 'h' => self::hmac($d)]
        ) === 1;
    }

    /** How many unused codes the person has left. */
    public static function left(int $userId): int
    {
        if (!Schema::accessReady()) {
            return 0;
        }
        return (int)Db::val('SELECT COUNT(*) FROM recovery_code WHERE user_id = :u AND used_at IS NULL', ['u' => $userId]);
    }

    public static function clear(int $userId): int
    {
        if (!Schema::accessReady()) {
            return 0;
        }
        return Db::exec('DELETE FROM recovery_code WHERE user_id = :u', ['u' => $userId]);
    }

    private static function hmac(string $digits): string
    {
        return Crypto::blindIndex('recovery', $digits);
    }
}
