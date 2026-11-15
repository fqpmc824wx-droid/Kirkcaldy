<?php
declare(strict_types=1);

namespace KD\Domain;

/** Name and postcode normalisation for plain-text search columns (§6: names and postcodes are kept plain). */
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
