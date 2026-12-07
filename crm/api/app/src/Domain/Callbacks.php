<?php
declare(strict_types=1);

namespace KD\Domain;

use DateTimeImmutable;
use KD\Core\Actor;
use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Json;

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

    /**
     * V1.2 D5: a "Missed call-back" on Needs you resolves itself once that call-back is moved (a new time), done (a
     * call, call-in or WhatsApp logged since 10 minutes before it), or cleared (no call-back any more: another next
     * step, On the list, Not going ahead, Stop, erased or merged). Run by the minute cron and before Needs you is read,
     * so the alert never outlives the call-back. Resolved as "system" (audited like any resolve).
     * @return int how many were resolved
     */
    /** settleMissed() for a polled read path (GET /api/shell): at most once a minute across everyone. */
    public static function settleMissedAtMostEveryMinute(): int
    {
        [$ok] = \KD\Core\RateLimiter::hit('settle_missed', 1, 60);
        return $ok ? self::settleMissed() : 0;
    }

    public static function settleMissed(): int
    {
        $rows = Db::all(
            "SELECT f.id, f.public_id, f.suggested_action_json, l.id AS lid, l.next_step_type, l.next_step_at, l.stage, l.stop_all, l.stop_call,
                    l.erased_at, l.merged_into_id
               FROM flag f LEFT JOIN `lead` l ON l.id = f.lead_id
              WHERE f.kind = 'missed_callback' AND f.resolved_at IS NULL"
        );
        if ($rows === []) {
            return 0;
        }
        $prev = Actor::current();
        Actor::set(Actor::system());
        $n = 0;
        try {
            foreach ($rows as $r) {
                $why = self::missedSettled($r);
                if ($why !== null) {
                    Flags::resolve((int)$r['id'], (string)$r['public_id'], $why);
                    $n++;
                }
            }
        } finally {
            Actor::set($prev);
        }
        return $n;
    }

    /** Why an open missed_callback flag is no longer true (null: it still is). @param array<string,mixed> $r */
    private static function missedSettled(array $r): ?string
    {
        if ($r['lid'] === null || $r['erased_at'] !== null || $r['merged_into_id'] !== null) {
            return 'Call-back cleared.';
        }
        if ($r['next_step_type'] !== 'callback' || !in_array($r['stage'], Leads::ACTIVE_STAGES, true) || (int)$r['stop_all'] === 1 || (int)$r['stop_call'] === 1) {
            return 'Call-back done or cleared.';
        }
        try {
            $was = Clock::parseIso((string)((Json::decode($r['suggested_action_json']) ?? [])['at'] ?? ''));
        } catch (\InvalidArgumentException) {
            return null;
        }
        $now = Clock::fromDb($r['next_step_at']);
        if ($now === null) {
            return null;
        }
        if ($now->format('YmdHi') !== $was->format('YmdHi')) {
            return 'Call-back moved to ' . Hours::hm($now) . '.';
        }
        $done = (int)Db::val(
            "SELECT COUNT(*) FROM activity WHERE lead_id = :l AND kind IN ('call_out','call_in','whatsapp') AND undone_at IS NULL AND at >= :a",
            ['l' => (int)$r['lid'], 'a' => Clock::db($was->modify('-10 minutes'))]
        );
        return $done > 0 ? 'Call-back done.' : null;
    }
}
