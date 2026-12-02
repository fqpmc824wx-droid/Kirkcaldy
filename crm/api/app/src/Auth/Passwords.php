<?php
declare(strict_types=1);

namespace KD\Auth;

/**
 * Password hashing (Argon2id, falling back to PASSWORD_DEFAULT where PHP was
 * built without Argon2) and the strength rule: at least 11 characters, not on
 * the local common-password list, not mostly one character, not the email.
 */
final class Passwords
{
    public const MIN_LENGTH = 11; // the owner, 2 Dec (was 12)

    public static function algo(): string|int|null
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    }

    public static function hash(string $password): string
    {
        return password_hash($password, self::algo());
    }

    /**
     * A fixed Argon2id hash (PHP's default cost) of a string nobody types, checked when there is no real hash, so an
     * unknown email or a no-password (link) account costs one password_verify, the same as a real account.
     */
    private const DUMMY_ARGON2ID = '$argon2id$v=19$m=65536,t=4,p=1$a1puZ2lDT1VPU0xzeUZFWQ$N6ndETC20nryInbxvQCmv29L7vWN8XCRq5wo39J3Omw';

    public static function verify(string $password, ?string $hash): bool
    {
        if ($hash === null || $hash === '') {
            // Spend comparable time so unknown accounts are not distinguishable by timing.
            password_verify($password, self::dummyHash());
            return false;
        }
        return password_verify($password, $hash);
    }

    private static function dummyHash(): string
    {
        if (self::algo() === (defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : null)) {
            return self::DUMMY_ARGON2ID;
        }
        // No Argon2 in this PHP: one bcrypt hash per process (rare; the first miss costs a hash as well).
        static $dummy = null;
        return $dummy ??= password_hash('kd-timing-equaliser-not-a-password', self::algo());
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, self::algo());
    }

    /** Returns null if fine, or a user-facing reason. */
    public static function weakness(string $password, ?string $email = null, ?string $name = null): ?string
    {
        if (mb_strlen($password) < self::MIN_LENGTH) {
            return 'Use at least ' . self::MIN_LENGTH . ' characters.';
        }
        if (mb_strlen($password) > 200) {
            return 'Use at most 200 characters.';
        }
        $lower = mb_strtolower($password);
        $chars = count(array_unique(mb_str_split($lower)));
        if ($chars < 4) {
            return 'Use more different characters.';
        }
        if (self::isCommon($lower)) {
            return 'That password is too common. Try a short sentence you will remember.';
        }
        foreach ([$email ? strstr($email, '@', true) : null, $name, 'kirkcaldy', 'dental', 'password', 'tolbooth'] as $bad) {
            if (is_string($bad) && mb_strlen($bad) >= 4 && str_contains($lower, mb_strtolower($bad)) && mb_strlen($password) < 20) {
                return 'Don\'t build the password from your name, email or the practice name.';
            }
        }
        return null;
    }

    public static function isCommon(string $lower): bool
    {
        static $list = null;
        if ($list === null) {
            $file = KD_APP_DIR . '/data/common-passwords.txt';
            $list = is_file($file)
                ? array_flip(array_filter(array_map('trim', file($file) ?: []), static fn($l) => $l !== '' && $l[0] !== '#'))
                : [];
        }
        if (isset($list[$lower])) {
            return true;
        }
        // Common word with digits/symbols tacked on ("password123!", "qwerty2026").
        $core = preg_replace('/[\d\W_]+$/u', '', $lower) ?? $lower;
        $core = preg_replace('/^[\d\W_]+/u', '', $core) ?? $core;
        return $core !== '' && isset($list[$core]) && mb_strlen($core) >= 4;
    }
}
