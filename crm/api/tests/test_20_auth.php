<?php
declare(strict_types=1);

use KDTest\Client;
use KDTest\Harness;

/**
 * Sign-in (Argon2id + owner TOTP), lockout and rate limits, idle lock, absolute
 * lifetime, invite links, roles, owner-without-2FA, sign-out.
 * The virtual clock (X-KD-Test-Now) drives every time rule.
 */

const RECEPTION_EMAIL = 'amy@example.test';
const RECEPTION_PASSWORD = 'harbour-biscuit-violet-73';

$owner = static fn() => Harness::$facts['owner'];

test('owner sign-in needs the password and then a TOTP code', static function () use ($owner): void {
    // A fixed start (Sun 15 Nov, 12:00 UTC), so the dated tests that follow (Monday 16 Nov onwards) pass whatever
    // the wall clock says. The installer ran on the wall clock: forget its TOTP step (replay protection) first.
    Harness::setNow('2026-11-15T12:00:00Z');
    \KD\Core\Db::exec("UPDATE `user` SET totp_last_step = NULL WHERE role = 'owner'");
    $o = $owner();
    $c = new Client();
    $r = $c->post('/api/auth/login', ['email' => $o['email'], 'password' => $o['password']]);
    status(200, $r);
    eq('mfa_pending', $r->json()['state']);
    $c->csrf = $r->json()['csrf'];
    $firstCookie = $c->cookies['kd_dev'] ?? $c->cookies['__Host-kd'] ?? null;
    ok($firstCookie !== null, 'session cookie set');
    $cookieHeader = implode(' ', $r->headers['set-cookie']);
    ok(str_contains($cookieHeader, 'HttpOnly') && str_contains($cookieHeader, 'SameSite=Strict'), 'HttpOnly + SameSite=Strict');

    $me = $c->get('/api/me');
    status(200, $me);
    eq('mfa_pending', $me->json()['session']['state']);
    ok(!isset($me->json()['permissions']), 'no permissions before the code');
    status(401, $c->get('/api/audit'), 'mfa_required');

    status(401, $c->post('/api/auth/totp', ['code' => '123456']), 'bad_code');
    $r = $c->post('/api/auth/totp', ['code' => Harness::totp($o['totp'])]);
    status(200, $r);
    eq('active', $r->json()['state']);
    eq('owner', $r->json()['me']['user']['role']);
    ok(in_array('audit.view', $r->json()['me']['permissions'], true), 'owner permissions');
    $newCookie = $c->cookies['kd_dev'] ?? $c->cookies['__Host-kd'] ?? null;
    ok($newCookie !== null && $newCookie !== $firstCookie, 'session id rotated after 2FA');
    ok($r->json()['csrf'] !== $c->csrf, 'CSRF token rotated after 2FA');
    $c->csrf = $r->json()['csrf'];
    status(200, $c->get('/api/audit'));
    Harness::$facts['owner_client'] = $c;
});

test('a TOTP code cannot be replayed; the previous 30-second step is still accepted', static function () use ($owner): void {
    $o = $owner();
    // Same step as the last successful sign-in: refused.
    $c = new Client();
    $r = $c->post('/api/auth/login', ['email' => $o['email'], 'password' => $o['password']]);
    $c->csrf = $r->json()['csrf'];
    status(401, $c->post('/api/auth/totp', ['code' => Harness::totp($o['totp'])]), 'bad_code');
    // One step later, the code from the step before "now" (clock drift) works.
    Harness::advance('+60 seconds');
    status(200, $c->post('/api/auth/totp', ['code' => Harness::totp($o['totp'], -1)]));
    Harness::advance('+20 minutes'); // clear the failure window for later tests
});

test('5 wrong passwords lock the account for 15 minutes and flag the owner', static function () use ($owner): void {
    $o = $owner();
    $c = new Client();
    for ($i = 1; $i <= 4; $i++) {
        status(401, $c->post('/api/auth/login', ['email' => $o['email'], 'password' => "wrong-password-$i"]), 'bad_credentials');
    }
    status(403, $c->post('/api/auth/login', ['email' => $o['email'], 'password' => 'wrong-password-5']), 'account_locked');
    // Even the right password is refused while locked.
    status(403, $c->post('/api/auth/login', ['email' => $o['email'], 'password' => $o['password']]), 'account_locked');
    $flag = \KD\Core\Db::one("SELECT * FROM flag WHERE kind = 'login_lockout' AND resolved_at IS NULL");
    ok($flag !== null, 'login_lockout flag raised');
    ok(\KD\Core\Db::val("SELECT COUNT(*) FROM audit WHERE action = 'login_lockout'") > 0, 'lockout audited');
    // Sessions already open are not thrown out by someone else's guesses.
    status(200, Harness::$facts['owner_client']->get('/api/me'));
    Harness::advance('+16 minutes');
    $r = $c->login($o['email'], $o['password'], $o['totp']);
    status(200, $r);
    eq('active', $r->json()['state']);
    Harness::$facts['owner_client'] = $c;
});

test('unknown emails lock out exactly like real ones (no account enumeration)', static function (): void {
    $c = new Client();
    for ($i = 1; $i <= 4; $i++) {
        status(401, $c->post('/api/auth/login', ['email' => 'nobody@example.test', 'password' => 'whatever-it-is-123']), 'bad_credentials');
    }
    status(403, $c->post('/api/auth/login', ['email' => 'nobody@example.test', 'password' => 'whatever-it-is-123']), 'account_locked');
    Harness::advance('+16 minutes');
});

test('owner makes an invite link (needs re-auth); reception sets a password and is signed in', static function (): void {
    /** @var Client $c */
    $c = Harness::$facts['owner_client'];
    status(403, $c->post('/api/users', ['name' => 'Amy', 'email' => RECEPTION_EMAIL, 'role' => 'reception']), 'reauth_required');
    // The owner has the 6-digit code on: a password alone never re-auths (B5, V36), a wrong code is refused.
    status(400, $c->post('/api/auth/reauth', ['password' => Harness::$facts['owner']['password']]), 'validation_failed');
    status(401, $c->post('/api/auth/reauth', ['code' => '000000']), 'bad_code');
    status(200, $c->reauth(Harness::$facts['owner']['password']));
    $r = $c->post('/api/users', ['name' => 'Amy', 'email' => RECEPTION_EMAIL, 'role' => 'reception']);
    status(200, $r);
    $url = $r->json()['link']['url'];
    ok(str_contains($url, '/invite/'), "invite url $url");
    $token = substr($url, strrpos($url, '/') + 1);
    Harness::$facts['reception_id'] = $r->json()['user']['id'];

    $amy = new Client();
    $info = $amy->get('/api/invite/' . $token);
    status(200, $info);
    eq('Amy', $info->json()['name']);
    status(422, $amy->post('/api/invite/' . $token, ['password' => 'short']), 'weak_password');
    status(422, $amy->post('/api/invite/' . $token, ['password' => 'password1234']), 'weak_password');
    $r = $amy->post('/api/invite/' . $token, ['password' => RECEPTION_PASSWORD]);
    status(200, $r);
    eq('active', $r->json()['state'], 'reception without 2FA goes straight in');
    eq('reception', $r->json()['me']['user']['role']);
    $amy->csrf = $r->json()['csrf'];
    // The link works once.
    status(404, (new Client())->post('/api/invite/' . $token, ['password' => RECEPTION_PASSWORD]), 'invite_invalid');
    status(404, (new Client())->get('/api/invite/' . $token), 'invite_invalid');
    Harness::$facts['reception'] = ['email' => RECEPTION_EMAIL, 'password' => RECEPTION_PASSWORD];
    Harness::$facts['reception_client'] = $amy;
    $u = \KD\Core\Db::one('SELECT password_hash FROM `user` WHERE email = :e', ['e' => RECEPTION_EMAIL]);
    ok(str_starts_with((string)$u['password_hash'], '$argon2id$'), 'Argon2id');
});

test('invite links expire after 24 hours', static function (): void {
    /** @var Client $c */
    $c = Harness::$facts['owner_client'];
    status(200, $c->reauth(Harness::$facts['owner']['password']));
    $r = $c->post('/api/users/' . Harness::$facts['reception_id'] . '/link', ['purpose' => 'reset']);
    status(200, $r);
    $token = substr($r->json()['link']['url'], strrpos($r->json()['link']['url'], '/') + 1);
    Harness::advance('+25 hours');
    status(404, (new Client())->get('/api/invite/' . $token), 'invite_invalid');
    Harness::advance('-25 hours');
    // Sessions of both staff are still within 12 h of sign-in at this point.
});

test('roles: reception cannot reach owner endpoints; the server re-checks every permission', static function (): void {
    /** @var Client $amy */
    $amy = Harness::$facts['reception_client'];
    $me = $amy->get('/api/me')->json();
    ok(!in_array('audit.view', $me['permissions'], true), 'no audit.view');
    ok(in_array('queue.claim', $me['permissions'], true), 'queue.claim');
    status(403, $amy->get('/api/audit'), 'forbidden');
    status(403, $amy->get('/api/users'), 'forbidden');
    status(403, $amy->get('/api/claude/tokens'), 'forbidden');
    status(403, $amy->req('PATCH', '/api/settings', ['calling_window_end' => '20:30']), 'forbidden');
    status(200, $amy->get('/api/settings'));
    ok(!array_key_exists('text_cost_pence', $amy->get('/api/settings')->json()['settings']), 'reception sees public settings only');
});

test('the 30-minute idle lock: background polls do not keep a session alive; unlock needs the password', static function (): void {
    $amy = new Client();
    $r = $amy->login(RECEPTION_EMAIL, RECEPTION_PASSWORD);
    status(200, $r);
    Harness::advance('+20 minutes');
    status(200, $amy->get('/api/claude/status', ['X-KD-Background' => '1']));
    Harness::advance('+11 minutes');
    status(401, $amy->get('/api/settings'), 'idle_locked');
    eq('idle_locked', $amy->get('/api/me')->json()['session']['state']);
    status(401, $amy->post('/api/auth/unlock', ['password' => 'nope-not-this-one']), 'bad_credentials');
    status(200, $amy->post('/api/auth/unlock', ['password' => RECEPTION_PASSWORD]));
    status(200, $amy->get('/api/settings'));
    // Activity keeps it alive: a touch every 20 minutes.
    Harness::advance('+20 minutes');
    status(204, $amy->post('/api/session/touch'));
    Harness::advance('+20 minutes');
    status(200, $amy->get('/api/settings'));
});

test('sessions end 12 hours after sign-in whatever happens', static function (): void {
    $amy = new Client();
    status(200, $amy->login(RECEPTION_EMAIL, RECEPTION_PASSWORD));
    for ($i = 0; $i < 6; $i++) {
        Harness::advance('+2 hours');
        $amy->post('/api/session/touch');
    }
    Harness::advance('+1 minute');
    status(401, $amy->get('/api/me'), 'session_expired');
});

test('an owner without 2FA can only set it up (owner TOTP is required)', static function (): void {
    /** @var Client $c */
    $c = new Client();
    $o = Harness::$facts['owner'];
    status(200, $c->login($o['email'], $o['password'], $o['totp']));
    status(200, $c->reauth($o['password']));
    $r = $c->post('/api/users', ['name' => 'Morven', 'email' => 'second.owner@example.test', 'role' => 'owner']);
    status(200, $r);
    $token = substr($r->json()['link']['url'], strrpos($r->json()['link']['url'], '/') + 1);
    $n = new Client();
    $r = $n->post('/api/invite/' . $token, ['password' => 'granite-orchard-mirror-58']);
    status(200, $r);
    eq('totp_setup', $r->json()['state']);
    $n->csrf = $r->json()['csrf'];
    status(403, $n->get('/api/audit'), 'totp_setup_required');
    $s = $n->post('/api/me/totp/setup');
    status(200, $s);
    ok(str_starts_with($s->json()['qr_svg_data_uri'], 'data:image/svg+xml;base64,'), 'QR as data URI');
    $secret = str_replace(' ', '', $s->json()['secret']);
    status(401, $n->post('/api/me/totp/enable', ['code' => '000000']), 'bad_code');
    $r = $n->post('/api/me/totp/enable', ['code' => Harness::totp($secret)]);
    status(200, $r);
    eq('active', $r->json()['state']);
    $n->csrf = $r->json()['csrf'];
    status(200, $n->get('/api/audit'));
    Harness::$facts['owner_client'] = $c;
});

test('sign-out ends the session', static function (): void {
    $amy = new Client();
    status(200, $amy->login(RECEPTION_EMAIL, RECEPTION_PASSWORD));
    status(204, $amy->post('/api/auth/logout'));
    status(401, $amy->get('/api/me'), 'unauthenticated');
});

test('per-IP limit: 20 failures from one address in 15 minutes gives 429', static function (): void {
    Harness::advance('+20 minutes');
    $c = new Client();
    $codes = [];
    for ($i = 0; $i < 21; $i++) {
        $codes[] = $c->post('/api/auth/login', ['email' => "someone$i@example.test", 'password' => 'incorrect-password'])->status;
    }
    eq(401, $codes[18], '19th is still a normal failure');
    eq(429, $codes[19], 'the 20th failure says the address is now blocked');
    eq(429, $codes[20], 'and it stays blocked');
    Harness::advance('+16 minutes');
    status(401, $c->post('/api/auth/login', ['email' => 'someone@example.test', 'password' => 'incorrect-password']), 'bad_credentials');
    Harness::advance('+16 minutes');
});

test('a lockout from the sign-in page never throws someone out of the session she already has open', static function (): void {
    Harness::advance('+16 minutes');
    $amy = new Client();
    status(200, $amy->login(RECEPTION_EMAIL, RECEPTION_PASSWORD));
    Harness::advance('+1 minute');
    $guesser = new Client();
    for ($i = 0; $i < 5; $i++) {
        $guesser->post('/api/auth/login', ['email' => RECEPTION_EMAIL, 'password' => "guess-number-$i-wrong"]);
    }
    status(403, $guesser->post('/api/auth/login', ['email' => RECEPTION_EMAIL, 'password' => RECEPTION_PASSWORD]), 'account_locked');
    // Her own session: the idle curtain and re-auth still take the right password.
    Harness::advance('+31 minutes');
    status(401, $amy->get('/api/settings'), 'idle_locked');
    status(200, $amy->post('/api/auth/unlock', ['password' => RECEPTION_PASSWORD]));
    status(200, $amy->reauth(RECEPTION_PASSWORD));
    // In-session typos are counted on the session, not the account: 5 wrong ones sign that session out.
    for ($i = 0; $i < 4; $i++) {
        status(401, $amy->reauth("typo-$i-not-it"), 'bad_credentials');
    }
    status(401, $amy->reauth('typo-5-not-it'), 'unauthenticated');
    status(401, $amy->get('/api/me'), 'unauthenticated');
    Harness::advance('+16 minutes');
    status(200, (new Client())->login(RECEPTION_EMAIL, RECEPTION_PASSWORD)); // the sign-in lock ran out on its own
});

test('promotion to owner needs 2FA first, and a role change signs the person out everywhere (§10.2)', static function (): void {
    /** @var Client $c */
    $c = new Client();
    $o = Harness::$facts['owner'];
    status(200, $c->login($o['email'], $o['password'], $o['totp']));
    status(200, $c->reauth($o['password']));
    $r = $c->post('/api/users', ['name' => 'Bea', 'email' => 'bea.promo@example.test', 'role' => 'reception']);
    status(200, $r);
    $bea = $r->json()['user'];
    $token = substr($r->json()['link']['url'], strrpos($r->json()['link']['url'], '/') + 1);
    $b = new Client();
    $r = $b->post('/api/invite/' . $token, ['password' => 'lantern-meadow-quiet-62']);
    status(200, $r);
    $b->csrf = $r->json()['csrf'];
    status(403, $b->get('/api/audit'), 'forbidden');
    $p = $c->req('PATCH', '/api/users/' . $bea['id'], ['version' => $bea['version'], 'role' => 'owner']);
    status(422, $p, 'not_allowed_now');
    eq('Ask them to turn on 2FA first.', $p->json()['detail'] ?? $p->json()['message'] ?? null);
    status(200, $b->get('/api/me')); // still signed in as reception
    // With 2FA on, the promotion goes through and her open session ends (owner rights need a fresh, 2FA sign-in).
    status(403, $b->post('/api/me/totp/setup'), 'reauth_required'); // V35: setting up a code needs a re-auth
    status(200, $b->reauth('lantern-meadow-quiet-62'));
    $s = $b->post('/api/me/totp/setup');
    status(200, $s);
    $secret = str_replace(' ', '', $s->json()['secret']);
    $e = $b->post('/api/me/totp/enable', ['code' => Harness::totp($secret)]);
    status(200, $e);
    $b->csrf = $e->json()['csrf'] ?? $b->csrf;
    $ver = (int)\KD\Core\Db::val('SELECT version FROM `user` WHERE public_id = :p', ['p' => $bea['id']]);
    status(200, $c->req('PATCH', '/api/users/' . $bea['id'], ['version' => $ver, 'role' => 'owner']));
    status(401, $b->get('/api/me'), 'unauthenticated');
    // Backstop: an owner row without 2FA (set behind the app's back) gets only the 2FA set-up, even on an active session.
    $ver = (int)\KD\Core\Db::val('SELECT version FROM `user` WHERE public_id = :p', ['p' => $bea['id']]);
    status(200, $c->reauth($o['password']));
    status(200, $c->req('PATCH', '/api/users/' . $bea['id'], ['version' => $ver, 'role' => 'reception']));
    $b2 = new Client();
    status(200, $b2->login('bea.promo@example.test', 'lantern-meadow-quiet-62', $secret));
    \KD\Core\Db::exec("UPDATE `user` SET role = 'owner', totp_enabled = 0 WHERE public_id = :p", ['p' => $bea['id']]);
    status(403, $b2->get('/api/audit'), 'totp_setup_required');
    \KD\Core\Db::exec("UPDATE `user` SET role = 'reception', active = 0 WHERE public_id = :p", ['p' => $bea['id']]);
});
