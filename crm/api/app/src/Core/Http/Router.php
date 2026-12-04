<?php
declare(strict_types=1);

namespace KD\Core\Http;

/**
 * Minimal router. Patterns use {name} for one path segment.
 *
 * Route options (all optional):
 *   auth       'session' (default) | 'public' | 'token'
 *   states     session states allowed (default ['active']); see SessionManager
 *   idle_ok    bool: allowed while the session is idle-locked (unlock, logout, me)
 *   perm       permission key from role_permission (session routes)
 *   scope      API token scope (token routes), e.g. 'outbox:run'
 *   reauth     bool: needs a password/code re-check in the last 5 minutes (§10.2); a device (link) session gets
 *              403 ask_owner instead (SessionManager::requireReauth)
 *   password_session  bool: refused with 403 ask_owner for a device (link) session (there is no password)
 *   csrf       bool: default true for unsafe methods on session routes
 *   origin     bool: default true for unsafe methods on session and public routes
 *   idem       bool: token writes require an Idempotency-Key header (default true for unsafe token routes)
 *   reads      bool: counts against the staff member's bulk-read limits (KD\Auth\ReadGuard, B8): People, the board,
 *              search, a person's page, Show, Hidden right now
 *   todo       string: marks a stub (handler returns 501 until the domain engineer fills it in)
 */
final class Router
{
    /** @var list<array{method:string, pattern:string, regex:string, handler:callable|array, opts:array<string,mixed>}> */
    private array $routes = [];

    /** @param callable|array{0:class-string,1:string} $handler */
    public function add(string $method, string $pattern, callable|array $handler, array $opts = []): void
    {
        $regex = '#^' . preg_replace_callback(
            '/\\\\\{([a-z_]+)\\\\\}/',
            static fn($m) => '(?P<' . $m[1] . '>[^/]+)',
            preg_quote($pattern, '#')
        ) . '$#';
        $this->routes[] = ['method' => strtoupper($method), 'pattern' => $pattern, 'regex' => $regex, 'handler' => $handler, 'opts' => $opts];
    }

    public function get(string $p, callable|array $h, array $o = []): void
    {
        $this->add('GET', $p, $h, $o);
    }

    public function post(string $p, callable|array $h, array $o = []): void
    {
        $this->add('POST', $p, $h, $o);
    }

    public function put(string $p, callable|array $h, array $o = []): void
    {
        $this->add('PUT', $p, $h, $o);
    }

    public function patch(string $p, callable|array $h, array $o = []): void
    {
        $this->add('PATCH', $p, $h, $o);
    }

    public function delete(string $p, callable|array $h, array $o = []): void
    {
        $this->add('DELETE', $p, $h, $o);
    }

    /** @return array{route:array<string,mixed>, params:array<string,string>} */
    public function match(string $method, string $path): array
    {
        $allowed = [];
        foreach ($this->routes as $r) {
            if (preg_match($r['regex'], $path, $m)) {
                if ($r['method'] === $method || ($method === 'HEAD' && $r['method'] === 'GET')) {
                    $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
                    return ['route' => $r, 'params' => array_map('strval', $params)];
                }
                $allowed[] = $r['method'];
            }
        }
        if ($allowed !== []) {
            throw new HttpError(405, 'method_not_allowed', 'Method not allowed.', [], ['Allow' => implode(', ', array_unique($allowed))]);
        }
        throw HttpError::notFound();
    }

    /** @return list<array{method:string, pattern:string, opts:array<string,mixed>}> */
    public function all(): array
    {
        return array_map(static fn($r) => ['method' => $r['method'], 'pattern' => $r['pattern'], 'opts' => $r['opts']], $this->routes);
    }
}
