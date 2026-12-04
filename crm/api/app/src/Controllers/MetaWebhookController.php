<?php
declare(strict_types=1);

namespace KD\Controllers;

use KD\Auth\Ctx;
use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Request;
use KD\Core\Http\Response;
use KD\Core\Log;
use KD\Core\RateLimiter;
use KD\Meta\JobState;
use KD\Meta\Secrets;
use KD\Meta\Webhook;

/**
 * The public Meta webhook (CONTRACT §17.1, META_INTEGRATION §3.1). No session, CSRF or Origin: Meta sends
 * none, and the signature is the control. Literal paths only: anything else under /api/meta/webhook/ is a 404.
 */
final class MetaWebhookController
{
    public const VERIFY_LOG_LIMIT = 30;
    public const VERIFY_LOG_WINDOW = 600;

    /** GET /api/meta/webhook: the verification handshake. PHP turns "hub.mode" into "hub_mode". */
    public static function verify(Request $req, Ctx $ctx): Response
    {
        $q = $req->query;
        $mode = is_string($q['hub_mode'] ?? null) ? $q['hub_mode'] : '';
        $tok = is_string($q['hub_verify_token'] ?? null) ? $q['hub_verify_token'] : '';
        $ch = is_string($q['hub_challenge'] ?? null) ? $q['hub_challenge'] : '';
        $want = Secrets::get('verify_token');
        // Meta's challenge is always an integer; anything else is refused rather than echoed.
        if ($mode === 'subscribe' && $want !== null && $tok !== '' && hash_equals($want, $tok) && preg_match('/^\d{1,128}$/', $ch)) {
            JobState::set('webhook_verified', ['last_at' => Clock::now(), 'last_result' => 'ok']);
            return new Response(200, $ch, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
        }
        // A counter only (the query string is never logged), and capped like signature failures: at most 30
        // lines per IP per 10 minutes, and no more rate-limit writes after that, so nobody can fill the disk.
        $key = 'metaverify:' . $req->ip;
        $ts = Clock::now()->getTimestamp();
        $window = gmdate('Y-m-d H:i:s', $ts - ($ts % self::VERIFY_LOG_WINDOW));
        $hits = (int)(Db::val('SELECT hits FROM rate_limit WHERE rl_key = :k AND window_start = :w', ['k' => $key, 'w' => $window]) ?? 0);
        if ($hits < self::VERIFY_LOG_LIMIT) {
            RateLimiter::hit($key, self::VERIFY_LOG_LIMIT, self::VERIFY_LOG_WINDOW);
            Log::write('warn', 'meta_webhook_verify_refused', ['request_id' => $req->requestId]);
        }
        throw HttpError::forbidden('Verification failed.');
    }

    /** POST /api/meta/webhook: events for the main app. */
    public static function receive(Request $req, Ctx $ctx): Response
    {
        return Webhook::receive($req, 'main');
    }
}
