<?php
declare(strict_types=1);

namespace KD\Controllers;

use KD\Auth\Ctx;
use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Request;
use KD\Core\Json;
use KD\Domain\Activity;
use KD\Domain\FreeText;
use KD\Domain\CallingWindow;
use KD\Domain\Callbacks;
use KD\Domain\Details;
use KD\Domain\FlagActions;
use KD\Domain\Flags;
use KD\Domain\Household;
use KD\Domain\Hours;
use KD\Domain\Leads;
use KD\Domain\Lists;
use KD\Domain\Outcomes;
use KD\Domain\Queue;
use KD\Domain\Shifts;
use KD\Domain\Stats;
use KD\Domain\Views;

/** Shell, Today, Overview v0, My day, Team today, Lists and flags (CONTRACT §8). */
final class HomeController
{
    /** GET /api/shell (background, every 30 s) */
    public static function shell(Request $req, Ctx $ctx): array
    {
        $now = Clock::now();
        $user = $ctx->user;
        $q = Queue::build($user, $now);
        $counts = [
            'ring_next' => count($q['rows']),
            'categories' => Queue::categoryCounts($q['rows'], $q['persons']),
            'follow_ups' => (int)Db::val("SELECT COUNT(*) FROM `lead` WHERE stage IN ('new','awaiting','tocall','callback') AND next_step_type <> 'none'
                AND next_step_at <= :n AND is_practice = 0 AND merged_into_id IS NULL AND erased_at IS NULL AND stop_all = 0", ['n' => Clock::db($now)]),
            'replies' => (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'reply_to_check' AND resolved_at IS NULL"),
            // The Call-backs badge: call-backs someone asked for, due by the end of today (follow_ups above counts
            // every due next step, which is not what the word Call-backs means). V1.2 C6: the same rows the
            // Call-backs page lists (missed from earlier days + today's), so the badge and the page agree.
            'callbacks_due' => (int)Db::val("SELECT COUNT(*) FROM `lead` WHERE stage IN ('new','awaiting','tocall','callback') AND next_step_type = 'callback'
                AND next_step_at < :e AND is_practice = 0 AND merged_into_id IS NULL AND erased_at IS NULL AND stop_all = 0 AND stop_call = 0" . \KD\Domain\Hold::notHeldSql(), ['e' => Clock::db(Hours::endOfDay($now))]),
        ];
        if ($ctx->isOwner()) {
            // V1.2 D5: never count a missed call-back that was moved, done or cleared. The shell is polled every 30 s,
            // so this read path settles at most once a minute (the minute cron is the main path, Jobs::minute).
            Callbacks::settleMissedAtMostEveryMinute();
            $counts['needs_you'] = (int)Db::val('SELECT COUNT(*) FROM flag WHERE resolved_at IS NULL');
        } else {
            $counts['my_callbacks_today'] = count(self::callbacksToday($user, $now, true));
        }
        return [
            'server_time' => Clock::isoOf($now),
            'calling' => CallingWindow::status($now),
            'claude' => self::claudeLine($now),
            'counts' => $counts,
            'banners' => self::banners($user, $now),
        ];
    }

    /** @return array{heartbeat:string, last_run_at:?string, text:string} */
    private static function claudeLine(\DateTimeImmutable $now): array
    {
        $last = Db::one('SELECT * FROM claude_run ORDER BY started_at DESC LIMIT 1');
        if ($last === null) {
            return ['heartbeat' => 'never', 'last_run_at' => null, 'text' => "Claude hasn't checked in yet"];
        }
        $at = Clock::fromDb($last['started_at']);
        $late = $now->getTimestamp() - $at->getTimestamp() >= 75 * 60;
        return ['heartbeat' => $late ? 'late' : 'ok', 'last_run_at' => Clock::isoOf($at),
            'text' => $late ? "Claude hasn't checked in since " . Hours::hm($at) : 'Claude checked ' . Hours::hm($at)];
    }

    /** @return list<array{kind:string,text:string}> */
    private static function banners(array $user, \DateTimeImmutable $now): array
    {
        $out = [];
        if (!CallingWindow::isOpen($now)) {
            $out[] = ['kind' => 'quiet_hours', 'text' => 'Quiet hours until ' . CallingWindow::bounds()[0] . '. You can read and add notes.'];
        }
        $shift = Shifts::shiftOf((int)$user['id'], Hours::date($now));
        if ($shift !== null) {
            $end = Hours::at(Hours::date($now), $shift['end']);
            $left = $end->getTimestamp() - $now->getTimestamp();
            if ($left > 0 && $left <= 15 * 60) {
                $after = 0;
                $to = null;
                foreach (self::callbacksToday($user, $now) as $l) {
                    $at = Clock::fromDb($l['next_step_at']);
                    if ($at >= $end) {
                        $after++;
                    }
                }
                [$a] = Callbacks::assign($end->modify('+1 minute'), null);
                $to = $a['name'] ?? 'Hamza';
                $out[] = ['kind' => 'shift_end', 'text' => 'Your shift ends at ' . $shift['end'] . '.' . ($after > 0 ? " $after call-" . ($after === 1 ? 'back' : 'backs') . ' after ' . $shift['end'] . " go to $to." : '')];
            }
        }
        return $out;
    }

    /**
     * Call-backs today. The Today and Follow-ups lists show every one (with who has it, so Amy sees Hamza's
     * and can take it, §4.3); $mineOnly keeps those assigned to the viewer or to anyone on shift (the badge).
     * @return list<array<string,mixed>>
     */
    private static function callbacksToday(array $user, \DateTimeImmutable $now, bool $mineOnly = false): array
    {
        return \KD\Domain\Names::leads(Db::all(
            "SELECT * FROM `lead` WHERE next_step_type = 'callback' AND next_step_at >= :a AND next_step_at < :b
               AND stage IN ('new','awaiting','tocall','callback') AND is_practice = 0 AND merged_into_id IS NULL AND erased_at IS NULL
               AND stop_all = 0 AND stop_call = 0" . \KD\Domain\Hold::notHeldSql() . " AND (next_step_user_id IS NULL OR next_step_user_id = :u" . (!$mineOnly || ($user['role'] ?? '') === 'owner' ? ' OR 1 = 1' : '') . ')
             ORDER BY next_step_at',
            ['a' => Clock::db(Hours::startOfDay($now)), 'b' => Clock::db(Hours::endOfDay($now)), 'u' => (int)$user['id']]
        ));
    }

    /**
     * V1.2 C6: call-backs from an earlier day still waiting (never moved, done or cleared), oldest first, for the
     * Call-backs page (with their date). Together with callbacksToday() these are the rows the badge counts.
     * @return list<array<string,mixed>>
     */
    private static function callbacksMissed(\DateTimeImmutable $now): array
    {
        return \KD\Domain\Names::leads(Db::all(
            "SELECT * FROM `lead` WHERE next_step_type = 'callback' AND next_step_at < :a
               AND stage IN ('new','awaiting','tocall','callback') AND is_practice = 0 AND merged_into_id IS NULL AND erased_at IS NULL
               AND stop_all = 0 AND stop_call = 0" . \KD\Domain\Hold::notHeldSql() . "
             ORDER BY next_step_at LIMIT 200",
            ['a' => Clock::db(Hours::startOfDay($now))]
        ));
    }

    /** GET /api/today */
    public static function today(Request $req, Ctx $ctx): array
    {
        $now = Clock::now();
        $user = $ctx->user;
        $q = Queue::build($user, $now);
        $first = $q['rows'][0] ?? null;
        $counts = array_column(Lists::counts($user, null, $now), 'count', 'key');
        $prevDay = Hours::previousWorkingDay(Hours::date($now));
        $since = Hours::at($prevDay, '00:00');
        $sinceWord = $prevDay === (new \DateTimeImmutable(Hours::date($now)))->modify('-1 day')->format('Y-m-d') ? 'yesterday' : Clock::london($since)->format('l');
        $newSince = (int)Db::val('SELECT COUNT(*) FROM `lead` WHERE signed_up_at >= :s AND is_practice = 0 AND merged_into_id IS NULL AND erased_at IS NULL', ['s' => Clock::db($since)]);
        $cbRows = self::callbacksToday($user, $now);
        $shift = Shifts::shiftOf((int)$user['id'], Hours::date($now));
        $cbLeads = Views::leadRows($cbRows, (int)$user['id']);
        $callbacks = [];
        foreach ($cbRows as $i => $l) {
            $at = Clock::fromDb($l['next_step_at']);
            $st = Callbacks::status($at, $now);
            $status = in_array($st, ['late', 'missed'], true) ? 'late' : 'due';
            if ($shift !== null && Hours::hm($at) >= $shift['end'] && ($l['next_step_user_id'] === null || (int)$l['next_step_user_id'] !== (int)$user['id'])) {
                $status = 'after_shift';
            } elseif ($l['next_step_user_id'] !== null && (int)$l['next_step_user_id'] !== (int)$user['id']) {
                $status = $status === 'late' ? 'late' : 'theirs'; // someone else's: shown with their name and "Take it"
            }
            $callbacks[] = ['at' => Clock::isoOf($at), 'lead' => $cbLeads[$i], 'booked_by' => Views::userRefById($l['callback_booked_by']),
                'assigned_to' => Views::userRefById($l['next_step_user_id']), 'status' => $status, 'note' => FreeText::get($l, 'callback_said') ?? FreeText::get($l, 'next_step_note')];
        }
        $missedRows = self::callbacksMissed($now);
        $missedLeads = Views::leadRows($missedRows, (int)$user['id']);
        $missed = [];
        foreach ($missedRows as $i => $l) {
            $missed[] = ['at' => Clock::iso($l['next_step_at']), 'lead' => $missedLeads[$i], 'booked_by' => Views::userRefById($l['callback_booked_by']),
                'assigned_to' => Views::userRefById($l['next_step_user_id']), 'status' => 'missed', 'note' => FreeText::get($l, 'callback_said') ?? FreeText::get($l, 'next_step_note')];
        }
        $finish = [];
        foreach (Lists::finishTheseRows((int)$user['id'], $now) as $d) {
            $l = Leads::byId((int)$d['lead_id']);
            $finish[] = ['lead' => Views::leadRows([$l], (int)$user['id'])[0], 'dial_id' => $d['public_id'], 'rang_at' => Clock::iso($d['started_at'])];
        }
        $listKeys = ['missing-dob', 'three-no-answers', 'wrong-number', 'stuck', 'going-in', 'dentally-errors'];
        $lists = [];
        foreach ($listKeys as $k) {
            $lists[] = ['key' => $k, 'label' => Lists::LABELS[$k], 'count' => $counts[$k] ?? 0];
        }
        $last = Db::one('SELECT * FROM claude_run ORDER BY started_at DESC LIMIT 1');
        $claudeLine = null;
        if ($last !== null) {
            $c = Json::decode($last['counts_json']) ?? [];
            $errs = (int)AdminController::runView($last)['error_count'];
            $claudeLine = 'Claude, ' . Hours::hm(Clock::fromDb($last['started_at'])) . ': added ' . (int)($c['added'] ?? $c['leads_added'] ?? 0)
                . ' sign-ups, ' . (int)($c['into_dentally'] ?? $c['dentally'] ?? 0) . ' into Dentally, ' . $errs . ' ' . ($errs === 1 ? 'problem' : 'problems');
        }
        $sunday = Hours::noFollowUps($now);
        $sundayText = null;
        if ($sunday) {
            $n = count($cbRows);
            $sundayText = 'No follow-ups on Sundays.' . ($n > 0 ? " $n call-" . ($n === 1 ? 'back is' : 'backs are') . ' booked today.' : '');
        }
        $banners = self::banners($user, $now);
        $shiftBanner = null;
        foreach ($banners as $b) {
            if ($b['kind'] === 'shift_end') {
                $shiftBanner = $b['text'];
            }
        }
        $out = [
            'date_label' => Hours::longDate($now),
            'greeting_name' => $user['name'],
            'calling' => CallingWindow::status($now),
            'ring_next' => [
                'count' => count($q['rows']),
                'first_up' => $first === null ? null : ['lead_id' => $first['lead']['public_id'], 'name' => $first['lead']['name'], 'why' => $first['why']['text']],
                'closed_text' => Queue::closedText($now),
            ],
            'tiles' => [
                ['key' => 'callbacks-today', 'label' => 'call-backs today', 'count' => $counts['callbacks-today'] ?? 0, 'alert' => false],
                ['key' => 'family-to-get', 'label' => 'family to get', 'count' => $counts['family-to-get'] ?? 0, 'alert' => false],
                ['key' => 'replies', 'label' => 'replies to check', 'count' => $counts['replies'] ?? 0, 'alert' => false],
                ['key' => 'new_since', 'label' => "new since $sinceWord", 'count' => $newSince, 'alert' => false],
            ],
            'finish_these' => $finish,
            'callbacks_today' => $callbacks,
            'missed_callbacks' => $missed,
            'lists' => $lists,
            'my_day' => Stats::myDay((int)$user['id'], 'today', $now),
            'claude_line' => $claudeLine,
            'practice_card' => $user['practice_card_dismissed_at'] === null,
            'sunday_text' => $sundayText,
            'shift_banner' => $shiftBanner,
            'empty_text' => $q['rows'] === [] && CallingWindow::isOpen($now) ? Queue::emptyText($user, $now) : null,
        ];
        if ($ctx->isOwner()) {
            $out['needs_you'] = self::openFlags($ctx, null, null);
        }
        return $out;
    }

    /** GET /api/overview — owner home, initials only, under 4 KB. */
    public static function overview(Request $req, Ctx $ctx): array
    {
        $now = Clock::now();
        $su = Stats::signups($now);
        $delta = $su['today'] - $su['yesterday'];
        $hm = Hours::hm($now);
        $spend = (int)Db::val('SELECT COALESCE(SUM(spend_pence), 0) FROM ad_metric');
        $hasAds = (int)Db::val('SELECT COUNT(*) FROM ad_metric') > 0;
        $pc = Stats::peopleComplete();
        $pct = $pc['people'] === 0 ? 0 : (int)round(100 * $pc['complete'] / $pc['people']);
        $rt = Stats::replyTime($now);
        $paidComplete = 0;
        if ($hasAds) {
            $paidComplete = (int)Db::val("SELECT COUNT(*) FROM person p JOIN `lead` l ON l.id = p.lead_id WHERE p.dentally_status = 'in_dentally'
                AND l.source IN ('facebook','instagram') AND l.is_practice = 0 AND l.erased_at IS NULL");
            $paidSignups = (int)Db::val("SELECT COUNT(*) FROM `lead` WHERE source IN ('facebook','instagram') AND is_practice = 0 AND erased_at IS NULL");
        }
        $tiles = [
            ['key' => 'signups_today', 'value' => $su['today'], 'unit' => null, 'label' => 'sign-up forms today', 'sub' => null,
                'compare' => ['delta' => $delta, 'better' => $delta >= 0, 'text' => $delta === 0 ? "Same as at $hm yesterday" : ($delta > 0 ? "$delta more than at $hm yesterday" : abs($delta) . " fewer than at $hm yesterday")],
                'link' => ['q' => 'signed_up=today', 'header' => $su['today'] . ' sign-up ' . ($su['today'] === 1 ? 'form' : 'forms') . ' today']],
            ['key' => 'cost_per_complete', 'value' => $hasAds && $paidComplete > 0 ? intdiv($spend, $paidComplete) : null, 'unit' => 'pence', 'label' => 'per complete person, so far',
                'sub' => !$hasAds ? 'Waiting for ad data' : (($paidSignups ?? 0) > 0 ? '£' . number_format($spend / 100 / $paidSignups, 2) . '/sign-up' : null),
                'compare' => null, 'link' => ['header' => 'People complete from paid ads']],
            ['key' => 'people_complete', 'value' => $pct, 'unit' => '%', 'label' => 'people complete', 'sub' => $pc['complete'] . ' of ' . $pc['people'] . ' ✓ in Dentally',
                'compare' => null, 'link' => ['list' => 'going-in', 'header' => $pc['complete'] . ' of ' . $pc['people'] . ' people complete in Dentally']],
            ['key' => 'reply_time', 'value' => $rt['median'], 'unit' => 'min', 'label' => 'to answer a reply (median)',
                'sub' => $rt['oldest'] === null ? 'No replies waiting' : 'oldest ' . Hours::duration($rt['oldest']),
                'compare' => null, 'link' => ['list' => 'replies', 'header' => 'Replies to check']],
        ];
        $team = [];
        foreach (Db::all("SELECT * FROM `user` WHERE active = 1 ORDER BY role = 'owner', name") as $u) {
            $t = Stats::team((int)$u['id'], 'today', $now);
            $onCall = Db::one("SELECT d.started_at FROM dial d JOIN `lead` l ON l.id = d.lead_id WHERE d.user_id = :u AND d.status = 'open' AND d.started_at > :c AND l.lock_user_id = :u ORDER BY d.started_at DESC LIMIT 1",
                ['u' => (int)$u['id'], 'c' => Clock::db($now->modify('-10 minutes'))]);
            $seen = Clock::fromDb($u['last_seen_at']);
            $status = $onCall !== null ? 'on_call' : ($seen !== null && $now->getTimestamp() - $seen->getTimestamp() < 300 ? 'active' : 'idle');
            $team[] = ['user' => Views::userRef($u), 'status' => $status, 'since' => $onCall !== null ? Clock::iso($onCall['started_at']) : Clock::isoOf($seen),
                'dialled' => $t['dialled'], 'reached' => $t['reached'], 'details' => $t['details_people'],
                'callbacks' => ['kept' => $t['callbacks']['kept'], 'due' => $t['callbacks']['due']], 'overdue' => $t['overdue']];
        }
        $needs = self::openFlags($ctx, null, null, true);
        usort($needs, static fn($a, $b) => [self::urgency($a['kind']), $a['created_at']] <=> [self::urgency($b['kind']), $b['created_at']]);
        $toRing = count(Queue::build($ctx->user, $now)['rows']);
        $est = (int)round($toRing * 2.5);
        // V1.2 C8: with no shifts set for today there is nothing to measure against: no "time left / over" maths.
        $shiftsSet = Shifts::onDate(Hours::date($now)) !== [];
        $left = $shiftsSet ? Stats::shiftMinutesLeft($now) : null;
        $text = "$toRing to ring ≈ " . Hours::duration($est);
        if ($left === null) {
            $text .= ' · Set your shifts to see if it fits.';
        } else {
            $text .= ' · shift time left ' . Hours::duration($left);
            $text .= $est > $left ? ' · ▲ about ' . Hours::duration($est - $left) . ' over' : ' · ✓ fits, ' . Hours::duration($left - $est) . ' spare';
        }
        return [
            'date_label' => Hours::longDate($now),
            'updated_at' => Clock::isoOf($now),
            'calling' => CallingWindow::status($now),
            'claude' => self::claudeLine($now),
            'tiles' => $tiles,
            // Under 4 KB (§4.2): the four most urgent flags, compact; the full list is GET /api/flags.
            'needs_you' => array_map(static fn($f) => array_diff_key($f, ['person_id' => 1, 'created_by' => 1, 'resolved_at' => 1]), array_slice($needs, 0, 4)),
            'needs_you_total' => count($needs),
            'team_now' => $team,
            'queue' => ['to_ring' => $toRing, 'estimate_minutes' => $est, 'shift_left_minutes' => $left, 'shifts_set' => $shiftsSet, 'text' => $text],
            'by_source' => null,
        ];
    }

    /** Needs you order: what costs a patient or a promise first. */
    private static function urgency(string $kind): int
    {
        $order = ['claude_down', 'missed_callback', 'ask_hamza', 'reply_to_check', 'not_reached', 'cant_reach', 'dentally_error', 'details_differ',
            'duplicate', 'outbox_failed', 'audit_broken', 'stop_undo_request', 'login_lockout', 'retention_review'];
        $i = array_search($kind, $order, true);
        return $i === false ? 99 : (int)$i;
    }

    /** GET /api/my-day */
    public static function myDay(Request $req, Ctx $ctx): array
    {
        return Stats::myDay($ctx->userId());
    }

    /** GET /api/team?day=today|yesterday */
    /** GET /api/numbers — Numbers v1 for owner and reception (CONTRACT §9.23). */
    public static function numbers(Request $req, Ctx $ctx): array
    {
        $range = is_string($req->query['range'] ?? null) ? $req->query['range'] : 'today';
        if (!in_array($range, \KD\Domain\Stats::RANGES, true)) {
            throw HttpError::validation(['range' => 'today, week, month or all.']);
        }
        // v1 fields unchanged; v2 (redesign) fields added alongside. Money only with money.view (owner).
        return \KD\Domain\Stats::numbers() + \KD\Domain\Stats::numbersV2($ctx->user, $ctx->can('money.view'), $range, null, $ctx->can('team.view_all'));
    }

    public static function team(Request $req, Ctx $ctx): array
    {
        $day = ($req->query['day'] ?? 'today') === 'yesterday' ? 'yesterday' : 'today';
        $people = [];
        foreach (Db::all("SELECT id FROM `user` WHERE active = 1 ORDER BY role = 'owner', name") as $u) {
            $people[] = Stats::team((int)$u['id'], $day);
        }
        return ['day' => $day, 'people' => $people, 'claude' => Stats::claude($day)];
    }

    /** GET /api/lists */
    public static function lists(Request $req, Ctx $ctx): array
    {
        return ['lists' => Lists::counts($ctx->user)];
    }

    /** GET /api/flags?open=1&kind=&lead_id= */
    public static function flags(Request $req, Ctx $ctx): array
    {
        $kind = is_string($req->query['kind'] ?? null) && $req->query['kind'] !== '' ? $req->query['kind'] : null;
        $leadId = is_string($req->query['lead_id'] ?? null) && $req->query['lead_id'] !== '' ? $req->query['lead_id'] : null;
        return ['flags' => self::openFlags($ctx, $kind, $leadId)];
    }

    /** @return list<array<string,mixed>> */
    private static function openFlags(Ctx $ctx, ?string $kind, ?string $leadPub, bool $initialsOnly = false): array
    {
        $w = ['f.resolved_at IS NULL'];
        $p = [];
        if ($kind !== null) {
            $w[] = 'f.kind = :k';
            $p['k'] = $kind;
        }
        if ($leadPub !== null) {
            $w[] = 'l.public_id = :lp';
            $p['lp'] = $leadPub;
        }
        if (!$ctx->isOwner()) {
            // Reception: flags for anyone, plus the flags on her own call-backs.
            $w[] = "(f.assignee = 'anyone' OR (f.kind = 'missed_callback' AND (l.next_step_user_id = :me OR f.user_id = :me)))";
            $p['me'] = $ctx->userId();
        }
        if ($kind === null || $kind === 'missed_callback') {
            Callbacks::settleMissed(); // V1.2 D5
        }
        $rows = Db::all('SELECT f.* FROM flag f LEFT JOIN `lead` l ON l.id = f.lead_id WHERE ' . implode(' AND ', $w) . ' ORDER BY f.created_at LIMIT 200', $p);
        $out = array_map([Views::class, 'flag'], $rows);
        if ($initialsOnly) {
            foreach ($out as &$f) {
                if ($f['lead'] !== null) {
                    $f['lead']['name'] = $f['lead']['initials'];
                }
            }
            unset($f);
        }
        return $out;
    }

    /** POST /api/flags/{id}/resolve {action, note?, version, at?} */
    public static function resolveFlag(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $action = $b['action'] ?? null;
        if (!is_string($action) || $action === '') {
            throw HttpError::validation(['action' => 'Which action?']);
        }
        $note = is_string($b['note'] ?? null) ? mb_substr(trim($b['note']), 0, 500) : null;
        $user = $ctx->user;
        return Db::tx(static function () use ($req, $b, $action, $note, $user, $ctx) {
            $f = Db::one('SELECT * FROM flag WHERE public_id = :p FOR UPDATE', ['p' => $req->param('id')]);
            if ($f === null) {
                throw HttpError::notFound('No such flag.');
            }
            if (!in_array($f['kind'], FlagActions::RECEPTION_KINDS, true) && !$ctx->can('flags.resolve_any')) {
                throw HttpError::forbidden('Only Hamza can close this one.');
            }
            if (($b['version'] ?? null) !== (int)$f['version']) {
                throw HttpError::conflict(Views::flag($f), 'Someone just updated this. Reload.');
            }
            if ($f['resolved_at'] !== null) {
                return ['flag' => Views::flag($f)];
            }
            $lead = $f['lead_id'] === null ? null : Leads::byId((int)$f['lead_id'], true);
            $now = Clock::now();
            $needLead = static function () use ($lead): array {
                if ($lead === null) {
                    throw HttpError::rule('not_allowed_now', 'This flag isn\'t about one person.');
                }
                return $lead;
            };
            // L1: actions that set up a call are refused while Stop is on for calls.
            if (in_array($action, ['ring_now', 'rebook', 'book_callback', 'try_again_7d'], true) && $lead !== null && Leads::stopOn($lead, 'call')) {
                throw HttpError::rule('stop_on', 'Stop is on.');
            }
            switch ($action) {
                case 'done':
                case 'keep':
                case 'send_anyway':
                    break;
                case 'ring_now':
                    $l = $needLead();
                    $lead = Leads::update($l, ['next_step_type' => $l['next_step_type'] === 'callback' ? 'callback' : 'ring', 'next_step_at' => Clock::db($now),
                        'next_step_user_id' => (int)$user['id'], 'next_step_source' => 'staff'], 'next_step', ['reason' => 'Ring now (from a flag)']);
                    break;
                case 'rebook':
                    $l = $needLead();
                    $at = Outcomes::parseAt($b['at'] ?? null, 'at');
                    $c = Callbacks::check($at, $user, $now);
                    if (!$c['ok']) {
                        throw HttpError::rule((string)$c['code'], (string)$c['reason']);
                    }
                    $lead = Leads::update($l, ['next_step_type' => 'callback', 'next_step_at' => Clock::db($at), 'next_step_user_id' => $c['assignee']['id'] ?? null,
                        'next_step_source' => 'staff', 'callback_booked_by' => (int)$user['id'], 'stage' => in_array($l['stage'], Leads::ACTIVE_STAGES, true) ? 'callback' : $l['stage']], 'next_step', ['reason' => 'Rebooked call-back']);
                    Activity::add((int)$lead['id'], 'next_step', ['meta' => ['next' => Views::nextStep($lead)['label'] ?? 'call-back', 'callback_at' => Clock::isoOf($at), 'assignee' => $c['assignee']['id'] ?? null]]);
                    break;
                case 'book_callback':
                    // Replies to check: accept Claude's suggested call-back time in one tap (§5.10).
                    $l = $needLead();
                    $sugg = Json::decode($f['suggested_action_json']) ?? [];
                    $at = Outcomes::parseAt($b['at'] ?? ($sugg['at'] ?? null), 'at');
                    $c = Callbacks::check($at, $user, $now);
                    if (!$c['ok']) {
                        throw HttpError::rule((string)$c['code'], (string)$c['reason']);
                    }
                    $lead = Leads::update($l, ['next_step_type' => 'callback', 'next_step_at' => Clock::db($at), 'next_step_band' => null, 'next_step_user_id' => $c['assignee']['id'] ?? null,
                        'next_step_source' => 'staff', 'callback_booked_by' => (int)$user['id'], 'stage' => in_array($l['stage'], Leads::ACTIVE_STAGES, true) ? 'callback' : $l['stage']],
                        'next_step', ['reason' => 'Call-back from a reply']);
                    Activity::add((int)$lead['id'], 'next_step', ['meta' => ['next' => Views::nextStep($lead)['label'] ?? 'call-back', 'callback_at' => Clock::isoOf($at), 'assignee' => $c['assignee']['id'] ?? null]]);
                    break;
                case 'ask_hamza':
                    $l = $needLead();
                    $text = Crypto::decrypt($f['text_enc']) ?? '';
                    Flags::raise('ask_hamza', ['lead_id' => (int)$l['id'], 'assignee' => 'owner', 'dedupe_key' => 'lead:' . $l['public_id'],
                        'text' => $user['name'] . ' asks about a reply: "' . mb_substr($note ?? $text, 0, 200) . '" · ' . Household::initials($l['name'])]);
                    break;
                case 'give_to_me':
                    $lead = Leads::update($needLead(), ['next_step_user_id' => (int)$user['id']], 'next_step', ['reason' => 'Given to ' . $user['name']]);
                    break;
                case 'try_again_7d':
                    $l = $needLead();
                    $at = Hours::at(Hours::addWorkingDays(Hours::date($now), 6), '10:00');
                    $lead = Leads::update($l, ['stage' => 'tocall', 'stage_entered_at' => Clock::db($now), 'attempts_since_reached' => 4, 'next_step_type' => 'ring',
                        'next_step_at' => Clock::db($at), 'next_step_band' => null, 'next_step_source' => 'staff'], 'stage_change', ['reason' => 'Try once more in 7 days']);
                    break;
                case 'email_only':
                    $lead = Leads::update($needLead(), ['preferred_channel' => 'email', 'next_step_type' => 'email', 'next_step_at' => Clock::db($now), 'next_step_source' => 'staff'], 'next_step', ['reason' => 'Email only']);
                    break;
                case 'not_going_ahead':
                    $l = $needLead();
                    $lead = Leads::update($l, ['stage' => 'lost', 'stage_entered_at' => Clock::db($now), 'lost_reason' => 'couldnt_reach', 'lost_at' => Clock::db($now),
                        'retention_review_at' => Clock::db($now->modify('+6 months'))] + Leads::clearedNextStep(), 'stage_change', ['reason' => "Not going ahead (couldn't reach)"]);
                    \KD\Domain\Outbox::cancelOpen($lead, null, 'not_needed');
                    break;
                case 'use_new':
                case 'keep_dentally':
                    if ($f['kind'] !== 'details_differ' || $f['person_id'] === null) {
                        throw HttpError::rule('not_allowed_now', 'Only for "Details differ from Dentally".');
                    }
                    $p = Db::one('SELECT * FROM person WHERE id = :id FOR UPDATE', ['id' => (int)$f['person_id']]);
                    $person = $p === null ? null : Household::hydrate($p); // names and DOB opened (M40)
                    $proposed = $p === null ? null : Details::proposal($p, (int)$f['lead_id']); // false: won't open (bound, R3)
                    if ($action === 'use_new' && $proposed === false) {
                        throw HttpError::rule('not_allowed_now', "The new details can't be read. Keep what Dentally has, then take the details again.");
                    }
                    if ($action === 'use_new' && is_array($proposed)) {
                        $fields = array_intersect_key($proposed, array_flip(['first_name', 'last_name', 'dob', 'address_line1', 'postcode']));
                        Details::write($lead, $person, $fields, (string)($proposed['source'] ?? 'staff_form'), (bool)($proposed['read_back'] ?? false),
                            isset($proposed['by']) ? Views::user((int)$proposed['by']) : $user, $now, 'details_use_new');
                    }
                    Db::update('person', ['proposed_enc' => null], 'id = :id', ['id' => (int)$f['person_id']]);
                    Audit::record('details_choice', 'person', (string)$p['public_id'], null, ['choice' => $action], ['lead_id' => (int)$f['lead_id'], 'person_id' => (int)$f['person_id']]);
                    break;
                case 'erase':
                    // Erasing is never a one-tap flag action: it needs the typed name and a re-auth on the person page.
                    throw HttpError::rule('not_allowed_now', 'Open their page › Export or erase to erase them (the owner types their name and enters the code).');
                default:
                    throw HttpError::validation(['action' => 'Not an action for this flag.']);
            }
            Flags::resolve((int)$f['id'], (string)$f['public_id'], $note ?? $action);
            if ($f['kind'] === 'ask_hamza' && $lead !== null && $note !== null && $note !== '') {
                Activity::add((int)$lead['id'], 'note', ['text' => $note, 'meta' => ['label' => $user['name'] . ' answered']]);
            }
            $fresh = Db::one('SELECT * FROM flag WHERE id = :id', ['id' => (int)$f['id']]);
            $out = ['flag' => Views::flag($fresh)];
            if ($lead !== null) {
                $out['lead'] = Views::leadRows([Leads::byId((int)$lead['id'])], (int)$user['id'])[0];
            }
            return $out;
        });
    }
}
