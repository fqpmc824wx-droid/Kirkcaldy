<?php
declare(strict_types=1);

namespace KD\Domain;

/** Name and postcode normalisation (names are stored encrypted: CONTRACT M40; nameKey() is the hashed match key). */
final class Text
{
    /** lower-cased, unaccented, single-spaced; letters, digits, spaces, hyphens and apostrophes only. */
    public static function nameNorm(?string $s): string
    {
        $s = trim((string)$s);
        if ($s === '') {
            return '';
        }
        if (class_exists(\Normalizer::class)) {
            $s = \Normalizer::normalize($s, \Normalizer::FORM_D) ?: $s;
            $s = preg_replace('/\p{Mn}+/u', '', $s) ?? $s;
        }
        $s = mb_strtolower($s);
        $s = preg_replace("/[^\p{L}\p{N}' -]+/u", ' ', $s) ?? $s;
        return trim(preg_replace('/\s+/', ' ', $s) ?? $s);
    }

    /**
     * Fixed transliteration for nameKey() (lower-case letters only): accented Latin letters to their base letter,
     * plus the letters a plain accent strip keeps (ß → ss, æ → ae, ł → l, ø → o, ...). A table, not intl, so the key
     * is the same in every PHP that runs Lead Desk (the web, and the CLI that runs `cron.php backfill`).
     */
    private const FOLD = [
        'ß' => 'ss', 'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'æ' => 'ae', 'ç' => 'c',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ð' => 'd',
        'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'ù' => 'u', 'ú' => 'u',
        'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'þ' => 'th', 'ÿ' => 'y', 'ā' => 'a', 'ă' => 'a', 'ą' => 'a', 'ć' => 'c',
        'ĉ' => 'c', 'ċ' => 'c', 'č' => 'c', 'ď' => 'd', 'đ' => 'd', 'ē' => 'e', 'ĕ' => 'e', 'ė' => 'e', 'ę' => 'e',
        'ě' => 'e', 'ĝ' => 'g', 'ğ' => 'g', 'ġ' => 'g', 'ģ' => 'g', 'ĥ' => 'h', 'ħ' => 'h', 'ĩ' => 'i', 'ī' => 'i',
        'ĭ' => 'i', 'į' => 'i', 'ı' => 'i', 'ĵ' => 'j', 'ķ' => 'k', 'ĸ' => 'k', 'ĺ' => 'l', 'ļ' => 'l', 'ľ' => 'l',
        'ŀ' => 'l', 'ł' => 'l', 'ń' => 'n', 'ņ' => 'n', 'ň' => 'n', 'ŋ' => 'n', 'ō' => 'o', 'ŏ' => 'o', 'ő' => 'o',
        'œ' => 'oe', 'ŕ' => 'r', 'ŗ' => 'r', 'ř' => 'r', 'ś' => 's', 'ŝ' => 's', 'ş' => 's', 'š' => 's', 'ţ' => 't',
        'ť' => 't', 'ŧ' => 't', 'ũ' => 'u', 'ū' => 'u', 'ŭ' => 'u', 'ů' => 'u', 'ű' => 'u', 'ų' => 'u', 'ŵ' => 'w',
        'ŷ' => 'y', 'ź' => 'z', 'ż' => 'z', 'ž' => 'z', 'ƀ' => 'b', 'ƒ' => 'f', 'ơ' => 'o', 'ư' => 'u', 'ǎ' => 'a',
        'ǐ' => 'i', 'ǒ' => 'o', 'ǔ' => 'u', 'ǖ' => 'u', 'ǘ' => 'u', 'ǚ' => 'u', 'ǜ' => 'u', 'ǝ' => 'e', 'ǟ' => 'a',
        'ǡ' => 'a', 'ǧ' => 'g', 'ǩ' => 'k', 'ǫ' => 'o', 'ǭ' => 'o', 'ǰ' => 'j', 'ǵ' => 'g', 'ǹ' => 'n', 'ǻ' => 'a',
        'ȁ' => 'a', 'ȃ' => 'a', 'ȅ' => 'e', 'ȇ' => 'e', 'ȉ' => 'i', 'ȋ' => 'i', 'ȍ' => 'o', 'ȏ' => 'o', 'ȑ' => 'r',
        'ȓ' => 'r', 'ȕ' => 'u', 'ȗ' => 'u', 'ș' => 's', 'ț' => 't', 'ȟ' => 'h', 'ȧ' => 'a', 'ȩ' => 'e', 'ȫ' => 'o',
        'ȭ' => 'o', 'ȯ' => 'o', 'ȱ' => 'o', 'ȳ' => 'y', 'ɇ' => 'e', 'ɨ' => 'i', 'ʉ' => 'u'
    ];

    /**
     * The exact-match key behind name_hmac (Crypto::nameIndex: R18 "same name and postcode", the name + date-of-birth
     * 409, the import refresh's same-name match) and the looser key name search compares on. Depends only on
     * mbstring and the FOLD table, never on intl, so the web and the cron CLI always agree. Lower-cased, accents and
     * ß/æ/ł/ø folded (FOLD; any other combining mark dropped), apostrophes of every kind removed (O'Neil = O’Neil =
     * ONeil), hyphens and other punctuation turned into spaces (Smith-Jones = Smith Jones), single-spaced.
     */
    public static function nameKey(?string $s): string
    {
        $s = trim((string)$s);
        if ($s === '') {
            return '';
        }
        $s = strtr(mb_strtolower($s, 'UTF-8'), self::FOLD);
        $s = preg_replace('/\p{Mn}+/u', '', $s) ?? $s;
        $s = preg_replace("/['\x{2018}\x{2019}\x{201B}\x{02BC}\x{02B9}`\x{00B4}]+/u", '', $s) ?? $s;
        $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? $s;
        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    /** "ky1 1rw" -> "KY1 1RW"; null if not a UK postcode shape. */
    public static function postcode(?string $s): ?string
    {
        $c = strtoupper(preg_replace('/\s+/', '', (string)$s) ?? '');
        if (!preg_match('/^[A-Z]{1,2}[0-9][A-Z0-9]?[0-9][A-Z]{2}$/', $c)) {
            return null;
        }
        return substr($c, 0, -3) . ' ' . substr($c, -3);
    }

    /** Postcode without the space, for "with or without the space" search. */
    public static function postcodeKey(?string $s): ?string
    {
        $c = strtoupper(preg_replace('/\s+/', '', (string)$s) ?? '');
        return $c === '' ? null : $c;
    }

    public static function firstName(string $full): string
    {
        $parts = preg_split('/\s+/', trim($full)) ?: [''];
        return $parts[0];
    }
}
