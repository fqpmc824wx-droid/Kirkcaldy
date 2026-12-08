<?php
declare(strict_types=1);

namespace KD\Domain;

use DateTimeImmutable;
use KD\Core\Clock;
use KD\Core\Http\HttpError;

/**
 * Sort and filter for the Calls queue and People (Dec 2026): the same words and the same rules on both.
 *
 *  sort       best (default: the server's own order) · oldest · newest · az (surname, then first name) ·
 *             people (most people on the form) · best_time (best time to call now)
 *  source     facebook (with Facebook groups) · instagram · website · leaflet · other (everything else)
 *  signed_up  7d · month (this calendar month, London) · older (before this month) · custom (signed_from/signed_to,
 *             YYYY-MM-DD, either may be blank); People also keeps today and 30d
 *  not_rung   1 = nobody has rung them yet (no call tried, never reached)
 *  has_stop   1 = Stop is on for something (the chip is Hamza's; the Stopped list is everyone's)
 *
 * Names are sorted here, in PHP, after the rows are loaded: never by SQL ORDER BY on a name column, as names are
 * to be stored encrypted.
 */
final class Find
{
    public const SORTS = ['best', 'oldest', 'newest', 'az', 'people', 'best_time'];
    public const SOURCES = ['facebook', 'instagram', 'website', 'leaflet', 'other'];
    public const SIGNED = ['7d', 'month', 'older', 'custom'];
    /** Older People addresses (CONTRACT §9.1) still work. */
    private const SORT_ALIASES = ['due' => 'best', 'signed_up' => 'newest', 'name' => 'az'];

    /**
     * Read and check the sort and filter fields. Unknown values answer 400. has_stop is open to everyone (the Has stop chip is drawn for Hamza only): the Stopped list already shows staff who said stop.
     * @param array<string,mixed> $q the query string (GET) or JSON body (POST)
     * @param list<string> $extraSigned other signed_up values a caller still accepts
     * @return array{sort:string, source:?string, signed_up:?string, from:?string, to:?string, not_rung:bool, has_stop:bool}
     */
    public static function params(array $q, bool $owner, array $extraSigned = [], string $prefix = ''): array
    {
        $errors = [];
        $str = static function (string $k) use ($q, &$errors, $prefix): ?string {
            $v = $q[$k] ?? null;
            if ($v === null || $v === '') {
                return null;
            }
            if (!is_string($v) && !is_int($v)) {
                $errors[$prefix . $k] = 'A word, not a list.';
                return null;
            }
            return (string)$v;
        };
        $sort = $str('sort') ?? 'best';
        $sort = self::SORT_ALIASES[$sort] ?? $sort;
        if (!in_array($sort, self::SORTS, true)) {
            $errors[$prefix . 'sort'] = 'best, oldest, newest, az, people or best_time.';
        }
        $source = $str('source');
        if ($source !== null && !in_array($source, self::SOURCES, true) && !in_array($source, \KD\Controllers\PeopleController::ADD_SOURCES, true)) {
            $errors[$prefix . 'source'] = 'facebook, instagram, website, leaflet or other.';
        }
        $signed = $str('signed_up');
        if ($signed !== null && !in_array($signed, self::SIGNED, true) && !in_array($signed, $extraSigned, true)) {
            $errors[$prefix . 'signed_up'] = '7d, month, older or custom.';
        }
        $from = $str('signed_from');
        $to = $str('signed_to');
        foreach (['signed_from' => $from, 'signed_to' => $to] as $k => $v) {
            if ($v !== null && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]))) {
                $errors[$prefix . $k] = 'A date as YYYY-MM-DD.';
            }
        }
        if ($signed === 'custom' && $from === null && $to === null && !isset($errors[$prefix . 'signed_from'])) {
            $errors[$prefix . 'signed_from'] = 'Pick a start or an end date.';
        }
        if ($from !== null && $to !== null && $from > $to && !isset($errors[$prefix . 'signed_from']) && !isset($errors[$prefix . 'signed_to'])) {
            $errors[$prefix . 'signed_to'] = 'The end date is before the start date.';
        }
        $flag = static function (string $k) use ($q, &$errors, $prefix): bool {
            $v = $q[$k] ?? null;
            if ($v === null || $v === '' || $v === '0' || $v === 0 || $v === false) {
                return false;
            }
            if ($v === '1' || $v === 1 || $v === true) {
                return true;
            }
            $errors[$prefix . $k] = '1 or nothing.';
            return false;
        };
        $notRung = $flag('not_rung');
        $hasStop = $flag('has_stop');
        if ($errors !== []) {
            throw HttpError::validation($errors);
        }
        return ['sort' => $sort, 'source' => $source, 'signed_up' => $signed, 'from' => $signed === 'custom' ? $from : null,
            'to' => $signed === 'custom' ? $to : null, 'not_rung' => $notRung, 'has_stop' => $hasStop];
    }

    /** Does a lead pass the filters? */
    public static function keep(array $l, array $f, DateTimeImmutable $now): bool
    {
        if ($f['source'] !== null && !self::sourceIs((string)$l['source'], $f['source'])) {
            return false;
        }
        if ($f['signed_up'] !== null) {
            $signed = Clock::fromDb($l['signed_up_at']);
            $day = Hours::date($signed);
            $monthStart = substr(Hours::date($now), 0, 8) . '01';
            $ok = match ($f['signed_up']) {
                'today' => $day === Hours::date($now),
                '7d' => $signed >= $now->modify('-7 days'),
                '30d' => $signed >= $now->modify('-30 days'),
                'month' => $day >= $monthStart,
                'older' => $day < $monthStart,
                'custom' => ($f['from'] === null || $day >= $f['from']) && ($f['to'] === null || $day <= $f['to']),
                default => true,
            };
            if (!$ok) {
                return false;
            }
        }
        if ($f['not_rung'] && ((int)$l['attempts_total'] > 0 || $l['reached_at'] !== null || $l['first_human_contact_at'] !== null)) {
            return false;
        }
        if ($f['has_stop'] && !Leads::anyStop($l)) {
            return false;
        }
        return true;
    }

    /** facebook takes Facebook groups too; other is everything outside the four named sources. An exact source still matches itself. */
    public static function sourceIs(string $source, string $want): bool
    {
        return match ($want) {
            'facebook' => in_array($source, ['facebook', 'fbgroups'], true),
            'other' => !in_array($source, ['facebook', 'fbgroups', 'instagram', 'website', 'leaflet'], true),
            default => $source === $want,
        };
    }

    /**
     * Sort items in place. $lead reads the lead row from an item; $best is the item's place in the server's own
     * order (its index in the list as given, when null).
     * @param list<mixed> $items
     * @param array<int,list<array>> $persons by lead id
     */
    public static function sort(array &$items, string $sort, array $persons, DateTimeImmutable $now, callable $lead): void
    {
        $keys = [];
        $band = Hours::band($now);
        foreach (array_values($items) as $i => $it) {
            $l = $lead($it);
            $id = (int)$l['id'];
            $p = $persons[$id] ?? [];
            $signed = (string)$l['signed_up_at'];
            $keys[$i] = match ($sort) {
                'oldest' => [$signed, $i],
                'newest' => [self::negate($signed), $i],
                'az' => array_merge(self::nameKey($l, $p), [$i]),
                'people' => [-Household::formPeople($l), -Household::size($l, $p), $i],
                'best_time' => array_merge(self::timeKey($l, $now, $band), [$i]),
                // 7 Dec (Hamza): "Best order" never mixes complete people in with people still missing something.
                default => [Household::complete($l, $p) ? 1 : 0, $i],
            };
        }
        $items = array_values($items);
        $order = array_keys($items);
        usort($order, static fn($a, $b) => $keys[$a] <=> $keys[$b]);
        $items = array_map(static fn($i) => $items[$i], $order);
    }

    /** Lower-case words that belong to the surname that follows them ("van der Berg", "de la Cruz", "bin Laden"). */
    private const PARTICLES = ['van', 'von', 'der', 'den', 'de', 'del', 'della', 'di', 'da', 'du', 'le', 'la', 'ten', 'ter', 'bin', 'al', 'el', 'st', 'st.'];

    /**
     * The surname to sort by: the last word, with any particles before it. A sign-up's full name is split at the
     * first space (Leads::splitName), so "Mary Jane Smith" is stored as first "Mary", last "Jane Smith": it sorts
     * under S, not J. "Anna van der Berg" keeps "van der Berg".
     */
    public static function surname(string $last): string
    {
        $words = preg_split('/\s+/u', trim($last)) ?: [];
        if (count($words) < 2) {
            return trim($last);
        }
        $out = [array_pop($words)];
        while ($words !== [] && in_array(mb_strtolower((string)end($words)), self::PARTICLES, true)) {
            array_unshift($out, array_pop($words));
        }
        return implode(' ', $out);
    }

    /** [surname, first name], lower case, accents kept: the main person's names, else the sign-up name split at the last space. */
    public static function nameKey(array $l, array $persons): array
    {
        $first = null;
        $last = null;
        foreach ($persons as $p) {
            if ($p['role'] === 'main') {
                $first = trim((string)($p['first_name'] ?? '')) ?: null;
                $last = trim((string)($p['last_name'] ?? '')) ?: null;
            }
        }
        if ($last === null) {
            $parts = preg_split('/\s+/', trim((string)$l['name'])) ?: [];
            $last = count($parts) > 1 ? (string)array_pop($parts) : '';
            $first ??= implode(' ', $parts);
        }
        $first ??= (string)$l['first_name'];
        $last = self::surname($last);
        $low = static fn(string $s) => mb_strtolower(Text::nameNorm($s) ?: $s);
        return [$last === '' ? "\u{10FFFF}" : $low($last), $low($first)];
    }

    /**
     * Best time to call now: a call-back due within the next hour (soonest first), then people whose best band is
     * the band we are in, then people this band hasn't been tried for, then everyone else.
     */
    private static function timeKey(array $l, DateTimeImmutable $now, ?string $band): array
    {
        $at = Clock::fromDb($l['next_step_at']);
        if ($l['next_step_type'] === 'callback' && $at !== null && $at <= $now->modify('+1 hour')) {
            return [0, $at->getTimestamp()];
        }
        if ($band !== null && $l['next_step_band'] === $band) {
            return [1, 0];
        }
        $tried = $l['bands_tried'] === '' || $l['bands_tried'] === null ? [] : explode(',', (string)$l['bands_tried']);
        if ($band !== null && !in_array($band, $tried, true)) {
            return [2, 0];
        }
        return [3, 0];
    }

    /** A string that sorts the other way round (for "newest first" on a DATETIME text). */
    private static function negate(string $s): string
    {
        return strtr($s, '0123456789', '9876543210');
    }
}
