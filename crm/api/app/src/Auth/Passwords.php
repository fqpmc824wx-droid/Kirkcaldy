<?php
declare(strict_types=1);

namespace KD\Auth;

/**
 * Password hashing (Argon2id, falling back to PASSWORD_DEFAULT where PHP was
 * built without Argon2) and the strength rule: at least 12 characters, not on
 * the local common-password list, not mostly one character, not the email.
 */
final class Passwords
{
    public const MIN_LENGTH = 12;

    public static function algo(): string|int|null
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    }

    public static function hash(string $password): string
    {
        return password_hash($password, self::algo());
    }

    public static function verify(string $password, ?string $hash): bool
    {
        if ($hash === null || $hash === '') {
            // Spend comparable time so unknown accounts are not distinguishable by timing.
            static $dummy = null;
            $dummy ??= password_hash('timing-equaliser-' . bin2hex(random_bytes(8)), self::algo());
            password_verify($password, $dummy);
            return false;
        }
        return password_verify($password, $hash);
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
