<?php
declare(strict_types=1);

namespace KD\Core;

/**
 * storage/logs/app-YYYY-MM-DD.log. Logs carry IDs, never patient values (§10.3):
 * pass ids and codes in $ctx, not names, numbers or text. Exception messages are
 * scrubbed of quoted literals and long digit runs before they are written, and every
 * string in $ctx goes through scrubSecrets() (Meta tokens, app secrets, appsecret_proof,
 * verify tokens; META_INTEGRATION §7.2), so a secret can't reach a log by mistake.
 */
final class Log
{
    /** @param array<string,scalar|null> $ctx */
    public static function write(string $level, string $event, array $ctx = []): void
    {
        $dir = Config::storageDir() . '/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        foreach ($ctx as $k => $v) {
            if (is_string($v)) {
                $ctx[$k] = self::scrubSecrets($v);
            }
        }
        $line = Json::encode(['at' => Clock::isoOf(Clock::now()), 'level' => $level, 'event' => self::scrubSecrets($event)] + $ctx) . "\n";
        @file_put_contents($dir . '/app-' . gmdate('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
    }

    public static function exception(\Throwable $e, ?string $requestId = null): void
    {
        self::write('error', 'exception', [
            'request_id' => $requestId,
            'class' => get_class($e),
            'code' => (string)$e->getCode(),
            'where' => basename($e->getFile()) . ':' . $e->getLine(),
            'message' => self::scrub($e->getMessage()),
        ]);
    }

    /** The token patterns of META_INTEGRATION §7.2: query secrets, Bearer values, Meta tokens, app secrets and app tokens. */
    public static function scrubSecrets(string $m): string
    {
        $m = preg_replace('/(access_token|input_token|client_secret|code|revoke_token|fb_exchange_token|appsecret_proof|hub[._]verify_token)=[^&\s]+/i', '$1=?', $m) ?? '';
        $m = preg_replace('/Bearer\s+\S+/i', 'Bearer ?', $m) ?? '';
        $m = preg_replace('/\bEAA[A-Za-z0-9]+/', 'EAA?', $m) ?? '';
        $m = preg_replace('/\d+\|[0-9a-f]{32}/i', '?|?', $m) ?? '';
        $m = preg_replace('/\b[0-9a-f]{32}\b/i', '?', $m) ?? '';
        return $m;
    }

    public static function scrub(string $m): string
    {
        $m = self::scrubSecrets($m);
        $m = preg_replace("/'[^']*'/", "'?'", $m) ?? '';
        $m = preg_replace('/"[^"]*"/', '"?"', $m) ?? '';
        $m = preg_replace('/\d{4,}/', '#', $m) ?? '';
        $m = preg_replace('/[^\s@]+@[^\s@]+/', '?@?', $m) ?? '';
        return mb_substr($m, 0, 300);
    }
}
