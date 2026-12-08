<?php
declare(strict_types=1);

namespace KD\Meta\Transport;

/**
 * The only file in the app that may open a network connection (test_00_lint). HTTPS with peer and host
 * verification, no redirects, no verbose output, responses capped at 5 MB (META_INTEGRATION §7.4).
 * Plain http is allowed only to a loopback fake Graph server, and only off production (KD\Meta\Graph decides).
 */
final class CurlTransport implements Transport
{
    public const MAX_RESPONSE = 5242880;

    public function __construct(private readonly bool $allowLoopbackHttp = false)
    {
    }

    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): array
    {
        if (!function_exists('curl_init')) {
            throw new TransportError('offline');
        }
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        $loopback = in_array($host, ['127.0.0.1', 'localhost', '::1', '[::1]'], true);
        if ($scheme !== 'https' && !($this->allowLoopbackHttp && $loopback && $scheme === 'http')) {
            throw new TransportError('protocol');
        }
        $ch = curl_init($url);
        $respHeaders = [];
        $buf = '';
        $tooBig = false;
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HTTPHEADER => array_map(static fn($k, $v) => "$k: $v", array_keys($headers), $headers),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => $loopback && $this->allowLoopbackHttp ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_VERBOSE => false,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeoutSeconds),
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_NOPROXY => '127.0.0.1,localhost,::1',
            CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$respHeaders): int {
                $p = strpos($line, ':');
                if ($p !== false) {
                    $respHeaders[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$buf, &$tooBig): int {
                if (strlen($buf) + strlen($chunk) > self::MAX_RESPONSE) {
                    $tooBig = true;
                    return 0; // abort the transfer
                }
                $buf .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $sentBytes = (int)curl_getinfo($ch, CURLINFO_REQUEST_SIZE);
        curl_close($ch);
        if ($tooBig) {
            throw new TransportError('too_large', true);
        }
        if ($ok === false || $errno !== 0) {
            $kind = match ($errno) {
                CURLE_OPERATION_TIMEDOUT => 'timeout',
                CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT => 'connect',
                default => 'network',
            };
            throw new TransportError($kind, $sentBytes > 0 && $kind === 'timeout');
        }
        return ['status' => $status, 'headers' => $respHeaders, 'body' => $buf];
    }
}
