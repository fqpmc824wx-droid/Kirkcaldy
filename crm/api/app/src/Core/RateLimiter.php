<?php
declare(strict_types=1);

namespace KD\Core;

/** Fixed-window counters in the rate_limit table. */
final class RateLimiter
{
    /**
     * Count one hit ($weight hits) against $key in a window of $windowSeconds. Returns
     * [allowed, hits, retryAfterSeconds].
     *
     * @return array{0:bool,1:int,2:int}
     */
    public static function hit(string $key, int $limit, int $windowSeconds, int $weight = 1): array
    {
        $weight = max(1, $weight);
        $now = Clock::now();
        $ts = $now->getTimestamp();
        $start = $ts - ($ts % $windowSeconds);
        $windowStart = gmdate('Y-m-d H:i:s', $start);
        $k = substr($key, 0, 190);
        Db::exec(
            'INSERT INTO rate_limit (rl_key, window_start, hits) VALUES (:k, :w, :n)
             ON DUPLICATE KEY UPDATE hits = hits + :n2',
            ['k' => $k, 'w' => $windowStart, 'n' => $weight, 'n2' => $weight]
        );
        $hits = (int)Db::val('SELECT hits FROM rate_limit WHERE rl_key = :k AND window_start = :w', ['k' => $k, 'w' => $windowStart]);
        return [$hits <= $limit, $hits, $start + $windowSeconds - $ts];
    }

    public static function purge(): int
    {
        return Db::exec('DELETE FROM rate_limit WHERE window_start < :t', ['t' => gmdate('Y-m-d H:i:s', Clock::now()->getTimestamp() - 86400)]);
    }
}
