<?php
declare(strict_types=1);

namespace KD\Core;

/** ULID generator: 26 chars, Crockford base32, time-ordered. Public IDs in URLs and the API. */
final class Ulid
{
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public static function new(?\DateTimeImmutable $t = null): string
    {
        $ms = (int)(($t ?? Clock::now())->format('Uv'));
        $time = '';
        for ($i = 9; $i >= 0; $i--) {
            $time = self::ALPHABET[$ms % 32] . $time;
            $ms = intdiv($ms, 32);
        }
        $rand = random_bytes(10); // 80 bits -> 16 chars
        $bits = '';
        foreach (str_split($rand) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec($chunk)];
        }
        return $time . $out;
    }

    public static function valid(string $v): bool
    {
        return (bool)preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $v);
    }
}
