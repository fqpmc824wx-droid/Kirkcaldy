<?php
declare(strict_types=1);

namespace KD\Domain;

use DateTimeImmutable;
use KD\Core\Clock;
use KD\Core\Db;

/**
 * The retry ladder (§5.2). The next try is the earliest time that:
 *  - is at least the cool-off (3 h) from now
 *  - is in a band not tried in the last three attempts (else the best-reach band)
 *  - is never a third try in one day (only try 1 may land later the same day)
 *  - is Monday–Saturday, 08:00–20:45; the evening band only when someone is rostered
 *
 *   no answer 1 → later today if an untried band is ahead and ≥ 3 h away, else the next
 *                 working day in a different band
 *   no answer 2 → the next working day, in the band not yet tried (evening if staffed)
 *   no answer 3 → +2 working days (Claude sends E1)
 *   no answer 4 → +3 working days
 *   no answer 5 → no more automatic tries (null): Waiting for reply + Not reached flag
 */
final class Ladder
{
    /** @var (callable(string):bool)|null test seam: is the evening band staffed on this London date? */
    public static $eveningStaffed = null;
    /** @var string|null test seam: the best-reach band */
    public static ?string $bestBand = null;

    /**
     * @param list<string> $bandsTried bands of the last three attempts, including the one just made
     * @return array{at:DateTimeImmutable, band:string}|null
     */
    public static function next(DateTimeImmutable $now, int $noAnswerNumber, array $bandsTried, ?string $currentBand = null): ?array
    {
        if ($noAnswerNumber >= 5 || $noAnswerNumber < 1) {
            return null;
        }
        $cooloff = max(3, (int)Settings::get('cooloff_hours', 3));
        $minAt = $now->modify("+$cooloff hours");
        $today = Hours::date($now);
        $currentBand ??= Hours::band($now);

        if ($noAnswerNumber === 1 && !Hours::isSundayDate($today)) {
            foreach (self::bandsFor($today) as $b) {
                if (in_array($b, $bandsTried, true)) {
                    continue;
                }
                $cand = self::roundUp(max($minAt, Hours::bandStart($today, $b)));
                if ($cand < Hours::bandEnd($today, $b) && Hours::date($cand) === $today && Hours::hm($cand) <= Hours::LAST_TRY) {
                    return ['at' => $cand, 'band' => $b];
                }
            }
            return self::pick(Hours::nextWorkingDay($today), $bandsTried, $currentBand, $minAt);
        }
        $day = match ($noAnswerNumber) {
            1, 2 => Hours::nextWorkingDay($today),
            3 => Hours::addWorkingDays($today, 2),
            default => Hours::addWorkingDays($today, 3),
        };
        return self::pick($day, $bandsTried, $noAnswerNumber === 1 ? $currentBand : null, $minAt);
    }

    /** @return list<string> the bands usable on a date (C only if someone is rostered in it) */
    public static function bandsFor(string $londonDate): array
    {
        $evening = self::$eveningStaffed !== null ? (bool)(self::$eveningStaffed)($londonDate) : Shifts::eveningStaffed($londonDate);
        return $evening ? ['A', 'B', 'C'] : ['A', 'B'];
    }

    /** @param list<string> $bandsTried @return array{at:DateTimeImmutable, band:string} */
    private static function pick(string $day, array $bandsTried, ?string $avoid, DateTimeImmutable $minAt): array
    {
        $cands = self::bandsFor($day);
        $untried = array_values(array_filter($cands, static fn($b) => !in_array($b, $bandsTried, true) && $b !== $avoid));
        if ($untried === []) {
            $untried = array_values(array_filter($cands, static fn($b) => !in_array($b, $bandsTried, true)));
        }
        if ($untried !== []) {
            $band = $untried[0];
        } else {
            $best = self::bestBand($cands);
            $band = ($best === $avoid && count($cands) > 1) ? (array_values(array_diff($cands, [$avoid]))[0]) : $best;
        }
        $at = max($minAt, Hours::bandStart($day, $band));
        return ['at' => self::roundUp($at), 'band' => $band];
    }

    /**
     * The band with the best reach rate over the last 30 days (≥ 10 dials per band),
     * else afternoon, morning, evening in that order.
     * @param list<string> $cands
     */
    public static function bestBand(array $cands): string
    {
        if (self::$bestBand !== null && in_array(self::$bestBand, $cands, true)) {
            return self::$bestBand;
        }
        $rows = Db::all(
            "SELECT a.band, COUNT(*) AS n,
                    SUM(a.outcome IN ('callback','got_details','prefers_messages','not_interested','stop')) AS reached
               FROM activity a JOIN `lead` l ON l.id = a.lead_id
              WHERE a.kind = 'call_out' AND a.band IS NOT NULL AND a.undone_at IS NULL AND a.at >= :since AND l.is_practice = 0
                AND a.outcome NOT IN ('skip','ask_hamza')
              GROUP BY a.band",
            ['since' => Clock::db(Clock::now()->modify('-30 days'))]
        );
        $best = null;
        $bestRate = -1.0;
        foreach ($rows as $r) {
            if ((int)$r['n'] < 10 || !in_array($r['band'], $cands, true)) {
                continue;
            }
            $rate = (int)$r['reached'] / (int)$r['n'];
            if ($rate > $bestRate) {
                $bestRate = $rate;
                $best = (string)$r['band'];
            }
        }
        if ($best !== null) {
            return $best;
        }
        foreach (['B', 'A', 'C'] as $b) {
            if (in_array($b, $cands, true)) {
                return $b;
            }
        }
        return 'A';
    }

    /** To the next whole 5 minutes, so toasts read "12:15" rather than "12:13". */
    private static function roundUp(DateTimeImmutable $t): DateTimeImmutable
    {
        $ts = $t->getTimestamp();
        $r = $ts % 300;
        return $r === 0 ? $t : $t->setTimestamp($ts + 300 - $r);
    }
}
