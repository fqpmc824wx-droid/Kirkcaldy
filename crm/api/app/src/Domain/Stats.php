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
            if ($d['status'] === 'abandoned') {
                continue; // includes an undone "other phone" outcome: it was never a call
            }
            if ($d['source'] === 'other_phone') {
                $noDial++;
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
            'SELECT a.lead_id, a.meta_json, a.at, ' . Names::leadCols('l') . " FROM activity a JOIN `lead` l ON l.id = a.lead_id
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
            $latest[(int)$b['lead_id']] = ['at' => Clock::parseIso((string)$m['callback_at']), 'assignee' => $m['assignee'] ?? null, 'name' => Names::lead($b)['name']];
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
        $leads = Names::leads(Db::all("SELECT * FROM `lead` l WHERE " . self::LIVE . " AND l.stage <> 'lost' AND l.stop_all = 0"));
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

    public const SOURCE_LABEL = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'website' => 'Website', 'banner' => 'Banner',
        'leaflet' => 'Leaflet', 'fbgroups' => 'FB groups', 'phone' => 'Phone', 'walk_in' => 'Walk-in', 'word_of_mouth' => 'Word of mouth', 'other' => 'Other'];

    /**
     * Numbers v1 (GET /api/numbers, CONTRACT §9.23), the prototype's Numbers tab: sign-ups by day
     * (last 14 days, from the first day with any), people per stage, sign-ups by source, calls by
     * person (last 7 days), how every call ended, % with details complete, and people incl. family.
     * Counted from what happened in the tool; the Practice Patient, merged and erased records are out.
     * Names and counts only: nothing personal.
     */
    public static function numbers(?DateTimeImmutable $now = null): array
    {
        $now ??= Clock::now();
        $leads = Names::leads(Db::all('SELECT * FROM `lead` l WHERE ' . self::LIVE));
        $persons = Household::persons(array_map(static fn($l) => (int)$l['id'], $leads));
        $byDate = [];
        $stages = array_fill_keys(array_keys(Views::STAGE_LABEL), 0);
        $sources = [];
        $people = 0;
        $complete = 0;
        foreach ($leads as $l) {
            $d = Hours::date(Clock::fromDb($l['signed_up_at']) ?? $now);
            $byDate[$d] = ($byDate[$d] ?? 0) + 1;
            $stages[$l['stage']] = ($stages[$l['stage']] ?? 0) + 1;
            $sources[$l['source']] = ($sources[$l['source']] ?? 0) + 1;
            if ($l['stage'] !== 'lost') {
                $people += Household::size($l, $persons[(int)$l['id']] ?? []);
            }
            if (in_array($l['stage'], ['complete', 'booked'], true)) {
                $complete++;
            }
        }
        $days = [];
        for ($i = 13; $i >= 0; $i--) {
            $t = Hours::startOfDay($now)->modify("-$i days")->modify('+12 hours');
            $d = Hours::date($t);
            $n = $byDate[$d] ?? 0;
            if ($n === 0 && $days === []) {
                continue; // like the prototype: start at the first day with a sign-up
            }
            $days[] = ['date' => $d, 'label' => Clock::london($t)->format('D j M'), 'n' => $n];
        }
        arsort($sources);
        $acts = Db::all(
            "SELECT a.actor_user_id, a.outcome, a.at FROM activity a JOIN `lead` l ON l.id = a.lead_id
              WHERE a.kind IN ('call_out','call_in') AND a.actor_type = 'user' AND a.undone_at IS NULL AND a.undo_of_activity_id IS NULL
                AND (a.outcome IS NULL OR a.outcome NOT IN ('skip','ask_hamza')) AND " . self::LIVE
        );
        $weekAgo = $now->modify('-7 days');
        $callers = [];
        $outcomes = [];
        $week = 0;
        foreach ($acts as $a) {
            $o = (string)($a['outcome'] ?? 'logged');
            $outcomes[$o] = ($outcomes[$o] ?? 0) + 1;
            if (Clock::fromDb($a['at']) >= $weekAgo) {
                $week++;
                $who = (string)(Views::user($a['actor_user_id'] === null ? null : (int)$a['actor_user_id'])['name'] ?? 'Someone');
                $callers[$who] = ($callers[$who] ?? 0) + 1;
            }
        }
        arsort($callers);
        arsort($outcomes);
        $all = count($leads);
        return [
            'signups' => $all,
            'people' => $people,
            'details_pct' => $all === 0 ? 0 : (int)round(100 * $complete / $all),
            'calls_7d' => $week,
            'by_day' => $days,
            'stages' => array_map(static fn($k) => ['key' => $k, 'label' => Views::STAGE_LABEL[$k], 'n' => $stages[$k]], array_keys(Views::STAGE_LABEL)),
            'sources' => array_map(static fn($k) => ['key' => $k, 'label' => self::SOURCE_LABEL[$k] ?? ucfirst((string)$k), 'n' => $sources[$k]], array_keys($sources)),
            'callers' => array_map(static fn($k) => ['name' => (string)$k, 'n' => $callers[$k]], array_keys($callers)),
            'outcomes' => array_map(static fn($k) => ['key' => (string)$k, 'label' => ucfirst(Views::OUTCOME_WORD[$k] ?? (string)$k), 'n' => $outcomes[$k]], array_keys($outcomes)),
        ];
    }

    /** Owner-set targets for Numbers (settings keys; null = no target). */
    public const TARGET_KEYS = ['target_patients_day', 'target_complete_pct', 'target_calls_day', 'target_details_day', 'goal_total', 'goal_date'];
    public const RANGES = ['today', 'week', 'month', 'all'];

    /**
     * Numbers v2 (redesign, design-mocks/08-numbers; add-only on GET /api/numbers): targets, the four waiting-list
     * cards, calls in the chosen range, new patients a day (14 days), ads (spend only with money.view) and where
     * people drop out. Counts and staff names only, like v1.
     * @return array<string,mixed>
     */
    public static function numbersV2(array $viewer, bool $money, string $range = 'today', ?DateTimeImmutable $now = null, ?bool $team = null): array
    {
        $now ??= Clock::now();
        // V1.2 D2: other callers' figures only with team.view_all (owner); reception sees her own line and the plain totals.
        $team ??= in_array('team.view_all', \KD\Auth\Permissions::forRole((string)($viewer['role'] ?? '')), true);
        $range = in_array($range, self::RANGES, true) ? $range : 'today';
        $today = Hours::startOfDay($now);
        $days = match ($range) { 'today' => 1, 'week' => 7, 'month' => 30, default => null };
        $from = $days === null ? null : Hours::startOfDay($today->modify('-' . ($days - 1) . ' days')->modify('+12 hours'));
        $targets = [];
        foreach (self::TARGET_KEYS as $k) {
            $v = Settings::get($k);
            $targets[substr($k, 0, 7) === 'target_' ? substr($k, 7) : $k] = $v === '' ? null : $v;
        }
        $status = static function (?float $value, $target, float $close = 0.8): string {
            if ($target === null || $value === null || !is_numeric($target) || (float)$target <= 0) {
                return 'none';
            }
            $r = $value / (float)$target;
            return $r >= 1 ? 'on' : ($r >= $close ? 'close' : 'behind');
        };

        // ---- the waiting list (running totals: the range doesn't change these)
        $leads = Names::leads(Db::all('SELECT * FROM `lead` l WHERE ' . self::LIVE));
        $byId = [];
        foreach ($leads as $l) {
            $byId[(int)$l['id']] = $l;
        }
        $persons = Household::persons(array_keys($byId));
        $inDentally = 0;
        $inToday = 0;
        $members = 0;
        $membersToday = 0;
        $familyLeads = 0;
        $syncDays = [];
        foreach ($persons as $lid => $ps) {
            $hasMember = false;
            foreach ($ps as $p) {
                if (($p['erased_at'] ?? null) !== null) {
                    continue;
                }
                if ($p['dentally_status'] === 'in_dentally') {
                    $inDentally++;
                    $at = Clock::fromDb($p['dentally_synced_at'] ?? null);
                    if ($at !== null) {
                        $syncDays[Hours::date($at)] = ($syncDays[Hours::date($at)] ?? 0) + 1;
                        if ($at >= $today) {
                            $inToday++;
                        }
                    }
                }
                if ($p['role'] === 'member' && trim((string)$p['first_name']) !== '') {
                    $members++;
                    $hasMember = true;
                    $c = Clock::fromDb($p['created_at'] ?? null);
                    if ($c !== null && $c >= $today) {
                        $membersToday++;
                    }
                }
            }
            if ($hasMember) {
                $familyLeads++;
            }
        }
        $pc = self::peopleComplete();
        $pct = $pc['people'] === 0 ? 0 : (int)round(100 * $pc['complete'] / $pc['people']);
        $week = 0;
        for ($i = 0; $i < 7; $i++) {
            $week += $syncDays[Hours::date($today->modify("-$i days")->modify('+12 hours'))] ?? 0;
        }
        $pace = $week / 7;
        $goal = is_int($targets['goal_total']) ? $targets['goal_total'] : null;
        $goalDate = is_string($targets['goal_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $targets['goal_date']) ? $targets['goal_date'] : null;
        $projected = null;
        if ($goalDate !== null) {
            $left = max(0, (int)floor((Hours::at($goalDate, '12:00')->getTimestamp() - $now->getTimestamp()) / 86400));
            $projected = (int)round($inDentally + $pace * $left);
        }
        $tPct = is_numeric($targets['complete_pct']) ? (int)$targets['complete_pct'] : null;
        $kpis = [
            ['key' => 'patients', 'value' => $inDentally, 'today' => $inToday, 'target' => $targets['patients_day'],
                'status' => $status((float)$inToday, $targets['patients_day'])],
            ['key' => 'complete', 'value' => $pct, 'complete' => $pc['complete'], 'people' => $pc['people'], 'target' => $tPct,
                'to_target' => $tPct === null ? null : max(0, (int)ceil($tPct * $pc['people'] / 100) - $pc['complete']),
                'status' => $status((float)$pct, $tPct, 0.9)],
            ['key' => 'family', 'value' => $members, 'today' => $membersToday,
                'per_family' => $familyLeads === 0 ? null : round(($members + $familyLeads) / $familyLeads, 1), 'target' => null, 'status' => 'none'],
            ['key' => 'projected', 'value' => $projected, 'goal_date' => $goalDate, 'target' => $goal, 'pace_per_day' => round($pace, 1),
                'status' => $projected === null ? 'none' : $status((float)$projected, $goal, 0.9)],
        ];

        // ---- calls in the range
        $p = [];
        $w = '';
        if ($from !== null) {
            $w = ' AND a.at >= :f';
            $p['f'] = Clock::db($from);
        }
        $acts = Db::all(
            "SELECT a.actor_user_id, a.outcome FROM activity a JOIN `lead` l ON l.id = a.lead_id
              WHERE a.kind IN ('call_out','call_in') AND a.actor_type = 'user' AND a.undone_at IS NULL AND a.undo_of_activity_id IS NULL
                AND (a.outcome IS NULL OR a.outcome NOT IN ('skip','ask_hamza')) AND " . self::LIVE . $w, $p
        );
        $made = count($acts);
        $answered = 0;
        $noAnswer = 0;
        $details = 0;
        $by = [];
        foreach ($acts as $a) {
            $o = (string)($a['outcome'] ?? '');
            if (in_array($o, Outcomes::REACHED, true)) {
                $answered++;
            }
            if (in_array($o, ['no_answer', 'voicemail'], true)) {
                $noAnswer++;
            }
            if ($o === 'got_details') {
                $details++;
            }
            $who = (string)(Views::user($a['actor_user_id'] === null ? null : (int)$a['actor_user_id'])['name'] ?? 'Someone');
            $by[$who] = ($by[$who] ?? 0) + 1;
        }
        arsort($by);
        $family = 0;
        foreach ($persons as $ps) {
            foreach ($ps as $pp) {
                $c = Clock::fromDb($pp['created_at'] ?? null);
                if ($pp['role'] === 'member' && trim((string)$pp['first_name']) !== '' && ($from === null || ($c !== null && $c >= $from))) {
                    $family++;
                }
            }
        }
        $scale = static fn($t) => $days === null || !is_int($t) ? null : $t * $days;
        $callsTarget = $scale($targets['calls_day']);
        $detailsTarget = $scale($targets['details_day']);
        $calls = [
            'made' => $made, 'made_target' => $callsTarget, 'made_status' => $status((float)$made, $callsTarget),
            'answered' => $answered, 'answered_pct' => $made === 0 ? null : (int)round(100 * $answered / $made), 'no_answer' => $noAnswer,
            'details' => $details, 'details_target' => $detailsTarget, 'details_status' => $status((float)$details, $detailsTarget),
            'family' => $family,
            'by_caller' => array_values(array_filter(array_map(static fn($k) => ['name' => (string)$k, 'n' => $by[$k]], array_keys($by)),
                static fn($c) => $team || $c['name'] === (string)(Views::user((int)$viewer['id'])['name'] ?? ''))),
        ];

        // ---- new patients a day, the last 14 London days (zeros included)
        $daily = [];
        for ($i = 13; $i >= 0; $i--) {
            $t = $today->modify("-$i days")->modify('+12 hours');
            $d = Hours::date($t);
            $daily[] = ['date' => $d, 'label' => Clock::london($t)->format('j M'), 'n' => $syncDays[$d] ?? 0];
        }

        // ---- ads (all time): sign-ups and people by ad (Facebook/Instagram) or by source; spend for money.view only
        $groups = [];
        foreach ($leads as $l) {
            $paid = in_array($l['source'], ['facebook', 'instagram'], true) && ($l['ad_id'] !== null || $l['ad_name'] !== null);
            $key = $paid ? 'ad:' . ($l['ad_id'] ?? $l['ad_name']) : 'src:' . $l['source'];
            $g = $groups[$key] ?? ['key' => $key, 'source' => $l['source'], 'name' => $paid ? (string)($l['ad_name'] ?? $l['ad_id']) : (self::SOURCE_LABEL[$l['source']] ?? ucfirst((string)$l['source'])),
                'ad_id' => $paid ? $l['ad_id'] : null, 'signups' => 0, 'people' => 0, 'complete' => 0];
            $g['signups']++;
            $ps = $persons[(int)$l['id']] ?? [];
            if ($l['stage'] !== 'lost') {
                $g['people'] += Household::size($l, $ps);
            }
            foreach ($ps as $pp) {
                if ($pp['dentally_status'] === 'in_dentally' && Household::personNeeds($l, $pp) === []) {
                    $g['complete']++;
                }
            }
            $groups[$key] = $g;
        }
        $spend = [];
        if ($money) {
            foreach (Db::all('SELECT ad_id, SUM(spend_pence) AS s FROM ad_metric GROUP BY ad_id') as $r) {
                $spend[(string)$r['ad_id']] = (int)$r['s'];
            }
        }
        $ads = [];
        // V1.2 D2: sign-ups by ad and every £ column are for money.view (owner) only: reception gets none of it.
        if (!$money) {
            $groups = [];
        }
        foreach ($groups as $g) {
            $s = $money ? ($g['ad_id'] !== null ? ($spend[(string)$g['ad_id']] ?? 0) : (in_array($g['source'], ['website'], true) ? 0 : null)) : null;
            $ads[] = $g + [
                'spend_pence' => $s,
                'per_signup_pence' => $s !== null && $s > 0 && $g['signups'] > 0 ? intdiv($s, $g['signups']) : null,
                'per_complete_pence' => $s !== null && $s > 0 && $g['complete'] > 0 ? intdiv($s, $g['complete']) : null,
            ];
        }
        usort($ads, static fn($a, $b) => [$a['ad_id'] === null ? 1 : 0, -$a['signups']] <=> [$b['ad_id'] === null ? 1 : 0, -$b['signups']]);

        // ---- where people drop out (now)
        $data = Lists::load($viewer, $now);
        $weekAgo = $now->modify('-7 days');
        $n = ['no_dob_7d' => 0, 'not_reached_3' => 0, 'stop_or_not' => 0, 'wrong_no_email' => 0];
        foreach ($data['leads'] as $l) {
            if (Lists::matches('missing-dob', $l, $data, $viewer, $now) && Clock::fromDb($l['signed_up_at']) < $weekAgo) {
                $n['no_dob_7d']++;
            }
            if (Lists::matches('three-no-answers', $l, $data, $viewer, $now)) {
                $n['not_reached_3']++;
            }
            if (Lists::matches('stopped', $l, $data, $viewer, $now) || Lists::matches('not-going-ahead', $l, $data, $viewer, $now)) {
                $n['stop_or_not']++;
            }
            if (Lists::matches('wrong-number', $l, $data, $viewer, $now) && ($l['email_enc'] === null || $l['email_status'] !== 'ok')) {
                $n['wrong_no_email']++;
            }
        }
        $dropouts = [
            ['key' => 'no_dob_7d', 'label' => 'No date of birth, 7+ days', 'n' => $n['no_dob_7d'], 'list' => 'missing-dob'],
            ['key' => 'not_reached_3', 'label' => 'Not reached after 3 tries', 'n' => $n['not_reached_3'], 'list' => 'three-no-answers'],
            ['key' => 'stop_or_not', 'label' => 'Said stop or not interested', 'n' => $n['stop_or_not'], 'list' => 'stopped'],
            ['key' => 'wrong_no_email', 'label' => 'Wrong number, no email', 'n' => $n['wrong_no_email'], 'list' => 'wrong-number'],
        ];

        return [
            'range' => $range,
            'date_label' => Hours::longDate($now),
            // "Example figures": only off a production install (a dev or test server's seeded data), never on the live one.
            'example' => \KD\Core\Config::env() !== 'production',
            'targets' => $targets,
            'kpis' => $kpis,
            'calls_range' => $calls,
            'daily_new' => $daily,
            'ads' => $ads,
            'money' => $money,
            // V1.2 C7: £ columns only once there is ad spend data to divide (else every cell would be a dash).
            'spend_known' => $money && (int)Db::val('SELECT COUNT(*) FROM ad_metric') > 0,
            // V1.2 C7: sign-up forms today, the same count as the owner's "sign-up forms today" (Stats::signups).
            'signups_today' => self::signups($now)['today'],
            'dropouts' => $dropouts,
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
