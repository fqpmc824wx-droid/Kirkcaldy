<?php
declare(strict_types=1);

namespace KD\Install;

use KD\Auth\ApiTokens;
use KD\Auth\LoginGuard;
use KD\Auth\OwnerTwoFactor;
use KD\Auth\Passwords;
use KD\Auth\Qr;
use KD\Auth\Totp;
use KD\Core\Actor;
use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Kernel;
use KD\Core\Http\Request;
use KD\Core\Http\Response;
use KD\Core\Http\SecurityHeaders;
use KD\Core\Json;
use KD\Core\Log;
use KD\Core\Migrator;
use KD\Core\Ulid;
use KD\Domain\PracticePatient;
use KD\Domain\Settings;

/**
 * The web installer at /install/ (server-rendered, no JavaScript).
 *
 * Step 1  database details + the owner's name, email and password
 *         → writes config/secret.php (fresh encryption + HMAC keys, chmod 600),
 *           runs the migrations, creates the owner, seeds the Practice Patient.
 * Step 2  the owner scans the QR into an authenticator app and types a code, or presses "Skip for now"
 *         (the owner, 15 Nov: 2FA "can be done later"; he can turn it on later in Settings › My account)
 *         → records "owner 2FA required" OFF (OwnerTwoFactor; the owner turns it on in Settings when he wants),
 *           creates the Claude API token (shown ONCE), sets installed_at.
 * Then it locks itself: every later request gets "Already installed".
 *
 * Only a database reachable as localhost is accepted unless
 * install_allow_remote_db is set: knowing this host's database password is
 * what proves the person installing controls the hosting account.
 */
final class Installer
{
    private const FORM_COOKIE = 'kd_install_form';
    private const STEP_COOKIE = 'kd_install_step';

    public static function handle(Request $req): Response
    {
        try {
            $res = self::route($req);
        } catch (InstallError $e) {
            $res = self::page('Something needs fixing', '<p class="error">' . self::h($e->getMessage()) . '</p><p><a href="/install/">Back</a></p>', 400);
        } catch (HttpError $e) {
            $res = self::page('Not allowed', '<p class="error">' . self::h($e->detail ?: $e->errorCode) . '</p>', $e->status);
        } catch (\Throwable $e) {
            Log::exception($e, $req->requestId);
            $res = self::page('Something went wrong', '<p class="error">The installer hit an error (reference ' . self::h($req->requestId) . '). Check storage/logs and try again.</p>', 500);
        }
        SecurityHeaders::apply($res, $req, true);
        return $res;
    }

    private static function route(Request $req): Response
    {
        if (self::isLocked()) {
            return self::page('Already installed', '<p>The Lead Desk is installed, so this installer is locked.</p><p><a href="/">Go to the sign-in page</a></p>', 403);
        }
        if ($req->method === 'GET') {
            if (!Config::hasSecret()) {
                return self::setupForm($req, []);
            }
            return self::totpStep($req, []);
        }
        if ($req->method !== 'POST') {
            return self::page('Not allowed', '<p>Method not allowed.</p>', 405);
        }
        Kernel::checkOrigin($req);
        $f = self::form($req);
        $cookie = $req->cookies[self::FORM_COOKIE] ?? '';
        if ($cookie === '' || !hash_equals($cookie, (string)($f['form_token'] ?? ''))) {
            throw new InstallError('The form expired. Reload the page and try again.');
        }
        return match ($f['action'] ?? '') {
            'setup' => Config::hasSecret() ? self::totpStep($req, []) : self::doSetup($req, $f),
            'signin' => self::doSignin($req, $f),
            'totp' => self::doTotp($req, $f),
            'skip_totp' => self::doSkipTotp($req),
            default => throw new InstallError('Unknown step.'),
        };
    }

    /** Written next to secret.php when the install finishes: from then on /install/ answers "locked" without the database. */
    public const LOCK_FILE = 'installed.lock';

    /**
     * Locked once installed (V43): the lock file, or installed_at in the database. With secret.php present it fails
     * CLOSED: a database that can't be read counts as installed (to start again, delete config/secret.php and the
     * database tables by hand, DEPLOY.md).
     */
    public static function isLocked(): bool
    {
        if (is_file(Config::configDir() . '/' . self::LOCK_FILE)) {
            return true;
        }
        if (!Config::hasSecret()) {
            return false;
        }
        try {
            $v = Db::val("SELECT value_json FROM setting WHERE setting_key = 'installed_at'");
        } catch (\Throwable) {
            return true;
        }
        return $v !== null && Json::decode((string)$v) !== null;
    }

    /**
     * What stops step 1 on this server (V19): a production install refuses to run without Argon2id (passwords would
     * silently fall back to bcrypt); dev and test only warn.
     * @return list<string>
     */
    public static function setupBlockers(string $env, bool $argon2id): array
    {
        $out = [];
        if (!$argon2id && $env === 'production') {
            $out[] = 'This PHP has no Argon2id, so passwords could not be stored safely. In hPanel › PHP Configuration, choose a PHP 8.3 build with Argon2 (sodium), then reload this page.';
        }
        return $out;
    }

    // ---------------------------------------------------------------- step 1

    /** @param array<string,string> $errors */
    private static function setupForm(Request $req, array $errors, array $old = []): Response
    {
        $token = Crypto::token(24);
        $host = (string)$req->header('host');
        $scheme = ($req->https || self::installEnv() === 'production') ? 'https' : 'http';
        $appUrl = $old['app_url'] ?? ($scheme . '://' . $host);
        $checks = self::envChecks();
        $html = '<p>This sets up the Lead Desk on this server. It runs once, then locks itself.</p>';
        $html .= '<ul class="checks">';
        foreach ($checks as [$ok, $label]) {
            $html .= '<li class="' . ($ok ? 'ok' : 'bad') . '">' . ($ok ? '✓ ' : '✕ ') . self::h($label) . '</li>';
        }
        $html .= '</ul>';
        if (array_filter($checks, static fn($c) => !$c[0]) !== []) {
            $html .= '<p class="error">Fix the items marked ✕ first.</p>';
        }
        $html .= self::errors($errors);
        $html .= '<form method="post" action="/install/" autocomplete="off">'
            . '<input type="hidden" name="action" value="setup"><input type="hidden" name="form_token" value="' . self::h($token) . '">'
            . '<h2>Database (from hPanel › Databases)</h2>'
            . self::field('db_host', 'Host', $old['db_host'] ?? 'localhost')
            . self::field('db_port', 'Port', $old['db_port'] ?? '3306')
            . self::field('db_name', 'Database name', $old['db_name'] ?? '')
            . self::field('db_user', 'Database user', $old['db_user'] ?? '')
            . self::field('db_pass', 'Database password', '', 'password')
            . '<h2>This site</h2>'
            . self::field('app_url', 'Address', $appUrl)
            . '<h2>The owner login</h2>'
            . self::field('owner_name', 'First name (shown in the tool)', $old['owner_name'] ?? '')
            . self::field('owner_email', 'Email (to sign in)', $old['owner_email'] ?? '', 'email')
            . self::field('owner_password', 'Password (at least 11 characters)', '', 'password')
            . self::field('owner_password2', 'Password again', '', 'password')
            . '<button type="submit" class="btn-primary">Install</button></form>';
        $res = self::page('Set up the Lead Desk', $html);
        $res->cookie(self::FORM_COOKIE, $token, ['path' => '/install/', 'secure' => self::secure($req), 'maxAge' => 3600]);
        return $res;
    }

    /** @return list<array{0:bool,1:string}> */
    private static function envChecks(): array
    {
        $dir = Config::configDir();
        return [
            [PHP_VERSION_ID >= 80200, 'PHP 8.2 or newer (this is ' . PHP_VERSION . ')'],
            [extension_loaded('pdo_mysql'), 'PDO MySQL extension'],
            [extension_loaded('sodium'), 'libsodium extension (field encryption)'],
            [extension_loaded('mbstring'), 'mbstring extension'],
            [extension_loaded('curl'), 'cURL extension (the Meta link reads sign-ups from Facebook with it)'],
            [is_dir($dir) && is_writable($dir), 'The config folder is writable (it will hold secret.php)'],
            [defined('PASSWORD_ARGON2ID'), self::installEnv() === 'production' ? 'Argon2id passwords (required)' : 'Argon2id passwords (required on the real server; this dev/test install would use bcrypt)'],
        ];
    }

    /** @param array<string,string> $f */
    private static function doSetup(Request $req, array $f): Response
    {
        $blockers = self::setupBlockers(self::installEnv(), defined('PASSWORD_ARGON2ID'));
        if ($blockers !== []) {
            throw new InstallError(implode(' ', $blockers));
        }
        $errors = [];
        $db = [
            'host' => trim($f['db_host'] ?? 'localhost'),
            'port' => (int)($f['db_port'] ?? 3306),
            'name' => trim($f['db_name'] ?? ''),
            'user' => trim($f['db_user'] ?? ''),
            'pass' => (string)($f['db_pass'] ?? ''),
        ];
        foreach (['name' => 'db_name', 'user' => 'db_user'] as $k => $field) {
            if ($db[$k] === '') {
                $errors[$field] = 'Required.';
            }
        }
        if (!Config::get('install_allow_remote_db') && !in_array(strtolower($db['host']), ['localhost', '127.0.0.1', '::1'], true)) {
            $errors['db_host'] = 'Use the local database host (localhost).';
        }
        $appUrl = rtrim(trim($f['app_url'] ?? ''), '/');
        $env = self::installEnv();
        if (!preg_match('#^https://[a-z0-9.-]+(:\d+)?$#i', $appUrl) && !($env !== 'production' && preg_match('#^http://(localhost|127\.0\.0\.1)(:\d+)?$#', $appUrl))) {
            $errors['app_url'] = 'Use the https:// address, for example https://team.kirkcaldydental.co.uk';
        }
        $name = trim($f['owner_name'] ?? '');
        $email = mb_strtolower(trim($f['owner_email'] ?? ''));
        $pw = (string)($f['owner_password'] ?? '');
        if ($name === '' || mb_strlen($name) > 80) {
            $errors['owner_name'] = 'Required (up to 80 characters).';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['owner_email'] = 'That doesn\'t look like an email address.';
        }
        $weak = Passwords::weakness($pw, $email, $name);
        if ($weak !== null) {
            $errors['owner_password'] = $weak;
        } elseif ($pw !== (string)($f['owner_password2'] ?? '')) {
            $errors['owner_password2'] = 'The two passwords don\'t match.';
        }
        if ($errors === []) {
            try {
                $pdo = Db::connect($db);
                $has = $pdo->query("SHOW TABLES LIKE 'user'")->fetchColumn();
                if ($has !== false && (int)$pdo->query('SELECT COUNT(*) FROM `user`')->fetchColumn() > 0) {
                    $errors['db_name'] = 'This database already has a Lead Desk in it. Use a new, empty database.';
                }
            } catch (\PDOException) {
                $errors['db_pass'] = 'Couldn\'t connect to the database with those details.';
            }
        }
        if ($errors !== []) {
            return self::setupForm($req, $errors, $f);
        }

        // Keys and config.
        $secret = [
            'env' => $env,
            'app_url' => $appUrl,
            'db' => $db,
            'keys' => [
                'enc' => 'base64:' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),
                'hmac' => 'base64:' . base64_encode(random_bytes(32)),
            ],
        ];
        if ($env !== 'production') {
            $secret['allow_time_travel'] = $env === 'test';
            if (str_starts_with($appUrl, 'http://')) {
                $secret['session'] = ['cookie' => 'kd_dev'];
            }
        }
        self::writeSecret($secret);
        Config::reload();
        Db::use(null);
        Crypto::resetCache();
        Settings::reset();
        Migrator::run();

        $installer = new Actor('installer', null, null, null, $req->ip, $req->userAgent());
        Actor::set($installer);
        $nonce = Crypto::token(32);
        Db::tx(static function () use ($name, $email, $pw, $nonce): void {
            $now = Clock::db();
            $pub = Ulid::new();
            Db::insert('user', [
                'public_id' => $pub,
                'name' => $name,
                'email' => $email,
                'role' => 'owner',
                'password_hash' => Passwords::hash($pw),
                'password_changed_at' => $now,
                'totp_pending_enc' => Crypto::encrypt(Totp::newSecret()),
                'active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
                'updated_by' => 'installer',
            ]);
            Audit::record('install', 'system', null, null, ['version' => KD_VERSION]);
            Audit::record('user_create', 'user', $pub, null, ['name' => $name, 'email' => $email, 'role' => 'owner']);
            Db::insert('setting', ['setting_key' => 'install_nonce_hash', 'value_json' => Json::encode(Crypto::sha256($nonce)), 'updated_at' => $now, 'updated_by' => 'installer']);
        });
        PracticePatient::seed();

        $res = new Response(303, '', ['Location' => '/install/?step=2']);
        $res->cookie(self::STEP_COOKIE, $nonce, ['path' => '/install/', 'secure' => self::secure($req), 'maxAge' => 3600]);
        return $res;
    }

    // ---------------------------------------------------------------- step 2

    /** @param array<string,string> $errors */
    private static function totpStep(Request $req, array $errors): Response
    {
        $owner = self::owner();
        $token = Crypto::token(24);
        if (!self::hasStepCookie($req)) {
            $html = '<p>Sign in as the owner to finish setting up.</p>' . self::errors($errors)
                . '<form method="post" action="/install/"><input type="hidden" name="action" value="signin">'
                . '<input type="hidden" name="form_token" value="' . self::h($token) . '">'
                . self::field('email', 'Email', '', 'email') . self::field('password', 'Password', '', 'password')
                . '<button type="submit" class="btn-primary">Continue</button></form>';
            $res = self::page('Finish setting up', $html);
            $res->cookie(self::FORM_COOKIE, $token, ['path' => '/install/', 'secure' => self::secure($req), 'maxAge' => 3600]);
            return $res;
        }
        $secret = Crypto::decrypt($owner['totp_pending_enc']);
        if ($secret === null) {
            $secret = Totp::newSecret();
            Db::update('user', ['totp_pending_enc' => Crypto::encrypt($secret)], 'id = :id', ['id' => (int)$owner['id']]);
        }
        $uri = Totp::uri($secret, (string)$owner['email']);
        $html = '<p>A 6-digit code from your phone keeps the owner login safe, even if someone learns your password. Open your authenticator app (Google Authenticator, Microsoft Authenticator or similar), add an account and scan this code.</p>'
            . '<p class="qr"><img src="' . self::h(Qr::dataUri($uri)) . '" alt="QR code for your authenticator app" width="240" height="240"></p>'
            . '<p>Can\'t scan? Type this key instead: <code>' . self::h(Totp::pretty($secret)) . '</code></p>'
            . self::errors($errors)
            . '<form method="post" action="/install/"><input type="hidden" name="action" value="totp">'
            . '<input type="hidden" name="form_token" value="' . self::h($token) . '">'
            . self::field('code', 'Enter the 6-digit code from your authenticator app', '', 'text', 'one-time-code')
            . '<button type="submit" class="btn-primary">Continue</button></form>'
            . '<h2>Not now?</h2>'
            . '<p>You can skip this and sign in with just your email and password for now. You can turn the code on later in Settings › My account.</p>'
            . '<form method="post" action="/install/"><input type="hidden" name="action" value="skip_totp">'
            . '<input type="hidden" name="form_token" value="' . self::h($token) . '">'
            . '<button type="submit" class="btn-secondary">Skip for now</button></form>';
        $res = self::page('Set up your authenticator', $html);
        $res->cookie(self::FORM_COOKIE, $token, ['path' => '/install/', 'secure' => self::secure($req), 'maxAge' => 3600]);
        return $res;
    }

    /** @param array<string,string> $f */
    private static function doSignin(Request $req, array $f): Response
    {
        $owner = self::owner();
        $email = mb_strtolower(trim($f['email'] ?? ''));
        $key = LoginGuard::emailKey($email);
        Actor::set(new Actor('installer', null, null, null, $req->ip, $req->userAgent()));
        LoginGuard::precheck($key, $req->ip, $email === $owner['email'] ? $owner : null);
        if ($email !== $owner['email'] || !Passwords::verify((string)($f['password'] ?? ''), $owner['password_hash'])) {
            LoginGuard::fail($key, $req->ip, $email === $owner['email'] ? $owner : null);
            return self::totpStep($req, ['password' => 'Email or password not right.']);
        }
        $nonce = Crypto::token(32);
        Settings::reset();
        Db::exec(
            "INSERT INTO setting (setting_key, value_json, updated_at, updated_by) VALUES ('install_nonce_hash', :v, :t, 'installer')
             ON DUPLICATE KEY UPDATE value_json = VALUES(value_json), updated_at = VALUES(updated_at)",
            ['v' => Json::encode(Crypto::sha256($nonce)), 't' => Clock::db()]
        );
        $res = new Response(303, '', ['Location' => '/install/?step=2']);
        $res->cookie(self::STEP_COOKIE, $nonce, ['path' => '/install/', 'secure' => self::secure($req), 'maxAge' => 3600]);
        return $res;
    }

    /** @param array<string,string> $f */
    private static function doTotp(Request $req, array $f): Response
    {
        if (!self::hasStepCookie($req)) {
            return self::totpStep($req, []);
        }
        $owner = self::owner();
        $secret = Crypto::decrypt($owner['totp_pending_enc']);
        $step = $secret === null ? null : Totp::verify($secret, (string)($f['code'] ?? ''));
        if ($step === null) {
            return self::totpStep($req, ['code' => 'That code didn\'t work. Check the time on your phone and try the newest code.']);
        }
        Actor::set(new Actor('installer', null, null, null, $req->ip, $req->userAgent()));
        return self::finish($req, static function () use ($owner, $step): void {
            Db::update('user', [
                'totp_secret_enc' => $owner['totp_pending_enc'],
                'totp_pending_enc' => null,
                'totp_enabled' => 1,
                'totp_last_step' => $step,
                'updated_at' => Clock::db(),
            ], 'id = :id', ['id' => (int)$owner['id']]);
            Audit::record('totp_enable', 'user', (string)$owner['public_id'], ['totp_enabled' => false], ['totp_enabled' => true]);
        }, true);
    }

    /** "Skip for now": the install finishes normally (token, keys reminder, lock), with no 2-step code yet. */
    private static function doSkipTotp(Request $req): Response
    {
        if (!self::hasStepCookie($req)) {
            return self::totpStep($req, []);
        }
        $owner = self::owner();
        Actor::set(new Actor('installer', null, null, null, $req->ip, $req->userAgent()));
        return self::finish($req, static function () use ($owner): void {
            // The secret shown on the page was never confirmed: drop it. Settings › My account makes a fresh one.
            Db::update('user', ['totp_pending_enc' => null, 'updated_at' => Clock::db()], 'id = :id', ['id' => (int)$owner['id']]);
            Audit::record('totp_skip', 'user', (string)$owner['public_id'], null, ['totp_enabled' => false], ['reason' => 'Installer: 2-step code skipped for now']);
        }, false);
    }

    /**
     * The end of step 2, either way: records "owner 2FA required" OFF (the owner's decision, 15 Nov; he turns it on
     * in Settings when he wants), makes Claude's token (shown once), locks the installer, shows the done page.
     */
    private static function finish(Request $req, callable $second, bool $withCode): Response
    {
        $codes = [];
        $token = Db::tx(static function () use ($second, $withCode, &$codes): string {
            $second();
            if ($withCode) {
                // Ten single-use recovery codes for a lost phone (B5, V35), shown once below.
                $codes = \KD\Auth\RecoveryCodes::generate((int)self::owner()['id']);
            }
            Settings::put(OwnerTwoFactor::KEY, false, $withCode
                ? 'Installer: owner 2FA not required for now (the owner set up his code)'
                : 'Installer: owner 2FA not required for now (the owner skipped the code)');
            $t = ApiTokens::create('Claude', 'claude', ApiTokens::claudeScopes(true), 'installer');
            Audit::record('api_token_create', 'api_token', $t['public_id'], null, ['name' => 'Claude', 'kind' => 'claude']);
            Db::exec("DELETE FROM setting WHERE setting_key = 'install_nonce_hash'");
            Settings::put('installed_at', Clock::isoOf(Clock::now()), 'Installer finished');
            Audit::record('install_complete', 'system', null, null, ['version' => KD_VERSION, 'owner_totp' => $withCode]);
            return $t['token'];
        });
        // From now on /install/ is locked without asking the database (V43).
        $lock = Config::configDir() . '/' . self::LOCK_FILE;
        @file_put_contents($lock, Clock::isoOf(Clock::now()) . "\n");
        @chmod($lock, 0600);
        $appUrl = rtrim((string)Config::get('app_url'), '/');
        $html = '<p class="ok">Installed. The installer is now locked.</p>'
            . ($withCode ? '' : '<p>You skipped the 2-step code, so for now you sign in with your email and password. You can turn the code on any time in Settings › My account.</p>')
            . '<h2>Claude\'s API token</h2>'
            . '<p>Save it in your password manager now, then give it to Claude only through the secure form Claude opens (never in a chat, email or WhatsApp). <strong>It is shown only once.</strong> You can rotate it later in Settings › Claude &amp; API.</p>'
            . '<p><code class="token">' . self::h($token) . '</code></p>'
            . '<p>API base: <code>' . self::h($appUrl . '/api/v1') . '</code></p>'
            . ($codes === [] ? '' : '<h2>Recovery codes</h2><p>If you lose the phone with your authenticator app, each of these signs you in once instead of the 6-digit code. Write them on paper and keep them in a drawer with the keys backup, never in email or cloud storage. <strong>They are shown only once.</strong> You can make new ones in Settings › My account.</p><ul class="codes">'
                . implode('', array_map(static fn($c) => '<li><code class="recovery">' . self::h($c) . '</code></li>', $codes)) . '</ul>')
            . '<h2>Next</h2><ol>'
            . '<li>Back up the keys file <code>config/secret.php</code> into your password manager (hPanel › File Manager › config › secret.php › Download). Without it, every encrypted detail is unreadable for ever. Never keep it next to database backups.</li>'
            . '<li>The two cron jobs (tell Claude "installed": it adds them through the Hostinger API; or add them in hPanel › Advanced › Cron Jobs):<br><code>* * * * * php ' . self::h(KD_APP_DIR) . '/cron.php minute</code><br><code>30 7 * * * php ' . self::h(KD_APP_DIR) . '/cron.php daily</code></li>'
            . '<li>Sign in at <a href="/">' . self::h($appUrl) . '</a> with your email, password' . ($withCode ? ' and a code from your authenticator app' : '') . '.</li>'
            . '<li>In Settings › Team &amp; logins, make the receptionist\'s invite link and send it to her yourself.</li>'
            . '</ol>';
        $res = self::page('Done', $html);
        $res->cookie(self::STEP_COOKIE, '', ['path' => '/install/', 'secure' => self::secure($req), 'maxAge' => 0]);
        $res->cookie(self::FORM_COOKIE, '', ['path' => '/install/', 'secure' => self::secure($req), 'maxAge' => 0]);
        return $res;
    }

    // ---------------------------------------------------------------- helpers

    private static function hasStepCookie(Request $req): bool
    {
        $c = $req->cookies[self::STEP_COOKIE] ?? '';
        if ($c === '') {
            return false;
        }
        $v = Db::val("SELECT value_json FROM setting WHERE setting_key = 'install_nonce_hash'");
        return $v !== null && hash_equals((string)Json::decode((string)$v), Crypto::sha256($c));
    }

    /** @return array<string,mixed> */
    private static function owner(): array
    {
        $o = Db::one("SELECT * FROM `user` WHERE role = 'owner' ORDER BY id LIMIT 1");
        if ($o === null) {
            throw new InstallError('config/secret.php exists but there is no owner. Use a new, empty database: delete config/secret.php and start again.');
        }
        return $o;
    }

    /** @param array<string,mixed> $secret */
    private static function writeSecret(array $secret): void
    {
        $dir = Config::configDir();
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new InstallError('The config folder is not writable. In hPanel File Manager, set its permissions to 700 and try again.');
        }
        $php = "<?php\n// Written by the Lead Desk installer on " . gmdate('Y-m-d H:i') . " UTC.\n"
            . "// Keep this file private (chmod 600). Never commit it, never copy it into public_html.\n"
            . "return " . var_export($secret, true) . ";\n";
        $tmp = $dir . '/.secret.' . bin2hex(random_bytes(6)) . '.tmp';
        $old = umask(0077);
        try {
            if (file_put_contents($tmp, $php, LOCK_EX) === false) {
                throw new InstallError('Could not write config/secret.php.');
            }
            chmod($tmp, 0600);
            if (!rename($tmp, Config::secretPath())) {
                @unlink($tmp);
                throw new InstallError('Could not write config/secret.php.');
            }
        } finally {
            umask($old);
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate(Config::secretPath(), true);
        }
    }

    /** dev/test installs only through the KD_INSTALL_ENV environment variable, never from the form. */
    private static function installEnv(): string
    {
        // Like KD_CONFIG_DIR (V46): only the local php -S server may ask for a dev/test install.
        $e = PHP_SAPI === 'cli-server' || PHP_SAPI === 'cli' ? getenv('KD_INSTALL_ENV') : false;
        return in_array($e, ['dev', 'test'], true) ? $e : 'production';
    }

    private static function secure(Request $req): bool
    {
        return $req->https || self::installEnv() === 'production';
    }

    /** @return array<string,string> */
    private static function form(Request $req): array
    {
        $out = [];
        parse_str($req->body, $out);
        return array_map(static fn($v) => is_string($v) ? $v : '', $out);
    }

    /** @param array<string,string> $errors */
    private static function errors(array $errors): string
    {
        if ($errors === []) {
            return '';
        }
        $h = '<div class="error"><p>Please fix:</p><ul>';
        foreach ($errors as $field => $msg) {
            $h .= '<li><strong>' . self::h(str_replace('_', ' ', $field)) . ':</strong> ' . self::h($msg) . '</li>';
        }
        return $h . '</ul></div>';
    }

    private static function field(string $name, string $label, string $value, string $type = 'text', string $autocomplete = 'off'): string
    {
        return '<label for="' . $name . '">' . self::h($label) . '</label>'
            . '<input id="' . $name . '" name="' . $name . '" type="' . $type . '" value="' . self::h($value) . '" autocomplete="' . $autocomplete . '">';
    }

    private static function page(string $title, string $body, int $status = 200): Response
    {
        $html = '<!doctype html><html lang="en-GB"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow">'
            . '<title>' . self::h($title) . ' · Kirkcaldy Dental Team</title>'
            . '<link rel="stylesheet" href="/install/install.css"></head><body><main class="card">'
            . '<p class="brand">Kirkcaldy Dental · Team</p><h1>' . self::h($title) . '</h1>' . $body
            . '</main></body></html>';
        return Response::html($html, $status);
    }

    public static function h(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
