<?php
declare(strict_types=1);

use KD\Core\Db;
use KDTest\Client;
use KDTest\Harness;
use KDTest\Kit;

/**
 * No-password device links (CONTRACT §2.2, M30). The owner, 16 Nov: "I don't even want there to be a password. I just
 * want them to go on there." He chose one-tap links: one per person, single use, 24 h; the phone or laptop that opens
 * it stays signed in for 90 days (30 days unused signs it out), the owner is told about every new device and can sign
 * one out with one tap. Owners keep a password.
 *
 * This file runs LAST (not as test_24, as the spec named it): it moves the virtual clock months ahead (the 90-day
 * expiry), and every file after test_85 needs a clock that only moves forward from 16 Nov. Synthetic data only.
 */

const DL_UA_IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';
const DL_UA_WIN = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';
const DL_BEA = 'bea.caller@example.test';
const DL_PW = 'pathhead-harbour-anchor-58';

/** Two POSTs at the same moment (copied from test_85's parallel_post, without a session). @return list<int> */
function dl_parallel_post(array $clients, string $path, array $body): array
{
    $mh = curl_multi_init();
    $hs = [];
    foreach ($clients as $c) {
        $h = ['Accept: application/json', 'Content-Type: application/json', 'Origin: ' . $c->origin, 'X-KD-Test-Now: ' . Harness::nowIso(), 'User-Agent: ' . DL_UA_IPHONE];
        $ch = curl_init($c->base . $path);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_TIMEOUT => 30]);
        curl_multi_add_handle($mh, $ch);
        $hs[] = $ch;
    }
    do {
        $st = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh);
        }
    } while ($running && $st === CURLM_OK);
    $codes = [];
    foreach ($hs as $ch) {
        $codes[] = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    sort($codes);
    return $codes;
}

$dl = new class {
    /** @var array<string,string> name => public id */
    public array $id = [];
    /** @var list<string> every raw token this file saw (none may reach the audit log) */
    public array $tokens = [];
    public ?Client $bea = null;
    public ?\DateTimeImmutable $beaAt = null;

    /** A freshly signed-in owner (sessions die after 12 hours, and lock after 30 minutes). */
    public function owner(): Client
    {
        $o = Harness::$facts['owner'];
        $c = new Client();
        status(200, $c->login($o['email'], $o['password'], $o['totp']));
        return $c;
    }

    public function reauth(Client $c): void
    {
        status(200, $c->reauth(Harness::$facts['owner']['password']));
    }

    public function token(string $url): string
    {
        $t = substr($url, strrpos($url, '/') + 1);
        $this->tokens[] = $t;
        return $t;
    }

    /** A new one-tap link for a person (owner re-auth first). */
    public function link(string $name, ?Client $o = null): string
    {
        $o ??= $this->owner();
        $this->reauth($o);
        $r = $o->post('/api/users/' . $this->id[$name] . '/link', ['purpose' => 'device']);
        status(200, $r);
        eq('device', $r->json()['link']['purpose']);
        return $this->token($r->json()['link']['url']);
    }

    /** Open a device link on a fresh phone and tap the button. @return array{0:Client,1:\KDTest\Resp} */
    public function accept(string $token, string $ua = DL_UA_IPHONE, ?Client $c = null): array
    {
        $c ??= new Client();
        $r = $c->post('/api/invite/' . $token, ['sign_in' => true], ['User-Agent' => $ua]);
        if ($r->status === 200) {
            $c->csrf = $r->json()['csrf'];
        }
        return [$c, $r];
    }

    public function beaRow(): array
    {
        return Db::one('SELECT * FROM `user` WHERE email = :e', ['e' => DL_BEA]);
    }

    public function maxSeq(): int
    {
        return (int)Db::val('SELECT COALESCE(MAX(seq), 0) FROM audit');
    }

    public function attempts(): int
    {
        return (int)Db::val('SELECT COUNT(*) FROM login_attempt');
    }

    /** @return array<string,mixed>|null */
    public function audit(string $action, ?string $entityId = null, int $after = 0): ?array
    {
        return Db::one('SELECT * FROM audit WHERE action = :a AND seq > :s' . ($entityId !== null ? ' AND entity_id = :e' : '') . ' ORDER BY seq DESC LIMIT 1',
            ['a' => $action, 's' => $after] + ($entityId !== null ? ['e' => $entityId] : []));
    }

    public function signOutAll(string $name): void
    {
        status(200, $this->owner()->post('/api/users/' . $this->id[$name] . '/sign-out-everywhere'));
    }
};

test('device links: the owner adds Bea with a one-tap link (re-auth); method defaults to password; owners and owner-level roles never get links', static function () use ($dl): void {
    Kit::advance('+1 day');
    $o = $dl->owner();
    Harness::advance('+6 minutes'); // the sign-in's own re-auth window has passed
    status(403, $o->post('/api/users', ['name' => 'Bea', 'email' => DL_BEA, 'role' => 'reception', 'sign_in_method' => 'link']), 'reauth_required');
    $dl->reauth($o);
    $r = $o->post('/api/users', ['name' => 'Bea', 'email' => DL_BEA, 'role' => 'reception', 'sign_in_method' => 'link']);
    status(200, $r);
    $u = $r->json()['user'];
    eq(['link', false], [$u['sign_in_method'], $u['has_password']]);
    eq('device', $r->json()['link']['purpose']);
    ok(str_contains($r->json()['link']['url'], '/invite/'), 'a /invite/ URL');
    $dl->id['Bea'] = $u['id'];
    Harness::$facts['dl_first_token'] = $dl->token($r->json()['link']['url']);
    ok($dl->audit('device_link_create', $u['id']) !== null, 'device_link_create audited');
    eq('link', json_decode((string)$dl->audit('user_create', $u['id'])['after_json'], true)['sign_in_method']);

    $p = $o->post('/api/users', ['name' => 'Pat', 'email' => 'pat.it@example.test', 'role' => 'reception']);
    status(200, $p);
    eq(['password', 'invite'], [$p->json()['user']['sign_in_method'], $p->json()['link']['purpose']], 'left out: password (D-B)');
    $dl->id['Pat'] = $p->json()['user']['id'];

    $x = $o->post('/api/users', ['name' => 'Ola', 'email' => 'ola.owner@example.test', 'role' => 'owner', 'sign_in_method' => 'link']);
    status(400, $x, 'validation_failed');
    eq('Owners sign in with a password.', $x->json()['fields']['sign_in_method'] ?? null);
    status(400, $o->post('/api/users', ['name' => 'Ola', 'email' => 'ola.owner@example.test', 'role' => 'reception', 'sign_in_method' => 'magic']), 'validation_failed');
    // Roles are data (D28): a "senior reception" role with audit.view is owner-level for links, whatever its name.
    Db::exec("INSERT IGNORE INTO role (role_key, label, is_human) VALUES ('senior', 'Senior reception', 1)");
    Db::exec("INSERT IGNORE INTO role_permission (role_key, permission) SELECT 'senior', permission FROM role_permission WHERE role_key = 'reception'");
    Db::exec("INSERT IGNORE INTO role_permission (role_key, permission) VALUES ('senior', 'audit.view')");
    $s = $o->post('/api/users', ['name' => 'Sen', 'email' => 'sen.senior@example.test', 'role' => 'senior', 'sign_in_method' => 'link']);
    status(400, $s, 'validation_failed');
    ok(isset($s->json()['fields']['sign_in_method']), 'senior + link refused');
});

test('device links: GET says who it is for (no email, never used up); POST guards leave the link usable', static function () use ($dl): void {
    $t = Harness::$facts['dl_first_token'];
    $c = new Client();
    $g = $c->get('/api/invite/' . $t);
    status(200, $g);
    $j = $g->json();
    eq(['device', 'Bea', 90, null], [$j['purpose'], $j['name'], $j['device_days'], $j['here']]);
    ok(!isset($j['email']) && !isset($j['password_rules']), 'no email, no password rules');
    ok(isset($j['expires_at']));
    status(200, $c->get('/api/invite/' . $t)); // a second GET is fine

    $c->sendOrigin = false;
    status(403, $c->post('/api/invite/' . $t, ['sign_in' => true]), 'origin_failed');
    $c->sendOrigin = true;
    status(415, $c->post('/api/invite/' . $t, 'sign_in=1', ['Content-Type' => 'application/x-www-form-urlencoded']), 'unsupported_media_type');
    $e = $c->post('/api/invite/' . $t, []);
    status(400, $e, 'validation_failed');
    eq('Tap "Sign in on this device".', $e->json()['fields']['sign_in'] ?? null);
    $e = $c->post('/api/invite/' . $t, ['sign_in' => true, 'password' => 'x']);
    status(400, $e, 'validation_failed');
    eq("This link doesn't use a password.", $e->json()['fields']['password'] ?? null);
    eq(null, Db::val('SELECT used_at FROM invite_link WHERE token_hash = :h', ['h' => hash('sha256', $t)]), 'still unused');
});

test('device links: one tap signs the phone in for 90 days (persistent cookie, device session, audited, owner flagged)', static function () use ($dl): void {
    $seq = $dl->maxSeq();
    [$c, $r] = $dl->accept(Harness::$facts['dl_first_token']);
    status(200, $r);
    $j = $r->json();
    eq(['active', 'link', 'device', false], [$j['state'], $j['me']['user']['sign_in_method'], $j['me']['session']['kind'], $j['me']['session']['idle_lock']]);
    ok(!in_array('audit.view', $j['me']['permissions'], true) && in_array('leads.read', $j['me']['permissions'], true), 'reception rights only');
    $cookie = implode(' ', $r->headers['set-cookie'] ?? []);
    ok(str_contains($cookie, 'Max-Age=8985600') /* 90 + 14 days' grace */ && str_contains($cookie, 'HttpOnly') && str_contains($cookie, 'SameSite=Strict'), $cookie);
    $bea = $dl->beaRow();
    $s = Db::one('SELECT * FROM session WHERE user_id = :u ORDER BY id DESC LIMIT 1', ['u' => (int)$bea['id']]);
    eq(['device', 'Safari on iPhone'], [$s['kind'], $s['device_label']]);
    $days = (strtotime($s['expires_at'] . ' UTC') - strtotime($s['created_at'] . ' UTC')) / 86400;
    eq(90, (int)round($days), 'expires 90 days on');
    eq((string)$s['id'], (string)Db::val('SELECT used_session_id FROM invite_link WHERE token_hash = :h', ['h' => hash('sha256', Harness::$facts['dl_first_token'])]));
    eq(true, json_decode((string)$dl->audit('device_link_used', $dl->id['Bea'], $seq)['after_json'], true)['lock_ack'] ?? null, 'lock_ack audited');
    $login = json_decode((string)$dl->audit('login', $dl->id['Bea'], $seq)['after_json'], true);
    eq(['device_link', 'device'], [$login['via'], $login['kind']]);
    $f = Db::one("SELECT * FROM flag WHERE kind = 'new_device' AND user_id = :u AND resolved_at IS NULL", ['u' => (int)$bea['id']]);
    ok($f !== null && $f['assignee'] === 'owner' && $f['dedupe_key'] === 'session:' . $s['id'], 'new_device flag for the owner');
    $flags = $dl->owner()->get('/api/flags?open=1&kind=new_device')->json()['flags'];
    ok(str_starts_with($flags[0]['text'] ?? '', 'Bea signed in on a new device: Safari on iPhone, '), $flags[0]['text'] ?? 'no flag');
    eq('devices', $flags[0]['actions'][0]['key']);
    $la = Db::one("SELECT * FROM login_attempt WHERE kind = 'link' AND ok = 1 ORDER BY id DESC LIMIT 1");
    ok($la !== null && $la['email_hmac'] === null && (int)$la['user_id'] === (int)$bea['id'], 'link ok row with email_hmac NULL');
    $dl->bea = $c;
    $dl->beaAt = Harness::$now;
});

test('device links: a used link is a 404; only a POST is audited; re-tapping it never rate-limits the clinic', static function () use ($dl): void {
    $t = Harness::$facts['dl_first_token'];
    $c = new Client();
    $seq = $dl->maxSeq();
    $r = $c->post('/api/invite/' . $t, ['sign_in' => true]);
    status(404, $r, 'invite_invalid');
    eq('This link has expired or was already used. Ask Hamza for a new one.', $r->json()['detail']);
    eq('used', json_decode((string)$dl->audit('device_link_refused', $dl->id['Bea'], $seq)['after_json'], true)['reason'] ?? null);
    $n = $dl->attempts();
    $seq = $dl->maxSeq();
    status(404, $c->get('/api/invite/' . $t), 'invite_invalid');
    eq([$n, $seq], [$dl->attempts(), $dl->maxSeq()], 'a GET of a known dead link records nothing');
    for ($i = 0; $i < 25; $i++) {
        status(404, $c->get('/api/invite/' . $t), 'invite_invalid');
    }
    status(200, $dl->bea->get('/api/me'));
});

test('device links: two taps at once: exactly one signs in', static function () use ($dl): void {
    $t = $dl->link('Bea');
    eq([200, 404], dl_parallel_post([new Client(), new Client()], '/api/invite/' . $t, ['sign_in' => true]));
});

test('device links: never idle-locked; the owner\'s password session is never idle-locked either (7 Dec)', static function () use ($dl): void {
    $o = $dl->owner();
    // From the tap: about +31 minutes, +7 days, +29 days, +58 days, +87 days (never 30 days without use).
    foreach (['+31 minutes', '+7 days', '+22 days', '+29 days', '+29 days'] as $i => $off) {
        Kit::advance($off);
        status(200, $dl->bea->get('/api/today'));
        eq('active', $dl->bea->get('/api/me')->json()['session']['state'], "me at $off");
        if ($i === 0) {
            eq('active', $o->get('/api/me')->json()['session']['state'], 'the owner is not locked');
        }
    }
});

test('device links: 90 days after the tap it signs itself out; lowering device_session_days applies at once', static function () use ($dl): void {
    Kit::at($dl->beaAt->modify('+90 days +1 minute')->format('Y-m-d\TH:i:s\Z'));
    $r = $dl->bea->get('/api/me');
    status(401, $r, 'session_expired');
    eq('link', $r->json()['sign_in'] ?? null);
    ok(str_contains($r->json()['detail'], 'Ask Hamza for a new link'), $r->json()['detail']);

    [$c, $a] = $dl->accept($dl->link('Bea'));
    status(200, $a);
    foreach (['+10 days', '+10 days'] as $off) {
        Kit::advance($off);
        status(200, $c->get('/api/today'));
    }
    $o = $dl->owner();
    $dl->reauth($o);
    status(200, $o->req('PATCH', '/api/settings', ['device_session_days' => 10]));
    $x = $c->get('/api/today');
    status(401, $x, 'session_expired');
    ok(str_contains($x->json()['detail'], '10 days'), $x->json()['detail']);
    status(400, $o->req('PATCH', '/api/settings', ['device_session_days' => 91]), 'validation_failed');
    status(400, $o->req('PATCH', '/api/settings', ['device_idle_days' => 0]), 'validation_failed');
    status(200, $o->req('PATCH', '/api/settings', ['device_session_days' => 90]));
    Harness::advance('+6 minutes');
    status(403, $o->req('PATCH', '/api/settings', ['device_idle_days' => 20]), 'reauth_required');
});

test('device links: 30 days unused signs a device out (background polls don\'t count); the daily cron tidies them', static function () use ($dl): void {
    [$c, $a] = $dl->accept($dl->link('Bea'));
    status(200, $a);
    foreach (['+10 days', '+10 days', '+9 days'] as $off) {
        Kit::advance($off);
        status(200, $c->get('/api/shell', ['X-KD-Background' => '1']));
        status(200, $c->get('/api/me'));
    }
    Kit::advance('+1 day +1 minute');
    $r = $c->get('/api/me');
    status(401, $r, 'session_expired');
    eq('link', $r->json()['sign_in'] ?? null);
    eq("This device hasn't been used for 30 days, so it has signed itself out. Ask Hamza for a new link.", $r->json()['detail']);
    eq('device_unused', Db::val('SELECT revoked_reason FROM session WHERE id = (SELECT used_session_id FROM invite_link WHERE token_hash = :h)', ['h' => hash('sha256', end($dl->tokens))]));

    [, $a] = $dl->accept($dl->link('Bea'));
    status(200, $a);
    $sid = (int)Db::val('SELECT used_session_id FROM invite_link WHERE token_hash = :h', ['h' => hash('sha256', end($dl->tokens))]);
    Kit::advance('+31 days');
    $seq = $dl->maxSeq();
    $out = \KD\Cron\Jobs::deviceSessions();
    ok($out['device_unused_revoked'] >= 1, json_encode($out));
    eq('device_unused', Db::val('SELECT revoked_reason FROM session WHERE id = :i', ['i' => $sid]));
    ok($dl->audit('session_revoke', null, $seq) !== null, 'the count is audited');
    ok($out['new_device_flags_closed'] >= 1, 'new_device flags older than 7 days are closed');
});

test('device links: every password route answers ask_owner on a device session, counts nothing and never signs it out', static function () use ($dl): void {
    [$c, $a] = $dl->accept($dl->link('Bea'));
    status(200, $a);
    $dl->bea = $c;
    $n = (int)Db::val('SELECT COUNT(*) FROM login_attempt WHERE ok = 0');
    $calls = [
        ['/api/auth/unlock', ['password' => 'x']], ['/api/auth/reauth', ['password' => 'x']], ['/api/auth/reauth', ['code' => '123456']],
        ['/api/me/password', ['current' => 'x', 'new' => 'a-long-enough-password-1']], ['/api/me/totp/setup', []],
        ['/api/me/totp/enable', ['code' => '123456']], ['/api/me/totp/disable', ['code' => '123456']],
    ];
    foreach (array_merge($calls, $calls) as [$path, $body]) {
        $r = $c->post($path, $body);
        status(403, $r, 'ask_owner');
        if ($path === '/api/auth/unlock') {
            eq("You sign in with Hamza's link, so there's no password here. Ask Hamza.", $r->json()['detail']);
        }
    }
    eq($n, (int)Db::val('SELECT COUNT(*) FROM login_attempt WHERE ok = 0'), 'no failures counted');
    eq('active', $c->get('/api/me')->json()['session']['state'], 'still signed in');
});

test('device links: re-auth and owner routes never ask a link user for a password; a forced owner role signs the device out', static function () use ($dl): void {
    $c = $dl->bea;
    $replace = static fn(string $p): string => preg_replace('/\{[a-z_]+\}/', '01JTEST0000000000000000000', $p);
    $n = 0;
    foreach (\KD\Core\Http\Kernel::router()->all() as $r) {
        if (empty($r['opts']['reauth'])) {
            continue;
        }
        $res = $c->req($r['method'], $replace($r['pattern']), []);
        ok($res->status === 403 && $res->code() !== 'reauth_required', $r['method'] . ' ' . $r['pattern'] . ': ' . $res);
        $n++;
    }
    ok($n >= 12, "$n re-auth routes checked");
    $s = $c->req('PATCH', '/api/settings', ['device_session_days' => 10]);
    ok($s->status === 403 && $s->code() !== 'reauth_required', (string)$s);
    // The re-auth helper itself (every in-handler site uses it: settings, the text override, the authenticator).
    try {
        \KD\Auth\SessionManager::requireReauth(['kind' => 'device', 'reauth_at' => \KD\Core\Clock::db()], 'x');
        ok(false, 'should throw');
    } catch (\KD\Core\Http\HttpError $e) {
        eq('ask_owner', $e->errorCode);
    }
    // The Ctx cap: even a role WITH owner-level rights never exercises them on a device session.
    $ctx = new \KD\Auth\Ctx(\KD\Core\Actor::system(), ['id' => 1, 'role' => 'senior'], ['kind' => 'device']);
    \KD\Auth\Permissions::reset();
    ok(!$ctx->can('audit.view') && $ctx->can('leads.read'), 'audit.view dropped');
    ok(!in_array('audit.view', $ctx->permissions(), true), 'permissions() filtered');
    try {
        $ctx->require('audit.view');
        ok(false, 'should throw');
    } catch (\KD\Core\Http\HttpError $e) {
        eq('ask_owner', $e->errorCode);
    }
    $pwCtx = new \KD\Auth\Ctx(\KD\Core\Actor::system(), ['id' => 1, 'role' => 'senior'], ['kind' => 'password']);
    ok($pwCtx->can('audit.view'), 'a password session keeps the role\'s rights');

    // Backstop: Bea's role forced to owner (or to the senior role) in the database signs the device out at once.
    foreach (['owner', 'senior'] as $role) {
        [$d, $a] = $dl->accept($dl->link('Bea'));
        status(200, $a);
        Db::exec('UPDATE `user` SET role = :r WHERE email = :e', ['r' => $role, 'e' => DL_BEA]);
        status(401, $d->get('/api/audit'), 'unauthenticated');
        eq('sign_in_changed', Db::val('SELECT revoked_reason FROM session WHERE id = (SELECT used_session_id FROM invite_link WHERE token_hash = :h)', ['h' => hash('sha256', end($dl->tokens))]));
        Db::exec("UPDATE `user` SET role = 'reception' WHERE email = :e", ['e' => DL_BEA]);
    }
});

test('device links: Reception\'s everyday screens all work on a device session (Practice Patient only)', static function () use ($dl): void {
    [$c, $a] = $dl->accept($dl->link('Bea'));
    status(200, $a);
    $dl->bea = $c;
    foreach (['/api/today', '/api/queue', '/api/people', '/api/templates', '/api/my-day', '/api/settings', '/api/me/sessions', '/api/flags?open=1', '/api/shell', '/api/numbers'] as $p) {
        status(200, $c->get($p));
    }
    status(200, $c->post('/api/search', ['q' => 'prac']));
    status(200, $c->post('/api/me/rules-ack'));
    $claim = $c->post('/api/queue/claim', ['practice' => true]);
    status(200, $claim);
    $lead = $claim->json()['card']['lead']['id'];
    status(200, $c->get('/api/leads/' . $lead));
    status(200, $c->get('/api/script?lead_id=' . $lead));
    $note = $c->post('/api/leads/' . $lead . '/notes', ['text' => 'Practice note from the phone.']);
    ok($note->status < 300, (string)$note);
    $pid = (int)Db::val('SELECT id FROM `lead` WHERE is_practice = 1');
    $main = (string)Db::val("SELECT public_id FROM person WHERE lead_id = :l AND role = 'main'", ['l' => $pid]);
    status(200, $c->post('/api/persons/' . $main . '/reveal', ['field' => 'dob', 'view_id' => 'devicetestview1']));
    $rel = $c->post('/api/locks/' . $lead . '/release', ['lock_token' => $claim->json()['card']['lock']['token']]);
    ok($rel->status < 300, (string)$rel);
    status(200, $c->get('/api/finish-these'));
    status(200, $dl->owner()->post('/api/practice/reset', []));
});

test('device links: a link user can never sign in with a password; a lockout leaves links and devices working; a link sign-in never resets the failure count', static function () use ($dl): void {
    Kit::advance('+20 minutes');
    $c = new Client();
    $unknown = $c->post('/api/auth/login', ['email' => 'nobody.here@example.test', 'password' => 'whatever-it-is-1']);
    $bea = $c->post('/api/auth/login', ['email' => DL_BEA, 'password' => 'whatever-it-is-1']);
    status(401, $bea, 'bad_credentials');
    eq([$unknown->json()['detail'], $unknown->json()['title']], [$bea->json()['detail'], $bea->json()['title']], 'the same answer as an unknown email');
    Db::exec('UPDATE `user` SET password_hash = :h WHERE email = :e', ['h' => \KD\Auth\Passwords::hash(DL_PW), 'e' => DL_BEA]);
    status(401, $c->post('/api/auth/login', ['email' => DL_BEA, 'password' => DL_PW]), 'bad_credentials');
    Db::exec('UPDATE `user` SET password_hash = NULL WHERE email = :e', ['e' => DL_BEA]);
    for ($i = 3; $i <= 4; $i++) {
        status(401, $c->post('/api/auth/login', ['email' => DL_BEA, 'password' => "wrong-$i-password"]), 'bad_credentials');
    }
    status(403, $c->post('/api/auth/login', ['email' => DL_BEA, 'password' => 'wrong-5-password']), 'account_locked');
    $f = $dl->owner()->get('/api/flags?open=1&kind=login_lockout')->json()['flags'];
    $texts = array_column($f, 'text');
    ok(in_array('Someone tried to sign in as Bea with a password 5 times. Bea uses a one-tap link, so their devices still work. Not expected? Check Team & logins › Devices.', $texts, true), json_encode($texts));
    status(200, $dl->bea->get('/api/today')); // the open device still works
    $key = \KD\Auth\LoginGuard::emailKey(DL_BEA);
    \KD\Core\Clock::set(Harness::$now);
    $before = \KD\Auth\LoginGuard::recentFailures($key);
    eq(5, $before);
    [$d, $a] = $dl->accept($dl->link('Bea'));
    status(200, $a); // a fresh link still signs in while password sign-in is locked
    eq($before, \KD\Auth\LoginGuard::recentFailures($key), 'the device sign-in did not reset the count');
    $dl->bea = $d;
    Kit::advance('+20 minutes');
});

test('device links: a new link kills the older one; purpose must match the method; a forced code makes the link a mismatch', static function () use ($dl): void {
    $o = $dl->owner();
    $old = $dl->link('Bea', $o);
    $new = $dl->link('Bea', $o);
    status(404, (new Client())->get('/api/invite/' . $old), 'invite_invalid');
    $users = array_column($o->get('/api/users')->json()['users'], null, 'id');
    eq('device', $users[$dl->id['Bea']]['open_link']['purpose'] ?? null);
    eq('link', $users[$dl->id['Bea']]['sign_in_method']);
    eq('password', $users[$dl->id['Pat']]['sign_in_method']);
    $dl->reauth($o);
    $x = $o->post('/api/users/' . $dl->id['Pat'] . '/link', ['purpose' => 'device']);
    status(422, $x, 'not_allowed_now');
    eq('They sign in with a password. Switch them to a one-tap link first.', $x->json()['detail']);
    foreach (['invite', 'reset'] as $p) {
        $x = $o->post('/api/users/' . $dl->id['Bea'] . '/link', ['purpose' => $p]);
        status(422, $x, 'not_allowed_now');
        ok(str_contains($x->json()['detail'], 'Make a sign-in link instead'), $x->json()['detail']);
    }
    Db::exec('UPDATE `user` SET totp_enabled = 1 WHERE email = :e', ['e' => DL_BEA]);
    status(404, (new Client())->get('/api/invite/' . $new), 'invite_invalid');
    $seq = $dl->maxSeq();
    status(404, (new Client())->post('/api/invite/' . $new, ['sign_in' => true]), 'invite_invalid');
    eq('mismatch', json_decode((string)$dl->audit('device_link_refused', $dl->id['Bea'], $seq)['after_json'], true)['reason'] ?? null);
    Db::exec('UPDATE `user` SET totp_enabled = 0 WHERE email = :e', ['e' => DL_BEA]);
});

test('device links: the owner sees each device and signs one out (no re-auth); opening the list resolves the new-device flags', static function () use ($dl): void {
    $dl->signOutAll('Bea');
    [$phone, $a] = $dl->accept($dl->link('Bea'), DL_UA_IPHONE);
    status(200, $a);
    Kit::advance('+1 minute');
    [$laptop, $b] = $dl->accept($dl->link('Bea'), DL_UA_WIN);
    status(200, $b);
    $bea = $dl->beaRow();
    ok((int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'new_device' AND user_id = :u AND resolved_at IS NULL", ['u' => (int)$bea['id']]) >= 2, 'two flags');
    $o = $dl->owner();
    Harness::advance('+6 minutes'); // no re-auth window: sign-outs don't need one (D-C)
    $l = $o->get('/api/users/' . $dl->id['Bea'] . '/sessions');
    status(200, $l);
    $list = $l->json()['sessions'];
    eq(2, count($list));
    eq(['Chrome on Windows', 'Safari on iPhone'], array_column($list, 'device'), 'newest last_active_at first');
    ok(isset($list[0]['expires_at'], $list[0]['last_active_at'], $list[0]['created_at']) && $list[0]['kind'] === 'device', json_encode($list[0]));
    eq(0, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'new_device' AND user_id = :u AND resolved_at IS NULL", ['u' => (int)$bea['id']]), 'seen by the owner');
    eq(2, array_column($o->get('/api/users')->json()['users'], null, 'id')[$dl->id['Bea']]['devices']);
    status(403, $phone->get('/api/users/' . $dl->id['Bea'] . '/sessions'));
    status(403, $phone->post('/api/users/' . $dl->id['Bea'] . '/sessions/' . $list[0]['id'] . '/revoke'));

    $seq = $dl->maxSeq();
    $r = $o->post('/api/users/' . $dl->id['Bea'] . '/sessions/' . $list[1]['id'] . '/revoke');
    status(200, $r);
    eq(1, $r->json()['signed_out']);
    $x = $phone->get('/api/today');
    status(401, $x, 'unauthenticated');
    eq(['link', "You've been signed out on this device. Ask Hamza for a new link."], [$x->json()['sign_in'] ?? null, $x->json()['detail']]);
    status(200, $laptop->get('/api/today'));
    eq('device', json_decode((string)$dl->audit('session_revoke', $dl->id['Bea'], $seq)['after_json'], true)['scope'] ?? null);

    $mine = array_values(array_filter($o->get('/api/me/sessions')->json()['sessions'], static fn($s) => $s['current']))[0]['id'];
    status(404, $o->post('/api/users/' . $dl->id['Bea'] . '/sessions/' . $mine . '/revoke'), 'not_found');
    status(404, $o->post('/api/users/' . $dl->id['Bea'] . '/sessions/abc/revoke'), 'not_found');
    $ownerId = $o->get('/api/me')->json()['user']['id'];
    $self = $o->post('/api/users/' . $ownerId . '/sessions/' . $mine . '/revoke');
    status(422, $self, 'not_allowed_now');
    eq("That's the device you're using. Use Sign out instead.", $self->json()['detail']);
    status(200, $o->post('/api/users/' . $dl->id['Bea'] . '/sign-out-everywhere'));
    status(401, $laptop->get('/api/today'), 'unauthenticated');
});

test('device links: at most 5 live devices; the least recently used one is signed out', static function () use ($dl): void {
    $dl->signOutAll('Bea');
    $bea = $dl->beaRow();
    $limited = static fn() => (int)Db::val("SELECT COUNT(*) FROM session WHERE user_id = :u AND revoked_reason = 'device_limit'", ['u' => (int)$bea['id']]);
    $before = $limited();
    $clients = [];
    for ($i = 0; $i < 6; $i++) {
        Kit::advance('+1 minute');
        [$c, $a] = $dl->accept($dl->link('Bea'));
        status(200, $a);
        $clients[] = $c;
        if ($i === 2) {
            Kit::advance('+1 minute');
            status(200, $clients[0]->get('/api/today')); // device 0 used again, so device 1 is now the least recently used
        }
    }
    Kit::advance('+1 minute');
    eq(5, count(\KD\Auth\SessionManager::liveDevices((int)$bea['id'])));
    status(401, $clients[1]->get('/api/me'), 'unauthenticated');
    status(200, $clients[0]->get('/api/me'));
    status(200, $clients[5]->get('/api/me'));
    eq(1, $limited() - $before);
    $dl->bea = $clients[5];
});

test('device links: turning Bea off ends her devices and her open link; turned back on, a new link works', static function () use ($dl): void {
    $o = $dl->owner();
    $open = $dl->link('Bea', $o);
    $dl->reauth($o);
    $v = array_column($o->get('/api/users')->json()['users'], null, 'id')[$dl->id['Bea']]['version'];
    status(200, $o->req('PATCH', '/api/users/' . $dl->id['Bea'], ['version' => $v, 'active' => false]));
    $x = $dl->bea->get('/api/today');
    status(401, $x, 'unauthenticated');
    eq('link', $x->json()['sign_in'] ?? null);
    status(404, (new Client())->get('/api/invite/' . $open), 'invite_invalid');
    status(200, $o->req('PATCH', '/api/users/' . $dl->id['Bea'], ['version' => $v + 1, 'active' => true]));
    [$c, $a] = $dl->accept($dl->link('Bea', $o));
    status(200, $a);
    $dl->bea = $c;
});

test('device links: switching method revokes everything, never audits a credential; owners can\'t be link users', static function () use ($dl): void {
    $o = $dl->owner();
    $dl->reauth($o);
    $ver = static fn(string $n) => array_column($o->get('/api/users')->json()['users'], null, 'id')[$dl->id[$n]]['version'];
    // Link → password: devices signed out, then a set-password link.
    $r = $o->req('PATCH', '/api/users/' . $dl->id['Bea'], ['version' => $ver('Bea'), 'sign_in_method' => 'password']);
    status(200, $r);
    eq(['password', false], [$r->json()['user']['sign_in_method'], $r->json()['user']['has_password']]);
    status(401, $dl->bea->get('/api/today'), 'unauthenticated');
    $inv = $o->post('/api/users/' . $dl->id['Bea'] . '/link', ['purpose' => 'invite']);
    status(200, $inv);
    $t = $dl->token($inv->json()['link']['url']);
    status(200, (new Client())->post('/api/invite/' . $t, ['password' => DL_PW]));
    $p = new Client();
    status(200, $p->login(DL_BEA, DL_PW));
    // Give her a code too, so the switch back has a TOTP secret to remove.
    Db::exec('UPDATE `user` SET totp_secret_enc = :s, totp_enabled = 1 WHERE email = :e', ['s' => \KD\Core\Crypto::encrypt('JBSWY3DPEHPK3PXP'), 'e' => DL_BEA]);
    $seq = $dl->maxSeq();
    $dl->reauth($o);
    $r = $o->req('PATCH', '/api/users/' . $dl->id['Bea'], ['version' => $ver('Bea'), 'sign_in_method' => 'link']);
    status(200, $r);
    $u = $dl->beaRow();
    eq([null, null, null, 0], [$u['password_hash'], $u['totp_secret_enc'], $u['totp_pending_enc'], (int)$u['totp_enabled']]);
    status(401, $p->get('/api/today'), 'unauthenticated');
    status(401, (new Client())->post('/api/auth/login', ['email' => DL_BEA, 'password' => DL_PW]), 'bad_credentials');
    $after = json_decode((string)$dl->audit('user_update', $dl->id['Bea'], $seq)['after_json'], true);
    // "password" is a hidden audit field (only a reference is stored, as for invite_used's "(set)"); totp is plain.
    eq(['link', true, '(removed)'], [$after['sign_in_method'], array_key_exists('password', $after), $after['totp']]);
    eq(0, (int)Db::val("SELECT COUNT(*) FROM audit WHERE CONCAT(COALESCE(before_json, ''), COALESCE(after_json, '')) LIKE '%argon2%'
        OR CONCAT(COALESCE(before_json, ''), COALESCE(after_json, '')) LIKE '%password_hash%' OR CONCAT(COALESCE(before_json, ''), COALESCE(after_json, '')) LIKE '%totp_secret%'"),
        'no audit row holds a hash or a secret');

    $x = $o->req('PATCH', '/api/users/' . $dl->id['Bea'], ['version' => $ver('Bea'), 'role' => 'owner']);
    status(422, $x, 'not_allowed_now');
    eq('Owners sign in with a password. Switch them to password sign-in first.', $x->json()['detail']);
    $me = $o->get('/api/me')->json()['user']['id'];
    $y = $o->req('PATCH', '/api/users/' . $me, ['version' => $ver('Bea') /* any */, 'sign_in_method' => 'link']);
    status(422, $y, 'not_allowed_now');
    eq('Owners sign in with a password.', $y->json()['detail']);
    // Pat (a password Reception login) switched to a one-tap link (the web's "Switch to one-tap link").
    $z = $o->req('PATCH', '/api/users/' . $dl->id['Pat'], ['version' => $ver('Pat'), 'sign_in_method' => 'link']);
    status(200, $z);
    [, $a] = $dl->accept($dl->link('Pat', $o));
    status(200, $a);
    [$c, $a] = $dl->accept($dl->link('Bea', $o));
    status(200, $a);
    $dl->bea = $c;
});

test('device links: a browser that is signed in never uses a link up (409); a dead cookie is simply replaced', static function () use ($dl): void {
    $o = $dl->owner();
    $t = $dl->link('Bea', $o);
    foreach (['active', 'after 31 minutes'] as $state) {
        if ($state !== 'active') {
            Kit::advance('+31 minutes');
            eq('active', $o->get('/api/me')->json()['session']['state'], 'the owner is never idle-locked');
        }
        $g = $o->get('/api/invite/' . $t);
        status(200, $g);
        eq(['someone_else', 'Hamza'], [$g->json()['here'], $g->json()['here_name'] ?? null], $state);
        $p = $o->post('/api/invite/' . $t, ['sign_in' => true]);
        status(409, $p, 'signed_in_here');
        eq('Hamza is signed in on this device. This link is for Bea: open it on their own phone or laptop.', $p->json()['detail']);
        eq(null, Db::val('SELECT used_at FROM invite_link WHERE token_hash = :h', ['h' => hash('sha256', $t)]), 'not used up');
        ok(in_array($o->get('/api/me')->json()['session']['state'], ['active', 'idle_locked'], true), 'the owner is still signed in');
    }
    $g = $dl->bea->get('/api/invite/' . $t);
    eq('you', $g->json()['here']);
    $p = $dl->bea->post('/api/invite/' . $t, ['sign_in' => true]);
    status(409, $p, 'signed_in_here');
    eq("You're already signed in on this device.", $p->json()['detail']);
    // Signing out all devices cancels the open link too (a lost phone may hold it in WhatsApp).
    $dead = $dl->bea;
    $dl->signOutAll('Bea');
    status(404, (new Client())->get('/api/invite/' . $t), 'invite_invalid');
    // A revoked cookie is ignored: a new link signs that browser in with a NEW cookie.
    $oldCookie = $dead->cookies;
    [, $a] = $dl->accept($dl->link('Bea'), DL_UA_IPHONE, $dead);
    status(200, $a);
    ok($dead->cookies !== $oldCookie, 'a fresh cookie');
    $dl->bea = $dead;
});

test('device links: signing out one device or all devices also cancels the unused link (lost phone holding a WhatsApp link)', static function () use ($dl): void {
    $o = $dl->owner();
    [$phone, $a] = $dl->accept($dl->link('Bea', $o));
    status(200, $a);
    $spare = $dl->link('Bea', $o); // for the laptop, sent by WhatsApp, not yet opened
    $sid = (string)Db::val('SELECT used_session_id FROM invite_link WHERE used_session_id IS NOT NULL ORDER BY id DESC LIMIT 1');
    $seq = $dl->maxSeq();
    $r = $o->post('/api/users/' . $dl->id['Bea'] . '/sessions/' . $sid . '/revoke');
    status(200, $r);
    eq([1, 1], [$r->json()['signed_out'], $r->json()['links_cancelled']]);
    eq(1, json_decode((string)$dl->audit('session_revoke', $dl->id['Bea'], $seq)['after_json'], true)['links_cancelled'] ?? null);
    status(401, $phone->get('/api/today'), 'unauthenticated');
    [, $x] = $dl->accept($spare);
    status(404, $x, 'invite_invalid');

    [$laptop, $a] = $dl->accept($dl->link('Bea', $o), DL_UA_WIN);
    status(200, $a);
    $spare = $dl->link('Bea', $o);
    $seq = $dl->maxSeq();
    $r = $o->post('/api/users/' . $dl->id['Bea'] . '/sign-out-everywhere');
    status(200, $r);
    eq(1, $r->json()['links_cancelled']);
    $aj = json_decode((string)$dl->audit('session_revoke', $dl->id['Bea'], $seq)['after_json'], true);
    eq(['everywhere', 1], [$aj['scope'] ?? null, $aj['links_cancelled'] ?? null]);
    status(401, $laptop->get('/api/today'), 'unauthenticated');
    [, $x] = $dl->accept($spare);
    status(404, $x, 'invite_invalid');
    eq(1, (int)Db::val("SELECT COUNT(*) FROM audit WHERE action = 'device_link_refused' AND seq > :s", ['s' => $seq]), 'refused, audited once');

    // Re-sending a known dead link can't grow the audit log: one row per link and reason per day.
    for ($i = 0; $i < 8; $i++) {
        [, $x] = $dl->accept($spare);
        status(404, $x, 'invite_invalid');
    }
    eq(1, (int)Db::val("SELECT COUNT(*) FROM audit WHERE action = 'device_link_refused' AND seq > :s", ['s' => $seq]), 'still one row');

    [$c, $a] = $dl->accept($dl->link('Bea', $o));
    status(200, $a);
    $dl->bea = $c;
});

test('device links: an unknown email and a link user cost one password check, like a real account (fixed dummy hash)', static function (): void {
    $dummy = (new \ReflectionClassConstant(\KD\Auth\Passwords::class, 'DUMMY_ARGON2ID'))->getValue();
    if (\KD\Auth\Passwords::algo() === PASSWORD_ARGON2ID) {
        eq(false, password_needs_rehash($dummy, PASSWORD_ARGON2ID), 'the dummy uses the same cost as a real hash');
    }
    eq(false, \KD\Auth\Passwords::verify('anything at all', null));
    eq(false, \KD\Auth\Passwords::verify('', ''));
});

test('device links: 20 unknown tokens from one connection give 429 (even for a good link); 16 minutes later it works; Bea is never locked by it', static function () use ($dl): void {
    Kit::advance('+20 minutes');
    $t = $dl->link('Bea');
    $c = new Client();
    for ($i = 0; $i < 20; $i++) {
        $bad = 'unknownToken' . str_repeat((string)($i % 10), 20);
        $r = $i % 2 ? $c->get('/api/invite/' . $bad) : $c->post('/api/invite/' . $bad, ['sign_in' => true]);
        status(404, $r, 'invite_invalid');
    }
    status(429, $c->get('/api/invite/' . $t), 'rate_limited');
    status(429, $c->post('/api/invite/' . $t, ['sign_in' => true]), 'rate_limited');
    Kit::advance('+16 minutes');
    status(200, $c->get('/api/invite/' . $t));
    eq(null, $dl->beaRow()['locked_until']);
    [, $a] = $dl->accept($t);
    status(200, $a);
});

test('device links: the audit chain still verifies and holds no raw token', static function () use ($dl): void {
    $v = $dl->owner()->get('/api/audit/verify');
    status(200, $v);
    eq(true, $v->json()['ok'], json_encode($v->json()));
    ok(count($dl->tokens) >= 10, count($dl->tokens) . ' tokens');
    foreach ($dl->tokens as $t) {
        eq(0, (int)Db::val("SELECT COUNT(*) FROM audit WHERE CONCAT(COALESCE(before_json, ''), COALESCE(after_json, ''), COALESCE(reason, '')) LIKE :t", ['t' => '%' . $t . '%']), 'token in audit');
    }
});

test('device links, the update window: new code on the old schema keeps password sign-in, /api/me, Team and invites working; device paths say "updating"', static function () use ($dl): void {
    Kit::advance('+1 hour');
    foreach (['ALTER TABLE `user` DROP COLUMN sign_in_method', 'ALTER TABLE session DROP COLUMN kind', 'ALTER TABLE invite_link DROP COLUMN used_session_id'] as $sql) {
        Db::pdo()->exec($sql);
    }
    \KD\Core\Schema::reset();
    try {
        $o = $dl->owner();
        $me = $o->get('/api/me');
        status(200, $me);
        eq(['password', 'password'], [$me->json()['user']['sign_in_method'], $me->json()['session']['kind']]);
        $u = $o->get('/api/users');
        status(200, $u);
        eq(0, array_column($u->json()['users'], null, 'id')[$dl->id['Pat']]['devices']);
        $dl->reauth($o);
        $r = $o->post('/api/users', ['name' => 'Ola', 'email' => 'ola.update@example.test', 'role' => 'reception']);
        status(200, $r);
        $t = $dl->token($r->json()['link']['url']);
        $c = new Client();
        status(200, $c->get('/api/invite/' . $t));
        $a = $c->post('/api/invite/' . $t, ['password' => DL_PW]);
        status(200, $a);
        $c->csrf = $a->json()['csrf'];
        status(200, $c->get('/api/today'));
        status(404, (new Client())->get('/api/invite/unknownTokenDuringUpdate00000'), 'invite_invalid');
        $x = $o->post('/api/users', ['name' => 'Lin', 'email' => 'lin.update@example.test', 'role' => 'reception', 'sign_in_method' => 'link']);
        status(503, $x, 'updating');
        eq('Lead Desk is updating. Try again in a minute.', $x->json()['detail']);
        status(503, $o->get('/api/users/' . $dl->id['Pat'] . '/sessions'), 'updating');
    } finally {
        // Put the schema back the way a real update does: migrate.php re-runs 0011 (its row removed first).
        Db::exec("DELETE FROM schema_migration WHERE version = '0011_device_links'");
        $cmd = 'KD_CONFIG_DIR=' . escapeshellarg(Harness::$configDir) . ' KD_STORAGE_DIR=' . escapeshellarg(Harness::$storageDir) . ' '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(Harness::$apiDir . '/app/migrate.php') . ' 2>&1';
        exec($cmd, $out, $rc);
        eq(0, $rc, implode("\n", $out));
        \KD\Core\Schema::reset();
    }
    ok(\KD\Core\Schema::deviceLinksReady(), 'migrated');
    eq('password', $dl->beaRow()['sign_in_method'], 'existing users come back as password');
});
