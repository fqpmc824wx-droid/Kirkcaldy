<?php
declare(strict_types=1);

namespace KD\Domain;

use DateTimeImmutable;
use KD\Core\Clock;

/**
 * House rule L2: calls, WhatsApp and texts only inside the calling window,
 * 08:00–21:00 Europe/London, narrowed (never widened) by the owner. Always the
 * SERVER clock. Sundays: the window still applies; "no follow-ups on Sundays"
 * is the queue's job (only rostered call-backs).
 *
 * Texts (SMS: the one text, send_text, and staff texts through Dentally, staff_text) have one more rule, Hamza's:
 * on a Sunday never before 11:00 (TEXT_SUNDAY_START). textBounds()/textOpen()/textStatus() apply it; Outbox::claim
 * holds a text until then and hands Claude the window with the Sunday start.
 */
final class CallingWindow
{
    public const HARD_START = '08:00';
    public const HARD_END = '21:00';
    /** Texts on a Sunday: not before 11:00 London (Hamza's rule), even if the calling window opens earlier. */
    public const TEXT_SUNDAY_START = '11:00';

    /** @return array{0:string,1:string} [start, end] as HH:MM, clamped to the hard limits */
    public static function bounds(): array
    {
        $s = (string)Settings::get('calling_window_start', self::HARD_START);
        $e = (string)Settings::get('calling_window_end', self::HARD_END);
        return [max($s, self::HARD_START), min($e, self::HARD_END)];
    }

    /**
     * Calls (and staff WhatsApp/email) have no hours since 6 Dec 2026 (Hamza: "just turn that crap off overall"):
     * setting call_hours = '0' (the default) keeps the Calls list open at any time, any day. '1' brings the
     * calling window back. Texts keep their own hours (textOpen/textStatus: 08:00–21:00, Sundays from 11:00),
     * and Claude's outbox uses windowStatus(), the real window, whatever this says.
     */
    public static function callsAlwaysOpen(): bool
    {
        return (string)Settings::get('call_hours', '0') !== '1';
    }

    public static function isOpen(?DateTimeImmutable $t = null): bool
    {
        if (self::callsAlwaysOpen()) {
            return true;
        }
        [$s, $e] = self::bounds();
        $hm = Clock::london($t)->format('H:i');
        return $hm >= $s && $hm < $e;
    }

    /** @return array{0:string,1:string} the text window on the London day of $t: the calling window, from 11:00 on a Sunday */
    public static function textBounds(?DateTimeImmutable $t = null): array
    {
        [$s, $e] = self::bounds();
        if (Hours::isSunday($t ?? Clock::now())) {
            $s = max($s, self::TEXT_SUNDAY_START);
        }
        return [$s, $e];
    }

    public static function textOpen(?DateTimeImmutable $t = null): bool
    {
        [$s, $e] = self::textBounds($t);
        $hm = Clock::london($t)->format('H:i');
        return $hm >= $s && $hm < $e;
    }

    /** status() for texts: opens at 11:00 on a Sunday (also when the next opening falls on a Sunday). */
    public static function textStatus(?DateTimeImmutable $t = null): array
    {
        return self::statusWith($t, [self::class, 'textBounds']);
    }

    /**
     * When a text due at $t would actually go (what Outbox::claim does with it): null when it can go now (the text
     * window is open with more than the $leaseMinutes lease left before it closes); otherwise the next opening of
     * the text window: 11:00 on a Sunday (also from a Saturday night), the window's start on other days.
     */
    public static function nextTextAt(?DateTimeImmutable $t = null, int $leaseMinutes = 15): ?DateTimeImmutable
    {
        $t ??= Clock::now();
        $st = self::textStatus($t);
        if ($st['open']) {
            if ($st['minutes_left'] === null || $st['minutes_left'] >= $leaseMinutes) {
                return null;
            }
            $close = Clock::parseIso((string)$st['closes_at']);
            $opens = self::textStatus($close)['opens_at'];
            return $opens === null ? $close : Clock::parseIso($opens);
        }
        return $st['opens_at'] === null ? null : Clock::parseIso($st['opens_at']);
    }

    /** "11:00" when $at is on today's London date, else "11:00 on Sunday" (for "after …" lines). */
    public static function whenWords(DateTimeImmutable $at, ?DateTimeImmutable $now = null): string
    {
        $hm = Hours::hm($at);
        return Hours::date($at) === Hours::date($now ?? Clock::now()) ? $hm : $hm . ' on ' . Clock::london($at)->format('l');
    }

    /**
     * For the calling-hours pill (§3.3) and run settings. any_time (V1.2 C1) is true while call_hours = '0': the pill
     * then reads "Calls: any time", never "Calls open until 23:59".
     * @return array{open:bool, start:string, end:string, closes_at:?string, opens_at:?string, minutes_left:?int, warn:bool, any_time:bool}
     */
    public static function status(?DateTimeImmutable $t = null): array
    {
        if (self::callsAlwaysOpen()) {
            return ['open' => true, 'start' => '00:00', 'end' => '23:59', 'closes_at' => null, 'opens_at' => null, 'minutes_left' => null, 'warn' => false, 'any_time' => true];
        }
        return self::windowStatus($t) + ['any_time' => false];
    }

    /** The real calling window (08:00–21:00 or narrower), for Claude's outbox: ignores call_hours. */
    public static function windowStatus(?DateTimeImmutable $t = null): array
    {
        return self::statusWith($t, static fn(?DateTimeImmutable $at = null): array => self::bounds());
    }

    /** @param callable(?DateTimeImmutable):array{0:string,1:string} $boundsFor the window on the London day of an instant */
    private static function statusWith(?DateTimeImmutable $t, callable $boundsFor): array
    {
        $t ??= Clock::now();
        [$s, $e] = $boundsFor($t);
        $local = Clock::london($t);
        $hm = $local->format('H:i');
        $open = $hm >= $s && $hm < $e;
        $today = $local->format('Y-m-d');
        $tz = Clock::londonTz();
        if ($open) {
            $close = new DateTimeImmutable("$today $e", $tz);
            $left = intdiv($close->getTimestamp() - $t->getTimestamp(), 60);
            return ['open' => true, 'start' => $s, 'end' => $e, 'closes_at' => Clock::isoOf($close), 'opens_at' => null, 'minutes_left' => $left, 'warn' => $left <= 15];
        }
        $next = new DateTimeImmutable("$today $s", $tz);
        if ($hm >= $e) {
            $tomorrow = (new DateTimeImmutable("$today 12:00", $tz))->modify('+1 day');
            $next = new DateTimeImmutable($tomorrow->format('Y-m-d') . ' ' . $boundsFor($tomorrow)[0], $tz);
        }
        return ['open' => false, 'start' => $s, 'end' => $e, 'closes_at' => null, 'opens_at' => Clock::isoOf($next), 'minutes_left' => null, 'warn' => false];
    }
}
