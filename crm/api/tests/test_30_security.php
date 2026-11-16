<?php
declare(strict_types=1);

use KDTest\Client;
use KDTest\Harness;

/**
 * CSRF + Origin on every unsafe request, JSON-only login, security headers,
 * the ETag/304 polling rule, the problem+json error shape, and API-token
 * auth for /api/v1 (scopes, Idempotency-Key, no cookies).
 */

$ownerClient = static function (): Client {
    $c = new Client();
    $o = Harness::$facts['owner'];
    $r = $c->login($o['email'], $o['password'], $o['totp']);
    status(200, $r);
    return $c;
};
$bearer = static fn(?string $t = null): array => ['Authorization' => 'Bearer ' . ($t ?? Harness::$facts['claude_token'])];

test('writes without the CSRF header, or with a wrong one, are refused', static function () use ($ownerClient): void {
    $c = $ownerClient();
    $good = $c->csrf;
    $c->csrf = null;
    status(403, $c->post('/api/me/rules-ack'), 'csrf_failed');
    $c->csrf = str_repeat('a', 64);
    status(403, $c->post('/api/me/rules-ack'), 'csrf_failed');
    $c->csrf = $good;
    status(200, $c->post('/api/me/rules-ack'));
});

test('writes from another Origin, or with no Origin or Referer at all, are refused', static function () use ($ownerClient): void {
    $c = $ownerClient();
    $c->origin = 'https://evil.example';
    status(403, $c->post('/api/me/rules-ack'), 'origin_failed');
    $c->sendOrigin = false;
    status(403, $c->post('/api/me/rules-ack'), 'origin_failed');
    status(200, $c->post('/api/me/rules-ack', [], ['Referer' => Harness::$base . '/#/today']));
    $c->sendOrigin = true;
    $c->origin = Harness::$base;
    status(200, $c->post('/api/me/rules-ack'));
});

test('login checks Origin and accepts JSON only (no cross-site form posts)', static function (): void {
    $o = Harness::$facts['owner'];
    $c = new Client();
    $c->origin = 'https://evil.example';
    status(403, $c->post('/api/auth/login', ['email' => $o['email'], 'password' => $o['password']]), 'origin_failed');
    $c->origin = Harness::$base;
    $r = $c->post('/api/auth/login', 'email=' . urlencode($o['email']) . '&password=x', ['Content-Type' => 'application/x-www-form-urlencoded']);
    status(415, $r, 'unsupported_media_type');
    $r = $c->post('/api/auth/login', '{not json', ['Content-Type' => 'application/json']);
    status(400, $r, 'invalid_json');
});

test('the device-link POST checks Origin before anything else (and nothing is counted); it takes JSON only (test_96)', static function (): void {
    $c = new Client();
    $before = (int)\KD\Core\Db::val('SELECT COUNT(*) FROM login_attempt');
    $c->origin = 'https://evil.example';
    status(403, $c->post('/api/invite/' . str_repeat('A', 43), ['sign_in' => true]), 'origin_failed');
    $c->sendOrigin = false;
    status(403, $c->post('/api/invite/' . str_repeat('A', 43), ['sign_in' => true]), 'origin_failed');
    eq($before, (int)\KD\Core\Db::val('SELECT COUNT(*) FROM login_attempt'), 'refused before the token is even looked up');
});

test('API responses carry the security headers and are never cached', static function () use ($ownerClient): void {
    $r = $ownerClient()->get('/api/me');
    eq("default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'", $r->header('content-security-policy'));
    eq('no-referrer', $r->header('referrer-policy'));
    eq('nosniff', $r->header('x-content-type-options'));
    eq('DENY', $r->header('x-frame-options'));
    eq('noindex, nofollow', $r->header('x-robots-tag'));
    eq('no-store', $r->header('cache-control'));
    ok(str_contains((string)$r->header('permissions-policy'), 'camera=()'), 'Permissions-Policy');
    ok($r->header('access-control-allow-origin') === null, 'no CORS');
});

test('polling rule: GETs carry an ETag and If-None-Match gives 304 with no body', static function () use ($ownerClient): void {
    $c = $ownerClient();
    $r = $c->get('/api/settings');
    $etag = $r->header('etag');
    ok(is_string($etag) && str_starts_with($etag, '"'), 'strong ETag');
    $r2 = $c->get('/api/settings', ['If-None-Match' => $etag]);
    eq(304, $r2->status);
    eq('', $r2->body);
    $r3 = $c->get('/api/settings', ['If-None-Match' => '"stale"']);
    eq(200, $r3->status);
});

test('errors are problem+json with a code; unknown routes 404, wrong method 405, stubs 501', static function () use ($ownerClient): void {
    $c = $ownerClient();
    $r = $c->get('/api/no-such-thing');
    status(404, $r, 'not_found');
    ok(str_starts_with((string)$r->header('content-type'), 'application/problem+json'), 'problem+json');
    foreach (['type', 'title', 'status', 'code', 'detail'] as $k) {
        ok(array_key_exists($k, $r->json()), "problem has $k");
    }
    status(405, $c->req('DELETE', '/api/me'), 'method_not_allowed');
    $stub = $c->get('/api/me/active'); // handset mode: still a stub (Monday stretch)
    status(501, $stub, 'not_implemented');
    ok(str_contains($stub->json()['detail'], 'TODO(domain)'), 'stub says TODO(domain)');
});

test('settings: the owner can narrow the calling window but never widen it', static function () use ($ownerClient): void {
    $c = $ownerClient();
    status(400, $c->req('PATCH', '/api/settings', ['calling_window_start' => '07:30']), 'validation_failed');
    status(400, $c->req('PATCH', '/api/settings', ['calling_window_end' => '21:30']), 'validation_failed');
    status(400, $c->req('PATCH', '/api/settings', ['cooloff_hours' => 2]), 'validation_failed');
    $r = $c->req('PATCH', '/api/settings', ['calling_window_end' => '20:30', 'last_callback_time' => '20:15']);
    status(200, $r);
    eq('20:30', $r->json()['settings']['calling_window_end']);
    status(200, $c->req('PATCH', '/api/settings', ['calling_window_end' => '21:00', 'last_callback_time' => '20:45']));
    ok(\KD\Core\Db::val("SELECT COUNT(*) FROM audit WHERE action = 'setting_change'") >= 2, 'setting changes audited');
});

test('Claude token: Bearer auth, no cookies, no CSRF; bad tokens 401', static function () use ($bearer): void {
    $c = new Client();
    status(401, $c->get('/api/v1/ping'), 'token_invalid');
    status(401, $c->get('/api/v1/ping', $bearer('kd_' . str_repeat('x', 43))), 'token_invalid');
    $r = $c->get('/api/v1/ping', $bearer());
    status(200, $r);
    ok(in_array('outbox:run', $r->json()['scopes'], true), 'scopes listed');
    // A staff session cookie does not open /api/v1.
    $s = new Client();
    $o = Harness::$facts['owner'];
    $s->login($o['email'], $o['password'], $o['totp']);
    status(401, $s->get('/api/v1/ping'), 'token_invalid');
});

test('Claude token writes need an Idempotency-Key; a replay returns the stored answer, a reuse with other data is 409', static function () use ($bearer): void {
    $c = new Client();
    $c->sendOrigin = false;
    status(400, $c->post('/api/v1/runs', [], $bearer()), 'bad_request');
    $h = $bearer() + ['Idempotency-Key' => 'run-start-0001'];
    $r1 = $c->post('/api/v1/runs', ['started_at' => Harness::nowIso()], $h);
    status(200, $r1);
    ok(isset($r1->json()['run_id'], $r1->json()['templates']['C1'], $r1->json()['calling_window']), 'run settings returned');
    eq(false, $r1->json()['paused']);
    $r2 = $c->post('/api/v1/runs', ['started_at' => Harness::nowIso()], $h);
    status(200, $r2);
    eq($r1->json()['run_id'], $r2->json()['run_id'], 'same run, not a second one');
    eq('true', $r2->header('idempotent-replayed'));
    eq(1, (int)\KD\Core\Db::val('SELECT COUNT(*) FROM claude_run'), 'one run row');
    status(409, $c->post('/api/v1/runs', ['started_at' => '2026-11-16T09:05:00Z'], $h), 'idempotency_conflict');
    $fin = $c->post('/api/v1/runs/' . $r1->json()['run_id'] . '/finish', ['counts' => ['new' => 9, 'texts' => 9], 'errors' => [], 'next_expected_at' => '2026-11-16T10:05:00Z'], $bearer() + ['Idempotency-Key' => 'run-finish-0001']);
    status(200, $fin);
    eq('ok', $fin->json()['run']['status']);
    ok(\KD\Core\Db::val("SELECT COUNT(*) FROM audit WHERE action = 'claude_run_start' AND actor_type = 'claude'") == 1, 'audited as Claude');
    ok(\KD\Core\Db::val('SELECT COUNT(*) FROM api_call_log') > 0, 'API calls logged');
});

test('a token without the scope gets 403 scope_missing', static function () use ($ownerClient, $bearer): void {
    $o = $ownerClient();
    status(200, $o->reauth(Harness::$facts['owner']['password']));
    $r = $o->post('/api/claude/tokens', ['name' => 'Website intake', 'kind' => 'intake', 'scopes' => ['intake:create']]);
    status(200, $r);
    $intake = $r->json()['token'];
    $c = new Client();
    status(403, $c->post('/api/v1/runs', [], $bearer($intake) + ['Idempotency-Key' => 'intake-try-0001']), 'scope_missing');
    // Revoked tokens stop at once.
    status(200, $o->post('/api/claude/tokens/' . $r->json()['details']['id'] . '/revoke'));
    status(401, $c->get('/api/v1/ping', $bearer($intake)), 'token_invalid');
});

test('the import scope expires on Monday 23 Nov at 12:00 by default, and a late install still gets 48 hours', static function (): void {
    $tok = \KD\Core\Db::one("SELECT * FROM api_token WHERE name = 'Claude'");
    \KD\Core\Clock::set(new DateTimeImmutable('2026-11-19T08:00:00Z'));
    ok(\KD\Auth\ApiTokens::hasScope($tok, 'import:write'), 'valid at the Thu 19 Nov switch');
    \KD\Core\Clock::set(new DateTimeImmutable('2026-11-23T11:59:00Z'));
    ok(\KD\Auth\ApiTokens::hasScope($tok, 'import:write'), 'valid until Mon 23 Nov 12:00 (the fallback)');
    \KD\Core\Clock::set(new DateTimeImmutable('2026-11-23T12:00:01Z'));
    ok(!\KD\Auth\ApiTokens::hasScope($tok, 'import:write'), 'expired after 12:00');
    ok(\KD\Auth\ApiTokens::hasScope($tok, 'outbox:run'), 'other scopes do not expire');
    // An install after the default (say Tue 24 Nov 09:10) keeps the import open for 48 h, rounded up to the hour.
    $before = \KD\Domain\Settings::get('import_scope_expires_at');
    \KD\Core\Clock::set(new DateTimeImmutable('2026-11-24T09:10:00Z'));
    \KD\Domain\Settings::reset();
    $scopes = \KD\Core\Db::tx(static fn() => \KD\Auth\ApiTokens::claudeScopes(true));
    eq('2026-11-26T10:00:00Z', $scopes['import:write'], 'late install: +48 h');
    eq('2026-11-26T10:00:00Z', \KD\Domain\Settings::get('import_scope_expires_at'), 'and the setting follows');
    // Put the default back for the tests after this one (a test-only shortcut, not audited).
    \KD\Core\Db::exec("UPDATE setting SET value_json = :v WHERE setting_key = 'import_scope_expires_at'", ['v' => json_encode($before)]);
    \KD\Domain\Settings::reset();
    \KD\Core\Clock::set(null);
});

test('only the three front controllers are PHP-reachable; config and dotfiles are denied', static function (): void {
    $c = new Client();
    foreach (['/app/bootstrap.php', '/api/../app/routes.php', '/.htaccess', '/.user.ini', '/config/secret.php', '/foo.php', '/x.json', '/x.sql'] as $p) {
        $r = $c->get($p);
        ok(in_array($r->status, [403, 404], true), "$p → {$r->status}");
        ok(!str_contains($r->body, '<?php') && !str_contains($r->body, 'base64:'), "$p leaks nothing");
    }
    eq(200, $c->get('/robots.txt')->status);
    ok(str_contains($c->get('/robots.txt')->body, 'Disallow: /'), 'robots disallow all');
});
