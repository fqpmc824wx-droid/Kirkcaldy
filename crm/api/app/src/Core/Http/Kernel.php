<?php
declare(strict_types=1);

namespace KD\Core\Http;

use KD\Auth\ApiTokens;
use KD\Auth\Ctx;
use KD\Auth\ReadGuard;
use KD\Auth\SessionManager;
use KD\Core\Actor;
use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Db;
use KD\Core\Log;
use KD\Core\RateLimiter;

/**
 * Request pipeline for /api/*:
 *   time travel (test only) → install check → route → auth (session | token | public)
 *   → Origin + CSRF (unsafe methods) → permission → re-auth → idempotency (token writes)
 *   → handler → ETag/304 (GET) → security headers → API call log.
 */
final class Kernel
{
    private static ?Router $router = null;
    /** @var list<callable():void> work queued to run after the response has been sent (afterSend) */
    private static array $after = [];

    /**
     * Queue work to run after the response is finished (public_html/api/index.php calls runAfterSend() after
     * litespeed_finish_request() / fastcgi_finish_request()). Used only by the Meta webhook's optional inline
     * processing (META_INTEGRATION §3.1.2 step 8): callers check finishRequestAvailable() first.
     */
    public static function afterSend(callable $fn): void
    {
        self::$after[] = $fn;
    }

    public static function finishRequestAvailable(): bool
    {
        return function_exists('litespeed_finish_request') || function_exists('fastcgi_finish_request');
    }

    public static function hasAfterSend(): bool
    {
        return self::$after !== [];
    }

    /** Finish the HTTP response, then run the queued work (each failure logged, never shown). */
    public static function runAfterSend(): void
    {
        if (self::$after === []) {
            return;
        }
        if (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } elseif (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        $jobs = self::$after;
        self::$after = [];
        foreach ($jobs as $fn) {
            try {
                $fn();
            } catch (\Throwable $e) {
                Log::exception($e, 'after_send');
            }
        }
    }

    public static function router(): Router
    {
        if (self::$router === null) {
            $r = new Router();
            (require KD_APP_DIR . '/routes.php')($r);
            self::$router = $r;
        }
        return self::$router;
    }

    public static function handle(Request $req): Response
    {
        $t0 = microtime(true);
        $route = null;
        $ctx = null;
        $res = null;
        try {
            self::timeTravel($req);
            if (!Config::hasSecret() && $req->path !== '/api/health') {
                throw new HttpError(503, 'not_installed', 'The tracker is not installed yet. Open /install/ to set it up.');
            }
            $m = self::router()->match($req->method, $req->path);
            $route = $m['route'];
            $req->params = $m['params'];
            $opts = $route['opts'] + [
                'auth' => 'session',
                'states' => ['active'],
                'idle_ok' => false,
                'perm' => null,
                'scope' => null,
                'reauth' => false,
            ];

            $ctx = self::authenticate($req, $opts);
            Actor::set($ctx->actor);

            if (!$req->isSafeMethod()) {
                if ($opts['auth'] !== 'token' && ($opts['origin'] ?? true)) {
                    self::checkOrigin($req);
                }
                if ($opts['auth'] === 'session' && ($opts['csrf'] ?? true)) {
                    self::checkCsrf($req, (array)$ctx->session);
                }
            }
            if (!empty($opts['password_session']) && $ctx->isDeviceSession()) {
                throw new HttpError(403, 'ask_owner', 'You sign in with Hamza\'s link, so there\'s no password here. Ask Hamza.');
            }
            if ($opts['perm'] !== null) {
                $ctx->require((string)$opts['perm']);
            }
            if ($opts['auth'] === 'token' && $opts['scope'] !== null && !$ctx->hasScope((string)$opts['scope'])) {
                throw new HttpError(403, 'scope_missing', 'This token does not have the ' . $opts['scope'] . ' scope (or it has expired).');
            }
            if ($opts['reauth']) {
                SessionManager::requireReauth((array)$ctx->session, 'Enter your password or code to carry on.');
            }
            // B8: the session's read bucket (People, the board, search, a person's page, Show).
            $reads = !empty($opts['reads']) && $opts['auth'] === 'session';
            if ($reads) {
                ReadGuard::before($ctx);
            }

            $useIdem = $opts['auth'] === 'token' && !$req->isSafeMethod() && ($opts['idem'] ?? true);
            if ($useIdem) {
                $replay = Idempotency::begin($req, (array)$ctx->token);
                if ($replay !== null) {
                    $res = $replay;
                }
            }
            if ($res === null) {
                if (isset($opts['todo'])) {
                    throw new HttpError(501, 'not_implemented', 'TODO(domain): ' . $opts['todo']);
                }
                $out = ($route['handler'])($req, $ctx);
                if ($reads && is_array($out)) {
                    ReadGuard::after($ctx, self::rowsIn($out));
                }
                $res = self::toResponse($out);
                if ($useIdem) {
                    Idempotency::finish($req, (array)$ctx->token, $res);
                }
            }
        } catch (HttpError $e) {
            $res = Response::problem($e->status, $e->errorCode, $e->detail, $e->extra);
            foreach ($e->headers as $k => $v) {
                $res->headers[$k] = $v;
            }
            if ($ctx?->token !== null && !$req->isSafeMethod() && (string)$req->header('idempotency-key') !== '' && $e->errorCode !== 'idempotency_conflict' && self::idemRoute($route)) {
                try {
                    Idempotency::finish($req, $ctx->token, $res);
                } catch (\Throwable) {
                }
            }
        } catch (\Throwable $e) {
            Log::exception($e, $req->requestId);
            $res = Response::problem(500, 'server_error', 'Something went wrong. Try again.', ['request_id' => $req->requestId]);
            if ($ctx?->token !== null && (string)$req->header('idempotency-key') !== '' && self::idemRoute($route)) {
                try {
                    Idempotency::finish($req, $ctx->token, $res);
                } catch (\Throwable) {
                }
            }
        }

        self::etag($req, $res);
        SecurityHeaders::apply($res, $req);
        $res->headers['X-Request-Id'] = $req->requestId;
        if ($ctx?->token !== null) {
            self::logApiCall($ctx->token, $req, $route, $res, $t0);
        }
        return $res;
    }

    /** @param array<string,mixed> $opts */
    private static function authenticate(Request $req, array $opts): Ctx
    {
        switch ($opts['auth']) {
            case 'public':
                // Not signed in (sign-in attempts, invite links). The /d page sets 'patient' itself.
                return Ctx::anonymous(new Actor('system', null, null, null, $req->ip, $req->userAgent()));
            case 'token':
                $token = ApiTokens::authenticate($req);
                [$ok, , $retry] = RateLimiter::hit(
                    'token:' . $token['id'],
                    (int)Config::get('api.rate_limit', 600),
                    (int)Config::get('api.rate_window_minutes', 10) * 60
                );
                if (!$ok) {
                    throw new HttpError(429, 'rate_limited', 'Rate limit: 600 requests per 10 minutes.', ['retry_after' => $retry], ['Retry-After' => (string)$retry]);
                }
                return new Ctx(new Actor('claude', null, (int)$token['id'], null, $req->ip, $req->userAgent()), null, null, $token);
            case 'session':
                $background = $req->header('x-kd-background') === '1' || !empty($opts['background']);
                $a = SessionManager::authenticate($req, (array)$opts['states'], (bool)$opts['idle_ok'], $background);
                return new Ctx(
                    new Actor('user', (int)$a['user']['id'], null, (int)$a['session']['id'], $req->ip, $req->userAgent()),
                    $a['user'],
                    $a['session'],
                );
            default:
                throw new \LogicException('Unknown auth mode');
        }
    }

    /** The allowed origin: config app_url, or (dev) this request's own host. */
    public static function allowedOrigin(Request $req): string
    {
        $url = Config::get('app_url');
        if (is_string($url) && $url !== '') {
            $p = parse_url($url);
            $origin = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '');
            if (isset($p['port'])) {
                $origin .= ':' . $p['port'];
            }
            return strtolower($origin);
        }
        return strtolower(($req->https ? 'https' : 'http') . '://' . (string)$req->header('host'));
    }

    public static function checkOrigin(Request $req): void
    {
        $allowed = self::allowedOrigin($req);
        $origin = $req->header('origin');
        if ($origin !== null && $origin !== '') {
            if (strtolower(rtrim($origin, '/')) !== $allowed) {
                throw new HttpError(403, 'origin_failed', 'Security check failed. Reload the page.');
            }
            return;
        }
        $ref = (string)$req->header('referer');
        if ($ref !== '' && str_starts_with(strtolower($ref), $allowed . '/')) {
            return;
        }
        throw new HttpError(403, 'origin_failed', 'Security check failed. Reload the page.');
    }

    /** @param array<string,mixed> $session */
    public static function checkCsrf(Request $req, array $session): void
    {
        $sent = (string)$req->header('x-csrf-token');
        if ($sent === '' || !isset($session['csrf_token']) || !hash_equals((string)$session['csrf_token'], $sent)) {
            throw new HttpError(403, 'csrf_failed', 'Security check failed. Reload the page.');
        }
    }

    private static function toResponse(mixed $out): Response
    {
        if ($out instanceof Response) {
            return $out;
        }
        if ($out === null) {
            return Response::empty(204);
        }
        return Response::json($out);
    }

    /** How many people a list reply carries: rows, plus the board's lane cards. @param array<mixed> $out */
    private static function rowsIn(array $out): int
    {
        $n = isset($out['rows']) && is_array($out['rows']) ? count($out['rows']) : 0;
        foreach ((array)($out['lanes'] ?? []) as $lane) {
            $n += is_array($lane) && isset($lane['cards']) && is_array($lane['cards']) ? count($lane['cards']) : 0;
        }
        return $n;
    }

    /** False for a route marked 'idem' => false (search, B4): its reply is never stored, not even an error. */
    private static function idemRoute(?array $route): bool
    {
        return ($route['opts']['idem'] ?? true) !== false;
    }

    /** Strong ETag on 200 JSON GETs; If-None-Match match → 304 with no body (§13 polling rule). */
    private static function etag(Request $req, Response $res): void
    {
        if (!in_array($req->method, ['GET', 'HEAD'], true) || $res->status !== 200) {
            return;
        }
        if (!str_starts_with($res->headers['Content-Type'] ?? '', 'application/json')) {
            return;
        }
        $tag = '"' . substr(hash('sha256', $res->body), 0, 32) . '"';
        $res->headers['ETag'] = $tag;
        $inm = (string)$req->header('if-none-match');
        if ($inm !== '') {
            foreach (explode(',', $inm) as $candidate) {
                $c = trim($candidate);
                if ($c === $tag || $c === 'W/' . $tag || $c === '*') {
                    $res->status = 304;
                    $res->body = '';
                    unset($res->headers['Content-Type']);
                    return;
                }
            }
        }
    }

    private static function timeTravel(Request $req): void
    {
        $h = $req->header('x-kd-test-now');
        if ($h === null || $h === '') {
            return;
        }
        if (!Config::get('allow_time_travel') || !in_array(Config::env(), ['dev', 'test'], true)) {
            return; // silently ignored in production
        }
        try {
            Clock::set(Clock::parseIso($h));
        } catch (\Throwable) {
            throw new HttpError(400, 'bad_request', 'X-KD-Test-Now must be ISO-8601 with an offset.');
        }
    }

    /** @param array<string,mixed>|null $route */
    private static function logApiCall(array $token, Request $req, ?array $route, Response $res, float $t0): void
    {
        try {
            Db::insert('api_call_log', [
                'token_id' => (int)$token['id'],
                'at' => Clock::db(),
                'method' => $req->method,
                'path' => mb_substr($route['pattern'] ?? $req->path, 0, 190),
                'status' => $res->status,
                'ms' => (int)round((microtime(true) - $t0) * 1000),
            ]);
        } catch (\Throwable) {
            // never fail a request because the call log could not be written
        }
    }
}
