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
 */
final class CallingWindow
{
    public const HARD_START = '08:00';
    public const HARD_END = '21:00';

    /** @return array{0:string,1:string} [start, end] as HH:MM, clamped to the hard limits */
    public static function bounds(): array
    {
        $s = (string)Settings::get('calling_window_start', self::HARD_START);
        $e = (string)Settings::get('calling_window_end', self::HARD_END);
        return [max($s, self::HARD_START), min($e, self::HARD_END)];
    }

    public static function isOpen(?DateTimeImmutable $t = null): bool
    {
        [$s, $e] = self::bounds();
        $hm = Clock::london($t)->format('H:i');
        return $hm >= $s && $hm < $e;
    }

    /**
     * For the calling-hours pill (§3.3) and run settings.
     * @return array{open:bool, start:string, end:string, closes_at:?string, opens_at:?string, minutes_left:?int, warn:bool}
     */
    public static function status(?DateTimeImmutable $t = null): array
    {
        $t ??= Clock::now();
        [$s, $e] = self::bounds();
        $local = Clock::london($t);
        $open = self::isOpen($t);
        $today = $local->format('Y-m-d');
        $tz = Clock::londonTz();
        if ($open) {
            $close = new DateTimeImmutable("$today $e", $tz);
            $left = intdiv($close->getTimestamp() - $t->getTimestamp(), 60);
            return ['open' => true, 'start' => $s, 'end' => $e, 'closes_at' => Clock::isoOf($close), 'opens_at' => null, 'minutes_left' => $left, 'warn' => $left <= 15];
        }
        $next = new DateTimeImmutable("$today $s", $tz);
        if ($local->format('H:i') >= $e) {
            $next = $next->modify('+1 day');
        }
        return ['open' => false, 'start' => $s, 'end' => $e, 'closes_at' => null, 'opens_at' => Clock::isoOf($next), 'minutes_left' => null, 'warn' => false];
    }
}
