<?php
declare(strict_types=1);

namespace KD\Domain;

/**
 * UK phone helpers. The tool only ever *stores and dials* numbers; it never
 * sends a text (house rule L3).
 *
 * Canonical stored form: E.164 ("+447700900123"), encrypted in phone_enc.
 * Search form: national digits ("07700900123"), indexed as 4-digit windows.
 */
final class Phone
{
    public static function digits(string $s): string
    {
        return preg_replace('/\D+/', '', $s) ?? '';
    }

    /** Parse anything a person might type into E.164, or null if it isn't a plausible UK number. */
    public static function toE164(?string $input): ?string
    {
        if ($input === null) {
            return null;
        }
        $raw = trim($input);
        $d = self::digits($raw);
        if ($d === '') {
            return null;
        }
        if (str_starts_with($d, '0044')) {
            $d = substr($d, 4);
        } elseif (str_starts_with($d, '44') && (str_starts_with($raw, '+') || strlen($d) >= 12)) {
            $d = substr($d, 2);
        } elseif (str_starts_with($d, '0')) {
            $d = substr($d, 1);
        }
        // Drop a trunk zero written after the country code: +44 (0)7700 ...
        if (str_starts_with($d, '0')) {
            $d = substr($d, 1);
        }
        if (strlen($d) < 9 || strlen($d) > 10) {
            return null;
        }
        return '+44' . $d;
    }

    /** "+447700900123" -> "07700900123" */
    public static function national(string $e164): string
    {
        return '0' . substr($e164, 3);
    }

    /**
     * mobile | landline | invalid | unknown. Spec §4.6: 01, 02, 03 are landlines
     * (no WhatsApp, Claude skips the text). 071-075, 077-079 are mobiles.
     */
    public static function type(?string $e164): string
    {
        if ($e164 === null) {
            return 'invalid';
        }
        $n = self::national($e164);
        if (strlen($n) === 11 && preg_match('/^07[1-57-9]/', $n)) {
            return 'mobile';
        }
        if (preg_match('/^0[123]/', $n) && in_array(strlen($n), [10, 11], true)) {
            return 'landline';
        }
        return 'unknown';
    }

    /** Display form: "07700 900123", "01592 214225", "020 7946 0000". */
    public static function display(?string $e164): ?string
    {
        if ($e164 === null) {
            return null;
        }
        $n = self::national($e164);
        if (str_starts_with($n, '02') && strlen($n) === 11) {
            return substr($n, 0, 3) . ' ' . substr($n, 3, 4) . ' ' . substr($n, 7);
        }
        return strlen($n) >= 10 ? substr($n, 0, 5) . ' ' . substr($n, 5) : $n;
    }

    /** Masked display for Stop: "07700 9•••••". */
    public static function masked(?string $e164): ?string
    {
        $d = self::display($e164);
        if ($d === null) {
            return null;
        }
        $out = '';
        $count = 0;
        foreach (mb_str_split($d) as $ch) {
            if (ctype_digit($ch)) {
                $count++;
                $out .= $count <= 6 ? $ch : '•'; // keep "07700 9", mask the rest
            } else {
                $out .= $ch;
            }
        }
        return $out;
    }

    /**
     * Normalise a search query to national digits. Returns null if fewer than 4 digits.
     * "+44 7700 900" -> "07700900", "0770 090" -> "0770090", "900123" -> "900123".
     */
    public static function searchDigits(string $q): ?string
    {
        $raw = trim($q);
        $d = self::digits($raw);
        if (str_starts_with($d, '0044')) {
            $d = '0' . substr($d, 4);
        } elseif (str_starts_with($d, '44') && (str_starts_with($raw, '+') || strlen($d) >= 12)) {
            $d = '0' . substr($d, 2);
        }
        return strlen($d) >= 4 ? $d : null;
    }
}
