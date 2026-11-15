<?php
declare(strict_types=1);

namespace KD\Domain;

use DateTimeImmutable;
use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Json;

/**
 * The numbers (§9.1): My day, Team, Overview tiles. Measured from what people do in
 * the tool (dial rows, logged outcomes), never self-reported. The Practice Patient,
 * merged and erased records are excluded from everything.
 */
final class Stats
{
    private const LIVE = 'l.is_practice = 0 AND l.merged_into_id IS NULL AND l.erased_at IS NULL';

    /** @return array{0:DateTimeImmutable,1:DateTimeImmutable} London day bounds */
    public static function day(string $which = 'today', ?DateTimeImmutable $now = null): array
    {
        $now ??= Clock::now();
        $start = Hours::startOfDay($now);
        if ($which === 'yesterday') {
            $start = Hours::startOfDay($start->modify('-12 hours'));
            return [$start, Hours::startOfDay($now)];
        }
        return [$start, Hours::endOfDay($now)];
    }

    /** MyDay (CONTRACT §8.4): the same numbers as the person's Team row (D22). */
    public static function myDay(int $userId, string $which = 'today', ?DateTimeImmutable $now = null): array
    {
        $t = self::team($userId, $which, $now);
        return [
            'dialled' => $t['dialled'],
            'reached' => $t['reached'],
            'details_people' => $t['details_people'],
            'callbacks' => ['kept' => $t['callbacks']['kept'], 'due' => $t['callbacks']['due']],
            'whatsapps' => $t['whatsapps'],
            'emails' => $t['emails'],
            'notes' => $t['notes'],
            'outcome_no_dial' => $t['outcome_no_dial'],
            'skips' => $t['skips']['total'],
        ];
    }

    /** One person's Team row (§8.5, §9.1). */
    public static function team(int $userId, string $which = 'today', ?DateTimeImmutable $now = null): array
    {
        $now ??= Clock::now();
        [$from, $to] = self::day($which, $now);
        $p = ['u' => $userId, 'f' => Clock::db($from), 't' => Clock::db(min($to, $now->modify('+1 second')))];
        $dials = Db::all("SELECT d.source, d.status, d.started_at FROM dial d JOIN `lead` l ON l.id = d.lead_id
                           WHERE d.user_id = :u AND d.started_at >= :f AND d.started_at < :t AND " . self::LIVE, $p);
        $dialled = 0;
        $noDial = 0;
        $noOutcome = 0;
        $perHour = [];
        foreach ($dials as $d) {
            if ($d['source'] === 'other_phone') {
                $noDial++;
                continue;
            }
            if ($d['status'] === 'abandoned') {
                continue;
            }
            $dialled++;
            if ($d['status'] === 'no_outcome') {
                $noOutcome++;
            }
            $h = Clock::london(Clock::fromDb($d['started_at']))->format('H');
            $perHour[$h] = ($perHour[$h] ?? 0) + 1;
        }
        ksort($perHour);
        $acts = Db::all("SELECT a.kind, a.outcome, a.meta_json, a.at, a.lead_id FROM activity a JOIN `lead` l ON l.id = a.lead_id
                          WHERE a.actor_user_id = :u AND a.actor_type = 'user' AND a.at >= :f AND a.at < :t AND a.undone_at IS NULL
                            AND a.undo_of_activity_id IS NULL AND " . self::LIVE . ' ORDER BY a.at', $p);
        $reached = 0;
        $details = 0;
        $family = 0;
        $wa = 0;
        $em = 0;
        $notes = 0;
        $skips = 0;
        $byReason = [];
        $first = null;
        $last = null;
        foreach ($acts as $a) {
            $first ??= $a['at'];
            $last = $a['at'];
            $meta = Json::decode($a['meta_json']) ?? [];
            if (in_array($a['kind'], ['call_out', 'call_in'], true) && in_array($a['outcome'], Outcomes::REACHED, true)) {
                $reached++;
            }
            if ($a['kind'] === 'details' || $a['outcome'] === 'got_details') {
                $details += (int)($meta['people'] ?? 0);
                $family += (int)($meta['members_added'] ?? 0);
            }
            if ($a['kind'] === 'whatsapp') {
                $wa++;
            } elseif ($a['kind'] === 'email') {
                $em++;
            } elseif ($a['kind'] === 'note') {
                $notes++;
            }
            if ($a['outcome'] === 'skip') {
                $skips++;
                $r = (string)($meta['reason'] ?? 'other');
                $byReason[$r] = ($byReason[$r] ?? 0) + 1;
            }
        }
        $cb = self::callbacks($userId, $from, $to, $now);
        $u = Views::user($userId);
        $shift = Shifts::shiftOf($userId, Hours::date($from));
        $overdue = (int)Db::val(
            "SELECT COUNT(*) FROM `lead` l WHERE " . self::LIVE . " AND l.stage IN ('new','awaiting','tocall','callback')
               AND l.stop_all = 0 AND l.next_step_type <> 'none' AND l.next_step_at < :cut
               AND (l.next_step_user_id = :u OR (l.next_step_user_id IS NULL AND l.owner_user_id = :u))",
            ['cut' => Clock::db($now->modify('-30 minutes')), 'u' => $userId]
        );
        return [
            'user' => Views::userRef($u),
            'first_action_at' => Clock::iso($first),
            'last_action_at' => Clock::iso($last),
            'rota' => $shift === null ? null : $shift['start'] . '–' . $shift['end'],
            'dialled' => $dialled,
            'reached' => $reached,
            'reach_pct' => $dialled === 0 ? null : (int)round(100 * $reached / $dialled),
            'details_people' => $details,
            'family_added' => $family,
            'whatsapps' => $wa,
            'emails' => $em,
            'notes' => $notes,
            'replies_handled' => (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'reply_to_check' AND resolved_by = :u AND resolved_at >= :f AND resolved_at < :t", ['u' => (string)$userId] + array_slice($p, 1)),
            'callbacks' => $cb,
            'overdue' => $overdue,
            'dialled_no_outcome' => $noOutcome,
            'outcome_no_dial' => $noDial,
            'skips' => ['total' => $skips, 'by_reason' => (object)$byReason],
            'sensitive_views' => (int)Db::val("SELECT COUNT(*) FROM audit WHERE action = 'view_sensitive' AND actor_type = 'user' AND actor_id = :u AND at >= :f AND at < :t", ['u' => (string)$userId] + array_slice($p, 1)),
            'calls_per_hour' => (object)$perHour,
        ];
    }

    /**
     * Call-backs due to $userId in [from, to): kept = any outcome by the assignee on that
     * person within −10 to +30 min of the time (§5.1.4). Missed = none by +30.
     * @return array{kept:int, due:int, missed:list<array{initials:string, at:string}>}
     */
    public static function callbacks(int $userId, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeImmutable $now): array
    {
        $bookings = Db::all(
            "SELECT a.lead_id, a.meta_json, a.at, l.name FROM activity a JOIN `lead` l ON l.id = a.lead_id
              WHERE a.undone_at IS NULL AND a.meta_json IS NOT NULL AND a.at >= :since AND " . self::LIVE . '
              ORDER BY a.at, a.id',
            ['since' => Clock::db($from->modify('-30 days'))]
        );
        $latest = [];
        foreach ($bookings as $b) {
            $m = Json::decode($b['meta_json']) ?? [];
            if (!isset($m['callback_at'])) {
                continue;
            }
            $latest[(int)$b['lead_id']] = ['at' => Clock::parseIso((string)$m['callback_at']), 'assignee' => $m['assignee'] ?? null, 'name' => $b['name']];
        }
        $kept = 0;
        $due = 0;
        $missed = [];
        foreach ($latest as $leadId => $cb) {
            if ($cb['at'] < $from || $cb['at'] >= $to || (int)($cb['assignee'] ?? 0) !== $userId || $cb['at'] > $now) {
                continue;
            }
            $due++;
            $hit = (int)Db::val(
                "SELECT COUNT(*) FROM activity WHERE lead_id = :l AND actor_user_id = :u AND kind IN ('call_out','call_in')
                    AND undone_at IS NULL AND at >= :a AND at <= :b",
                ['l' => $leadId, 'u' => $userId, 'a' => Clock::db($cb['at']->modify('-10 minutes')), 'b' => Clock::db($cb['at']->modify('+30 minutes'))]
            );
            if ($hit > 0) {
                $kept++;
            } elseif ($now >= $cb['at']->modify('+30 minutes')) {
                $missed[] = ['initials' => Household::initials($cb['name']), 'at' => Clock::isoOf($cb['at'])];
            }
        }
        return ['kept' => $kept, 'due' => $due, 'missed' => $missed];
    }

    /** Claude's line in Team (§8.5). */
    public static function claude(string $which = 'today', ?DateTimeImmutable $now = null): array
    {
        [$from, $to] = self::day($which, $now);
        $p = ['f' => Clock::db($from), 't' => Clock::db($to)];
        $runs = Db::all('SELECT status FROM claude_run WHERE started_at >= :f AND started_at < :t', $p);
        return [
            'runs' => count($runs),
            'ok' => count(array_filter($runs, static fn($r) => $r['status'] === 'ok')),
            'added' => (int)Db::val("SELECT COUNT(*) FROM `lead` l WHERE l.created_by = 'claude' AND l.created_at >= :f AND l.created_at < :t AND " . self::LIVE, $p),
            'into_dentally' => (int)Db::val("SELECT COUNT(*) FROM person WHERE dentally_status = 'in_dentally' AND dentally_synced_at >= :f AND dentally_synced_at < :t", $p),
            'texts' => (int)Db::val("SELECT COUNT(*) FROM outbox WHERE action = 'send_text' AND status = 'done' AND completed_at >= :f AND completed_at < :t", $p),
            'emails' => (int)Db::val("SELECT COUNT(*) FROM outbox WHERE action = 'send_email' AND status = 'done' AND completed_at >= :f AND completed_at < :t", $p),
        ];
    }

    /**
     * People incl. family and how many are complete in Dentally (tile 3, §9.1).
     * @return array{people:int, complete:int}
     */
    public static function peopleComplete(): array
    {
        $leads = Db::all("SELECT * FROM `lead` l WHERE " . self::LIVE . " AND l.stage <> 'lost' AND l.stop_all = 0");
        $persons = Household::persons(array_map(static fn($l) => (int)$l['id'], $leads));
        $people = 0;
        $complete = 0;
        foreach ($leads as $l) {
            $ps = $persons[(int)$l['id']] ?? [];
            $people += count(array_filter($ps, static fn($p) => $p['role'] === 'main' || trim((string)$p['first_name']) !== '')) + Household::placeholders($l, $ps);
            foreach ($ps as $p) {
                if ($p['dentally_status'] === 'in_dentally' && Household::personNeeds($l, $p) === []) {
                    $complete++;
                }
            }
        }
        return ['people' => $people, 'complete' => $complete];
    }

    /**
     * Reply response time (tile 4): median contact-hours minutes from a reply arriving to
     * the first staff action on it (its flag resolved), for replies handled today; plus
     * the oldest open one.
     * @return array{median:?int, oldest:?int}
     */
    public static function replyTime(?DateTimeImmutable $now = null): array
    {
        $now ??= Clock::now();
        [$from] = self::day('today', $now);
        $done = Db::all("SELECT created_at, resolved_at FROM flag WHERE kind = 'reply_to_check' AND resolved_at >= :f", ['f' => Clock::db($from)]);
        $mins = array_map(static fn($f) => Hours::contactMinutes(Clock::fromDb($f['created_at']), Clock::fromDb($f['resolved_at'])), $done);
        sort($mins);
        $median = $mins === [] ? null : $mins[intdiv(count($mins), 2)];
        $open = Db::val("SELECT MIN(created_at) FROM flag WHERE kind = 'reply_to_check' AND resolved_at IS NULL");
        return ['median' => $median, 'oldest' => $open === null ? null : Hours::contactMinutes(Clock::fromDb((string)$open), $now)];
    }

    /** Sign-ups since 00:00, and at the same clock time yesterday (§4.2). @return array{today:int, yesterday:int} */
    public static function signups(?DateTimeImmutable $now = null): array
    {
        $now ??= Clock::now();
        $start = Hours::startOfDay($now);
        $yStart = Hours::startOfDay($start->modify('-12 hours'));
        $sameTime = $now->modify('-1 day');
        $q = "SELECT COUNT(*) FROM `lead` l WHERE " . self::LIVE . ' AND l.signed_up_at >= :a AND l.signed_up_at < :b';
        return [
            'today' => (int)Db::val($q, ['a' => Clock::db($start), 'b' => Clock::db($now->modify('+1 second'))]),
            'yesterday' => (int)Db::val($q, ['a' => Clock::db($yStart), 'b' => Clock::db($sameTime)]),
        ];
    }

    /** Minutes left on shift today, summed over everyone rostered (capacity, §9.2). */
    public static function shiftMinutesLeft(?DateTimeImmutable $now = null): int
    {
        $now ??= Clock::now();
        $d = Hours::date($now);
        $total = 0;
        foreach (Shifts::onDate($d) as $s) {
            $end = Hours::at($d, substr((string)$s['end_time'], 0, 5));
            $start = Hours::at($d, substr((string)$s['start_time'], 0, 5));
            $from = max($start, $now);
            if ($end > $from) {
                $total += intdiv($end->getTimestamp() - $from->getTimestamp(), 60);
            }
        }
        return $total;
    }
}
