<?php
declare(strict_types=1);

/**
 * OPTIONAL, LOCAL ONLY: checks the real .htaccess files under Apache 2.4 +
 * mod_php + mod_ssl (the nearest local stand-in for Hostinger's LiteSpeed,
 * which reads the same .htaccess). Run as root in a dev container:
 *
 *   php api/tests/apache_check.php
 *
 * It builds the server layout in a temp dir (public_html/, app/, config/,
 * storage/ side by side, exactly as §13), starts Apache on 127.0.0.1:18080
 * (http) and :18443 (https, self-signed), runs the web installer in
 * PRODUCTION mode, and probes routing, denies, headers, cookies and the
 * Authorization pass-through. Synthetic data only.
 */

use KDTest\Client;
use KDTest\Harness;

require __DIR__ . '/lib/Harness.php';

$apache = trim((string)shell_exec('command -v apache2 2>/dev/null'));
$modPhp = glob('/usr/lib/apache2/modules/libphp8*.so')[0] ?? '';
if ($apache === '' || $modPhp === '') {
    echo "SKIP: apache2 and libapache2-mod-php are not installed.\n";
    exit(0);
}

$apiDir = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/kd-apache-' . getmypid();
$site = "$tmp/site";
@mkdir("$site/config", 0700, true);
@mkdir("$site/storage/logs", 0700, true);
exec('cp -a ' . escapeshellarg("$apiDir/public_html") . ' ' . escapeshellarg("$site/public_html"));
exec('cp -a ' . escapeshellarg("$apiDir/app") . ' ' . escapeshellarg("$site/app"));
// Stand-ins for the front-end build and for files that must never be served.
file_put_contents("$site/public_html/index.html", "<!doctype html><title>Lead Desk</title><p>app shell</p>");
@mkdir("$site/public_html/assets");
file_put_contents("$site/public_html/assets/app-AbCdEf12.js", "console.log(1)");
file_put_contents("$site/public_html/assets/data.json", '{"secret":true}');
file_put_contents("$site/public_html/stray.php", '<?php echo "should never run";');
file_put_contents("$site/public_html/dump.sql", 'SELECT 1;');
exec('chown -R www-data:www-data ' . escapeshellarg($tmp));

exec(sprintf(
    'openssl req -x509 -newkey rsa:2048 -nodes -subj /CN=127.0.0.1 -days 2 -keyout %s -out %s 2>/dev/null',
    escapeshellarg("$tmp/key.pem"),
    escapeshellarg("$tmp/cert.pem")
));

Harness::$apiDir = $apiDir;
Harness::recreateDatabase(Harness::dbFor('apache'));

$mods = '/usr/lib/apache2/modules';
$conf = <<<CONF
ServerRoot "/etc/apache2"
ServerName 127.0.0.1
Listen 127.0.0.1:18080
Listen 127.0.0.1:18443
PidFile "$tmp/httpd.pid"
ErrorLog "$tmp/error.log"
LogLevel warn
LoadModule mpm_prefork_module $mods/mod_mpm_prefork.so
LoadModule authz_core_module $mods/mod_authz_core.so
LoadModule authz_host_module $mods/mod_authz_host.so
LoadModule dir_module $mods/mod_dir.so
LoadModule mime_module $mods/mod_mime.so
LoadModule rewrite_module $mods/mod_rewrite.so
LoadModule headers_module $mods/mod_headers.so
LoadModule env_module $mods/mod_env.so
LoadModule ssl_module $mods/mod_ssl.so
LoadModule socache_shmcb_module $mods/mod_socache_shmcb.so
LoadModule reqtimeout_module $mods/mod_reqtimeout.so
LoadModule php_module $modPhp
# Slow clients (slowloris, red-team R12): the request headers must arrive within 20 s (up to 40 s while at least
# 500 bytes a second keep coming), the body likewise; a bounded worker pool and short keep-alive. LiteSpeed in
# production has its own equivalents (DEPLOY.md, "Slow clients").
RequestReadTimeout header=20-40,MinRate=500 body=20,MinRate=500
Timeout 30
KeepAliveTimeout 5
MaxRequestWorkers 150
User www-data
Group www-data
TypesConfig /etc/mime.types
SSLSessionCache "shmcb:$tmp/ssl_cache(512000)"
DocumentRoot "$site/public_html"
<Directory />
  AllowOverride None
  Require all denied
</Directory>
<Directory "$site/public_html">
  AllowOverride All
  Require all granted
</Directory>
<FilesMatch "\\.php$">
  SetHandler application/x-httpd-php
</FilesMatch>
<VirtualHost 127.0.0.1:18080>
  DocumentRoot "$site/public_html"
</VirtualHost>
<VirtualHost 127.0.0.1:18443>
  DocumentRoot "$site/public_html"
  SSLEngine on
  SSLCertificateFile "$tmp/cert.pem"
  SSLCertificateKeyFile "$tmp/key.pem"
</VirtualHost>
CONF;
file_put_contents("$tmp/httpd.conf", $conf);
exec(escapeshellarg($apache) . ' -f ' . escapeshellarg("$tmp/httpd.conf") . ' -k start 2>&1', $o, $rc);
if ($rc !== 0) {
    echo "Apache did not start:\n" . implode("\n", $o) . "\n";
    exit(1);
}
usleep(800000);

$pass = 0;
$fail = 0;
$check = static function (string $label, bool $ok, string $extra = '') use (&$pass, &$fail): void {
    if ($ok) {
        $pass++;
        echo "  PASS $label\n";
    } else {
        $fail++;
        echo "  FAIL $label $extra\n";
    }
};

try {
    $base = 'https://127.0.0.1:18443';
    $c = new Client($base);
    $c->insecureTls = true;

    // HTTP → HTTPS
    $plain = new Client('http://127.0.0.1:18080');
    $r = $plain->get('/api/health');
    $check('http redirects to https', $r->status === 301 && str_starts_with((string)$r->header('location'), 'https://'), (string)$r);

    // API through the front controller, headers from PHP and from api/.htaccess
    $r = $c->get('/api/health');
    $check('GET /api/health → 200 JSON', $r->status === 200 && ($r->json()['ok'] ?? false) === true, (string)$r);
    if (getenv('KD_DUMP_HEADERS') === '1') {
        print_r($r->headers);
    }
    $dupes = array_keys(array_filter($r->headers, static fn($v) => count($v) > 1));
    $check('no duplicated security headers (PHP + .htaccess)', array_diff($dupes, ['set-cookie']) === [], implode(', ', $dupes));
    $check('API CSP is default-src none', str_starts_with((string)$r->header('content-security-policy'), "default-src 'none'"), (string)$r->header('content-security-policy'));
    $check('HSTS on https', $r->header('strict-transport-security') === 'max-age=31536000');
    $check('no X-Powered-By', $r->header('x-powered-by') === null);
    $r = $c->get('/api');
    $check('/api (no slash) → 301 to /api/ (mod_dir), not a loop', $r->status === 301 && str_ends_with((string)$r->header('location'), '/api/'), (string)$r);
    $r = $c->get('/api/');
    $check('/api/ reaches the front controller (problem JSON), no rewrite loop', in_array($r->code(), ['not_found', 'not_installed'], true), (string)$r);
    $r = $c->get('/api/index.php');
    $check('/api/index.php direct is handled by the front controller', in_array($r->code(), ['not_found', 'not_installed'], true), (string)$r);
    $r = $c->get('/api/me');
    $check('API answers not_installed before install', $r->status === 503, (string)$r);

    // Installer in production mode
    $r = $c->get('/install/', ['Accept' => 'text/html']);
    $check('installer form served', $r->status === 200 && str_contains($r->body, 'Set up the Lead Desk'), (string)$r);
    $check('installer cookie is Secure', str_contains(implode(' ', $r->headers['set-cookie'] ?? []), 'Secure'));
    preg_match('/name="form_token" value="([^"]+)"/', $r->body, $m);
    $d = Harness::db();
    $pw = 'tolbooth-lighthouse-kettle-29';
    $r = $c->req('POST', '/install/', http_build_query([
        'action' => 'setup', 'form_token' => $m[1] ?? '', 'db_host' => $d['host'], 'db_port' => (string)$d['port'],
        'db_name' => Harness::dbFor('apache'), 'db_user' => $d['user'], 'db_pass' => $d['pass'], 'app_url' => $base,
        'owner_name' => 'Hamza', 'owner_email' => 'owner@example.test', 'owner_password' => $pw, 'owner_password2' => $pw,
    ]), ['Content-Type' => 'application/x-www-form-urlencoded']);
    $check('installer step 1 → 303', $r->status === 303, (string)$r);
    $secretFile = "$site/config/secret.php";
    $check('secret.php written outside public_html with 0600', is_file($secretFile) && substr(sprintf('%o', fileperms($secretFile)), -4) === '0600');
    $cfg = is_file($secretFile) ? require $secretFile : [];
    $check('production env installed', ($cfg['env'] ?? '') === 'production');
    $r = $c->get('/install/?step=2', ['Accept' => 'text/html']);
    preg_match('#<code>([A-Z2-7 ]{20,})</code>#', $r->body, $sm);
    $secret = str_replace(' ', '', $sm[1] ?? '');
    preg_match('/name="form_token" value="([^"]+)"/', $r->body, $m);
    require_once $apiDir . '/app/src/Auth/Totp.php';
    $r = $c->req('POST', '/install/', http_build_query(['action' => 'totp', 'form_token' => $m[1] ?? '', 'code' => KD\Auth\Totp::code($secret, intdiv(time(), 30))]), ['Content-Type' => 'application/x-www-form-urlencoded']);
    preg_match('#<code class="token">(kd_[A-Za-z0-9_-]+)</code>#', $r->body, $tk);
    $check('installer step 2 → token shown', isset($tk[1]), (string)$r);
    $r = $c->get('/install/');
    $check('installer locked afterwards', $r->status === 403);

    // Sign-in over HTTPS: __Host- cookie
    $u = new Client($base);
    $u->insecureTls = true;
    $r = $u->post('/api/auth/login', ['email' => 'owner@example.test', 'password' => $pw]);
    $setCookie = implode(' ', $r->headers['set-cookie'] ?? []);
    $check('login → mfa_pending', $r->status === 200 && ($r->json()['state'] ?? '') === 'mfa_pending', (string)$r);
    $check('cookie is __Host-kd; Secure; HttpOnly; SameSite=Strict; Path=/', str_contains($setCookie, '__Host-kd=') && str_contains($setCookie, 'Secure') && str_contains($setCookie, 'HttpOnly') && str_contains($setCookie, 'SameSite=Strict') && str_contains($setCookie, 'Path=/'), $setCookie);
    $u->csrf = $r->json()['csrf'] ?? null;
    sleep(1);
    $code = KD\Auth\Totp::code($secret, intdiv(time(), 30) + 1);
    $r = $u->post('/api/auth/totp', ['code' => $code]);
    $check('TOTP → active', $r->status === 200 && ($r->json()['state'] ?? '') === 'active', (string)$r);
    $u->csrf = $r->json()['csrf'] ?? null;
    $check('GET /api/me with the cookie', $u->get('/api/me')->status === 200);
    $u->origin = 'https://evil.example';
    $check('foreign Origin refused through Apache', $u->post('/api/me/rules-ack')->code() === 'origin_failed');

    // Bearer token survives LiteSpeed/Apache (Authorization pass-through)
    $r = $c->get('/api/v1/ping', ['Authorization' => 'Bearer ' . ($tk[1] ?? '')]);
    $check('Authorization header reaches PHP (Bearer token works)', $r->status === 200, (string)$r);

    // Static files, SPA routes, denies
    $r = $c->get('/');
    $check('/ serves index.html with the page CSP', $r->status === 200 && str_contains($r->body, 'app shell') && str_contains((string)$r->header('content-security-policy'), "script-src 'self'"), (string)$r);
    $check('index.html is no-cache', $r->header('cache-control') === 'no-cache', (string)$r->header('cache-control'));
    foreach (['/login', '/invite/AbCdEf123456789012345678'] as $p) { // /h (never built) removed, V1.2 C9
        $r = $c->get($p);
        $check("SPA path $p → index.html", $r->status === 200 && str_contains($r->body, 'app shell'), (string)$r);
    }
    $r = $c->get('/assets/app-AbCdEf12.js');
    $check('hashed asset is immutable', str_contains((string)$r->header('cache-control'), 'immutable'), (string)$r->header('cache-control'));
    foreach (['/.htaccess', '/.user.ini', '/stray.php', '/dump.sql', '/assets/data.json', '/assets/', '/api/.htaccess', '/install/../stray.php'] as $p) {
        $r = $c->get($p);
        $check("$p denied", in_array($r->status, [403, 404], true) && !str_contains($r->body, 'should never run') && !str_contains($r->body, '"secret"'), "{$r->status}");
    }
    $r = $c->get('/robots.txt');
    $check('robots.txt allowed and disallows all', $r->status === 200 && str_contains($r->body, 'Disallow: /'));
    $r = $c->get('/d/AbCdEfGh12');
    $check('/d/{code} reaches d/index.php (week-1 stub)', $r->status === 404 && str_contains($r->body, 'opening soon'), (string)$r);
    $r = $c->get('/install/install.css');
    $check('installer stylesheet served', $r->status === 200 && str_contains($r->body, '--gold'));
} finally {
    exec(escapeshellarg($apache) . ' -f ' . escapeshellarg("$tmp/httpd.conf") . ' -k stop 2>&1');
    usleep(500000);
    $err = @file_get_contents("$tmp/error.log");
    if ($fail > 0 && $err) {
        echo "--- apache error.log ---\n" . substr($err, -3000) . "\n";
    }
    if (getenv('KD_TEST_KEEP') !== '1') {
        exec('rm -rf ' . escapeshellarg($tmp));
    }
}
printf("\nApache check: %d passed, %d failed\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
