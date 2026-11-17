<?php
declare(strict_types=1);

namespace KD\Auth;

use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Http\HttpError;
use KD\Core\RateLimiter;
use KD\Domain\Flags;
use KD\Domain\Settings;

/**
 * Bulk-read limits (security hardening B8, V38/V37; CONTRACT M38).
 *
 * Staff sessions: the routes marked 'reads' (People and the board, search, a person's page, Show on a DOB or address)
 * share one bucket per session: each request costs 1, plus 1 for every 100 rows a list returns. Over
 * read_limit (default 600) in 10 minutes the session is paused with 429 rate_limited until the window ends, and the
 * owner gets one bulk_access flag for it. Normal work (a person's page polls twice a minute; People with 1,500 people
 * costs 16) stays far below; a script copying the records does not.
 *
 * Claude: GET /api/v1/leads/{id} answers only while a Dentally push or note for that person is waiting, and at most
 * api.lead_reads_per_day (default 300) times a day per token; over it, 429 and a bulk_access flag.
 */
final class ReadGuard
{
    public const WINDOW_SECONDS = 600;

    public static function limit(): int
    {
        return max(50, (int)Settings::get('read_limit', 600));
    }

    /** Before the handler: one unit for the request. Throws 429 when the session is over. */
    public static function before(Ctx $ctx): void
    {
        self::spend($ctx, 1);
    }

    /** After the handler: the rows a list sent back (1 per 100). Never throws: the reply already exists. */
    public static function after(Ctx $ctx, int $rows): void
    {
        $w = intdiv($rows, 100);
        if ($w > 0) {
            try {
                self::spend($ctx, $w);
            } catch (HttpError) {
                // counted; the next request is refused
            }
        }
    }

    private static function spend(Ctx $ctx, int $weight): void
    {
        $sid = (int)($ctx->session['id'] ?? 0);
        if ($sid === 0) {
            return;
        }
        $limit = self::limit();
        [$ok, $hits, $retry] = RateLimiter::hit('reads:' . $sid, $limit, self::WINDOW_SECONDS, $weight);
        if ($ok) {
            return;
        }
        $u = $ctx->user ?? [];
        $f = Flags::alert('bulk_access', 'session:' . $sid, ($u['name'] ?? 'Someone') . ' opened over ' . $limit
            . ' records in 10 minutes, so their session was paused. Not expected? Team & logins › Devices.', ['user_id' => isset($u['id']) ? (int)$u['id'] : null]);
        if ($f !== null && $f['created']) {
            Audit::record('bulk_access', 'user', $u['public_id'] ?? null, null, ['session' => (string)$sid, 'count' => $hits, 'scope' => 'session']);
        }
        throw new HttpError(429, 'rate_limited', 'You\'ve opened a lot of records in a few minutes, so Lead Desk has paused for a moment. Wait ' . max(1, (int)ceil($retry / 60)) . ' minutes, then carry on.',
            ['retry_after' => $retry], ['Retry-After' => (string)$retry]);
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
