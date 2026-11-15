<?php
declare(strict_types=1);

namespace KD\Core;

/**
 * storage/logs/app-YYYY-MM-DD.log. Logs carry IDs, never patient values (§10.3):
 * pass ids and codes in $ctx, not names, numbers or text. Exception messages are
 * scrubbed of quoted literals and long digit runs before they are written.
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
        $line = Json::encode(['at' => Clock::isoOf(Clock::now()), 'level' => $level, 'event' => $event] + $ctx) . "\n";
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

    public static function scrub(string $m): string
    {
        $m = preg_replace("/'[^']*'/", "'?'", $m) ?? '';
        $m = preg_replace('/"[^"]*"/', '"?"', $m) ?? '';
        $m = preg_replace('/\d{4,}/', '#', $m) ?? '';
        $m = preg_replace('/[^\s@]+@[^\s@]+/', '?@?', $m) ?? '';
        return mb_substr($m, 0, 300);
    }
}
