<?php
declare(strict_types=1);

namespace KD\Domain;

use DateTimeImmutable;
use KD\Core\Clock;

/**
 * Call-backs (§5.5, D8, D23): 08:00 to last_callback_time (20:45), Sunday only if
 * someone is rostered then, assigned to whoever is rostered at that time (ties to
 * the booker), otherwise the owner. Status windows: soon from −10 min, late at +15,
 * missed at +30 (the cron raises the missed_callback flag).
 */
final class Callbacks
{
    public const SOON_MIN = 10;
    public const LATE_MIN = 15;
    public const MISSED_MIN = 30;

    /**
     * Check a call-back time and work out who gets it.
     * @return array{ok:bool, code:?string, reason:?string, assignee:?array, message:?string}
     */
    public static function check(DateTimeImmutable $at, ?array $booker, ?DateTimeImmutable $now = null): array
    {
        $now ??= Clock::now();
        [$start] = CallingWindow::bounds();
        $last = (string)Settings::get('last_callback_time', '20:45');
        $hm = Hours::hm($at);
        $fail = static fn(string $code, string $reason) => ['ok' => false, 'code' => $code, 'reason' => $reason, 'assignee' => null, 'message' => null];
        if ($at < $now->modify('-1 minute')) {
            return $fail('not_allowed_now', 'That time has already passed.');
        }
        if ($hm < $start || $hm > $last) {
            return $fail('outside_window', "Call-backs can be booked {$start}–{$last}.");
        }
        $on = Shifts::onShiftAt($at);
        if (Hours::noFollowUps($at) && $on === []) {
            return $fail('sunday', 'No follow-ups on Sundays unless someone is on shift.');
        }
        [$assignee, $message] = self::assign($at, $booker, $on);
        return ['ok' => true, 'code' => null, 'reason' => null, 'assignee' => $assignee, 'message' => $message];
    }

    /**
     * @param list<array<string,mixed>>|null $onShift
     * @return array{0:?array, 1:?string} [assignee user row, message for the booker]
     */
    public static function assign(DateTimeImmutable $at, ?array $booker, ?array $onShift = null): array
    {
        $onShift ??= Shifts::onShiftAt($at);
        $assignee = null;
        foreach ($onShift as $u) {
            if ($booker !== null && (int)$u['id'] === (int)$booker['id']) {
                $assignee = $u;
                break;
            }
        }
        $assignee ??= $onShift[0] ?? Shifts::fallbackOwner();
        $message = null;
        if ($booker !== null && $assignee !== null && (int)$assignee['id'] !== (int)$booker['id']) {
            $hm = Hours::hm($at);
            $mine = Shifts::shiftOf((int)$booker['id'], Hours::date($at));
            $where = match (true) {
                $mine !== null && $hm >= $mine['end'] => 'after your shift',
                $mine !== null && $hm < $mine['start'] => 'before your shift',
                default => 'outside your shift',
            };
            $message = "$hm is $where, so it goes to " . $assignee['name'] . '.';
        }
        return [$assignee, $message];
    }

    /** later | soon | due | late | missed, for a call-back at $at. */
    public static function status(DateTimeImmutable $at, ?DateTimeImmutable $now = null): string
    {
        $now ??= Clock::now();
        $d = intdiv($now->getTimestamp() - $at->getTimestamp(), 60);
        $secs = $now->getTimestamp() - $at->getTimestamp();
        if ($secs < -self::SOON_MIN * 60) {
            return 'later';
        }
        if ($secs < 0) {
            return 'soon';
        }
        if ($d < self::LATE_MIN) {
            return 'due';
        }
        if ($d < self::MISSED_MIN) {
            return 'late';
        }
        return 'missed';
    }

    /** In the queue (T1) from 10 minutes before, and any time after. */
    public static function inQueueWindow(DateTimeImmutable $at, ?DateTimeImmutable $now = null): bool
    {
        $now ??= Clock::now();
        return $now->getTimestamp() >= $at->getTimestamp() - self::SOON_MIN * 60;
    }

    /**
     * The quick picks (§5.1.4 outcome 3): Later today 17:30 · This evening 18:00 ·
     * Tomorrow morning · Tomorrow after work (17:15). Rota-aware; invalid ones are left out.
     * @return list<array{label:string, at:string, assignee:?array, note:?string}>
     */
    public static function quickPicks(?array $booker, ?DateTimeImmutable $now = null): array
    {
        $now ??= Clock::now();
        $today = Hours::date($now);
        $tomorrow = Hours::nextWorkingDay($today);
        $tomorrowWord = $tomorrow === (new DateTimeImmutable($today, Clock::londonTz()))->modify('+1 day')->format('Y-m-d')
            ? 'Tomorrow' : Clock::london(Hours::at($tomorrow, '09:00'))->format('l');
        $picks = [
            ['Later today 17:30', Hours::at($today, '17:30')],
            ['This evening 18:00', Hours::at($today, '18:00')],
            ["$tomorrowWord morning", Hours::at($tomorrow, '09:30')],
            ["$tomorrowWord after work", Hours::at($tomorrow, '17:15')],
        ];
        $out = [];
        foreach ($picks as [$label, $at]) {
            $c = self::check($at, $booker, $now);
            if (!$c['ok'] || $at <= $now) {
                continue;
            }
            $out[] = ['label' => $label, 'at' => Clock::isoOf($at), 'assignee' => Views::userRef($c['assignee']), 'note' => $c['message']];
        }
        return $out;
    }
}
