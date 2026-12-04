<?php
declare(strict_types=1);

namespace KD\Meta;

use KD\Core\Config;
use KD\Core\Json;
use KD\Core\Log;
use KD\Meta\Transport\CurlTransport;
use KD\Meta\Transport\FakeTransport;
use KD\Meta\Transport\Transport;
use KD\Meta\Transport\TransportError;

/**
 * The Graph API client (META_INTEGRATION §7.4). The only class that builds Graph URLs (test_00_lint):
 * - the version comes from config (v27.0), never left unversioned;
 * - it never follows a URL Meta hands back (`paging.next`): next pages are rebuilt from cursors by callers;
 * - every call carries the token in the Authorization header and an appsecret_proof, except the app token
 *   (`{app_id}|{app_secret}`, header only, built at call time, never stored) and the Conversions API token,
 *   which Events Manager makes for Meta's own Conversions API app, so our app secret can't prove it;
 * - errors are built from error.code / error_subcode / fbtrace_id only; a URL is never logged, only the
 *   path pattern ("GET /{form}/leads");
 * - GETs are retried at most twice on 5xx or a network error; POSTs never (there is no idempotency key at Meta);
 * - every POST passes SendGuard first. Off production nothing leaves the server: the transport is the fake
 *   (or a loopback fake Graph server in dev/test) and the guard refuses anything else.
 */
final class Graph
{
    private const PROD_BASE = 'https://graph.facebook.com';
    private static ?Transport $override = null;

    /** Tests: use this transport (e.g. a FakeTransport over the fake server's route table). Null restores the default. */
    public static function useTransport(?Transport $t): void
    {
        self::$override = $t;
    }

    public static function version(): string
    {
        $v = (string)Config::get('meta.graph_version', 'v27.0');
        return preg_match('/^v\d{2}\.\d$/', $v) ? $v : 'v27.0';
    }

    /** The loopback fake Graph server, honoured only in dev/test (e.g. http://127.0.0.1:8090). */
    public static function fakeBase(): ?string
    {
        if (Config::isProduction()) {
            return null;
        }
        $b = Config::get('meta.graph_base');
        if (!is_string($b) || $b === '') {
            return null;
        }
        $host = strtolower((string)parse_url($b, PHP_URL_HOST));
        $scheme = strtolower((string)parse_url($b, PHP_URL_SCHEME));
        return in_array($host, ['127.0.0.1', 'localhost', '::1'], true) && in_array($scheme, ['http', 'https'], true) ? rtrim($b, '/') : null;
    }

    public static function base(): string
    {
        return self::fakeBase() ?? self::PROD_BASE;
    }

    /** True when calls stay on this server (the in-process fake, or a loopback fake Graph server). */
    public static function isLocal(): bool
    {
        return self::$override instanceof FakeTransport || self::fakeBase() !== null || !self::realAllowed();
    }

    /** Real Graph is reached only from production, or from a dev instance with its own test app (meta.dev_real_graph). */
    private static function realAllowed(): bool
    {
        return Config::isProduction() || (Config::env() === 'dev' && Config::get('meta.dev_real_graph') === true);
    }

    public static function transport(): Transport
    {
        if (self::$override !== null) {
            return self::$override;
        }
        if (Config::isProduction()) {
            return new CurlTransport(false);
        }
        if (self::fakeBase() !== null) {
            return new CurlTransport(true);
        }
        return self::realAllowed() ? new CurlTransport(false) : new FakeTransport(null);
    }

    /**
     * GET a Graph path.
     * @param string $pattern e.g. "/{page}/leadgen_forms" (each {name} filled from $vars, ids only)
     * @param array<string,string> $vars
     * @param array<string,scalar> $query
     * @param string $auth system | page | app | capi | none (none: the "Require app secret" check, see health)
     * @param array{timeout?:int, proof?:bool} $o
     * @return array{data:array<string,mixed>, headers:array<string,string>}
     */
    public static function get(string $pattern, array $vars, array $query, string $auth, array $o = []): array
    {
        $tries = 0;
        while (true) {
            $tries++;
            try {
                return self::call('GET', $pattern, $vars, $query, null, $auth, $o);
            } catch (TransportError $e) {
                if ($tries > 2 || $e->kind === 'timeout' || $e->kind === 'offline' || $e->kind === 'protocol') {
                    throw $e;
                }
            } catch (GraphError $e) {
                if ($tries > 2 || $e->httpStatus < 500) {
                    throw $e;
                }
            }
            usleep(100000 * $tries);
        }
    }

    /**
     * POST to Graph. Never retried. $purpose: config (subscribed_apps) | capi (Conversions API events) | message.
     * @param array<string,mixed>|null $json body (sent as application/json)
     * @return array{data:array<string,mixed>, headers:array<string,string>}
     */
    public static function post(string $pattern, array $vars, array $query, ?array $json, string $auth, string $purpose): array
    {
        SendGuard::check($purpose, $pattern);
        return self::call('POST', $pattern, $vars, $query, $json, $auth, []);
    }

    /** @return array{data:array<string,mixed>, headers:array<string,string>} */
    private static function call(string $method, string $pattern, array $vars, array $query, ?array $json, string $auth, array $o): array
    {
        $path = preg_replace_callback('/\{([a-z_]+)\}/', static function ($m) use ($vars): string {
            $v = (string)($vars[$m[1]] ?? '');
            if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $v)) {
                throw new \InvalidArgumentException('graph: bad path value for ' . $m[1]);
            }
            return $v;
        }, $pattern);
        if (!is_string($path) || !str_starts_with($path, '/')) {
            throw new \InvalidArgumentException('graph: bad path');
        }
        [$token, $proof] = self::token($auth);
        if ($proof !== null && ($o['proof'] ?? true)) {
            $query['appsecret_proof'] = $proof;
        }
        $url = self::base() . '/' . self::version() . $path . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        $headers = ['Accept' => 'application/json', 'User-Agent' => 'LeadDesk/1.0'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        $body = null;
        if ($json !== null) {
            $headers['Content-Type'] = 'application/json';
            $body = Json::encode($json);
        }
        $t0 = microtime(true);
        try {
            $res = self::transport()->send($method, $url, $headers, $body, (int)($o['timeout'] ?? 10));
        } catch (TransportError $e) {
            Log::write('warn', 'graph_call', ['method' => $method, 'path' => $pattern, 'error' => $e->kind, 'ms' => (int)((microtime(true) - $t0) * 1000)]);
            throw $e;
        }
        try {
            $data = $res['body'] === '' ? [] : json_decode($res['body'], true, 64, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = null;
        }
        if (!is_array($data)) {
            $data = [];
        }
        if ($res['status'] >= 400 || isset($data['error'])) {
            $err = is_array($data['error'] ?? null) ? $data['error'] : [];
            $ge = new GraphError(
                (int)($err['code'] ?? 0),
                isset($err['error_subcode']) ? (int)$err['error_subcode'] : null,
                $res['status'] >= 400 ? $res['status'] : 400,
                is_string($err['fbtrace_id'] ?? null) ? mb_substr($err['fbtrace_id'], 0, 40) : null,
                self::userText($err),
            );
            Log::write('warn', 'graph_call', ['method' => $method, 'path' => $pattern, 'status' => $res['status'], 'error' => $ge->code(), 'fbtrace' => $ge->fbtrace]);
            throw $ge;
        }
        return ['data' => $data, 'headers' => $res['headers']];
    }

    /** Meta's own explanation, plain text, at most 300 characters (never logged: see GraphError). */
    private static function userText(array $err): ?string
    {
        $parts = [];
        foreach (['error_user_title', 'error_user_msg', 'message'] as $k) {
            $v = $err[$k] ?? null;
            if (is_string($v) && trim($v) !== '' && !in_array(trim($v), $parts, true)) {
                $parts[] = trim($v);
            }
        }
        if ($parts === []) {
            return null;
        }
        $t = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', implode(' – ', $parts)) ?? '';
        return mb_substr($t, 0, 300);
    }

    /** @return array{0:?string, 1:?string} [token, appsecret_proof] */
    private static function token(string $auth): array
    {
        switch ($auth) {
            case 'none':
                return [null, null];
            case 'app':
                $appId = Assets::appId();
                $secret = Secrets::get('app_secret');
                if ($appId === null || $secret === null) {
                    throw new MetaNotReady('app');
                }
                return [$appId . '|' . $secret, null];
            case 'capi':
                $t = Secrets::get('capi_token');
                if ($t === null) {
                    throw new MetaNotReady('capi_token');
                }
                return [$t, null];
            case 'system':
            case 'page':
            case 'page_noproof':
                $key = $auth === 'system' ? 'system_user_token' : 'page_token';
                $t = Secrets::get($key);
                $secret = Secrets::get('app_secret');
                if ($t === null || $secret === null) {
                    throw new MetaNotReady($key);
                }
                return [$t, $auth === 'page_noproof' ? null : hash_hmac('sha256', $t, $secret)];
            default:
                throw new \InvalidArgumentException('graph: unknown auth');
        }
    }

    /**
     * X-Business-Use-Case-Usage (§4.1 step 3): the highest call_count / total_time / total_cputime percentage
     * and the minutes until access is regained.
     * @param array<string,string> $headers
     * @return array{pct:int, regain_minutes:int}
     */
    public static function usage(array $headers): array
    {
        $raw = $headers['x-business-use-case-usage'] ?? null;
        $pct = 0;
        $regain = 0;
        $j = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($j)) {
            foreach ($j as $rows) {
                foreach ((array)$rows as $r) {
                    if (!is_array($r)) {
                        continue;
                    }
                    $pct = max($pct, (int)($r['call_count'] ?? 0), (int)($r['total_time'] ?? 0), (int)($r['total_cputime'] ?? 0));
                    $regain = max($regain, (int)($r['estimated_time_to_regain_access'] ?? 0));
                }
            }
        }
        return ['pct' => $pct, 'regain_minutes' => $regain];
    }
}
