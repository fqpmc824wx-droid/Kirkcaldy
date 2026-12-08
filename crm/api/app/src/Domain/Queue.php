<?php
declare(strict_types=1);

namespace KD\Domain;

use DateTimeImmutable;
use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Http\HttpError;

/**
 * Ring next (§5.1.1–§5.1.3).
 *
 * Eligible = active stage, no Stop on calls, a usable number, not locked by someone
 * else, inside the calling window, not Sunday (unless a rostered call-back), due,
 * < 2 tries today, < 5 tries since reached, not skipped, no open Ask Hamza (unless the
 * viewer is the owner), outside the 3-hour cool-off (call-backs exempt), a live record.
 *
 * Order, first tier with anyone wins:
 *   T1 call-backs due (from −10 min; late ones stay on top)      earliest first
 *   T2 fresh sign-ups inside the R2 window, nobody has rung yet newest first
 *   T4 follow-ups due: never reached → current band untried → more people missing → oldest sign-up
 * (T3 replies-to-ring and T5 the family WhatsApp round are week 1.)
 */
final class Queue
{
    /** Calls screen tabs (redesign, Dec 2026): grouped by what the person still needs, never by day. */
    public const CATEGORIES = ['all', 'dob', 'address', 'family', 'anyone_else', 'never_asked'];

    public const HIDDEN_REASONS = ['cooloff', 'stop', 'locked', 'tries_today', 'skip', 'ask_hamza', 'not_reached', 'wrong_number', 'finish_these'];

    /**
     * Evaluate every live lead in an active stage for a viewer.
     * @param array<string,mixed> $viewer the `user` row
     * `rows` are the claimable people in queue order; `locked` are people who would be in it but are on
     * someone else's call (shown with the lock pill, never claimed; also listed in `hidden`).
     * @return array{rows:list<array>, hidden:list<array>, locked:list<array>, closed_reason:?string, persons:array}
     */
    public static function build(array $viewer, ?DateTimeImmutable $now = null): array
    {
        $now ??= Clock::now();
        $leads = Names::leads(Db::all(
            "SELECT * FROM `lead` WHERE stage IN ('new','awaiting','tocall','callback')
               AND is_practice = 0 AND merged_into_id IS NULL AND erased_at IS NULL"
        ));
        $persons = Household::persons(array_map(static fn($l) => (int)$l['id'], $leads));
        $askHamza = array_flip(array_map('intval', array_column(Db::all("SELECT DISTINCT lead_id FROM flag WHERE kind = 'ask_hamza' AND resolved_at IS NULL AND lead_id IS NOT NULL"), 'lead_id')));
        // Today's dials with no outcome yet (open, or waiting in Finish these): they count as tries (L4).
        $dials = [];
        foreach (Db::all("SELECT lead_id, status, started_at FROM dial WHERE status IN ('open','no_outcome') AND started_at >= :f AND started_at < :t ORDER BY started_at",
            ['f' => Clock::db(Hours::startOfDay($now)), 't' => Clock::db(Hours::endOfDay($now))]) as $d) {
            $k = (int)$d['lead_id'];
            $dials[$k] ??= ['count' => 0, 'unlogged_at' => null];
            $dials[$k]['count']++;
            if ($d['status'] === 'no_outcome') {
                $dials[$k]['unlogged_at'] = $d['started_at'];
            }
        }
        // L5 per number, not per lead: another sign-up with the same mobile (a possible duplicate) that was just
        // contacted keeps this one in the cool-off too, so nobody is rung twice in a morning.
        $byNumber = [];
        $h = max(3, (int)Settings::get('cooloff_hours', 3));
        foreach (Db::all('SELECT phone_hmac, last_contact_at, last_contact_by FROM `lead` WHERE phone_hmac IS NOT NULL AND last_contact_at > :s AND erased_at IS NULL',
            ['s' => Clock::db($now->modify("-$h hours"))]) as $r) {
            $k = bin2hex((string)$r['phone_hmac']);
            if (!isset($byNumber[$k]) || $r['last_contact_at'] > $byNumber[$k]['last_contact_at']) {
                $byNumber[$k] = $r;
            }
        }
        $ctx = [
            'by_number' => $byNumber,
            'dials' => $dials,
            'viewer_id' => (int)$viewer['id'],
            'owner' => ($viewer['role'] ?? '') === 'owner',
            'ask_hamza' => $askHamza,
            'sunday' => Hours::noFollowUps($now),
            'staffed' => Shifts::staffedAt($now),
            'band' => Hours::band($now),
            'shift_start' => self::firstShiftStart($now),
        ];
        $rows = [];
        $hidden = [];
        $locked = [];
        foreach ($leads as $l) {
            $e = self::evaluate($l, $persons[(int)$l['id']] ?? [], $now, $ctx);
            if ($e === null) {
                continue;
            }
            if ($e['hidden'] !== null) {
                $hidden[] = ['lead' => $l, 'reason' => $e['hidden'], 'text' => $e['text'], 'back_at' => $e['back_at']];
                if (($e['locked'] ?? false) === true) {
                    $locked[] = $e + ['lead' => $l];
                }
            } else {
                $rows[] = $e + ['lead' => $l];
            }
        }
        usort($rows, static fn($a, $b) => $a['sort'] <=> $b['sort']);
        usort($locked, static fn($a, $b) => $a['sort'] <=> $b['sort']);
        $closed = null;
        if (!CallingWindow::isOpen($now)) {
            $closed = 'outside_window';
        } elseif ($ctx['sunday'] && $rows === []) {
            $closed = 'sunday';
        }
        return ['rows' => $rows, 'hidden' => $hidden, 'locked' => $locked, 'closed_reason' => $closed, 'persons' => $persons];
    }

    /**
     * @return array{tier:string, why:array, sort:array, hidden:?string, text:?string, back_at:?string}|null null = not due / not in the queue at all
     */
    public static function evaluate(array $l, array $persons, DateTimeImmutable $now, array $ctx): ?array
    {
        if (!in_array($l['stage'], Leads::ACTIVE_STAGES, true) || !Leads::isLive($l)) {
            return null;
        }
        if (Hold::on($l)) {
            return null; // "Hold – don't call" (V1.2 B9): never in Calls, claim-next or the counts until it is taken off
        }
        $at = Clock::fromDb($l['next_step_at']);
        $type = (string)$l['next_step_type'];
        $isCallback = $type === 'callback' && $at !== null;
        if ($isCallback) {
            if (!Callbacks::inQueueWindow($at, $now)) {
                return null;
            }
            // Call-backs go only to the person they're assigned to, or to anyone on shift (§5.1.2).
            if ($l['next_step_user_id'] !== null && (int)$l['next_step_user_id'] !== $ctx['viewer_id']) {
                return null;
            }
        } elseif (!in_array($type, ['ring', 'check_reply'], true) || $at === null || $at > $now) {
            return null;
        }
        if ($ctx['sunday'] && !($isCallback && $ctx['staffed'])) {
            return null; // no follow-ups on Sundays (D23)
        }
        $hide = static fn(string $r, string $t, ?DateTimeImmutable $back = null) => ['tier' => '', 'why' => [], 'sort' => [], 'hidden' => $r, 'text' => $t, 'back_at' => Clock::isoOf($back)];

        if (Leads::stopOn($l, 'call')) {
            return $hide('stop', 'Stop is on');
        }
        if (!Leads::mainCallable($l) && !Leads::altCallable($l)) {
            return $hide('wrong_number', $l['phone_status'] === 'wrong' ? 'Wrong number' : 'No number we can ring');
        }
        // On someone else's call: hidden with reason "locked" (that reason wins over the ones below), and
        // when nothing else hides them they keep their tier too, so the queue pane can draw them in place
        // with the charcoal "Amy is on this call" pill (§4.4.1: "Locked rows show a charcoal pill … and are
        // skipped"). build() returns those in `locked`, never in the claimable `rows`.
        $lockHide = null;
        if (Leads::lockedByOther($l, $ctx['viewer_id'], $now)) {
            $who = Views::user((int)$l['lock_user_id'])['name'] ?? 'Someone';
            $lockHide = $hide('locked', "On $who's call", Clock::fromDb($l['lock_expires_at']));
        }
        $dials = $ctx['dials'][(int)$l['id']] ?? (array_key_exists('dials', $ctx) ? ['count' => 0, 'unlogged_at' => null] : null);
        if ($dials === null) {
            $dials = ['count' => Leads::dialsToday($l, $now), 'unlogged_at' => Db::val("SELECT MAX(started_at) FROM dial WHERE lead_id = :l AND status = 'no_outcome' AND started_at >= :f",
                ['l' => (int)$l['id'], 'f' => Clock::db($now->modify('-3 hours'))])];
        }
        if (Leads::attemptsToday($l, $now) + $dials['count'] >= 2 && !$isCallback) {
            return $lockHide ?? $hide('tries_today', 'Already tried twice today', Hours::at(Hours::nextWorkingDay(Hours::date($now)), CallingWindow::bounds()[0]));
        }
        // Rung, but the outcome isn't logged yet (Finish these): not back in the shared queue until it is,
        // or 3 hours after the call (the cool-off it would have started).
        $unlogged = Clock::fromDb($dials['unlogged_at']);
        if ($unlogged !== null && $unlogged->modify('+3 hours') > $now && !$isCallback) {
            return $lockHide ?? $hide('finish_these', 'Rang at ' . Hours::hm($unlogged) . ', outcome not logged', $unlogged->modify('+3 hours'));
        }
        if ((int)$l['attempts_since_reached'] >= 5) {
            return $lockHide ?? $hide('not_reached', '5 tries, no answer: Hamza decides');
        }
        $skip = Clock::fromDb($l['skip_until']);
        if ($skip !== null && $skip > $now) {
            return $lockHide ?? $hide('skip', 'Skipped · back at ' . Hours::hm($skip), $skip);
        }
        if (isset($ctx['ask_hamza'][(int)$l['id']]) && !$ctx['owner']) {
            return $lockHide ?? $hide('ask_hamza', 'Waiting for Hamza');
        }
        $other = $l['phone_hmac'] !== null ? ($ctx['by_number'][bin2hex((string)$l['phone_hmac'])] ?? null) : null;
        if ($other !== null && ($l['last_contact_at'] === null || $other['last_contact_at'] > $l['last_contact_at'])) {
            $l = ['last_contact_at' => $other['last_contact_at'], 'last_contact_by' => $other['last_contact_by']] + $l;
        }
        $cool = Leads::cooloffUntil($l, $now);
        if ($cool !== null && !$isCallback) {
            $by = Views::actorFromTag($l['last_contact_by'])['name'];
            $ago = Hours::ago(Clock::fromDb($l['last_contact_at']), $now);
            return $lockHide ?? $hide('cooloff', "Contacted by $by $ago · back at " . Hours::hm($cool), $cool);
        }
        $row = self::tierRow($l, $persons, $now, $ctx, $isCallback, $at);
        if ($lockHide !== null) {
            $row = ['hidden' => 'locked', 'text' => $lockHide['text'], 'back_at' => $lockHide['back_at'], 'locked' => true] + $row;
        }
        return $row;
    }

    /** The tier, why-now line and sort key of a person who is due and not hidden by a rule. */
    private static function tierRow(array $l, array $persons, DateTimeImmutable $now, array $ctx, bool $isCallback, ?DateTimeImmutable $at): array
    {
        $first = (string)$l['first_name'];
        if ($isCallback) {
            $st = Callbacks::status($at, $now);
            $late = in_array($st, ['late', 'missed'], true);
            $mins = intdiv($now->getTimestamp() - $at->getTimestamp(), 60);
            $text = $late ? ($mins < 90 ? "Call-back $mins min late" : 'Call-back missed, was ' . Hours::dayTime($at, $now)) : "Call-back $first asked for, " . Hours::hm($at);
            $said = $late ? null : FreeText::get($l, 'callback_said');
            if ($said) {
                $text .= ' · "' . $said . '"';
            }
            return ['tier' => 'T1', 'why' => ['tier' => 'T1', 'text' => $text, 'late' => $late], 'sort' => [1, $at->getTimestamp(), 0, 0], 'hidden' => null, 'text' => null, 'back_at' => null];
        }
        $hold = Clock::fromDb($l['fresh_until'] ?? null) ?? Clock::fromDb($l['text_hold_until']); // D24: the fresh window (R2)
        $signed = Clock::fromDb($l['signed_up_at']);
        if ($hold !== null && $hold > $now && $l['first_human_contact_at'] === null) {
            $today = Hours::date($now);
            $shiftStart = $ctx['shift_start'] ?? null;
            $text = $shiftStart !== null && $signed < $shiftStart && Hours::date($signed) === $today
                ? 'Signed up before the shift, ' . Hours::hm($signed)
                : 'Signed up ' . Hours::ago($signed, $now);
            return ['tier' => 'T2', 'why' => ['tier' => 'T2', 'text' => $text, 'late' => false], 'sort' => [2, -$signed->getTimestamp(), 0, 0], 'hidden' => null, 'text' => null, 'back_at' => null];
        }
        $neverReached = $l['reached_at'] === null && $l['first_human_contact_at'] === null;
        $tried = $l['bands_tried'] === '' || $l['bands_tried'] === null ? [] : explode(',', (string)$l['bands_tried']);
        $bandUntried = $ctx['band'] !== null && !in_array($ctx['band'], $tried, true);
        $missing = Household::missingCount($l, $persons);
        $size = Household::size($l, $persons);
        if ($neverReached && (int)$l['attempts_since_reached'] === 0) {
            $text = $l['first_email_sent_at'] !== null && in_array($l['stage'], ['awaiting', 'tocall'], true)
                ? 'No reply since ' . Hours::dayInline(Clock::fromDb($l['first_email_sent_at']), $now)
                : 'Signed up ' . Hours::dayInline($signed, $now) . ', not rung yet';
        } elseif ($bandUntried && (int)$l['attempts_since_reached'] > 0) {
            $text = ucfirst(Hours::BAND_WORD[$ctx['band']]) . ' not tried yet';
        } elseif ($size > 1 && $missing > 1) {
            $text = "$missing of $size people still missing";
        } elseif ($l['last_contact_at'] !== null) {
            $text = 'No reply since ' . Hours::dayInline(Clock::fromDb($l['last_contact_at']), $now);
        } else {
            $text = 'Follow-up due';
        }
        return [
            'tier' => 'T4',
            'why' => ['tier' => 'T4', 'text' => $text, 'late' => false],
            'sort' => [4, $neverReached ? 0 : 1, $bandUntried ? 0 : 1, -$missing, $signed->getTimestamp()],
            'hidden' => null, 'text' => null, 'back_at' => null,
        ];
    }

    /**
     * Does a queue row's person fall in a Calls tab? One tab per person (Hamza, 7 Dec): the first thing they are
     * missing, in the order date of birth, address, family names, anyone else, never asked. So the tab counts add
     * up to All (bar people due for another reason, who are in All only) and nobody is rung twice from two tabs.
     */
    public static function inCategory(string $category, array $lead, array $persons): bool
    {
        if ($category === 'all') {
            return true;
        }
        foreach (array_slice(self::CATEGORIES, 1) as $c) {
            if (self::needsCategory($c, $lead, $persons)) {
                return $c === $category;
            }
        }
        return false;
    }

    /** The raw test behind each tab (a person can match several; inCategory keeps the first). */
    private static function needsCategory(string $category, array $lead, array $persons): bool
    {
        return match ($category) {
            'dob' => Lists::missingDob($persons),
            'address' => Lists::addressToFix($lead, $persons),
            'family' => Lists::familyToGet($lead, $persons),
            'anyone_else' => Lists::anyoneElse($lead, $persons),
            'never_asked' => Lists::neverAskedFamily($lead, $persons),
            default => true,
        };
    }

    /**
     * Counts per Calls tab over the claimable rows of build().
     * @param list<array> $rows
     * @param array<int,list<array>> $persons
     * @return array<string,int> every key of CATEGORIES
     */
    public static function categoryCounts(array $rows, array $persons): array
    {
        $out = array_fill_keys(self::CATEGORIES, 0);
        foreach ($rows as $r) {
            $p = $persons[(int)$r['lead']['id']] ?? [];
            foreach (self::CATEGORIES as $c) {
                if (self::inCategory($c, $r['lead'], $p)) {
                    $out[$c]++;
                }
            }
        }
        return $out;
    }

    /** Keep only the rows in a Calls tab. @param list<array> $rows @return list<array> */
    public static function filterCategory(array $rows, array $persons, string $category): array
    {
        if ($category === 'all') {
            return $rows;
        }
        return array_values(array_filter($rows, static fn($r) => self::inCategory($category, $r['lead'], $persons[(int)$r['lead']['id']] ?? [])));
    }

    /**
     * The sort and filters a caller picked (Find): keep the rows that pass, in the order asked for. "Best order" keeps
     * the server's own order (the rows as build() sorted them).
     * @param list<array> $rows
     * @return list<array>
     */
    public static function find(array $rows, array $persons, array $find, DateTimeImmutable $now): array
    {
        $rows = array_values(array_filter($rows, static fn($r) => Find::keep($r['lead'], $find, $now)));
        Find::sort($rows, $find['sort'], $persons, $now, static fn($r) => $r['lead']);
        return $rows;
    }

    public static function firstShiftStart(DateTimeImmutable $now): ?DateTimeImmutable
    {
        $today = Hours::date($now);
        $first = null;
        foreach (Shifts::onDate($today) as $s) {
            $st = Hours::at($today, substr((string)$s['start_time'], 0, 5));
            $first = $first === null || $st < $first ? $st : $first;
        }
        return $first;
    }

    /**
     * POST /api/queue/claim. The atomic conditional UPDATE of §5.1.1: two people pressing at
     * the same moment always get different people. Back-quoted `lead`, time bound from Clock.
     * Returns [lead row, why_now, position, total] or null when nobody is left.
     */
    public static function claimNext(array $viewer, int $sessionId, string $category = 'all', ?array $find = null): ?array
    {
        $now = Clock::now();
        $q = self::build($viewer, $now);
        $rows = self::filterCategory($q['rows'], $q['persons'], $category);
        if ($find !== null) {
            $rows = self::find($rows, $q['persons'], $find, $now);
        }
        $total = count($rows);
        foreach ($rows as $i => $r) {
            $token = self::tryLock((int)$r['lead']['id'], (int)$viewer['id'], $sessionId, $now);
            if ($token !== null) {
                return ['lead' => Leads::byId((int)$r['lead']['id']), 'why' => $r['why'], 'position' => $i + 1, 'total' => $total, 'token' => $token];
            }
        }
        return null;
    }

    /** One conditional UPDATE; returns the lock token, or null if someone else holds it. */
    public static function tryLock(int $leadId, int $userId, int $sessionId, DateTimeImmutable $now, bool $practice = false): ?string
    {
        $token = bin2hex(random_bytes(16));
        $exp = $now->modify('+' . (int)Settings::get('lock_minutes', 3) . ' minutes');
        $n = Db::exec(
            'UPDATE `lead` SET lock_user_id = :me, lock_session_id = :s, lock_token = :t, lock_expires_at = :exp, lock_since = :now, version = version + 1
              WHERE id = :id AND stop_all = 0 AND stop_call = 0' . ($practice ? '' : ' AND is_practice = 0') . '
                AND (lock_expires_at IS NULL OR lock_expires_at < :now OR lock_user_id = :me)',
            ['me' => $userId, 's' => $sessionId, 't' => $token, 'exp' => Clock::db($exp), 'now' => Clock::db($now), 'id' => $leadId]
        );
        if ($n !== 1) {
            return null;
        }
        // She works one person at a time: let go of any other lock she holds without an open dial.
        Db::exec(
            "UPDATE `lead` SET lock_user_id = NULL, lock_session_id = NULL, lock_token = NULL, lock_expires_at = NULL, lock_since = NULL
              WHERE lock_user_id = :me AND id <> :id
                AND NOT EXISTS (SELECT 1 FROM dial d WHERE d.lead_id = `lead`.id AND d.user_id = :me AND d.status = 'open')",
            ['me' => $userId, 'id' => $leadId]
        );
        $pub = (string)Db::val('SELECT public_id FROM `lead` WHERE id = :id', ['id' => $leadId]);
        Audit::record('lock_claim', 'lead', $pub, null, ['lock_expires_at' => Clock::db($exp)], ['lead_id' => $leadId]);
        return $token;
    }

    /** "Everyone due today has been rung. Next call-back: 17:30, Callum Rennie." */
    public static function emptyText(array $viewer, ?DateTimeImmutable $now = null): string
    {
        $now ??= Clock::now();
        if (Hours::noFollowUps($now)) {
            return 'No follow-ups on Sundays.';
        }
        $next = Names::leadOrNull(Db::one(
            'SELECT ' . Names::leadCols() . ", next_step_at FROM `lead` WHERE next_step_type = 'callback' AND next_step_at > :now AND next_step_at < :end
               AND stage IN ('new','awaiting','tocall','callback') AND is_practice = 0 AND merged_into_id IS NULL AND erased_at IS NULL
               AND stop_all = 0 AND stop_call = 0" . Hold::notHeldSql() . " ORDER BY next_step_at LIMIT 1",
            ['now' => Clock::db($now), 'end' => Clock::db(Hours::endOfDay($now))]
        ));
        if ($next !== null) {
            return 'Everyone due today has been rung. Next call-back: ' . Hours::hm(Clock::fromDb($next['next_step_at'])) . ', ' . $next['name'] . '.';
        }
        return 'Nobody to ring. Try the Family names list on WhatsApp.';
    }

    /** Today's closed-window copy: "Calls open at 08:00. First up: 2 call-backs at 09:30." */
    public static function closedText(?DateTimeImmutable $now = null): ?string
    {
        $now ??= Clock::now();
        if (CallingWindow::isOpen($now)) {
            return null;
        }
        $st = CallingWindow::status($now);
        $opens = Clock::parseIso((string)$st['opens_at']);
        $text = 'Calls open at ' . $st['start'] . '.';
        $rows = Db::all(
            "SELECT next_step_at FROM `lead` WHERE next_step_type = 'callback' AND next_step_at >= :o AND next_step_at < :e
               AND stage IN ('new','awaiting','tocall','callback') AND is_practice = 0 AND erased_at IS NULL AND stop_all = 0 AND stop_call = 0" . Hold::notHeldSql() . "
             ORDER BY next_step_at",
            ['o' => Clock::db($opens), 'e' => Clock::db(Hours::endOfDay($opens))]
        );
        if ($rows !== []) {
            $first = $rows[0]['next_step_at'];
            $n = count(array_filter($rows, static fn($r) => $r['next_step_at'] === $first));
            $text .= ' First up: ' . ($n === 1 ? '1 call-back' : "$n call-backs") . ' at ' . Hours::hm(Clock::fromDb($first)) . '.';
        }
        return $text;
    }

    /** Lock check for a write that needs the caller to hold (or be able to hold) the lock. */
    public static function assertNotLockedByOther(array $lead, int $userId): void
    {
        if (Leads::lockedByOther($lead, $userId)) {
            throw Leads::lockHeldError($lead);
        }
    }

    /** POST /api/locks/{id}/renew — background heartbeat (not audited: it runs every 30 s). */
    public static function renew(array $lead, int $userId, string $token): string
    {
        $now = Clock::now();
        $exp = Clock::fromDb($lead['lock_expires_at']);
        if ($lead['lock_token'] === null || !hash_equals((string)$lead['lock_token'], $token) || (int)$lead['lock_user_id'] !== $userId || $exp === null || $exp < $now) {
            if ($lead['lock_user_id'] !== null && $exp !== null && $exp > $now) {
                throw Leads::lockHeldError($lead);
            }
            throw new HttpError(409, 'lock_held', 'The lock has gone. Open the person again.', ['held_by' => null, 'since' => null]);
        }
        $new = max($exp, $now->modify('+' . (int)Settings::get('lock_minutes', 3) . ' minutes'));
        Db::exec('UPDATE `lead` SET lock_expires_at = :e WHERE id = :id AND lock_token = :t', ['e' => Clock::db($new), 'id' => (int)$lead['id'], 't' => $token]);
        return Clock::isoOf($new);
    }
}
