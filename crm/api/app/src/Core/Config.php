<?php
declare(strict_types=1);

namespace KD\Core;

/**
 * Configuration loader.
 *
 * Secrets live in config/secret.php (outside public_html, chmod 600), written by
 * the web installer. Nothing secret is ever committed: the repo ships only
 * config/secret.example.php.
 *
 * Paths can be overridden with environment variables (used by tests and the
 * local dev server only): KD_CONFIG_DIR, KD_STORAGE_DIR. Production ignores them (V46): they are honoured only
 * from the command line or the local php -S server, and never once the real config/secret.php next to app/ says
 * env 'production' (someone able to set a web server variable must not be able to point Lead Desk at other keys).
 */
final class Config
{
    /** @var array<string,mixed> */
    private static array $data = [];
    private static bool $hasSecret = false;
    private static string $configDir = '';
    private static string $storageDir = '';

    /** Non-secret defaults. secret.php may override any of these. */
    private const DEFAULTS = [
        'env' => 'production',            // production | dev | test
        'app_url' => null,                // e.g. https://team.kirkcaldydental.co.uk (Origin check)
        'session' => [
            'cookie' => '__Host-kd',
            'idle_minutes' => 30,
            'absolute_hours' => 12,
            'mfa_pending_minutes' => 5,
            'reauth_minutes' => 5,
            'device_max' => 5,            // live no-password device sessions per person (CONTRACT §2.2)
        ],
        'login' => [
            'max_failures' => 5,          // per account (email) per window
            'window_minutes' => 15,
            'lock_minutes' => 15,
            'ip_max' => 20,               // per IP per window
        ],
        'api' => [
            'rate_limit' => 600,          // per token per window (§8.2)
            'rate_window_minutes' => 10,
            // Sign-ups one token may send in a day (red-team R7): upsert, import (not a dry run) and intake count each
            // sign-up sent. Over it: 429 and one owner bulk_access flag a day. The website form's intake token is the
            // least trusted place a token lives, so it has its own, tighter budget.
            'creates_per_day' => 1500,
            'intake_creates_per_day' => 150,
            'require_https' => true,
        ],
        'texts' => [
            'per_hour' => 20,             // staff texts queued per staff member per clock hour (L6, CONTRACT §9.22)
        ],
        'invite_hours' => 24,
        // The direct Meta link (META_INTEGRATION.md §2.3, CONTRACT §17). Existing installs have no `meta` block in
        // secret.php, so these defaults must be safe: nothing is sent, and production only ever talks to Graph v27.0.
        'meta' => [
            'graph_version' => 'v27.0',
            'send_live' => false,         // hard kill switch for every message send (Phase B); only hPanel can flip it
            'transport' => 'curl',        // off production the client uses the fake (or a loopback fake server) whatever this says
            'graph_base' => null,         // dev/test only, a loopback fake Graph server, e.g. http://127.0.0.1:8090
            'signup_lock_wait' => 10,     // seconds Signups::withLock waits for the sign-up lock
        ],
        // Test-only: honour the X-KD-Test-Now header. Refused unless env is dev/test.
        'allow_time_travel' => false,
        // Installer: only accept a local database host unless explicitly allowed.
        'install_allow_remote_db' => false,
    ];

    public static function boot(): void
    {
        $overrides = self::overridesAllowed();
        self::$configDir = rtrim((string)(($overrides ? getenv('KD_CONFIG_DIR') : false) ?: KD_ROOT_DIR . '/config'), '/');
        self::$storageDir = rtrim((string)(($overrides ? getenv('KD_STORAGE_DIR') : false) ?: KD_ROOT_DIR . '/storage'), '/');
        self::reload();
    }

    /** KD_CONFIG_DIR / KD_STORAGE_DIR: only for the CLI and php -S, and never over a production install (V46). */
    public static function overridesAllowed(): bool
    {
        if (!self::overridesAllowedFor(PHP_SAPI, false, null)) {
            return false; // the web server: never, and without reading secret.php twice
        }
        $real = KD_ROOT_DIR . '/config/secret.php';
        return self::overridesAllowedFor(PHP_SAPI, is_file($real), is_file($real) ? @include $real : null);
    }

    /** The rule itself (tested): which SAPI, and whether a real secret.php sits next to app/ and what it says. */
    public static function overridesAllowedFor(string $sapi, bool $realExists, mixed $realSecret): bool
    {
        if (!in_array($sapi, ['cli', 'cli-server', 'phpdbg'], true)) {
            return false;
        }
        if ($realExists && (!is_array($realSecret) || ($realSecret['env'] ?? 'production') === 'production')) {
            return false;
        }
        return true;
    }

    public static function reload(): void
    {
        $data = self::DEFAULTS;
        self::$hasSecret = false;
        $file = self::secretPath();
        if (is_file($file)) {
            $secret = require $file;
            if (is_array($secret)) {
                $data = self::merge($data, $secret);
                self::$hasSecret = isset($secret['keys']['enc'], $secret['keys']['hmac'], $secret['db']);
            }
        }
        self::$data = $data;
    }

    public static function secretPath(): string
    {
        return self::$configDir . '/secret.php';
    }

    public static function configDir(): string
    {
        return self::$configDir;
    }

    public static function storageDir(): string
    {
        return self::$storageDir;
    }

    /** True once the installer has written secret.php with keys and DB settings. */
    public static function hasSecret(): bool
    {
        return self::$hasSecret;
    }

    public static function get(string $path, mixed $default = null): mixed
    {
        $node = self::$data;
        foreach (explode('.', $path) as $part) {
            if (!is_array($node) || !array_key_exists($part, $node)) {
                return $default;
            }
            $node = $node[$part];
        }
        return $node;
    }

    /** Test helper: override a value in memory only. */
    public static function set(string $path, mixed $value): void
    {
        $parts = explode('.', $path);
        $ref = &self::$data;
        foreach ($parts as $p) {
            if (!isset($ref[$p]) || !is_array($ref[$p])) {
                $ref[$p] = $ref[$p] ?? [];
            }
            $ref = &$ref[$p];
        }
        $ref = $value;
    }

    public static function env(): string
    {
        return (string)self::get('env', 'production');
    }

    public static function isProduction(): bool
    {
        return self::env() === 'production';
    }

    /** Raw 32-byte key from config (stored as "base64:..."). */
    public static function key(string $name): string
    {
        $v = self::get('keys.' . $name);
        if (!is_string($v) || $v === '') {
            throw new \RuntimeException("Missing key: $name");
        }
        $raw = str_starts_with($v, 'base64:') ? base64_decode(substr($v, 7), true) : false;
        if ($raw === false || strlen($raw) !== 32) {
            throw new \RuntimeException("Key $name must be base64:<32 bytes>");
        }
        return $raw;
    }

    /** @param array<string,mixed> $a @param array<string,mixed> $b @return array<string,mixed> */
    private static function merge(array $a, array $b): array
    {
        foreach ($b as $k => $v) {
            if (is_array($v) && isset($a[$k]) && is_array($a[$k]) && !array_is_list($v)) {
                $a[$k] = self::merge($a[$k], $v);
            } else {
                $a[$k] = $v;
            }
        }
        return $a;
    }
}
