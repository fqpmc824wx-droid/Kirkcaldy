<?php
declare(strict_types=1);

namespace KD\Auth;

use KD\Core\Clock;

/**
 * RFC 6238 TOTP: HMAC-SHA1, 6 digits, 30-second steps, ±1 step of drift.
 * Works with Google Authenticator, Microsoft Authenticator, 1Password, etc.
 * Replay protection: the caller stores the last accepted step (user.totp_last_step)
 * and passes it in; a code for that step or an earlier one is refused.
 */
final class Totp
{
    public const DIGITS = 6;
    public const PERIOD = 30;
    public const ISSUER = 'Kirkcaldy Dental Team';
    private const B32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function newSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function step(?\DateTimeImmutable $t = null): int
    {
        return intdiv(($t ?? Clock::now())->getTimestamp(), self::PERIOD);
    }

    public static function code(string $secretB32, int $step): string
    {
        $key = self::base32Decode($secretB32);
        $msg = pack('N2', ($step >> 32) & 0xFFFFFFFF, $step & 0xFFFFFFFF);
        $h = hash_hmac('sha1', $msg, $key, true);
        $o = ord($h[19]) & 0x0F;
        $bin = ((ord($h[$o]) & 0x7F) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
        return str_pad((string)($bin % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /** Returns the matched step, or null. */
    public static function verify(string $secretB32, string $code, ?int $lastStep = null, int $window = 1): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (!preg_match('/^\d{6}$/', $code)) {
            return null;
        }
        $now = self::step();
        for ($d = -$window; $d <= $window; $d++) {
            $s = $now + $d;
            if ($lastStep !== null && $s <= $lastStep) {
                continue;
            }
            if (hash_equals(self::code($secretB32, $s), $code)) {
                return $s;
            }
        }
        return null;
    }

    public static function uri(string $secretB32, string $account): string
    {
        return 'otpauth://totp/' . rawurlencode(self::ISSUER . ':' . $account)
            . '?secret=' . $secretB32
            . '&issuer=' . rawurlencode(self::ISSUER)
            . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::PERIOD;
    }

    public static function base32Encode(string $bin): string
    {
        $bits = '';
        foreach (str_split($bin) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::B32[bindec(str_pad($chunk, 5, '0'))];
        }
        return $out;
    }

    public static function base32Decode(string $b32): string
    {
        $b32 = strtoupper(preg_replace('/[\s=]+/', '', $b32) ?? '');
        $bits = '';
        foreach (str_split($b32) as $c) {
            $v = strpos(self::B32, $c);
            if ($v === false) {
                throw new \InvalidArgumentException('Not base32');
            }
            $bits .= str_pad(decbin($v), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }

    /** "ABCD EFGH IJKL ..." for typing by hand. */
    public static function pretty(string $secretB32): string
    {
        return trim(chunk_split($secretB32, 4, ' '));
    }
}
