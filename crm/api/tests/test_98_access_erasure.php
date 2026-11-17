<?php
declare(strict_types=1);

/**
 * Security hardening stage 3 (docs/SECURITY-HARDENING-PLAN-2026-11-17.md; CONTRACT M35–M38):
 *   B5  sign-in and 2FA: a code-only re-auth while the code is on (V36), a re-auth before the code is set up or moved
 *       (V35), single-use recovery codes, the owner's Reset 2FA, the CLI recovery script, wrong current passwords
 *       counted (V40), the same sign-in time for unknown and known emails (V41)
 *   B6  token ends and owner alerts: every scope ends, erase:run held back, a password change turns Claude's token
 *       off, flags on a new token, a new login, a new device or connection, a token used from a new connection, and
 *       a token about to end (V34, V37)
 *   B7  erasure (the sign-up, everyone on it, anything merged in) and the single-person export (V21, V32)
 *   B8  the per-session read bucket, the earlier-notes access row, Claude's lead read gate and daily cap (V37, V38)
 * Runs after test_96 (the clock is months ahead) and before test_99 (which checks the whole suite's audit rows).
 */

require_once __DIR__ . '/lib/DomainKit.php';

use KD\Auth\ApiTokens;
use KD\Auth\Ctx;
use KD\Auth\Passwords;
use KD\Auth\ReadGuard;
use KD\Auth\RecoveryCodes;
use KD\Core\Actor;
use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Json;
use KD\Core\Ulid;
use KD\Domain\Erase;
use KDTest\Client;
use KDTest\Harness;
use KDTest\Kit;

const S3_PW = 'thistle-lighthouse-copper-41';
const S3_UA_NEW = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_4) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Safari/605.1.15';
const S3_UA_OWNER = 'Mozilla/5.0 (X11; Linux x86_64; rv:126.0) Gecko/20100101 Firefox/126.0';

/** A password user made in the database (test set-up), optionally with the 6-digit code on. @return array{id:int, pub:string, email:string, totp:?string} */
function s3_user(string $name, string $role, bool $totp = false): array
{
    $email = strtolower(str_replace(' ', '.', $name)) . '.' . substr(Ulid::new(), -6) . '@example.test';
    $secret = $totp ? \KD\Auth\Totp::newSecret() : null;
    $pub = Ulid::new();
    $id = Db::insert('user', [
        'public_id' => $pub, 'name' => $name, 'email' => strtolower($email), 'role' => $role,
        'password_hash' => Passwords::hash(S3_PW), 'password_changed_at' => Clock::db(), 'active' => 1,
        'totp_secret_enc' => $secret === null ? null : Crypto::encrypt($secret), 'totp_enabled' => $totp ? 1 : 0,
        'rules_ack_at' => Clock::db(), 'created_at' => Clock::db(), 'updated_at' => Clock::db(), 'updated_by' => 'system',
    ]);
    return ['id' => $id, 'pub' => $pub, 'email' => strtolower($email), 'totp' => $secret];
}

function s3_owner(): Client
{
    $o = Harness::$facts['owner'];
    $c = new Client();
    status(200, $c->login($o['email'], $o['password'], $o['totp']));
    Kit::sync();
    return $c;
}

function s3_flag(string $kind, string $dedupePrefix): ?array
{
    return Db::one('SELECT * FROM flag WHERE kind = :k AND dedupe_key LIKE :d ORDER BY id DESC LIMIT 1', ['k' => $kind, 'd' => $dedupePrefix . '%']);
}

/**
 * Every place in the database where any needle still appears: every column of every row of every table, the
 * decrypted value of every *_enc column, and every audit_value (case does not matter).
 * @param list<string> $needles
 * @return list<string> "table.column ~ needle"
 */
function s3_hits(array $needles): array
{
    $hits = [];
    foreach (Db::all("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'") as $t) {
        $table = (string)$t['TABLE_NAME'];
        foreach (Db::all("SELECT * FROM `$table`") as $row) {
            foreach ($row as $col => $v) {
                if ($v === null) {
                    continue;
                }
                $texts = [(string)$v];
                if (str_ends_with((string)$col, '_enc')) {
                    try {
                        $plain = Crypto::decrypt((string)$v);
                        if ($plain !== null) {
                            $texts[] = $plain;
                        }
                    } catch (\Throwable) {
                    }
                }
                foreach ($texts as $s) {
                    foreach ($needles as $n) {
                        if (stripos($s, $n) !== false) {
                            $hits["$table.$col ~ $n"] = true;
                        }
                    }
                }
            }
        }
    }
    return array_keys($hits);
}

// ====================================================================== B5

test('B5 (V36): with the code on, a password alone never re-auths (refused, not counted); a code does; reception without a code still uses the password', static function (): void {
    Kit::advance('+16 minutes'); // a clean per-IP window
    $o = s3_owner();
    $sid = (int)Db::val("SELECT id FROM session WHERE user_id = :u ORDER BY id DESC LIMIT 1", ['u' => Kit::ownerId()]);
    $r = $o->post('/api/auth/reauth', ['password' => Harness::$facts['owner']['password']]);
    status(400, $r, 'validation_failed');
    ok(str_contains($r->json()['detail'], 'enter the 6-digit code'), 'the reason is said: ' . $r->json()['detail']);
    eq(0, (int)Db::val('SELECT mfa_failures FROM session WHERE id = :id', ['id' => $sid]), 'not counted as a wrong try');
    status(401, $o->post('/api/auth/reauth', ['code' => '000000']), 'bad_code');
    eq(1, (int)Db::val('SELECT mfa_failures FROM session WHERE id = :id', ['id' => $sid]), 'a wrong code counts');
    status(200, $o->reauth('ignored: a code is sent'));
    eq(0, (int)Db::val('SELECT mfa_failures FROM session WHERE id = :id', ['id' => $sid]), 'reset after a good code');
    $row = Db::one("SELECT after_json FROM audit WHERE action = 'reauth' ORDER BY seq DESC LIMIT 1");
    eq(['via' => 'totp'], json_decode((string)$row['after_json'], true));
    // Reception, no code: the password re-auths as before.
    Kit::ensureStaff();
    $amy = new Client();
    status(200, $amy->login(Harness::$facts['reception']['email'], Harness::$facts['reception']['password']));
    status(200, $amy->reauth(Harness::$facts['reception']['password']));
});

test('B5 (V35): setting up or moving the code always needs a re-auth; a fresh totp_setup sign-in counts as one for 5 minutes', static function (): void {
    $u = s3_user('Fiona Setup', 'reception');
    $c = new Client();
    status(200, $c->login($u['email'], S3_PW));
    Kit::advance('+6 minutes');
    status(403, $c->post('/api/me/totp/setup'), 'reauth_required');
    status(200, $c->reauth(S3_PW));
    $s = $c->post('/api/me/totp/setup');
    status(200, $s);
    $secret = str_replace(' ', '', $s->json()['secret']);
    Kit::advance('+6 minutes'); // the window closes between the set-up and the code
    status(403, $c->post('/api/me/totp/enable', ['code' => Harness::totp($secret)]), 'reauth_required');
    status(200, $c->reauth(S3_PW));
    $e = $c->post('/api/me/totp/enable', ['code' => Harness::totp($secret)]);
    status(200, $e);
    eq(10, count($e->json()['recovery_codes']), 'ten recovery codes, shown once');
    eq(1, count(array_unique(array_map(static fn($x) => strlen(str_replace(' ', '', $x)), $e->json()['recovery_codes']))), 'all 12 digits');
    $me = $c->get('/api/me')->json();
    eq(10, $me['user']['recovery_codes_left']);
    // Moving it to a new phone: a re-auth, now by code only.
    Kit::advance('+6 minutes');
    status(403, $c->post('/api/me/totp/setup'), 'reauth_required');
    status(400, $c->post('/api/auth/reauth', ['password' => S3_PW]), 'validation_failed');
    Kit::advance('+31 seconds');
    status(200, $c->post('/api/auth/reauth', ['code' => Harness::totp($secret)]));
    status(200, $c->post('/api/me/totp/setup'));
    ok(Db::val('SELECT code_hmac FROM recovery_code WHERE user_id = :u LIMIT 1', ['u' => $u['id']]) !== null, 'stored');
    foreach ($e->json()['recovery_codes'] as $code) {
        ok(!str_contains((string)Db::val('SELECT GROUP_CONCAT(HEX(code_hmac)) FROM recovery_code'), str_replace(' ', '', $code)), 'only an HMAC is kept');
    }
    // An owner forced into the set-up gets the window at sign-in (no re-auth box on that screen).
    $ow = s3_user('Gregor Forced', 'owner');
    \KD\Domain\Settings::put('owner_2fa_required', true, 'test');
    try {
        $f = new Client();
        $r = $f->login($ow['email'], S3_PW);
        eq('totp_setup', $r->json()['state']);
        status(200, $f->post('/api/me/totp/setup')); // the password just typed counts
        Kit::advance('+6 minutes');
        $late = $f->post('/api/me/totp/setup');
        status(403, $late, 'reauth_required');
        eq('For safety, sign out and sign in again, then set up your code.', $late->json()['detail']);
    } finally {
        \KD\Domain\Settings::put('owner_2fa_required', false, 'test');
    }
});

test('B5: a recovery code signs in once in place of the 6-digit code (and re-auths once); used again it fails and counts; the owner is told', static function (): void {
    Kit::advance('+16 minutes');
    $u = s3_user('Hazel Recovery', 'reception', true);
    $codes = Db::tx(static fn() => RecoveryCodes::generate($u['id']));
    eq(10, RecoveryCodes::left($u['id']));
    $c = new Client();
    $r = $c->post('/api/auth/login', ['email' => $u['email'], 'password' => S3_PW]);
    eq('mfa_pending', $r->json()['state']);
    $c->csrf = $r->json()['csrf'];
    $ok = $c->post('/api/auth/totp', ['code' => $codes[0]]); // "1234 5678 9012", spaces and all
    status(200, $ok);
    eq('active', $ok->json()['state']);
    $c->csrf = $ok->json()['csrf'];
    eq(9, RecoveryCodes::left($u['id']));
    $login = json_decode((string)Db::val("SELECT after_json FROM audit WHERE action = 'login' AND entity_id = :e ORDER BY seq DESC LIMIT 1", ['e' => $u['pub']]), true);
    eq(['password+recovery', 'active'], [$login['via'] ?? null, $login['state'] ?? null]);
    ok(Db::val("SELECT 1 FROM audit WHERE action = 'recovery_code_used' AND entity_id = :e", ['e' => $u['pub']]) !== null, 'audited');
    ok(s3_flag('security', 'recovery:' . $u['pub']) !== null, 'the owner is told');
    // The same code again: refused like a wrong code (and counted toward the lock).
    $c2 = new Client();
    $r = $c2->post('/api/auth/login', ['email' => $u['email'], 'password' => S3_PW]);
    $c2->csrf = $r->json()['csrf'];
    $fails = (int)Db::val("SELECT COUNT(*) FROM login_attempt WHERE user_id = :u AND ok = 0", ['u' => $u['id']]);
    status(401, $c2->post('/api/auth/totp', ['code' => $codes[0]]), 'bad_code');
    eq($fails + 1, (int)Db::val("SELECT COUNT(*) FROM login_attempt WHERE user_id = :u AND ok = 0", ['u' => $u['id']]), 'counted');
    // Lost phone, signed in: a recovery code re-auths (once) so the code can be moved to the new phone.
    status(200, $c->post('/api/auth/reauth', ['code' => str_replace(' ', '-', $codes[1])]));
    eq(8, RecoveryCodes::left($u['id']));
    status(200, $c->post('/api/me/totp/setup'));
    status(401, $c->post('/api/auth/reauth', ['code' => $codes[1]]), 'bad_code');
    // The app has one box for "password or code": a recovery code typed there is taken as a code.
    status(200, $c->post('/api/auth/reauth', ['password' => $codes[4]]));
    eq(7, RecoveryCodes::left($u['id']));
    // New codes from My account (re-auth): the old ones stop working.
    Kit::advance('+6 minutes');
    status(403, $c->post('/api/me/recovery-codes'), 'reauth_required');
    status(200, $c->post('/api/auth/reauth', ['code' => $codes[2]]));
    $n = $c->post('/api/me/recovery-codes');
    status(200, $n);
    eq(10, count($n->json()['recovery_codes']));
    eq(10, RecoveryCodes::left($u['id']));
    ok(!RecoveryCodes::consume($u['id'], $codes[3]), 'an old code no longer works');
    // Turning the code off removes them.
    Kit::advance('+31 seconds');
    $secret = (string)$u['totp'];
    status(200, $c->post('/api/me/totp/disable', ['code' => Harness::totp($secret)]));
    eq(0, (int)Db::val('SELECT COUNT(*) FROM recovery_code WHERE user_id = :u', ['u' => $u['id']]));
    // Without the code on there is nothing to make.
    status(200, $c->reauth(S3_PW));
    status(422, $c->post('/api/me/recovery-codes'), 'not_allowed_now');
});

test('B5: the owner\'s Reset 2FA (re-auth) removes someone else\'s code and recovery codes and signs them out; never for yourself', static function (): void {
    $u = s3_user('Isla Lostphone', 'reception', true);
    Db::tx(static fn() => RecoveryCodes::generate($u['id']));
    $their = new Client();
    status(200, $their->login($u['email'], S3_PW, $u['totp']));
    $o = s3_owner();
    Kit::advance('+6 minutes');
    status(403, $o->post('/api/users/' . $u['pub'] . '/reset-2fa'), 'reauth_required');
    status(200, $o->reauth(''));
    $r = $o->post('/api/users/' . $u['pub'] . '/reset-2fa');
    status(200, $r);
    eq(false, $r->json()['user']['totp_enabled']);
    ok($r->json()['signed_out'] >= 1, 'signed out');
    $row = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => $u['id']]);
    eq([null, null, 0], [$row['totp_secret_enc'], $row['totp_pending_enc'], (int)$row['totp_enabled']]);
    eq(0, RecoveryCodes::left($u['id']));
    status(401, $their->get('/api/me'), 'unauthenticated');
    $a = Db::one("SELECT * FROM audit WHERE action = 'totp_reset' AND entity_id = :e ORDER BY seq DESC LIMIT 1", ['e' => $u['pub']]);
    eq('owner_reset_2fa', json_decode((string)$a['after_json'], true)['reason']);
    // Their password still works; they set the code up again.
    $c = new Client();
    eq('active', $c->login($u['email'], S3_PW)->json()['state']);
    status(422, $o->post('/api/users/' . $u['pub'] . '/reset-2fa'), 'not_allowed_now'); // nothing left to reset
    status(422, $o->post('/api/users/' . Db::val('SELECT public_id FROM `user` WHERE id = :id', ['id' => Kit::ownerId()]) . '/reset-2fa'), 'not_allowed_now');
    // Reception can't.
    $amy = new Client();
    status(200, $amy->login(Harness::$facts['reception']['email'], Harness::$facts['reception']['password']));
    status(403, $amy->post('/api/users/' . $u['pub'] . '/reset-2fa'), 'forbidden');
});

test('B5: the CLI recovery script (php app/reset-2fa.php) resets a locked-out owner, only with --yes, and audits it', static function (): void {
    $u = s3_user('Jamie Cliowner', 'owner', true);
    Db::tx(static fn() => RecoveryCodes::generate($u['id']));
    $c = new Client();
    status(200, $c->login($u['email'], S3_PW, $u['totp']));
    $run = static function (array $args): array {
        $cmd = array_merge([PHP_BINARY, Harness::$apiDir . '/app/reset-2fa.php'], $args);
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, getenv() + ['KD_TEST_NOW' => Harness::nowIso()]);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        return [proc_close($p), $out];
    };
    [$rc, $out] = $run([]);
    eq(2, $rc, $out);
    [$rc, $out] = $run([$u['email']]);
    eq(0, $rc, $out);
    ok(str_contains($out, '--yes'), 'asks for --yes: ' . $out);
    eq(1, (int)Db::val('SELECT totp_enabled FROM `user` WHERE id = :id', ['id' => $u['id']]), 'nothing changed yet');
    [$rc, $out] = $run([$u['email'], '--yes']);
    eq(0, $rc, $out);
    ok(str_contains($out, 'Done.'), $out);
    eq([0, 0], [(int)Db::val('SELECT totp_enabled FROM `user` WHERE id = :id', ['id' => $u['id']]), RecoveryCodes::left($u['id'])]);
    status(401, $c->get('/api/me'), 'unauthenticated');
    $a = Db::one("SELECT * FROM audit WHERE action = 'totp_reset' AND entity_id = :e", ['e' => $u['pub']]);
    eq(['system', 'cli_reset_2fa'], [$a['actor_type'], json_decode((string)$a['after_json'], true)['reason']]);
    [$rc, $out] = $run(['nobody@example.test', '--yes']);
    eq(1, $rc, $out);
});

test('B5 (V40): a wrong current password on Change password counts: the 5th signs the session out; the account lock is untouched', static function (): void {
    Kit::advance('+16 minutes');
    $u = s3_user('Kenny Typo', 'reception');
    $c = new Client();
    status(200, $c->login($u['email'], S3_PW));
    for ($i = 1; $i <= 4; $i++) {
        status(401, $c->post('/api/me/password', ['current' => "wrong-$i-password-x", 'new' => 'brand-new-password-for-kenny']), 'bad_credentials');
    }
    status(401, $c->post('/api/me/password', ['current' => 'wrong-5-password-x', 'new' => 'brand-new-password-for-kenny']), 'unauthenticated');
    status(401, $c->get('/api/me'), 'unauthenticated');
    eq(null, Db::val('SELECT locked_until FROM `user` WHERE id = :id', ['id' => $u['id']]), 'no account lock: a new sign-in works');
    status(200, (new Client())->login($u['email'], S3_PW));
    Kit::advance('+16 minutes');
});

test('B5 (V41): an unknown email, a link user and a known email with a wrong password take about the same time', static function (): void {
    Kit::advance('+16 minutes');
    $u = s3_user('Lorna Timing', 'reception');
    $time = static function (string $email): float {
        $t = [];
        for ($i = 0; $i < 3; $i++) {
            $s = microtime(true);
            (new Client())->post('/api/auth/login', ['email' => $email, 'password' => 'not-the-password-' . $i]);
            $t[] = microtime(true) - $s;
        }
        sort($t);
        return $t[1];
    };
    $known = $time($u['email']);
    $unknown = $time('nobody.' . substr(Ulid::new(), -8) . '@example.test');
    $link = Db::val("SELECT email FROM `user` WHERE sign_in_method = 'link' LIMIT 1");
    $linkT = $link === null ? $unknown : $time((string)$link);
    $max = max($known, $unknown, $linkT);
    $min = min($known, $unknown, $linkT);
    ok($min > 0.3 * $max, sprintf('loose bound: known %.0f ms, unknown %.0f ms, link %.0f ms', $known * 1000, $unknown * 1000, $linkT * 1000));
    Kit::advance('+16 minutes');
});

test('B5: a one-tap-link device session gets ask_owner from every new re-auth step, never reauth_required', static function (): void {
    $o = s3_owner();
    status(200, $o->reauth(''));
    $r = $o->post('/api/users', ['name' => 'Morven Device', 'email' => 'morven.' . substr(Ulid::new(), -6) . '@example.test', 'role' => 'reception', 'sign_in_method' => 'link']);
    status(200, $r);
    $token = substr($r->json()['link']['url'], strrpos($r->json()['link']['url'], '/') + 1);
    $d = new Client();
    $a = $d->post('/api/invite/' . $token, ['sign_in' => true], ['User-Agent' => S3_UA_NEW]);
    status(200, $a);
    $d->csrf = $a->json()['csrf'];
    $lead = Kit::lead(['name' => 'Test Devicecheck Person']);
    foreach ([
        ['/api/me/recovery-codes', []], ['/api/auth/reauth', ['code' => '1234 5678 9012']],
        ['/api/me/totp/setup', []], ['/api/me/totp/enable', ['code' => '123456']],
    ] as [$path, $body]) {
        $x = $d->post($path, $body);
        status(403, $x, 'ask_owner');
    }
    foreach (['/api/leads/' . $lead['public_id'] . '/erase', '/api/leads/' . $lead['public_id'] . '/export'] as $path) {
        $x = $d->post($path, ['confirm' => 'x', 'why' => 'asked', 'reason' => 'x']);
        ok(in_array($x->code(), ['forbidden', 'ask_owner'], true) && $x->code() !== 'reauth_required', "$path: $x");
    }
    status(200, $d->get('/api/me')); // still signed in
});

// ====================================================================== B6

test('B6: every token scope ends (90 days, rotate starts a new term); an older scope with no end is read as 90 days from when it was made; erase:run is held back', static function (): void {
    $o = s3_owner();
    status(200, $o->reauth(''));
    $r = $o->post('/api/claude/tokens', ['name' => 'Test Ends', 'kind' => 'claude', 'scopes' => ['leads:read', 'outbox:run']]);
    status(200, $r);
    $tok = $r->json()['token'];
    foreach ($r->json()['details']['scopes'] as $s) {
        ok($s['expires_at'] !== null, $s['scope'] . ' ends');
        $days = (Clock::parseIso($s['expires_at'])->getTimestamp() - Clock::now()->getTimestamp()) / 86400;
        ok($days > 89 && $days <= 90, "about 90 days ($days)");
    }
    eq(1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'security' AND dedupe_key = :d", ['d' => 'token_new:' . $r->json()['details']['id']]), 'the owner is told about the new token');
    status(400, $o->post('/api/claude/tokens', ['name' => 'Test Erase', 'kind' => 'claude', 'scopes' => ['erase:run']]), 'validation_failed');
    ok(!array_key_exists('erase:run', ApiTokens::claudeScopes()), 'not in the Claude token');
    $call = static fn() => (new Client())->req('GET', '/api/v1/changes?since=0&limit=1', null, ['Authorization' => 'Bearer ' . $tok, 'Origin' => null]);
    status(200, $call());
    // Past its end: refused.
    $row = Db::one('SELECT * FROM api_token WHERE public_id = :p', ['p' => $r->json()['details']['id']]);
    $sc = json_decode((string)$row['scopes'], true);
    $sc['leads:read'] = Clock::isoOf(Clock::now()->modify('-1 minute'));
    Db::update('api_token', ['scopes' => json_encode($sc)], 'id = :id', ['id' => (int)$row['id']]);
    status(403, $call(), 'scope_missing');
    // An older token stored with no end: 90 days from when it was made.
    $sc['leads:read'] = null;
    Db::update('api_token', ['scopes' => json_encode($sc), 'created_at' => Clock::db(Clock::now()->modify('-91 days'))], 'id = :id', ['id' => (int)$row['id']]);
    status(403, $call(), 'scope_missing');
    Db::update('api_token', ['created_at' => Clock::db(Clock::now()->modify('-89 days'))], 'id = :id', ['id' => (int)$row['id']]);
    status(200, $call());
    // Rotate: a new secret and a new term.
    Kit::advance('+6 minutes');
    status(200, $o->reauth(''));
    $rot = $o->post('/api/claude/tokens/' . $row['public_id'] . '/rotate');
    status(200, $rot);
    foreach ($rot->json()['details']['scopes'] as $s) {
        ok(Clock::parseIso($s['expires_at']) > Clock::now()->modify('+89 days'), 'a new term for ' . $s['scope']);
    }
    // The daily job warns 14 days before the first scope ends, once.
    $sc = json_decode((string)Db::val('SELECT scopes FROM api_token WHERE id = :id', ['id' => (int)$row['id']]), true);
    $sc['outbox:run'] = Clock::isoOf(Clock::now()->modify('+10 days'));
    Db::update('api_token', ['scopes' => json_encode($sc)], 'id = :id', ['id' => (int)$row['id']]);
    ok(\KD\Cron\Jobs::tokenExpiryWarnings() >= 1, 'warned');
    eq(0, \KD\Cron\Jobs::tokenExpiryWarnings(), 'once');
    ok(s3_flag('security', 'token_end:' . $row['public_id']) !== null, 'a security flag');
    Db::exec('UPDATE api_token SET revoked_at = :t WHERE id = :id', ['t' => Clock::db(), 'id' => (int)$row['id']]);
});

test('B6 (V34): a token manager\'s password change turns Claude\'s tokens off (not the intake token) and tells the owner; reception\'s changes nothing', static function (): void {
    $o = s3_owner();
    status(200, $o->reauth(''));
    $intake = $o->post('/api/claude/tokens', ['name' => 'Test Website', 'kind' => 'intake', 'scopes' => ['intake:create']]);
    status(200, $intake);
    $live = array_column(Db::all("SELECT id FROM api_token WHERE kind = 'claude' AND revoked_at IS NULL"), 'id');
    ok($live !== [], 'Claude has a live token');
    // Reception: nothing happens to tokens.
    $rec = s3_user('Nora Change', 'reception');
    $c = new Client();
    status(200, $c->login($rec['email'], S3_PW));
    $r = $c->post('/api/me/password', ['current' => S3_PW, 'new' => 'quarry-meadow-silver-77x']);
    status(200, $r);
    eq(0, $r->json()['api_tokens_revoked']);
    // A second owner changes theirs: every live Claude token is off, the intake token stays.
    $ow = s3_user('Olive Owner', 'owner', true);
    $c = new Client();
    status(200, $c->login($ow['email'], S3_PW, $ow['totp']));
    $r = $c->post('/api/me/password', ['current' => S3_PW, 'new' => 'harbour-thistle-copper-90x']);
    status(200, $r);
    eq(count($live), $r->json()['api_tokens_revoked']);
    eq(0, (int)Db::val("SELECT COUNT(*) FROM api_token WHERE kind = 'claude' AND revoked_at IS NULL"));
    eq(null, Db::val('SELECT revoked_at FROM api_token WHERE public_id = :p', ['p' => $intake->json()['details']['id']]), 'the intake token is kept');
    status(401, Kit::claude('GET', '/api/v1/ping'), 'token_invalid');
    ok(s3_flag('security', 'tokens_revoked:') !== null, 'the owner is told to make a new one');
    ok(Db::val("SELECT 1 FROM audit WHERE action = 'api_token_revoke' AND JSON_UNQUOTE(JSON_EXTRACT(after_json, '$.reason')) = 'password_change'") !== null, 'audited');
    // Test clean-up: the suite's Claude token back on (the owner would make a new one).
    Db::exec("UPDATE api_token SET revoked_at = NULL WHERE id IN (" . implode(',', array_map('intval', $live)) . ')');
    status(200, Kit::claude('GET', '/api/v1/ping'));
});

test('B6: owner alerts on a new login, a promotion to owner, a password sign-in from a new device or connection, and a token used from a new connection', static function (): void {
    $o = s3_owner();
    status(200, $o->reauth(''));
    $r = $o->post('/api/users', ['name' => 'Pippa New', 'email' => 'pippa.' . substr(Ulid::new(), -6) . '@example.test', 'role' => 'reception', 'sign_in_method' => 'password']);
    status(200, $r);
    $f = s3_flag('security', 'user_new:' . $r->json()['user']['id']);
    ok($f !== null && $f['assignee'] === 'owner', 'a new login');
    ok(str_contains((string)Crypto::decrypt($f['text_enc']), 'Pippa New'), Crypto::decrypt($f['text_enc']));
    // Sign-in from a new device: the owner's own, with a new browser.
    $before = (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'new_device' AND user_id = :u", ['u' => Kit::ownerId()]);
    $c = new Client();
    $ow = Harness::$facts['owner'];
    $l = $c->post('/api/auth/login', ['email' => $ow['email'], 'password' => $ow['password']], ['User-Agent' => S3_UA_OWNER]);
    $c->csrf = $l->json()['csrf'];
    Harness::advance('+31 seconds');
    status(200, $c->post('/api/auth/totp', ['code' => Harness::totp($ow['totp'])], ['User-Agent' => S3_UA_OWNER]));
    Kit::sync();
    eq($before + 1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'new_device' AND user_id = :u", ['u' => Kit::ownerId()]), 'a new device');
    ok(Db::val("SELECT 1 FROM audit WHERE action = 'login_new_place' ORDER BY seq DESC LIMIT 1") !== null, 'audited');
    // The same browser again: nothing new.
    $c = new Client();
    $l = $c->post('/api/auth/login', ['email' => $ow['email'], 'password' => $ow['password']], ['User-Agent' => S3_UA_OWNER]);
    $c->csrf = $l->json()['csrf'];
    Harness::advance('+31 seconds');
    status(200, $c->post('/api/auth/totp', ['code' => Harness::totp($ow['totp'])], ['User-Agent' => S3_UA_OWNER]));
    Kit::sync();
    eq($before + 1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'new_device' AND user_id = :u", ['u' => Kit::ownerId()]), 'a known device: no flag');
    // A token used from a new connection (the suite runs on 127.0.0.1: make that one unknown).
    $tid = (int)Db::val('SELECT id FROM api_token WHERE token_hash = :h', ['h' => Crypto::sha256(Harness::$facts['claude_token'])]);
    status(200, Kit::claude('GET', '/api/v1/ping'));
    eq(1, (int)Db::val('SELECT COUNT(*) FROM api_token_ip WHERE token_id = :t', ['t' => $tid]), 'remembered as an HMAC');
    ok(Db::val('SELECT 1 FROM api_token_ip WHERE ip_hmac = :h', ['h' => '127.0.0.1']) === null, 'never the IP itself');
    Db::exec('DELETE FROM api_token_ip WHERE token_id = :t', ['t' => $tid]);
    Db::insert('api_token_ip', ['token_id' => $tid, 'ip_hmac' => Crypto::blindIndex('token_ip', '203.0.113.9'), 'first_seen_at' => Clock::db(), 'last_seen_at' => Clock::db()]);
    status(200, Kit::claude('GET', '/api/v1/ping'));
    $pub = (string)Db::val('SELECT public_id FROM api_token WHERE id = :t', ['t' => $tid]);
    ok(s3_flag('security', 'token_ip:' . $pub) !== null, 'a new connection is flagged');
    status(200, Kit::claude('GET', '/api/v1/ping'));
    eq(1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'security' AND dedupe_key = :d AND resolved_at IS NULL", ['d' => 'token_ip:' . $pub]), 'once, until he looks');
});

// ====================================================================== B7

/** The erase fixture: a sign-up with a family, notes, history, messages, flags, links, Claude replies and a merged older record. */
$s3 = new class {
    public array $lead = [];
    public array $member = [];
    public array $older = [];
    /** Every personal value of the fixture: none may survive the erasure anywhere in the database. */
    public const NEEDLES = ['Vexlomb', 'Vexkidd', 'Vexalt', '900091', '900092', 'eilidh.erase', 'KY2 9ZZ', 'KY29ZZ', '1988-02-03', '2015-06-07',
        'Forget Me Lane', 'Erasure Close', 'Erase-note'];
};

test('B7: the fixture: a sign-up with every kind of personal value in every place it can be', static function () use ($s3): void {
    Kit::advance('+1 day');
    $amy = Kit::staff('amy');
    $lead = Kit::lead(['name' => 'Eilidh Vexlomb', 'phone' => '+447700900091', 'email' => 'eilidh.erase@example.test', 'postcode' => 'KY2 9ZZ', 'postcode_key' => 'KY29ZZ',
        'form_people' => 2, 'form_who_for' => 'family', 'meta_lead_id' => '920000000000911', 'sheet_row' => 9911, 'source' => 'facebook',
        'next_step_note' => 'Erase-note-next', 'callback_said' => 'Erase-note-callback', 'alt_contact_name' => 'Grannie Vexalt']);
    $lead = Kit::set($lead, ['background_notes_enc' => Crypto::encrypt('Erase-note-earlier'), 'alt_contact_phone_enc' => Crypto::encrypt('+447700900092'), 'alt_contact_phone_hmac' => Crypto::blindIndex('phone', '+447700900092')]);
    $page = $amy->get('/api/leads/' . $lead['public_id'])->json();
    $main = $page['persons'][0]['id'];
    $d = $amy->post('/api/leads/' . $lead['public_id'] . '/details', ['version' => $page['lead']['version'], 'confirmed_read_back' => true, 'source' => 'call', 'persons' => [
        ['id' => $main, 'role' => 'main', 'first_name' => 'Eilidh', 'last_name' => 'Vexlomb', 'dob' => '1988-02-03', 'address_line1' => '7 Forget Me Lane', 'postcode' => 'KY2 9ZZ'],
        ['role' => 'member', 'first_name' => 'Rory', 'last_name' => 'Vexkidd', 'dob' => '2015-06-07', 'address_line1' => '9 Erasure Close', 'postcode' => 'KY2 9ZZ'],
    ]]);
    status(200, $d);
    status(200, $amy->post('/api/leads/' . $lead['public_id'] . '/notes', ['text' => 'Erase-note-activity: she rang about Rory Vexkidd']));
    status(200, $amy->post('/api/leads/' . $lead['public_id'] . '/ask-hamza', ['note' => 'Erase-note-ask: can Eilidh Vexlomb come Tuesday?']));
    $member = Db::one("SELECT * FROM person WHERE lead_id = :l AND role = 'member'", ['l' => (int)$lead['id']]);
    status(200, $amy->post('/api/persons/' . $member['public_id'] . '/reveal', ['field' => 'dob', 'view_id' => 'pageview00b7']));
    // Claude: a waiting Dentally job (from the details), a read for it, an idempotent write naming her, a run error.
    ok((int)Db::val("SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND action = 'push_dentally' AND status = 'queued'", ['l' => (int)$lead['id']]) > 0, 'a Dentally push is waiting');
    status(200, Kit::claude('GET', '/api/v1/leads/' . $lead['public_id']));
    status(200, Kit::claude('POST', '/api/v1/leads/' . $lead['public_id'] . '/contact-events', ['kind' => 'email_bounced', 'at' => Harness::nowIso()]));
    Db::insert('claude_run', ['public_id' => Ulid::new(), 'started_at' => Clock::db(), 'status' => 'errors', 'error_count' => 2,
        'errors_enc' => Crypto::encrypt(Json::encode(['Sheet row 9911: Eilidh Vexlomb has no phone', 'Something unrelated']))]);
    // A staff text (its words), a /d link, a stop with a note, a flag with a note.
    Db::insert('outbox', ['public_id' => Ulid::new(), 'lead_id' => (int)$lead['id'], 'action' => 'staff_text', 'payload_json' => '{"to":"+447700900091"}',
        'body_enc' => Crypto::encrypt('Hi Eilidh, Erase-note-text'), 'idempotency_key' => 'test:erase-text-' . $lead['id'], 'created_at' => Clock::db(), 'created_by' => 'system',
        'not_before' => Clock::db(), 'status' => 'done']);
    Db::insert('link_token', ['lead_id' => (int)$lead['id'], 'token_hash' => hash('sha256', 'erase-link-' . $lead['id']), 'created_at' => Clock::db(), 'expires_at' => Clock::db(Clock::now()->modify('+7 days'))]);
    $v = (int)Kit::fresh($lead)['version'];
    status(200, $amy->post('/api/leads/' . $lead['public_id'] . '/stop', ['version' => $v, 'channels' => ['whatsapp'], 'how' => 'phone', 'note' => 'Erase-note-stop']));
    // An older sign-up of hers, merged into this one.
    $older = Kit::lead(['name' => 'Eilidh Vexlomb', 'phone' => null, 'email' => 'eilidh.erase@example.test', 'merged_into_id' => (int)$lead['id'], 'postcode' => 'KY2 9ZZ', 'postcode_key' => 'KY29ZZ']);
    $s3->lead = Kit::fresh($lead);
    $s3->member = $member;
    $s3->older = $older;
    $hits = s3_hits($s3::NEEDLES);
    foreach ($s3::NEEDLES as $n) {
        ok(array_filter($hits, static fn($h) => str_ends_with($h, "~ $n")) !== [], "the fixture holds $n somewhere");
    }
    ok(count($hits) > 25, 'many places: ' . count($hits));
});

test('B7: Erase is owner only, needs a re-auth, the typed name and a reason code; it is never offered for the Practice Patient', static function () use ($s3): void {
    $lead = $s3->lead;
    $amy = Kit::staff('amy');
    status(403, $amy->post('/api/leads/' . $lead['public_id'] . '/erase', ['confirm' => 'Eilidh Vexlomb', 'why' => 'asked']), 'forbidden');
    $o = s3_owner();
    Kit::advance('+6 minutes');
    status(403, $o->post('/api/leads/' . $lead['public_id'] . '/erase', ['confirm' => 'Eilidh Vexlomb', 'why' => 'asked']), 'reauth_required');
    status(200, $o->reauth(''));
    status(400, $o->post('/api/leads/' . $lead['public_id'] . '/erase', ['confirm' => 'Eilidh', 'why' => 'asked']), 'validation_failed');
    status(400, $o->post('/api/leads/' . $lead['public_id'] . '/erase', ['confirm' => 'Eilidh Vexlomb', 'why' => 'she phoned']), 'validation_failed');
    $pp = (string)Db::val('SELECT public_id FROM `lead` WHERE is_practice = 1');
    status(422, $o->post('/api/leads/' . $pp . '/erase', ['confirm' => (string)Db::val('SELECT name FROM `lead` WHERE is_practice = 1'), 'why' => 'test']), 'not_allowed_now');
    ok(Kit::fresh($lead)['erased_at'] === null, 'nothing erased yet');
});

test('B7: the single-person export: owner only, re-auth, a reason, never cached; everything about her, decrypted; audited with the reason encrypted', static function () use ($s3): void {
    $lead = $s3->lead;
    $amy = Kit::staff('amy');
    status(403, $amy->post('/api/leads/' . $lead['public_id'] . '/export', ['reason' => 'She asked']), 'forbidden');
    $o = s3_owner();
    Kit::advance('+6 minutes');
    status(403, $o->post('/api/leads/' . $lead['public_id'] . '/export', ['reason' => 'She asked']), 'reauth_required');
    status(200, $o->reauth(''));
    status(400, $o->post('/api/leads/' . $lead['public_id'] . '/export', ['reason' => '']), 'validation_failed');
    $r = $o->post('/api/leads/' . $lead['public_id'] . '/export', ['reason' => 'Eilidh asked by email for her data']);
    status(200, $r);
    eq('no-store', $r->header('cache-control'));
    ok(str_starts_with((string)$r->header('content-disposition'), 'attachment; filename="lead-desk-'), (string)$r->header('content-disposition'));
    $x = $r->json();
    eq('Eilidh Vexlomb', $x['contact']['name']);
    eq('+447700900091', $x['contact']['phone']);
    eq('eilidh.erase@example.test', $x['contact']['email']);
    eq(['Grannie Vexalt', '+447700900092'], [$x['contact']['other_contact']['name'], $x['contact']['other_contact']['phone']]);
    eq(['1988-02-03', '2015-06-07'], array_column($x['people'], 'date_of_birth'), 'both people, DOBs decrypted');
    eq(['7 Forget Me Lane', '9 Erasure Close'], array_column($x['people'], 'address_line1'));
    eq('Erase-note-earlier', $x['sign_up']['earlier_notes']);
    eq('Erase-note-stop', $x['sign_up']['stop']['note']);
    ok(in_array('Erase-note-activity: she rang about Rory Vexkidd', array_column($x['history'], 'text'), true), 'history with the words');
    ok(in_array('Hi Eilidh, Erase-note-text', array_column($x['messages'], 'text'), true), 'messages with the words');
    eq('meta_form', $x['sign_up']['consent']['how']);
    $a = Db::one("SELECT * FROM audit WHERE action = 'export' AND entity_id = :e ORDER BY seq DESC LIMIT 1", ['e' => $lead['public_id']]);
    $after = json_decode((string)$a['after_json'], true);
    eq(['person', 2], [$after['what'] ?? null, $after['count'] ?? null]);
    eq(null, $a['reason'], 'the reason is not in the chained columns');
    eq('Eilidh asked by email for her data', Audit::reasonOf((int)$a['seq']), 'it is encrypted, with her (erased with her)');
});

test('B7: erasing one family member removes only their values; the rest of the household stays', static function () use ($s3): void {
    $m = $s3->member;
    $o = s3_owner();
    status(200, $o->reauth(''));
    $main = (string)Db::val("SELECT public_id FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$s3->lead['id']]);
    status(422, $o->post('/api/persons/' . $main . '/erase', ['confirm' => 'Eilidh', 'why' => 'asked']), 'not_allowed_now');
    status(400, $o->post('/api/persons/' . $m['public_id'] . '/erase', ['confirm' => 'Someone', 'why' => 'asked']), 'validation_failed');
    $r = $o->post('/api/persons/' . $m['public_id'] . '/erase', ['confirm' => 'Rory', 'why' => 'asked']);
    status(200, $r);
    $row = Db::one('SELECT * FROM person WHERE id = :id', ['id' => (int)$m['id']]);
    ok($row['erased_at'] !== null && $row['first_name'] === null && $row['dob_enc'] === null && $row['address_line1_enc'] === null, 'blanked and marked');
    eq(0, (int)Db::val('SELECT COUNT(*) FROM audit_value WHERE person_id = :p', ['p' => (int)$m['id']]), 'their audit values are gone');
    $hits = s3_hits(['2015-06-07', 'Erasure Close']);
    eq([], $hits, 'the member\'s DOB and address are nowhere');
    $page = $o->get('/api/leads/' . $s3->lead['public_id'])->json();
    eq(1, count($page['persons']), 'the household shows one person now');
    ok(s3_hits(['1988-02-03', 'Forget Me Lane']) !== [], 'the main person\'s values stay');
    status(404, $o->post('/api/persons/' . $m['public_id'] . '/erase', ['confirm' => 'Rory', 'why' => 'asked']), 'not_found');
});

test('B7: Erase removes every personal value of the sign-up, everyone on it and the record merged in, from every table; the audit chain still verifies', static function () use ($s3): void {
    $lead = $s3->lead;
    $o = s3_owner();
    status(200, $o->reauth(''));
    $feed0 = (int)Db::val('SELECT COALESCE(MAX(seq), 0) FROM change_log');
    $r = $o->post('/api/leads/' . $lead['public_id'] . '/erase', ['confirm' => '  eilidh   VEXLOMB ', 'why' => 'asked']);
    status(200, $r);
    eq(true, $r->json()['erased']);
    $todo = implode(' | ', $r->json()['still_to_do']);
    ok(str_contains($todo, 'row 9911') && str_contains($todo, 'Leads Center'), 'the owner\'s own steps: ' . $todo);
    // Nothing of hers is anywhere.
    eq([], s3_hits($s3::NEEDLES), 'no personal value left in any table');
    // What is kept: the rows (counts), the ids that stop a re-creation, the audit rows.
    $l = Db::one('SELECT * FROM `lead` WHERE id = :id', ['id' => (int)$lead['id']]);
    ok($l['erased_at'] !== null && $l['name'] === Erase::TOMBSTONE && $l['phone_hmac'] === null && $l['email_hmac'] === null, 'tombstoned');
    eq(['920000000000911', '9911'], [$l['meta_lead_id'], (string)$l['sheet_row']], 'other systems\' ids kept');
    ok(Db::one('SELECT erased_at FROM `lead` WHERE id = :id', ['id' => (int)$s3->older['id']])['erased_at'] !== null, 'the merged older record is erased too');
    eq(0, (int)Db::val("SELECT COUNT(*) FROM person WHERE lead_id = :l AND erased_at IS NULL", ['l' => (int)$lead['id']]), 'everyone on it');
    eq(0, (int)Db::val('SELECT COUNT(*) FROM audit_value WHERE lead_id IN (:a, :b)', ['a' => (int)$lead['id'], 'b' => (int)$s3->older['id']]));
    eq(0, (int)Db::val('SELECT COUNT(*) FROM link_token WHERE lead_id = :l', ['l' => (int)$lead['id']]));
    eq(0, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND status IN ('queued','claimed')", ['l' => (int)$lead['id']]), 'waiting jobs cancelled');
    eq('erased', Db::val("SELECT cancel_reason FROM outbox WHERE lead_id = :l AND action = 'push_dentally' LIMIT 1", ['l' => (int)$lead['id']]));
    eq(0, (int)Db::val('SELECT COUNT(*) FROM flag WHERE lead_id = :l AND resolved_at IS NULL', ['l' => (int)$lead['id']]), 'her flags closed');
    eq('erased', Db::val("SELECT status FROM meta_lead_intake WHERE leadgen_id = '920000000000911'"), 'Meta: kept as erased');
    eq(0, (int)Db::val('SELECT COUNT(*) FROM idempotency WHERE path LIKE :p', ['p' => '%' . $lead['public_id'] . '%']), 'Claude\'s stored replies about her');
    eq(['Something unrelated'], json_decode((string)Crypto::decrypt(Db::val('SELECT errors_enc FROM claude_run ORDER BY id DESC LIMIT 1')), true), 'only the run error naming her goes');
    $a = Db::one("SELECT * FROM audit WHERE action = 'erase' AND entity_id = :e", ['e' => $lead['public_id']]);
    eq('asked', json_decode((string)$a['after_json'], true)['reason']);
    eq(true, Audit::verify(true)['ok'], 'the chain verifies');
    eq(1, (int)Db::val("SELECT COUNT(*) FROM change_log WHERE seq > :s AND entity = 'erase' AND entity_id = :e", ['s' => $feed0, 'e' => $lead['public_id']]), 'Claude sees the erase in the feed');
    // Gone from every screen, and never recreated: Claude's sheet row and the Meta lead answer `erased`.
    status(404, $o->get('/api/leads/' . $lead['public_id']), 'not_found');
    status(404, Kit::claude('GET', '/api/v1/leads/' . $lead['public_id']), 'not_found');
    $up = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [[
        'ref' => 'erase-1', 'sheet_row' => 9911, 'source' => 'facebook', 'signed_up_at' => Harness::nowIso(), 'name' => 'Eilidh Vexlomb', 'phone' => '07700 900091',
        'consent' => ['source' => 'meta_form', 'at' => Harness::nowIso()],
    ]]]);
    status(200, $up);
    eq('erased', $up->json()['results'][0]['result'] ?? null, 'the sheet row is not recreated: ' . $up->body);
    eq(0, (int)Db::val("SELECT COUNT(*) FROM `lead` WHERE name = 'Eilidh Vexlomb'"));
    status(404, $o->post('/api/leads/' . $lead['public_id'] . '/erase', ['confirm' => 'Eilidh Vexlomb', 'why' => 'asked']), 'not_found');
});

test('B7: the erase plan is data and covers every encrypted or keyed column in the schema', static function (): void {
    $cols = Db::all("SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                      AND (COLUMN_NAME LIKE '%\\_enc' OR COLUMN_NAME LIKE '%\\_hmac')");
    ok(count($cols) > 15, 'found the columns');
    foreach ($cols as $x) {
        $k = $x['t'] . '.' . $x['c'];
        $planned = isset(Erase::PLAN[$x['t']]) && array_key_exists($x['c'], Erase::PLAN[$x['t']][1]);
        ok($planned || isset(Erase::NOT_ABOUT_A_SIGN_UP[$k]), "$k is in Erase::PLAN or NOT_ABOUT_A_SIGN_UP");
    }
    // The plain personal columns too.
    foreach (['lead.name', 'lead.first_name', 'lead.name_norm', 'lead.postcode', 'lead.postcode_key', 'person.first_name', 'person.last_name', 'person.name_norm',
        'person.postcode', 'person.postcode_key', 'person.birth_year', 'person.dentally_error'] as $k) {
        [$t, $c] = explode('.', $k);
        ok(array_key_exists($c, Erase::PLAN[$t][1]), "$k is blanked");
    }
});

// ====================================================================== B8

test('B8 (V38): the per-session read bucket trips with 429 and one bulk_access flag; long lists cost more; the next window is open again', static function (): void {
    Kit::advance('+1 hour');
    Db::exec("INSERT INTO setting (setting_key, value_json, version, updated_at, updated_by) VALUES ('read_limit', '50', 1, :t, 'test') ON DUPLICATE KEY UPDATE value_json = '50'", ['t' => Clock::db()]);
    \KD\Domain\Settings::reset();
    try {
        $u = s3_user('Quinn Scraper', 'reception');
        $c = new Client();
        status(200, $c->login($u['email'], S3_PW));
        $lead = Kit::lead(['name' => 'Test Bucket Person']);
        $sid = (int)Db::val('SELECT id FROM session WHERE user_id = :u ORDER BY id DESC LIMIT 1', ['u' => $u['id']]);
        // Start of a fresh 10-minute window.
        $ts = Harness::$now->getTimestamp();
        Kit::at(gmdate('Y-m-d\TH:i:s\Z', $ts - ($ts % 600) + 600 + 5));
        for ($i = 0; $i < 50; $i++) {
            $r = $c->get('/api/leads/' . $lead['public_id']);
            if ($r->status !== 200) {
                throw new \TestFailure("read $i: $r");
            }
        }
        $r = $c->get('/api/leads/' . $lead['public_id']);
        status(429, $r, 'rate_limited');
        ok((int)$r->header('retry-after') > 0, 'Retry-After');
        status(429, $c->post('/api/search', ['q' => 'Bucket']), 'rate_limited');
        status(200, $c->get('/api/me')); // still signed in; other screens work
        eq(1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'bulk_access' AND dedupe_key = :d", ['d' => 'session:' . $sid]), 'one flag');
        eq(1, (int)Db::val("SELECT COUNT(*) FROM audit WHERE action = 'bulk_access' AND entity_id = :e", ['e' => $u['pub']]), 'one audit row');
        Kit::advance('+10 minutes');
        status(200, $c->get('/api/leads/' . $lead['public_id'])); // a new window
        // Lists: one more unit for every 100 rows sent back.
        $ctx = new Ctx(new Actor('user', $u['id'], null, $sid, '127.0.0.1', null), Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => $u['id']]), Db::one('SELECT * FROM session WHERE id = :id', ['id' => $sid]));
        $key = 'reads:' . $sid;
        $hits = static function () use ($key): int {
            $t = Clock::now()->getTimestamp();
            return (int)Db::val('SELECT hits FROM rate_limit WHERE rl_key = :k AND window_start = :w', ['k' => $key, 'w' => gmdate('Y-m-d H:i:s', $t - ($t % ReadGuard::WINDOW_SECONDS))]);
        };
        $h0 = $hits();
        ReadGuard::after($ctx, 250);
        eq($h0 + 2, $hits(), '250 rows cost 2 more');
        ReadGuard::after($ctx, 99);
        eq($h0 + 2, $hits(), 'under 100 rows cost nothing more');
    } finally {
        Db::exec("DELETE FROM setting WHERE setting_key = 'read_limit'");
        \KD\Domain\Settings::reset();
    }
});

test('B8: opening a person whose earlier notes are shown writes a view_lead access row, once an hour per session (the page re-reads itself)', static function (): void {
    $amy = Kit::staff('amy');
    $lead = Kit::lead(['name' => 'Test Earlier Notes']);
    $count = static fn() => (int)Db::val("SELECT COUNT(*) FROM audit WHERE action = 'view_lead' AND entity_id = :e", ['e' => $lead['public_id']]);
    status(200, $amy->get('/api/leads/' . $lead['public_id']));
    eq(0, $count(), 'no earlier notes: no row');
    Kit::set($lead, ['background_notes_enc' => Crypto::encrypt('From the prototype: prefers mornings')]);
    status(200, $amy->get('/api/leads/' . $lead['public_id']));
    status(200, $amy->get('/api/leads/' . $lead['public_id'], ['X-KD-Background' => '1']));
    eq(1, $count());
    $a = Db::one("SELECT * FROM audit WHERE action = 'view_lead' AND entity_id = :e", ['e' => $lead['public_id']]);
    eq(['field' => 'background_notes'], json_decode((string)$a['after_json'], true));
    Kit::advance('+61 minutes');
    $amy = Kit::staff('amy');
    status(200, $amy->get('/api/leads/' . $lead['public_id']));
    eq(2, $count(), 'again after an hour');
});

test('B8 (V37): Claude reads a person only while a Dentally job for them waits, and at most api.lead_reads_per_day a day (then 429 and a flag)', static function (): void {
    $lead = Kit::lead(['name' => 'Test Claudecap Person']);
    status(403, Kit::claude('GET', '/api/v1/leads/' . $lead['public_id']), 'forbidden');
    Kit::dentallyJob($lead);
    status(200, Kit::claude('GET', '/api/v1/leads/' . $lead['public_id']));
    $tok = Db::one('SELECT * FROM api_token WHERE token_hash = :h', ['h' => Crypto::sha256(Harness::$facts['claude_token'])]);
    $ts = Clock::now()->getTimestamp();
    $window = gmdate('Y-m-d H:i:s', $ts - ($ts % 86400));
    Db::exec('UPDATE rate_limit SET hits = 300 WHERE rl_key = :k AND window_start = :w', ['k' => 'lead_reads:' . $tok['id'], 'w' => $window]);
    $r = Kit::claude('GET', '/api/v1/leads/' . $lead['public_id']);
    status(429, $r, 'rate_limited');
    ok(s3_flag('bulk_access', 'token:' . $tok['public_id']) !== null, 'the owner is told');
    Db::exec('DELETE FROM rate_limit WHERE rl_key = :k', ['k' => 'lead_reads:' . $tok['id']]);
    status(200, Kit::claude('GET', '/api/v1/leads/' . $lead['public_id']));
});

test('the update window (new code, migration 0015 not run yet): alerts are logged instead, recovery codes and token connections wait, nothing fails', static function (): void {
    $r = new \ReflectionProperty(\KD\Core\Schema::class, 'tables');
    $r->setValue(null, ['recovery_code' => false]);
    try {
        ok(!\KD\Core\Schema::accessReady(), 'simulated');
        $n = (int)Db::val('SELECT COUNT(*) FROM flag');
        eq(null, \KD\Domain\Flags::alert('security', 'window:test', 'A test alert'));
        eq($n, (int)Db::val('SELECT COUNT(*) FROM flag'), 'no flag row (the kind may not exist yet)');
        eq([], RecoveryCodes::generate(Kit::ownerId()));
        eq(false, RecoveryCodes::consume(Kit::ownerId(), '1234 5678 9012'));
        $tok = Db::one('SELECT * FROM api_token WHERE token_hash = :h', ['h' => Crypto::sha256(Harness::$facts['claude_token'])]);
        $rows = (int)Db::val('SELECT COUNT(*) FROM api_token_ip');
        ApiTokens::noteConnection($tok, '198.51.100.7');
        eq($rows, (int)Db::val('SELECT COUNT(*) FROM api_token_ip'), 'token connections wait');
    } finally {
        \KD\Core\Schema::reset();
    }
    ok(\KD\Core\Schema::accessReady());
});
