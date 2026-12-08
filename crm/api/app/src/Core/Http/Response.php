<?php
declare(strict_types=1);

namespace KD\Core\Http;

use KD\Core\Json;

final class Response
{
    /** @var array<string,string> */
    public array $headers = [];
    /** @var list<string> raw Set-Cookie values */
    public array $cookies = [];

    public function __construct(public int $status = 200, public string $body = '', array $headers = [])
    {
        foreach ($headers as $k => $v) {
            $this->headers[$k] = $v;
        }
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self($status, Json::encode($data), ['Content-Type' => 'application/json; charset=utf-8']);
    }

    /** RFC 9457 problem+json. Shape documented in CONTRACT.md §3. */
    public static function problem(int $status, string $code, string $detail = '', array $extra = []): self
    {
        $body = [
            'type' => 'https://team.kirkcaldydental.co.uk/problems/' . $code,
            'title' => Problems::title($code, $status),
            'status' => $status,
            'code' => $code,
            'detail' => $detail !== '' ? $detail : Problems::title($code, $status),
        ] + $extra;
        return new self($status, Json::encode($body), ['Content-Type' => 'application/problem+json; charset=utf-8']);
    }

    public static function empty(int $status = 204): self
    {
        return new self($status, '');
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($status, $html, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public function header(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    /** @param array{expires?:int, maxAge?:int, path?:string, secure?:bool, httpOnly?:bool, sameSite?:string} $o */
    public function cookie(string $name, string $value, array $o = []): self
    {
        $parts = [rawurlencode($name) . '=' . rawurlencode($value)];
        $parts[] = 'Path=' . ($o['path'] ?? '/');
        if (isset($o['maxAge'])) {
            $parts[] = 'Max-Age=' . $o['maxAge'];
            $parts[] = 'Expires=' . gmdate('D, d M Y H:i:s \G\M\T', time() + $o['maxAge']);
        }
        if ($o['secure'] ?? true) {
            $parts[] = 'Secure';
        }
        if ($o['httpOnly'] ?? true) {
            $parts[] = 'HttpOnly';
        }
        $parts[] = 'SameSite=' . ($o['sameSite'] ?? 'Strict');
        $this->cookies[] = implode('; ', $parts);
        return $this;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            header_remove('X-Powered-By');
            foreach ($this->headers as $k => $v) {
                header($k . ': ' . $v);
            }
            foreach ($this->cookies as $c) {
                header('Set-Cookie: ' . $c, false);
            }
        }
        if ($this->status !== 204 && $this->status !== 304) {
            echo $this->body;
        }
    }
}
