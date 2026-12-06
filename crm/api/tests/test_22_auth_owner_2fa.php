<?php
declare(strict_types=1);

use KD\Core\Db;
use KDTest\Client;
use KDTest\Harness;

/**
 * The one switch "owner 2FA required" (setting owner_2fa_required, KD\Auth\OwnerTwoFactor).
 * The owner, 15 Nov: "Forget all this two factor right, that can be done later. I just want it live for the caller."
 *
 * - An install with "Skip for now" (a second, separate instance with its own database).
 * - OFF: an owner without a code signs in with email + password straight to an active session.
 * - OFF: an owner who HAS turned the code on is still asked for it (an enabled code is never skipped).
 * - The role change to owner follows the switch.
 * - ON again: an owner without a code gets the set-up (at the next sign-in, and in a session already open),
 *   never a dead end.
 * - Every flip is a re-auth'd, audited setting change.
 *
 * The rest of the suite runs with the switch ON, so this file always leaves it ON.
 */

define('O2FA_SKIP_DB', \KDTest\Harness::subDb('skip'));

/** Audit JSON is stored canonical (keys sorted): compare it key-sorted. */
function o2fa_keys(array|string|null $j): array
{
    $a = is_array($j) ? $j : (json_decode((string)$j, true) ?? []);
    ksort($a);
    return $a;
}
const O2FA_PW = 'saltire-harbour-pebble-41';

$o2 = new class {
    /** @var array<string,Client> */
    public array $c = [];
    /** @var array<string,string> name => public id */
    public array $id = [];

    public function owner(): Client
    {
        $o = Harness::$facts['owner'];
        $c = new Client();
        $r = $c->login($o['email'], $o['password'], $o['totp']);
        status(200, $r);
        eq('active', $r->json()['state'], 'the owner with a code ends up signed in');
        return $c;
    }

    /** Flip the switch as $c (re-auth first) and check what the server now says. */
    public function flip(Client $c, bool $on, string $password): void
    {
        status(200, $c->reauth($password));
        $r = $c->req('PATCH', '/api/settings', ['owner_2fa_required' => $on]);
        status(200, $r);
        eq($on, $r->json()['settings']['owner_2fa_required'] ?? null, 'the switch reads back');
    }

    /** A new team member through the real invite link; returns the client she is signed in with. */
    public function invite(Client $by, string $name, string $email, string $role): array
    {
        status(200, $by->reauth(Harness::$facts['owner']['password']));
        $r = $by->post('/api/users', ['name' => $name, 'email' => $email, 'role' => $role]);
        status(200, $r);
        $this->id[$name] = $r->json()['user']['id'];
        $url = $r->json()['link']['url'];
        $c = new Client();
        $a = $c->post('/api/invite/' . substr($url, strrpos($url, '/') + 1), ['password' => O2FA_PW]);
        status(200, $a);
        $c->csrf = $a->json()['csrf'] ?? null;
        return [$c, $a];
    }

    /** @return array<string,mixed>|null the newest audit row for an action (and entity id) */
    public function audit(string $action, ?string $entityId = null): ?array
    {
        return $entityId === null
            ? Db::one('SELECT * FROM audit WHERE action = :a ORDER BY seq DESC LIMIT 1', ['a' => $action])
            : Db::one('SELECT * FROM audit WHERE action = :a AND entity_id = :e ORDER BY seq DESC LIMIT 1', ['a' => $action, 'e' => $entityId]);
    }
};

test('install with "Skip for now": no code, the switch recorded OFF and audited, the token still shown once; the owner signs in with email and password', static function (): void {
    Harness::recreateDatabase(O2FA_SKIP_DB);
    $inst = Harness::spawnInstance('skip');
    $html = ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'text/html'];
    $tok = static function (string $body): string {
        ok((bool)preg_match('/name="form_token" value="([^"]+)"/', $body, $m), 'form token present');
        return $m[1];
    };
    $d = Harness::db();
    $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $d['host'], $d['port'], O2FA_SKIP_DB), $d['user'], $d['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $email = 'skip.owner@example.test';
    $password = 'kinghorn-ferry-lantern-36';
    try {
        $c = new Client($inst['base']);
        $r = $c->get('/install/', ['Accept' => 'text/html']);
        $r = $c->req('POST', '/install/', http_build_query([
            'action' => 'setup', 'form_token' => $tok($r->body),
            'db_host' => $d['host'], 'db_port' => (string)$d['port'], 'db_name' => O2FA_SKIP_DB, 'db_user' => $d['user'], 'db_pass' => $d['pass'],
            'app_url' => $inst['base'], 'owner_name' => 'Hamza', 'owner_email' => $email, 'owner_password' => $password, 'owner_password2' => $password,
        ]), $html);
        eq(303, $r->status, 'step 1: ' . substr($r->body, 0, 300));

        $step2 = $c->get('/install/?step=2', ['Accept' => 'text/html']);
        eq(200, $step2->status);
        ok(str_contains($step2->body, 'Skip for now'), 'the 2-step page offers "Skip for now"');
        ok(str_contains($step2->body, 'name="code"'), 'setting the code up is still offered as before');
        ok(str_contains($step2->body, 'turn the code on later in Settings › My account'), 'it says where to turn it on later');

        // Someone without the owner's step cookie can't finish the install by skipping.
        $x = new Client($inst['base']);
        $xt = $tok($x->get('/install/', ['Accept' => 'text/html'])->body);
        $xr = $x->req('POST', '/install/', http_build_query(['action' => 'skip_totp', 'form_token' => $xt]), $html);
        ok(str_contains($xr->body, 'Sign in as the owner'), 'no step cookie: the owner\'s sign-in, not a finished install');
        eq('null', (string)$pdo->query("SELECT value_json FROM setting WHERE setting_key = 'installed_at'")->fetchColumn(), 'still not installed');

        $done = $c->req('POST', '/install/', http_build_query(['action' => 'skip_totp', 'form_token' => $tok($step2->body)]), $html);
        eq(200, $done->status, substr($done->body, 0, 300));
        ok(str_contains($done->body, 'Installed. The installer is now locked.'), 'done page');
        ok(str_contains($done->body, 'You skipped the 2-step code'), 'it says the code was skipped');
        ok(str_contains($done->body, 'config/secret.php'), 'the keys backup is still on the list');
        ok(!str_contains($done->body, 'a code from your authenticator app'), 'sign in with email and password only');
        ok((bool)preg_match('#<code class="token">(kd_[A-Za-z0-9_-]+)</code>#', $done->body), 'Claude\'s token shown once, as before');

        $owner = $pdo->query("SELECT * FROM `user` WHERE email = '$email'")->fetch(PDO::FETCH_ASSOC);
        eq('owner', $owner['role']);
        eq(0, (int)$owner['totp_enabled'], 'no code');
        ok($owner['totp_secret_enc'] === null && $owner['totp_pending_enc'] === null, 'the unconfirmed secret is dropped');
        eq('false', (string)$pdo->query("SELECT value_json FROM setting WHERE setting_key = 'owner_2fa_required'")->fetchColumn(), 'switch recorded OFF');
        ok((string)$pdo->query("SELECT value_json FROM setting WHERE setting_key = 'installed_at'")->fetchColumn() !== 'null', 'installed_at set');
        eq(1, (int)$pdo->query('SELECT COUNT(*) FROM api_token')->fetchColumn(), 'Claude\'s token made');
        $actions = $pdo->query('SELECT action FROM audit ORDER BY seq')->fetchAll(PDO::FETCH_COLUMN);
        foreach (['install', 'user_create', 'totp_skip', 'setting_change', 'api_token_create', 'install_complete'] as $a) {
            ok(in_array($a, $actions, true), "audit has $a");
        }
        ok(!in_array('totp_enable', $actions, true), 'no totp_enable');
        $sw = $pdo->query("SELECT before_json, after_json, actor_type, reason FROM audit WHERE action = 'setting_change' AND entity_id = 'owner_2fa_required'")->fetch(PDO::FETCH_ASSOC);
        eq(['owner_2fa_required' => false], json_decode((string)$sw['after_json'], true));
        eq('installer', $sw['actor_type']);
        eq(null, $sw['reason'], 'the reason is not in a plain column (B1: encrypted in audit_value)');

        // Locked, as before.
        eq(403, $c->get('/install/', ['Accept' => 'text/html'])->status, 'installer locked');

        // Sign in: email + password, straight to an active owner session.
        $h = new Client($inst['base']);
        $r = $h->post('/api/auth/login', ['email' => $email, 'password' => $password]);
        status(200, $r);
        eq('active', $r->json()['state'], 'no code asked');
        eq('owner', $r->json()['me']['user']['role']);
        ok(in_array('audit.view', $r->json()['me']['permissions'], true), 'owner rights');
        $h->csrf = $r->json()['csrf'];
        status(200, $h->get('/api/audit'));
        $swView = $h->get('/api/audit?action=setting_change&entity_id=owner_2fa_required')->json()['items'][0] ?? [];
        ok(str_contains((string)($swView['reason'] ?? ''), 'skipped'), 'the owner\'s audit viewer shows the reason: it was skipped: ' . json_encode($swView));
        $login = $pdo->query("SELECT after_json FROM audit WHERE action = 'login' ORDER BY seq DESC LIMIT 1")->fetchColumn();
        eq(o2fa_keys(['via' => 'password', 'state' => 'active', 'owner_2fa_required' => false]), o2fa_keys($login), 'the sign-in without a code is audited as such');
        eq(true, $h->get('/api/audit/verify')->json()['ok'] ?? null, 'the audit chain is intact');

        // Later, from Settings › My account: turn the code on (after a re-auth, V35). From then on it is always asked.
        status(403, $h->post('/api/me/totp/setup'), 'reauth_required');
        status(200, $h->reauth($password));
        $s = $h->post('/api/me/totp/setup');
        status(200, $s);
        $secret = str_replace(' ', '', $s->json()['secret']);
        $e = $h->post('/api/me/totp/enable', ['code' => Harness::totp($secret)]);
        status(200, $e);
        eq(true, $e->json()['totp_enabled'] ?? null);
        $again = (new Client($inst['base']))->post('/api/auth/login', ['email' => $email, 'password' => $password]);
        status(200, $again);
        eq('mfa_pending', $again->json()['state'], 'with the code on, the code is asked even though the switch is off');
    } finally {
        Harness::stopInstance('skip');
        Harness::pdoServer()->exec('DROP DATABASE IF EXISTS `' . O2FA_SKIP_DB . '`');
    }
});

test('switch OFF (re-auth, audited): an owner without a code signs in with email and password straight to an active session', static function () use ($o2): void {
    $owner = $o2->owner(); // signing in with the code opens a 5-minute re-auth window
    $o2->c['owner'] = $owner;
    status(400, $owner->req('PATCH', '/api/settings', ['owner_2fa_required' => 'off']), 'validation_failed');
    $o2->flip($owner, false, Harness::$facts['owner']['password']);
    $row = $o2->audit('setting_change', 'owner_2fa_required');
    eq(['owner_2fa_required' => true], json_decode((string)$row['before_json'], true));
    eq(['owner_2fa_required' => false], json_decode((string)$row['after_json'], true));
    eq('Owner 2FA not required for now', \KD\Core\Audit::reasonOf((int)$row['seq']), 'the reason, encrypted in audit_value');
    eq(null, $row['reason'], 'not in the plain column');
    eq('user', $row['actor_type']);
    eq(false, $owner->get('/api/settings')->json()['settings']['owner_2fa_required']);

    // A new owner (invited as owner, no code): straight in.
    [$cal, $a] = $o2->invite($owner, 'Callum', 'callum.owner@example.test', 'owner');
    eq('active', $a->json()['state'], 'invite → active, not totp_setup');
    eq('owner', $a->json()['me']['user']['role']);
    status(200, $cal->get('/api/audit'));
    eq('active', $cal->get('/api/me')->json()['session']['state']);
    eq(o2fa_keys(['via' => 'invite', 'state' => 'active', 'owner_2fa_required' => false]), o2fa_keys($o2->audit('login', $o2->id['Callum'])['after_json']));
    status(204, $cal->post('/api/auth/logout'));

    // And again at the sign-in page: email + password, no code.
    $cal = new Client();
    $r = $cal->post('/api/auth/login', ['email' => 'callum.owner@example.test', 'password' => O2FA_PW]);
    status(200, $r);
    eq('active', $r->json()['state']);
    ok(in_array('users.manage', $r->json()['me']['permissions'], true), 'full owner rights');
    $cal->csrf = $r->json()['csrf'];
    status(200, $cal->get('/api/users'));
    // Reception can't touch the switch.
    [$rec] = $o2->invite($owner, 'Iona', 'iona.front@example.test', 'reception');
    status(403, $rec->req('PATCH', '/api/settings', ['owner_2fa_required' => true]), 'forbidden');
    ok(!array_key_exists('owner_2fa_required', $rec->get('/api/settings')->json()['settings']), 'reception doesn\'t even see it');
    $o2->c['callum'] = $cal;
    $o2->c['iona'] = $rec;
});

test('switch OFF: an owner who HAS turned the code on is still asked for it; owners can turn their code on from Settings › My account', static function () use ($o2): void {
    $o = Harness::$facts['owner'];
    Harness::advance('+31 seconds');
    $c = new Client();
    $r = $c->post('/api/auth/login', ['email' => $o['email'], 'password' => $o['password']]);
    status(200, $r);
    eq('mfa_pending', $r->json()['state'], 'the code is still asked while the switch is off');
    ok(!isset($r->json()['me']), 'nothing about the account before the code');
    $c->csrf = $r->json()['csrf'];
    status(401, $c->get('/api/audit'), 'mfa_required');
    status(401, $c->post('/api/auth/totp', ['code' => '000000']), 'bad_code');
    status(200, $c->post('/api/auth/totp', ['code' => Harness::totp($o['totp'])]));

    // Callum (no code, active session) turns his on from Settings › My account: the same set-up endpoints.
    $cal = $o2->c['callum'];
    status(200, $cal->reauth(O2FA_PW)); // V35: the set-up needs a re-auth
    $s = $cal->post('/api/me/totp/setup');
    status(200, $s);
    $secret = str_replace(' ', '', $s->json()['secret']);
    $e = $cal->post('/api/me/totp/enable', ['code' => Harness::totp($secret)]);
    status(200, $e);
    eq(['state' => 'active', 'totp_enabled' => true], array_diff_key($e->json(), ['recovery_codes' => 1]), 'turned on in place; the session carries on');
    eq(10, count($e->json()['recovery_codes'] ?? []), 'ten recovery codes, shown once (B5)');
    status(200, $cal->get('/api/audit'));
    ok($o2->audit('totp_enable', $o2->id['Callum']) !== null, 'totp_enable audited');
    status(403, $cal->post('/api/me/totp/disable', ['code' => Harness::totp($secret)]), 'forbidden'); // an owner's code stays on, as before
    $r = (new Client())->post('/api/auth/login', ['email' => 'callum.owner@example.test', 'password' => O2FA_PW]);
    eq('mfa_pending', $r->json()['state'] ?? null, 'from now on Callum is asked for his code');
    Harness::$facts['o2fa_callum_totp'] = $secret;
});

test('role change to owner follows the switch: OFF it goes through without 2FA; ON it needs 2FA first', static function () use ($o2): void {
    $owner = $o2->c['owner'];
    $iona = $o2->c['iona'];
    status(200, $owner->reauth(Harness::$facts['owner']['password']));
    $ver = (int)Db::val('SELECT version FROM `user` WHERE public_id = :p', ['p' => $o2->id['Iona']]);
    $p = $owner->req('PATCH', '/api/users/' . $o2->id['Iona'], ['version' => $ver, 'role' => 'owner']);
    status(200, $p, null);
    eq('owner', $p->json()['user']['role'], 'switch OFF: promoted without 2FA');
    eq(false, $p->json()['user']['totp_enabled']);
    status(401, $iona->get('/api/me'), 'unauthenticated'); // a role change still signs her out everywhere
    $iona = new Client();
    $r = $iona->post('/api/auth/login', ['email' => 'iona.front@example.test', 'password' => O2FA_PW]);
    status(200, $r);
    eq('active', $r->json()['state'], 'and she signs in as owner with her password');
    $iona->csrf = $r->json()['csrf'];
    status(200, $iona->get('/api/audit'));
    $o2->c['iona'] = $iona;

    // ON: the old rule is back.
    [, $a] = $o2->invite($owner, 'Ewan', 'ewan.front@example.test', 'reception');
    eq('active', $a->json()['state']);
    $o2->flip($owner, true, Harness::$facts['owner']['password']);
    $ver = (int)Db::val('SELECT version FROM `user` WHERE public_id = :p', ['p' => $o2->id['Ewan']]);
    $p = $owner->req('PATCH', '/api/users/' . $o2->id['Ewan'], ['version' => $ver, 'role' => 'owner']);
    status(422, $p, 'not_allowed_now');
    eq('Ask them to turn on 2FA first.', $p->json()['detail'] ?? null);
});

test('switch ON again: an owner without a code gets the set-up at the next sign-in, and in the session already open (never locked out); the flip is re-auth\'d and audited', static function () use ($o2): void {
    $row = $o2->audit('setting_change', 'owner_2fa_required');
    eq(['owner_2fa_required' => false], json_decode((string)$row['before_json'], true));
    eq(['owner_2fa_required' => true], json_decode((string)$row['after_json'], true));
    eq('Owner 2FA required: every owner needs a code', \KD\Core\Audit::reasonOf((int)$row['seq']));

    // Iona (owner, no code) was signed in when it went on: her session is now set-up only.
    $iona = $o2->c['iona'];
    status(403, $iona->get('/api/audit'), 'totp_setup_required');
    $me = $iona->get('/api/me');
    status(200, $me);
    eq('totp_setup', $me->json()['session']['state'], 'the app is told to show the set-up screen');
    ok(!isset($me->json()['permissions']), 'no owner rights meanwhile');

    // Her next sign-in gets the existing totp_setup flow.
    $next = new Client();
    $r = $next->post('/api/auth/login', ['email' => 'iona.front@example.test', 'password' => O2FA_PW]);
    status(200, $r);
    eq('totp_setup', $r->json()['state'], 'next sign-in: totp_setup');
    $next->csrf = $r->json()['csrf'];
    status(403, $next->get('/api/users'), 'totp_setup_required');
    status(204, $next->post('/api/auth/logout'));

    // The open session is never idle-locked into a dead end: after 31 minutes the set-up asks for a re-auth (V35: a
    // stolen session must not enrol its own authenticator), which the session can still give with the password
    // (the app's set-up screen says to sign in again, which gives the same).
    Harness::advance('+31 minutes');
    eq('totp_setup', $iona->get('/api/me')->json()['session']['state']);
    $ra = $iona->post('/api/me/totp/setup');
    status(403, $ra, 'reauth_required');
    eq('For safety, sign out and sign in again, then set up your code.', $ra->json()['detail']);
    status(200, $iona->reauth(O2FA_PW));
    $s = $iona->post('/api/me/totp/setup');
    status(200, $s);
    $secret = str_replace(' ', '', $s->json()['secret']);
    $old = $iona->cookies;
    $e = $iona->post('/api/me/totp/enable', ['code' => Harness::totp($secret)]);
    status(200, $e);
    eq('active', $e->json()['state']);
    eq('owner', $e->json()['me']['user']['role'] ?? null, 'the session is upgraded, as from totp_setup');
    ok($iona->cookies !== $old && ($e->json()['csrf'] ?? '') !== $iona->csrf, 'fresh cookie and CSRF token');
    $iona->csrf = $e->json()['csrf'];
    status(200, $iona->get('/api/audit'));

    // Turning it off again needs a re-auth too (Callum signed in with his code > 5 minutes ago).
    $cal = new Client();
    status(200, $cal->login('callum.owner@example.test', O2FA_PW, Harness::$facts['o2fa_callum_totp']));
    Harness::advance('+6 minutes');
    status(403, $cal->req('PATCH', '/api/settings', ['owner_2fa_required' => false]), 'reauth_required');
    eq(true, $cal->get('/api/settings')->json()['settings']['owner_2fa_required'], 'unchanged');

    // Tidy up for the rest of the suite: the switch stays ON; these logins are turned off.
    foreach (['Callum', 'Iona', 'Ewan'] as $n) {
        Db::exec('UPDATE `user` SET active = 0 WHERE public_id = :p', ['p' => $o2->id[$n]]);
    }
    \KD\Domain\Settings::reset();
    eq(true, \KD\Auth\OwnerTwoFactor::required(), 'left ON');
});
