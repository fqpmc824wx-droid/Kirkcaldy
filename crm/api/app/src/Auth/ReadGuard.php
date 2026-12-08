<?php
declare(strict_types=1);

namespace KD\Auth;

use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\RateLimiter;
use KD\Domain\Flags;
use KD\Domain\Settings;

/**
 * Bulk-read limits (security hardening B8, V38/V37; CONTRACT M38).
 *
 * Staff: the routes marked 'reads' (People and the board, search, a person's page, Show on a DOB or address, the
 * "Hidden right now" list) count against two limits per STAFF MEMBER (not per session, so signing in again starts
 * nothing afresh):
 *  - requests: each costs 1, plus 1 for every 100 rows a list returns; over read_limit (default 600) in 10 minutes
 *    the person is paused with 429 rate_limited until the window ends;
 *  - different people shown (each row of a list carries a name and a phone): each person counts once an hour, however
 *    often the same screen re-reads itself. Over read_people_limit (default 600) different people in an hour, the
 *    person is paused until the hour ends; over read_people_day_alert (default 1,000) in a day the owner is told
 *    without pausing anyone. A whole working day (the board, People, Ring next, a few searches) stays well under both;
 *    paging through every sign-up does not. Opening one person's page, or Show on their DOB or address, counts that
 *    person too (singleRecord), so going through people one by one is caught like a list.
 * Either pause gives the owner one bulk_access flag for that staff member and window.
 *
 * Claude: GET /api/v1/leads/{id} answers only while a Dentally push or note for that person is waiting, and at most
 * api.lead_reads_per_day (default 300) times a day per token; over it, 429 and a bulk_access flag.
 */
final class ReadGuard
{
    public const WINDOW_SECONDS = 600;
    public const PEOPLE_WINDOW_SECONDS = 3600;
    public const DAY_SECONDS = 86400;

    public static function limit(): int
    {
        return max(50, (int)Settings::get('read_limit', 600));
    }

    public static function peopleLimit(): int
    {
        return max(20, (int)Settings::get('read_people_limit', 600));
    }

    public static function peopleDayAlert(): int
    {
        return max(20, (int)Settings::get('read_people_day_alert', 1000));
    }

    /** The bucket key: the staff member (any session), else the session. */
    public static function who(Ctx $ctx): ?string
    {
        $uid = (int)($ctx->user['id'] ?? 0);
        if ($uid > 0) {
            return 'u' . $uid;
        }
        $sid = (int)($ctx->session['id'] ?? 0);
        return $sid > 0 ? 's' . $sid : null;
    }

    /** Before the handler: one unit for the request. Throws 429 while the person is paused. */
    public static function before(Ctx $ctx): void
    {
        $who = self::who($ctx);
        if ($who === null) {
            return;
        }
        $people = self::current('people:' . $who, self::PEOPLE_WINDOW_SECONDS);
        if ($people > self::peopleLimit()) {
            self::refuse($ctx, $who, 'people', $people, self::retryIn(self::PEOPLE_WINDOW_SECONDS));
        }
        self::spend($ctx, $who, 1);
    }

    /**
     * After the handler, before the reply is sent: the rows a list carries (1 more unit per 100) and the different
     * people in it. Throws 429 when this reply takes the person over a limit (the reply is then not sent).
     * @param array<mixed> $out the handler's reply
     */
    public static function after(Ctx $ctx, array $out, ?string $single = null): void
    {
        $who = self::who($ctx);
        if ($who === null) {
            return;
        }
        $ids = self::peopleIn($out);
        if ($single !== null && !in_array($single, $ids, true)) {
            $ids[] = $single;
        }
        $w = intdiv(count($ids), 100);
        if ($w > 0) {
            self::spend($ctx, $who, $w);
        }
        if ($ids === []) {
            return;
        }
        $hour = self::seen($who, 'h', $ids, self::PEOPLE_WINDOW_SECONDS);
        $day = self::seen($who, 'd', $ids, self::DAY_SECONDS);
        if ($day > 0) {
            [, $dayHits] = RateLimiter::hit('people_day:' . $who, PHP_INT_MAX, self::DAY_SECONDS, $day);
            if ($dayHits > self::peopleDayAlert()) {
                self::alertDay($ctx, $who, $dayHits);
            }
        }
        if ($hour > 0) {
            [, $hits, $retry] = RateLimiter::hit('people:' . $who, PHP_INT_MAX, self::PEOPLE_WINDOW_SECONDS, $hour);
            if ($hits > self::peopleLimit()) {
                self::refuse($ctx, $who, 'people', $hits, $retry);
            }
        }
    }

    /**
     * The lead a single-record read is about ('reads' => 'lead': GET /api/leads/{id}; 'reads' => 'person': Show on a
     * DOB or address, POST /api/persons/{id}/reveal, counted as that person's lead), so that opening people one at a
     * time spends the same "different people" budget as listing them. Null for a list route (true) or an id that
     * matches nothing (the handler has already answered 404 then).
     */
    public static function singleRecord(mixed $kind, \KD\Core\Http\Request $req): ?string
    {
        if ($kind !== 'lead' && $kind !== 'person') {
            return null;
        }
        $id = $req->params['id'] ?? null;
        if (!is_string($id) || !preg_match('/^[0-9A-Z]{26}$/', $id)) {
            return null;
        }
        if ($kind === 'lead') {
            return $id;
        }
        $lead = Db::val('SELECT l.public_id FROM person p JOIN `lead` l ON l.id = p.lead_id WHERE p.public_id = :p', ['p' => $id]);
        return $lead === null ? null : (string)$lead;
    }

    /**
     * The public ids of the people a list reply shows: rows (or rows[].lead), the board's lane cards. A single
     * person's page or Show is added by after() from singleRecord(). @param array<mixed> $out @return list<string>
     */
    public static function peopleIn(array $out): array
    {
        $ids = [];
        $add = static function (mixed $row) use (&$ids): void {
            if (is_array($row) && isset($row['lead']) && is_array($row['lead'])) {
                $row = $row['lead'];
            }
            if (is_array($row) && isset($row['id']) && is_string($row['id'])) {
                $ids[$row['id']] = true;
            }
        };
        foreach ((array)($out['rows'] ?? []) as $r) {
            $add($r);
        }
        // POST /api/duplicate-check (V1.2 B2): each match names a person (name, source, sign-up date), so it counts too.
        foreach ((array)($out['matches'] ?? []) as $r) {
            $add($r);
        }
        foreach ((array)($out['lanes'] ?? []) as $lane) {
            foreach ((array)(is_array($lane) ? ($lane['cards'] ?? []) : []) as $c) {
                $add($c);
            }
        }
        return array_map('strval', array_keys($ids));
    }

    /**
     * Mark these people as seen by $who in the current window; returns how many were not seen yet. One row per
     * person and window in rate_limit (purged after a day). @param list<string> $ids
     */
    private static function seen(string $who, string $tag, array $ids, int $window): int
    {
        $ts = Clock::now()->getTimestamp();
        $w = gmdate('Y-m-d H:i:s', $ts - ($ts % $window));
        $n = 0;
        foreach (array_chunk($ids, 200) as $chunk) {
            $vals = [];
            $p = ['w' => $w];
            foreach ($chunk as $i => $id) {
                $vals[] = "(:k$i, :w, 1)";
                $p["k$i"] = substr("seen:$tag:$who:$id", 0, 190);
            }
            $n += Db::exec('INSERT IGNORE INTO rate_limit (rl_key, window_start, hits) VALUES ' . implode(', ', $vals), $p);
        }
        return $n;
    }

    private static function current(string $key, int $window): int
    {
        $ts = Clock::now()->getTimestamp();
        return (int)(Db::val('SELECT hits FROM rate_limit WHERE rl_key = :k AND window_start = :w', ['k' => $key, 'w' => gmdate('Y-m-d H:i:s', $ts - ($ts % $window))]) ?? 0);
    }

    private static function retryIn(int $window): int
    {
        $ts = Clock::now()->getTimestamp();
        return $window - ($ts % $window);
    }

    private static function spend(Ctx $ctx, string $who, int $weight): void
    {
        [$ok, $hits, $retry] = RateLimiter::hit('reads:' . $who, self::limit(), self::WINDOW_SECONDS, $weight);
        if (!$ok) {
            self::refuse($ctx, $who, 'requests', $hits, $retry);
        }
    }

    /** One owner flag per staff member and window, then 429. @return never */
    private static function refuse(Ctx $ctx, string $who, string $what, int $hits, int $retry): void
    {
        $u = $ctx->user ?? [];
        $ts = Clock::now()->getTimestamp();
        $window = $what === 'people' ? self::PEOPLE_WINDOW_SECONDS : self::WINDOW_SECONDS;
        $text = $what === 'people'
            ? ($u['name'] ?? 'Someone') . ' was shown over ' . self::peopleLimit() . ' different people in an hour, so Lead Desk paused them until the hour ends.'
            : ($u['name'] ?? 'Someone') . ' opened over ' . self::limit() . ' records in 10 minutes, so Lead Desk paused them for a few minutes.';
        $f = Flags::alert('bulk_access', $what . ':' . $who . ':' . ($ts - ($ts % $window)), $text . ' Not expected? Team & logins › Devices.',
            ['user_id' => isset($u['id']) ? (int)$u['id'] : null]);
        if ($f !== null && $f['created']) {
            Audit::record('bulk_access', 'user', $u['public_id'] ?? null, null, ['session' => (string)($ctx->session['id'] ?? ''), 'count' => $hits, 'scope' => $what === 'people' ? 'people' : 'session']);
        }
        throw new HttpError(429, 'rate_limited', 'You\'ve opened a lot of records in a short time, so Lead Desk has paused for a moment. Wait ' . max(1, (int)ceil($retry / 60)) . ' minutes, then carry on.',
            ['retry_after' => $retry], ['Retry-After' => (string)$retry]);
    }

    /** Over the day's alert: the owner is told once a day; nobody is paused. */
    private static function alertDay(Ctx $ctx, string $who, int $hits): void
    {
        $u = $ctx->user ?? [];
        $f = Flags::alert('bulk_access', 'day:' . $who . ':' . Clock::london(Clock::now())->format('Y-m-d'), ($u['name'] ?? 'Someone') . ' has been shown over '
            . self::peopleDayAlert() . ' different people today. Not expected? Team & logins › Devices.', ['user_id' => isset($u['id']) ? (int)$u['id'] : null]);
        if ($f !== null && $f['created']) {
            Audit::record('bulk_access', 'user', $u['public_id'] ?? null, null, ['count' => $hits, 'scope' => 'day']);
        }
    }

    /** Claude's daily cap on reading one person's details (12.2.5). */
    public static function claudeLeadRead(array $token): void
    {
        $cap = max(10, (int)Config::get('api.lead_reads_per_day', 300));
        [$ok, $hits, $retry] = RateLimiter::hit('lead_reads:' . (int)$token['id'], $cap, 86400);
        if ($ok) {
            return;
        }
        $f = Flags::alert('bulk_access', 'token:' . $token['public_id'] . ':' . Clock::london(Clock::now())->format('Y-m-d'), 'API token "' . $token['name']
            . "\" read over $cap people's details today and was stopped until tomorrow. Not expected? Settings › Claude & API.");
        if ($f !== null && $f['created']) {
            Audit::record('bulk_access', 'api_token', (string)$token['public_id'], null, ['count' => $hits, 'scope' => 'token']);
        }
        throw new HttpError(429, 'rate_limited', "Daily limit: $cap person reads.", ['retry_after' => $retry], ['Retry-After' => (string)$retry]);
    }
}
