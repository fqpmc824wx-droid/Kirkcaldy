<?php
declare(strict_types=1);

use KDTest\Client;
use KDTest\Harness;

/**
 * The web installer: first visit creates the owner, writes secret.php with fresh
 * keys, sets up TOTP with a QR, issues the Claude token once, then locks itself.
 * Every later test file uses the instance installed here.
 */

const OWNER_EMAIL = 'owner@example.test';
const OWNER_PASSWORD = 'tolbooth-lighthouse-kettle-29';

$form = static function (Client $c, string $html): string {
    ok((bool)preg_match('/name="form_token" value="([^"]+)"/', $html, $m), 'form token present');
    return $m[1];
};
$postForm = static function (Client $c, array $fields): KDTest\Resp {
    return $c->req('POST', '/install/', http_build_query($fields), ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'text/html']);
};
$setupFields = static function (string $token, array $over = []): array {
    $d = Harness::db();
    return $over + [
        'action' => 'setup', 'form_token' => $token,
        'db_host' => $d['host'], 'db_port' => (string)$d['port'], 'db_name' => Harness::dbName(),
        'db_user' => $d['user'], 'db_pass' => $d['pass'],
        'app_url' => Harness::$base,
        'owner_name' => 'Hamza', 'owner_email' => OWNER_EMAIL,
        'owner_password' => OWNER_PASSWORD, 'owner_password2' => OWNER_PASSWORD,
    ];
};

test('before install: the API answers 503 not_installed and the installer shows its form', static function (): void {
    $c = new Client();
    status(503, $c->get('/api/me'), 'not_installed');
    $r = $c->get('/install/', ['Accept' => 'text/html']);
    eq(200, $r->status);
    ok(str_contains($r->body, 'Set up the Lead Desk'), 'form page');
    ok(str_contains((string)$r->header('content-security-policy'), "script-src 'self'"), 'page CSP');
});

test('installer refuses a missing form token and a foreign Origin', static function () use ($postForm, $setupFields): void {
    $c = new Client();
    $c->get('/install/');
    $r = $postForm($c, $setupFields('wrong-token'));
    eq(400, $r->status);
    ok(str_contains($r->body, 'form expired'), 'form token check');
    $c->origin = 'https://evil.example';
    $r = $postForm($c, $setupFields($c->cookies['kd_install_form'] ?? ''));
    eq(403, $r->status, 'Origin check');
    ok(!is_file(Harness::$configDir . '/secret.php'), 'no secret.php written');
});

test('installer rejects a weak owner password and bad database details', static function () use ($form, $postForm, $setupFields): void {
    $c = new Client();
    $t = $form($c, $c->get('/install/')->body);
    $r = $postForm($c, $setupFields($t, ['owner_password' => 'password123', 'owner_password2' => 'password123']));
    ok(str_contains($r->body, 'at least 11') || str_contains($r->body, 'too common'), 'weak password refused');
    $t = $form($c, $r->body);
    $r = $postForm($c, $setupFields($t, ['db_pass' => 'not-the-password']));
    ok(str_contains($r->body, 'Couldn&apos;t connect to the database') || str_contains($r->body, "Couldn't connect"), 'bad DB refused');
    $t = $form($c, $r->body);
    $r = $postForm($c, $setupFields($t, ['db_host' => 'db.elsewhere.example']));
    ok(str_contains($r->body, 'local database host'), 'remote DB host refused');
    ok(!is_file(Harness::$configDir . '/secret.php'), 'still no secret.php');
});

test('installer: step 1 writes secret.php (0600, fresh keys) and runs the migrations', static function () use ($form, $postForm, $setupFields): void {
    $c = new Client();
    $t = $form($c, $c->get('/install/')->body);
    $r = $postForm($c, $setupFields($t));
    eq(303, $r->status, 'redirect to step 2: ' . substr($r->body, 0, 300));
    $file = Harness::$configDir . '/secret.php';
    ok(is_file($file), 'secret.php exists');
    eq('0600', substr(sprintf('%o', fileperms($file)), -4), 'secret.php permissions');
    $cfg = require $file;
    ok(strlen((string)base64_decode(substr($cfg['keys']['enc'], 7), true)) === 32, 'enc key 32 bytes');
    ok($cfg['keys']['enc'] !== $cfg['keys']['hmac'], 'distinct keys');
    eq('test', $cfg['env']);
    Harness::$facts['installer_client'] = $c;
});

test('installer: step 2 shows a scannable QR and enables owner TOTP; the Claude token is shown once', static function () use ($form, $postForm): void {
    /** @var Client $c */
    $c = Harness::$facts['installer_client'];
    $r = $c->get('/install/?step=2', ['Accept' => 'text/html']);
    eq(200, $r->status);
    ok((bool)preg_match('#<code>([A-Z2-7 ]{20,})</code>#', $r->body, $m), 'manual key shown');
    $secret = str_replace(' ', '', $m[1]);
    ok((bool)preg_match('#src="data:image/svg\+xml;base64,([^"]+)"#', $r->body, $q), 'QR image');
    $svg = base64_decode($q[1]);
    $decoded = qr_decode_svg($svg);
    if ($decoded !== null) {
        ok(str_starts_with($decoded, 'otpauth://totp/') && str_contains($decoded, 'secret=' . $secret), "QR decodes to the otpauth URI ($decoded)");
    }
    // A wrong code is refused.
    $t = $form($c, $r->body);
    $bad = $postForm($c, ['action' => 'totp', 'form_token' => $t, 'code' => '000000']);
    ok(str_contains($bad->body, 'didn&apos;t work') || str_contains($bad->body, "didn't work"), 'wrong code refused');
    $t = $form($c, $bad->body);
    $ok = $postForm($c, ['action' => 'totp', 'form_token' => $t, 'code' => \KD\Auth\Totp::code($secret, intdiv(time(), 30))]);
    eq(200, $ok->status, substr($ok->body, 0, 300));
    ok(str_contains($ok->body, 'Installed'), 'done page');
    ok((bool)preg_match('#<code class="token">(kd_[A-Za-z0-9_-]+)</code>#', $ok->body, $tk), 'token shown');
    // Ten recovery codes, shown once (B5): 12 digits each, all different.
    ok((bool)preg_match_all('#<code class="recovery">(\d{4} \d{4} \d{4})</code>#', $ok->body, $rc), 'recovery codes shown');
    eq(10, count(array_unique($rc[1])), 'ten different recovery codes');
    Harness::$facts['owner'] = ['email' => OWNER_EMAIL, 'password' => OWNER_PASSWORD, 'totp' => $secret, 'recovery' => $rc[1]];
    Harness::$facts['claude_token'] = $tk[1];
    Harness::bootInProcess();
    // Every scope ends api.token_days (90) after the token is made (B6). The suite moves the virtual clock months
    // ahead (test_96), so Claude's token is given a year, as the owner's Rotate would give it a new term.
    $tok = \KD\Core\Db::one("SELECT id, scopes FROM api_token WHERE kind = 'claude'");
    $sc = json_decode((string)$tok['scopes'], true);
    ok(!array_key_exists('erase:run', $sc), 'no erase:run until Claude\'s half of an erasure exists');
    foreach ($sc as $k => $v) {
        ok($v !== null, "$k has an end");
        if ($k !== 'import:write') {
            $sc[$k] = '2027-11-01T00:00:00Z';
        }
    }
    \KD\Core\Db::update('api_token', ['scopes' => json_encode((object)$sc)], 'id = :id', ['id' => (int)$tok['id']]);
});

test('installer locks itself after the first install', static function () use ($postForm, $setupFields): void {
    $c = new Client();
    $r = $c->get('/install/', ['Accept' => 'text/html']);
    eq(403, $r->status);
    ok(str_contains($r->body, 'Already installed'), 'locked page');
    $r = $postForm($c, $setupFields('x'));
    eq(403, $r->status, 'POST also locked');
    status(401, $c->get('/api/me'), 'unauthenticated');
});

test('install left: owner with TOTP on, a scoped Claude token, the Practice Patient and an audit trail', static function (): void {
    $owner = \KD\Core\Db::one("SELECT * FROM `user` WHERE email = :e", ['e' => OWNER_EMAIL]);
    eq('owner', $owner['role']);
    eq(1, (int)$owner['totp_enabled']);
    ok(str_starts_with((string)$owner['password_hash'], '$argon2id$'), 'Argon2id hash');
    ok($owner['totp_pending_enc'] === null && $owner['totp_secret_enc'] !== null, 'secret stored encrypted');
    $tok = \KD\Core\Db::one('SELECT * FROM api_token');
    eq('Claude', $tok['name']);
    ok(!str_contains((string)$tok['token_hash'], 'kd_') && strlen((string)$tok['token_hash']) === 64, 'token stored hashed');
    $scopes = json_decode((string)$tok['scopes'], true);
    eq('2026-12-14T12:00:00Z', $scopes['import:write'], 'import scope expires Mon 14 Dec 12:00 (go-live moved to December)');
    ok(!array_key_exists('intake:create', $scopes), 'no intake scope on the Claude token');
    eq(1, (int)\KD\Core\Db::val('SELECT COUNT(*) FROM `lead` WHERE is_practice = 1'), 'Practice Patient');
    $actions = array_column(\KD\Core\Db::all('SELECT action FROM audit ORDER BY seq'), 'action');
    foreach (['install', 'user_create', 'practice_seed', 'totp_enable', 'api_token_create', 'install_complete'] as $a) {
        ok(in_array($a, $actions, true), "audit has $a");
    }
    ok(\KD\Domain\Settings::get('installed_at') !== null, 'installed_at set');
});

test('install left the owner on password sign-in (owners never use one-tap links, M30); their sessions are password sessions', static function (): void {
    $owner = \KD\Core\Db::one("SELECT * FROM `user` WHERE email = :e", ['e' => OWNER_EMAIL]);
    eq('password', $owner['sign_in_method']);
    eq(false, \KD\Auth\Permissions::linkAllowed('owner'), 'the owner role may never use a link');
    eq(true, \KD\Auth\Permissions::linkAllowed('reception'));
    eq(0, (int)\KD\Core\Db::val("SELECT COUNT(*) FROM session WHERE user_id = :u AND kind <> 'password'", ['u' => (int)$owner['id']]));
});

test('install default: "owner 2FA required" is recorded OFF (the owner, 15 Nov) and audited; the rest of the suite runs with it ON', static function (): void {
    eq(false, \KD\Domain\Settings::get('owner_2fa_required'), 'a fresh install ends with the switch off');
    $row = \KD\Core\Db::one("SELECT * FROM audit WHERE action = 'setting_change' AND entity_id = 'owner_2fa_required' ORDER BY seq DESC LIMIT 1");
    ok($row !== null, 'the installer\'s choice is in the audit log');
    eq(['owner_2fa_required' => true], json_decode((string)$row['before_json'], true), 'it was ON (migration 0010) before');
    eq(['owner_2fa_required' => false], json_decode((string)$row['after_json'], true));
    eq('installer', $row['actor_type']);
    // Every later test file was written for "owner 2FA required" ON (exactly the behaviour before the switch);
    // test_22 checks the OFF behaviour itself and puts it back ON.
    \KD\Domain\Settings::put('owner_2fa_required', true, 'Tests: the suite runs with owner 2FA required');
    // A fresh install has no call hours (call_hours unset = calls open any time, Hamza 6 Dec); the suite was written
    // for the 08:00–21:00 calling window, so it runs with call_hours = '1'. test_85 checks the default itself.
    eq(true, \KD\Domain\CallingWindow::callsAlwaysOpen(), 'fresh install: calls open any time');
    \KD\Domain\Settings::put('call_hours', '1', 'Tests: the suite runs with the calling window on');
    \KD\Domain\Settings::reset();
    eq(true, \KD\Auth\OwnerTwoFactor::required());
});

/** Decode an SVG QR (as drawn by KD\Auth\Qr) with zbarimg, if available. Null = no decoder here. */
function qr_decode_svg(string $svg): ?string
{
    $zbar = trim((string)shell_exec('command -v zbarimg 2>/dev/null'));
    if ($zbar === '' || !function_exists('imagecreatetruecolor')) {
        return null;
    }
    preg_match('/viewBox="0 0 (\d+) (\d+)"/', $svg, $vb);
    $n = (int)$vb[1];
    $scale = 6;
    $img = imagecreatetruecolor($n * $scale, $n * $scale);
    imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
    $black = imagecolorallocate($img, 0, 0, 0);
    preg_match_all('/M(\d+),(\d+)h1v1h-1z/', $svg, $mods, PREG_SET_ORDER);
    foreach ($mods as [, $x, $y]) {
        imagefilledrectangle($img, (int)$x * $scale, (int)$y * $scale, ((int)$x + 1) * $scale - 1, ((int)$y + 1) * $scale - 1, $black);
    }
    $png = Harness::$tmp . '/qr.png';
    imagepng($img, $png);
    $out = shell_exec(escapeshellarg($zbar) . ' -q --raw ' . escapeshellarg($png) . ' 2>/dev/null');
    return $out === null ? '' : rtrim($out, "\n");
}
