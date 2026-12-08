<?php
declare(strict_types=1);

namespace KD\Core\Http;

final class Request
{
    public const MAX_BODY = 1048576; // 1 MiB (import batches go in pages of 100)
    /** WhatsApp payloads can be 3 MB (META_INTEGRATION §3.1.4): only the WhatsApp webhook may read this much (Phase B, not routed yet). */
    public const MAX_BODY_WEBHOOK = 4194304;
    /** The body of a webhook POST whose Content-Type or X-Hub-Signature-256 header was wrong: never read (§3.1.2 step 1). */
    public const UNREAD = "\0unread";
    /** The webhook paths (literal; any other path under /api/meta/webhook/ is a 404). */
    public const WEBHOOK_PATHS = ['/api/meta/webhook'];

    /** @var array<string,string> route params */
    public array $params = [];
    public string $requestId;
    private mixed $jsonCache = null;
    private bool $jsonParsed = false;

    /**
     * @param array<string,mixed> $query
     * @param array<string,string> $headers lower-cased names
     * @param array<string,string> $cookies
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        private readonly array $headers,
        public readonly string $body,
        public readonly array $cookies,
        public readonly string $ip,
        public readonly bool $https,
    ) {
        $this->requestId = bin2hex(random_bytes(6));
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = (string)$v;
            }
        }
        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $k => $n) {
            if (isset($_SERVER[$k])) {
                $headers[$n] = (string)$_SERVER[$k];
            }
        }
        // LiteSpeed/Apache may strip Authorization; .htaccess copies it to these.
        if (!isset($headers['authorization'])) {
            $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? $_SERVER['HTTP_X_KD_AUTHORIZATION'] ?? null;
            if (is_string($auth) && $auth !== '') {
                $headers['authorization'] = $auth;
            }
        }
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) ? rawurldecode($path) : '/';
        if (strlen($path) > 1) {
            $path = rtrim($path, '/');
        }
        $body = '';
        $len = (int)($headers['content-length'] ?? 0);
        $cap = self::capFor($path);
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method === 'POST' && in_array($path, self::WEBHOOK_PATHS, true) && !self::webhookHeadersOk($headers)) {
            $body = self::UNREAD; // checked before reading anything (Meta webhook, §3.1.2 step 1)
        } elseif ($len > $cap) {
            $body = "\0too_large";
        } else {
            $body = (string)file_get_contents('php://input', false, null, 0, $cap + 1);
        }
        $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
        return new self(
            strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            $path,
            $_GET,
            $headers,
            $body,
            array_filter($_COOKIE, 'is_string'),
            (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'),
            $https,
        );
    }

    /** The body cap for a path: 1 MiB everywhere, including the Page/Instagram webhook (§3.1.4). */
    public static function capFor(string $path): int
    {
        return self::MAX_BODY;
    }

    /**
     * A Meta webhook POST must say Content-Type: application/json and carry X-Hub-Signature-256: sha256=<64 hex>
     * before its body is read (the legacy sha1 X-Hub-Signature header is ignored).
     * @param array<string,string> $headers lower-cased names
     */
    public static function webhookHeadersOk(array $headers): bool
    {
        $ct = strtolower(trim(explode(';', (string)($headers['content-type'] ?? ''))[0]));
        return $ct === 'application/json' && preg_match('/^sha256=[0-9a-f]{64}$/i', (string)($headers['x-hub-signature-256'] ?? '')) === 1;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function isSafeMethod(): bool
    {
        return in_array($this->method, ['GET', 'HEAD', 'OPTIONS'], true);
    }

    public function param(string $name): string
    {
        return $this->params[$name] ?? '';
    }

    public function userAgent(): string
    {
        return mb_substr((string)$this->header('user-agent'), 0, 255);
    }

    /** Parsed JSON body (object). Empty body -> []. */
    public function json(): array
    {
        if ($this->jsonParsed) {
            return $this->jsonCache;
        }
        $this->jsonParsed = true;
        if ($this->body === "\0too_large" || strlen($this->body) > self::MAX_BODY) {
            throw new HttpError(413, 'too_large', 'That request is too big.');
        }
        if (trim($this->body) === '') {
            return $this->jsonCache = [];
        }
        $ct = strtolower((string)$this->header('content-type'));
        if (!str_starts_with($ct, 'application/json')) {
            throw new HttpError(415, 'unsupported_media_type', 'Send JSON (Content-Type: application/json).');
        }
        try {
            $data = json_decode($this->body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpError(400, 'invalid_json', 'The request body is not valid JSON.');
        }
        if (!is_array($data)) {
            throw new HttpError(400, 'invalid_json', 'The request body must be a JSON object or array.');
        }
        return $this->jsonCache = $data;
    }

    /** Typed accessors for JSON fields. Missing required -> 400 validation_failed. */
    public function str(string $key, bool $required = true, int $max = 1000): ?string
    {
        $v = $this->json()[$key] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                throw HttpError::validation([$key => 'Required.']);
            }
            return null;
        }
        if (!is_string($v)) {
            throw HttpError::validation([$key => 'Must be text.']);
        }
        if (mb_strlen($v) > $max) {
            throw HttpError::validation([$key => "At most $max characters."]);
        }
        return $v;
    }

    public function int(string $key, bool $required = true): ?int
    {
        $v = $this->json()[$key] ?? null;
        if ($v === null) {
            if ($required) {
                throw HttpError::validation([$key => 'Required.']);
            }
            return null;
        }
        if (!is_int($v)) {
            throw HttpError::validation([$key => 'Must be a whole number.']);
        }
        return $v;
    }

    public function bool(string $key, ?bool $default = null): ?bool
    {
        $v = $this->json()[$key] ?? null;
        if ($v === null) {
            if ($default === null) {
                throw HttpError::validation([$key => 'Required.']);
            }
            return $default;
        }
        if (!is_bool($v)) {
            throw HttpError::validation([$key => 'Must be true or false.']);
        }
        return $v;
    }
}
