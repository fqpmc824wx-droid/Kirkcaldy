<?php
declare(strict_types=1);

namespace KD\Domain;

use DateTimeImmutable;
use KD\Core\Clock;

/**
 * Calendar maths in Europe/London: time bands (§5.1.4), working days (Mon–Sat),
 * Sundays, contact hours (§9) and the short labels the UI shows.
 * Every function takes and returns UTC DateTimeImmutables; London is only for rules.
 */
final class Hours
{
    /** Band => [start, end) London time. C ends at 20:45 for planned tries (§5.2). */
    public const BANDS = ['A' => ['08:00', '12:00'], 'B' => ['12:00', '17:00'], 'C' => ['17:00', '20:45']];
    public const BAND_WORD = ['A' => 'morning', 'B' => 'afternoon', 'C' => 'evening'];
    public const BAND_SHORT = ['A' => 'am', 'B' => 'pm', 'C' => 'eve'];
    public const LAST_TRY = '20:45';

    public static function local(DateTimeImmutable $t): DateTimeImmutable
    {
        return $t->setTimezone(Clock::londonTz());
    }

    /** London calendar date "Y-m-d". */
    public static function date(?DateTimeImmutable $t = null): string
    {
        return Clock::london($t)->format('Y-m-d');
    }

    /** UTC instant for a London date + "HH:MM". */
    public static function at(string $londonDate, string $hm): DateTimeImmutable
    {
        return (new DateTimeImmutable("$londonDate $hm:00", Clock::londonTz()))->setTimezone(Clock::utc());
    }

    public static function hm(DateTimeImmutable $t): string
    {
        return Clock::london($t)->format('H:i');
    }

    public static function isSunday(DateTimeImmutable $t): bool
    {
        return Clock::london($t)->format('N') === '7';
    }

    /**
     * "No follow-ups on Sundays" (D23). Hamza turned it off on 6 Dec 2026: setting sunday_calls = '1' (the default)
     * lets the Calls list work on a Sunday inside the calling window; '0' brings the old rule back.
     */
    public static function noFollowUps(DateTimeImmutable $t): bool
    {
        return self::isSunday($t) && (string)Settings::get('sunday_calls', '1') !== '1';
    }

    public static function isSundayDate(string $londonDate): bool
    {
        return (new DateTimeImmutable($londonDate, Clock::londonTz()))->format('N') === '7';
    }

    /** The working day (Mon–Sat) after $londonDate. */
    public static function nextWorkingDay(string $londonDate): string
    {
        $d = new DateTimeImmutable($londonDate, Clock::londonTz());
        do {
            $d = $d->modify('+1 day');
        } while ($d->format('N') === '7');
        return $d->format('Y-m-d');
    }

    public static function previousWorkingDay(string $londonDate): string
    {
        $d = new DateTimeImmutable($londonDate, Clock::londonTz());
        do {
            $d = $d->modify('-1 day');
        } while ($d->format('N') === '7');
        return $d->format('Y-m-d');
    }

    public static function addWorkingDays(string $londonDate, int $n): string
    {
        for ($i = 0; $i < $n; $i++) {
            $londonDate = self::nextWorkingDay($londonDate);
        }
        return $londonDate;
    }

    /** A follow-up that would land on a Sunday moves to Monday at the same clock time (D23). */
    public static function offSunday(DateTimeImmutable $t): DateTimeImmutable
    {
        if (!self::isSunday($t)) {
            return $t;
        }
        $l = Clock::london($t);
        return self::at($l->modify('+1 day')->format('Y-m-d'), $l->format('H:i'));
    }

    /** +n working days at the same clock time (never a Sunday). */
    public static function plusWorkingDays(DateTimeImmutable $t, int $n): DateTimeImmutable
    {
        $l = Clock::london($t);
        return self::at(self::addWorkingDays($l->format('Y-m-d'), $n), $l->format('H:i'));
    }

    /** The band a time falls in (08:00–11:59 A, 12:00–16:59 B, 17:00–20:59 C), or null. */
    public static function band(DateTimeImmutable $t): ?string
    {
        $hm = self::hm($t);
        if ($hm >= '08:00' && $hm < '12:00') {
            return 'A';
        }
        if ($hm >= '12:00' && $hm < '17:00') {
            return 'B';
        }
        if ($hm >= '17:00' && $hm < '21:00') {
            return 'C';
        }
        return null;
    }

    public static function bandStart(string $londonDate, string $band): DateTimeImmutable
    {
        return self::at($londonDate, self::BANDS[$band][0]);
    }

    public static function bandEnd(string $londonDate, string $band): DateTimeImmutable
    {
        return self::at($londonDate, self::BANDS[$band][1]);
    }

    public static function startOfDay(?DateTimeImmutable $t = null): DateTimeImmutable
    {
        return self::at(self::date($t), '00:00');
    }

    public static function endOfDay(?DateTimeImmutable $t = null): DateTimeImmutable
    {
        return self::startOfDay($t)->modify('+1 day');
    }

    /** "Monday 16 November" */
    public static function longDate(?DateTimeImmutable $t = null): string
    {
        return Clock::london($t)->format('l j F');
    }

    /** "Today", "Tomorrow", "Yesterday" or "Mon 16 Nov". */
    /** dayLabel() for the middle of a sentence: "today", "tomorrow", "yesterday", otherwise "Sun 8 Nov" (never "sun 8 nov"). */
    public static function dayInline(DateTimeImmutable $t, ?DateTimeImmutable $now = null): string
    {
        $w = self::dayLabel($t, $now);
        return in_array($w, ['Today', 'Tomorrow', 'Yesterday'], true) ? strtolower($w) : $w;
    }

    public static function dayLabel(DateTimeImmutable $t, ?DateTimeImmutable $now = null): string
    {
        $now ??= Clock::now();
        $d = self::date($t);
        $today = self::date($now);
        if ($d === $today) {
            return 'Today';
        }
        $l = new DateTimeImmutable($today, Clock::londonTz());
        if ($d === $l->modify('+1 day')->format('Y-m-d')) {
            return 'Tomorrow';
        }
        if ($d === $l->modify('-1 day')->format('Y-m-d')) {
            return 'Yesterday';
        }
        return Clock::london($t)->format('D j M');
    }

    /** "Mon 7 Dec, 09:30", "Today 17:30", for labels. */
    public static function dayTime(DateTimeImmutable $t, ?DateTimeImmutable $now = null): string
    {
        $day = self::dayLabel($t, $now);
        // V1.2 B6: a weekday always carries its date ("Wed 2 Dec, 16:43"), never a bare "Wed 16:43".
        return $day === 'Today' || $day === 'Tomorrow' || $day === 'Yesterday' ? $day . ' ' . self::hm($t) : Clock::london($t)->format('D j M') . ', ' . self::hm($t);
    }

    /** dayTime() for the middle of a sentence: "today 17:30", "tomorrow 10:00", otherwise "Wed 2 Dec, 16:43". */
    public static function dayTimeInline(DateTimeImmutable $t, ?DateTimeImmutable $now = null): string
    {
        $s = self::dayTime($t, $now);
        return preg_match('/^(Today|Tomorrow|Yesterday) /', $s) ? lcfirst($s) : $s;
    }

    /** "Tue 8 Dec afternoon" / "this afternoon" / "tomorrow evening" for toasts (V1.2 B6: never a bare weekday). */
    public static function whenWords(DateTimeImmutable $t, ?string $band, ?DateTimeImmutable $now = null): string
    {
        $band ??= self::band($t) ?? 'A';
        $day = self::dayLabel($t, $now);
        $word = self::BAND_WORD[$band];
        return match ($day) {
            'Today' => "this $word",
            'Tomorrow' => "tomorrow $word",
            'Yesterday' => "yesterday $word",
            default => "$day $word",
        };
    }

    /** {callback_when}: "today at 17:30", "tomorrow at 18:00", "on Saturday at 10:00". */
    public static function callbackWhen(DateTimeImmutable $t, ?DateTimeImmutable $now = null): string
    {
        $day = self::dayLabel($t, $now);
        $hm = self::hm($t);
        return match ($day) {
            'Today' => "today at $hm",
            'Tomorrow' => "tomorrow at $hm",
            default => 'on ' . Clock::london($t)->format('l') . " at $hm",
        };
    }

    /**
     * Minutes between two instants counting contact hours only (08:00–21:00, Mon–Sat), §9.
     */
    public static function contactMinutes(DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        if ($to <= $from) {
            return 0;
        }
        $total = 0;
        $day = self::date($from);
        $guard = 0;
        while ($guard++ < 400) {
            if (!self::isSundayDate($day)) {
                $open = self::at($day, '08:00');
                $close = self::at($day, '21:00');
                $s = max($open->getTimestamp(), $from->getTimestamp());
                $e = min($close->getTimestamp(), $to->getTimestamp());
                if ($e > $s) {
                    $total += $e - $s;
                }
            }
            if (self::at($day, '00:00')->modify('+1 day') >= $to) {
                break;
            }
            $day = (new DateTimeImmutable($day, Clock::londonTz()))->modify('+1 day')->format('Y-m-d');
        }
        return intdiv($total, 60);
    }

    /** "2h 10m", "52 min" */
    public static function duration(int $minutes): string
    {
        if ($minutes < 60) {
            return $minutes . ' min';
        }
        return intdiv($minutes, 60) . 'h ' . ($minutes % 60) . 'm';
    }

    /** "6 min ago", "2h ago", "3 days ago" */
    public static function ago(DateTimeImmutable $t, ?DateTimeImmutable $now = null): string
    {
        $now ??= Clock::now();
        $m = max(0, intdiv($now->getTimestamp() - $t->getTimestamp(), 60));
        if ($m < 60) {
            return $m . ' min ago';
        }
        if ($m < 48 * 60) {
            return intdiv($m, 60) . 'h ago';
        }
        return intdiv($m, 1440) . ' days ago';
    }
}
