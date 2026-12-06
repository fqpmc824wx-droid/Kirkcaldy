<?php
declare(strict_types=1);

namespace KDTest;

/**
 * Test harness: a throwaway MariaDB/MySQL database, a temp config dir, the
 * PHP built-in server running api/dev/router.php, a cookie-aware HTTP client
 * and a virtual clock (sent as X-KD-Test-Now, honoured only in env=test).
 *
 * Database credentials come from the environment (defaults match the local
 * set-up described in api/README.md):
 *   KD_TEST_DB_HOST=127.0.0.1 KD_TEST_DB_PORT=3306 KD_TEST_DB_USER=kd_test KD_TEST_DB_PASS=kd_test_pw
 * The user needs ALL on databases named kd_test%.
 *
 * Database names (so two builds can share one server): KD_TEST_DB_NAME is the suite's own database (default
 * kd_test_run); KD_TEST_DB_PREFIX is put in front of every other database a test creates (default "<KD_TEST_DB_NAME>_"
 * when that is set, else kd_test_, e.g. kd_test_mig). Example: KD_TEST_DB_NAME=kd_test_enc KD_TEST_DB_PREFIX=kd_test_enc_ php tests/run.php
 */
final class Harness
{
    public static string $apiDir;
    public static string $tmp;
    public static string $configDir;
    public static string $storageDir;
    public static string $base = '';
    public static int $port = 0;
    /** @var resource|null */
    private static $server = null;
    public static ?\DateTimeImmutable $now = null;
    /** @var array<string,mixed> shared facts between test files (owner credentials, token...) */
    public static array $facts = [];

    public static function db(): array
    {
        return [
            'host' => getenv('KD_TEST_DB_HOST') ?: '127.0.0.1',
            'port' => (int)(getenv('KD_TEST_DB_PORT') ?: 3306),
            'user' => getenv('KD_TEST_DB_USER') ?: 'kd_test',
            'pass' => getenv('KD_TEST_DB_PASS') ?: 'kd_test_pw',
        ];
    }

    /** The suite's own throwaway database: KD_TEST_DB_NAME (must start kd_test), default kd_test_run. */
    public static function dbName(): string
    {
        $n = (string)(getenv('KD_TEST_DB_NAME') ?: 'kd_test_run');
        if (!preg_match('/^kd_test[a-z0-9_]*$/', $n)) {
            throw new \RuntimeException('KD_TEST_DB_NAME must look like kd_test_something');
        }
        return $n;
    }

    /**
     * Another throwaway database a test creates: KD_TEST_DB_PREFIX + $suffix. The prefix defaults to
     * "<KD_TEST_DB_NAME>_" when that is set (so two checkouts running at once never share one), else kd_test_.
     */
    public static function dbFor(string $suffix): string
    {
        $prefix = (string)(getenv('KD_TEST_DB_PREFIX') ?: (getenv('KD_TEST_DB_NAME') ? self::dbName() . '_' : 'kd_test_'));
        $n = $prefix . $suffix;
        if (!preg_match('/^kd_test[a-z0-9_]*$/', $n)) {
            throw new \RuntimeException('KD_TEST_DB_PREFIX must look like kd_test_something_');
        }
        return $n;
    }

    public static function setup(): void
    {
        self::$apiDir = dirname(__DIR__, 2);
        self::$tmp = sys_get_temp_dir() . '/kd-tests-' . getmypid();
        @mkdir(self::$tmp, 0700, true);
        self::$configDir = self::$tmp . '/config';
        self::$storageDir = self::$tmp . '/storage';
        @mkdir(self::$configDir, 0700, true);
        @mkdir(self::$storageDir . '/logs', 0700, true);
        putenv('KD_CONFIG_DIR=' . self::$configDir);
        putenv('KD_STORAGE_DIR=' . self::$storageDir);
        self::recreateDatabase(self::dbName());
    }

    public static function pdoServer(): \PDO
    {
        $d = self::db();
        return new \PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $d['host'], $d['port']), $d['user'], $d['pass'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    public static function recreateDatabase(string $name): void
    {
        $pdo = self::pdoServer();
        $pdo->exec("DROP DATABASE IF EXISTS `$name`");
        $pdo->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }

    public static function startServer(): void
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($sock, false);
        fclose($sock);
        self::$port = (int)substr((string)$name, strrpos((string)$name, ':') + 1);
        self::$base = 'http://127.0.0.1:' . self::$port;
        $env = [
            'KD_CONFIG_DIR' => self::$configDir,
            'KD_STORAGE_DIR' => self::$storageDir,
            'KD_INSTALL_ENV' => 'test',
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        ];
        $cmd = [PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:' . self::$port, self::$apiDir . '/dev/router.php'];
        self::$server = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', self::$tmp . '/server.log', 'a'], 2 => ['file', self::$tmp . '/server.log', 'a']], $pipes, self::$apiDir, $env);
        for ($i = 0; $i < 50; $i++) {
            usleep(100000);
            $c = @file_get_contents(self::$base . '/api/health');
            if ($c !== false) {
                return;
            }
        }
        throw new \RuntimeException('PHP built-in server did not start; see ' . self::$tmp . '/server.log');
    }

    public static function stop(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
        foreach (array_keys(self::$extra) as $name) {
            self::stopInstance($name);
        }
    }

    /** @var array<string,resource> second instances started by spawnInstance() */
    private static array $extra = [];

    /**
     * A second, separate instance: its own config dir, storage and server (the caller picks its database), e.g. to
     * run the installer another way without touching the suite's own install.
     * @return array{base:string, configDir:string, storageDir:string}
     */
    public static function spawnInstance(string $name): array
    {
        $root = self::$tmp . '/instance-' . $name;
        @mkdir($root . '/config', 0700, true);
        @mkdir($root . '/storage/logs', 0700, true);
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $addr = (string)stream_socket_get_name($sock, false);
        fclose($sock);
        $port = (int)substr($addr, strrpos($addr, ':') + 1);
        $base = 'http://127.0.0.1:' . $port;
        $env = [
            'KD_CONFIG_DIR' => $root . '/config',
            'KD_STORAGE_DIR' => $root . '/storage',
            'KD_INSTALL_ENV' => 'test',
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        ];
        $cmd = [PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:' . $port, self::$apiDir . '/dev/router.php'];
        self::$extra[$name] = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $root . '/server.log', 'a'], 2 => ['file', $root . '/server.log', 'a']], $pipes, self::$apiDir, $env);
        for ($i = 0; $i < 50; $i++) {
            usleep(100000);
            if (@file_get_contents($base . '/api/health') !== false) {
                return ['base' => $base, 'configDir' => $root . '/config', 'storageDir' => $root . '/storage'];
            }
        }
        throw new \RuntimeException("Second PHP server '$name' did not start; see $root/server.log");
    }

    public static function stopInstance(string $name): void
    {
        if (isset(self::$extra[$name])) {
            proc_terminate(self::$extra[$name]);
            proc_close(self::$extra[$name]);
            unset(self::$extra[$name]);
        }
    }

    public static function cleanup(): void
    {
        self::stop();
        if (getenv('KD_TEST_KEEP') !== '1') {
            self::rrmdir(self::$tmp);
        }
    }

    /** Move the virtual clock (the server sees it through X-KD-Test-Now). */
    public static function advance(string $modify): void
    {
        self::$now = (self::$now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify($modify);
    }

    public static function setNow(string $iso): void
    {
        self::$now = new \DateTimeImmutable($iso, new \DateTimeZone('UTC'));
    }

    public static function nowIso(): string
    {
        return (self::$now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
    }

    /** TOTP code for a base32 secret at the virtual time, offset in steps. */
    public static function totp(string $secret, int $stepOffset = 0): string
    {
        $t = (self::$now ?? new \DateTimeImmutable('now'))->getTimestamp();
        return \KD\Auth\Totp::code($secret, intdiv($t, 30) + $stepOffset);
    }

    /** Point the in-process app (Crypto, Audit, Db) at the installed config. */
    public static function bootInProcess(): void
    {
        \KD\Core\Config::reload();
        \KD\Core\Db::use(null);
        \KD\Core\Crypto::resetCache();
        \KD\Domain\Settings::reset();
        \KD\Auth\Permissions::reset();
    }

    private static function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}

final class Resp
{
    /** @param array<string,list<string>> $headers lower-cased */
    public function __construct(public int $status, public array $headers, public string $body)
    {
    }

    public function json(): array
    {
        $j = json_decode($this->body, true);
        return is_array($j) ? $j : [];
    }

    public function header(string $n): ?string
    {
        return $this->headers[strtolower($n)][0] ?? null;
    }

    public function code(): ?string
    {
        return $this->json()['code'] ?? null;
    }

    public function __toString(): string
    {
        return $this->status . ' ' . substr($this->body, 0, 400);
    }
}

/** A browser-ish client: cookies, CSRF header, Origin, virtual clock. */
final class Client
{
    /** @var array<string,string> */
    public array $cookies = [];
    public ?string $csrf = null;
    public ?string $origin = null;
    public bool $sendOrigin = true;
    public string $ip = '127.0.0.1';
    /** Only for the local Apache check against a self-signed certificate. */
    public bool $insecureTls = false;
    /** The TOTP secret this client signed in with: re-auth then sends a fresh code (B5, V36: a password is refused). */
    public ?string $totpSecret = null;

    public function __construct(public string $base = '')
    {
        $this->base = $base !== '' ? $base : Harness::$base;
        $this->origin = $this->base;
    }

    /** @param array<string,mixed>|string|null $body @param array<string,string> $headers */
    public function req(string $method, string $path, array|string|null $body = null, array $headers = []): Resp
    {
        $h = ['Accept' => 'application/json'];
        $unsafe = !in_array($method, ['GET', 'HEAD'], true);
        if ($unsafe && $this->sendOrigin && $this->origin !== null) {
            $h['Origin'] = $this->origin;
        }
        if ($unsafe && $this->csrf !== null) {
            $h['X-CSRF-Token'] = $this->csrf;
        }
        if (Harness::$now !== null) {
            $h['X-KD-Test-Now'] = Harness::nowIso();
        }
        $payload = null;
        if (is_array($body)) {
            $payload = json_encode($body);
            $h['Content-Type'] = 'application/json';
        } elseif (is_string($body)) {
            $payload = $body;
        }
        foreach ($headers as $k => $v) {
            if ($v === null) {
                unset($h[$k]);
            } else {
                $h[$k] = $v;
            }
        }
        if ($this->cookies !== []) {
            $h['Cookie'] = implode('; ', array_map(static fn($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies));
        }
        $ch = curl_init($this->base . $path);
        $respHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => array_map(static fn($k, $v) => "$k: $v", array_keys($h), $h),
            CURLOPT_HEADERFUNCTION => static function ($c, $line) use (&$respHeaders) {
                $p = strpos($line, ':');
                if ($p !== false) {
                    $respHeaders[strtolower(trim(substr($line, 0, $p)))][] = trim(substr($line, $p + 1));
                }
                return strlen($line);
            },
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }
        if ($this->insecureTls) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        }
        $out = curl_exec($ch);
        if ($out === false) {
            throw new \RuntimeException('HTTP failed: ' . curl_error($ch));
        }
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        foreach ($respHeaders['set-cookie'] ?? [] as $c) {
            $first = explode(';', $c)[0];
            [$name, $val] = array_map('trim', explode('=', $first, 2) + [1 => '']);
            $name = rawurldecode($name);
            if ($val === '' || preg_match('/max-age=0/i', $c)) {
                unset($this->cookies[$name]);
            } else {
                $this->cookies[$name] = $val;
            }
        }
        return new Resp($status, $respHeaders, (string)$out);
    }

    public function get(string $p, array $h = []): Resp
    {
        return $this->req('GET', $p, null, $h);
    }

    public function post(string $p, array|string|null $b = [], array $h = []): Resp
    {
        return $this->req('POST', $p, $b, $h);
    }

    /** Sign in with password (+ TOTP if the response asks for it). Returns the final response. */
    public function login(string $email, string $password, ?string $totpSecret = null): Resp
    {
        $r = $this->post('/api/auth/login', ['email' => $email, 'password' => $password]);
        if ($r->status !== 200) {
            return $r;
        }
        $this->csrf = $r->json()['csrf'] ?? null;
        if (($r->json()['state'] ?? '') === 'mfa_pending' && $totpSecret !== null) {
            Harness::advance('+31 seconds'); // a fresh step: replay protection refuses reused codes
            $r = $this->post('/api/auth/totp', ['code' => Harness::totp($totpSecret)]);
            if ($r->status === 200) {
                $this->csrf = $r->json()['csrf'] ?? null;
                $this->totpSecret = $totpSecret;
            }
        }
        return $r;
    }

    /**
     * Re-auth. Signed in with a code, the client sends a fresh code (a password alone is refused while the code is
     * on, V36), and the clock moves 31 s for a new step; otherwise the password.
     */
    public function reauth(string $password): Resp
    {
        if ($this->totpSecret !== null) {
            Harness::advance('+31 seconds');
            if (class_exists(Kit::class, false)) {
                Kit::sync();
            }
            return $this->post('/api/auth/reauth', ['code' => Harness::totp($this->totpSecret)]);
        }
        return $this->post('/api/auth/reauth', ['password' => $password]);
    }
}
