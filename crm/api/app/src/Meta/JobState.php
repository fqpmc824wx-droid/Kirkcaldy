<?php
declare(strict_types=1);

namespace KD\Meta;

use DateTimeImmutable;
use KD\Core\Clock;
use KD\Core\Db;

/**
 * Job timers and last-seen values (`meta_job`), written by cron with plain upserts: never Settings::put, which
 * audits every write. last_result holds counts, codes or a hash, never personal data or secrets.
 */
final class JobState
{
    /** @return array{next_at:?DateTimeImmutable, last_at:?DateTimeImmutable, last_result:?string} */
    public static function get(string $key): array
    {
        $r = Db::one('SELECT next_at, last_at, last_result FROM meta_job WHERE job_key = :k', ['k' => $key]);
        return [
            'next_at' => Clock::fromDb($r['next_at'] ?? null),
            'last_at' => Clock::fromDb($r['last_at'] ?? null),
            'last_result' => $r['last_result'] ?? null,
        ];
    }

    public static function due(string $key, ?DateTimeImmutable $now = null): bool
    {
        $n = self::get($key)['next_at'];
        return $n === null || $n <= ($now ?? Clock::now());
    }

    /** @param array{next_at?:?DateTimeImmutable, last_at?:?DateTimeImmutable, last_result?:?string} $v */
    public static function set(string $key, array $v): void
    {
        $cols = [];
        $p = ['k' => $key];
        foreach (['next_at', 'last_at'] as $c) {
            if (array_key_exists($c, $v)) {
                $cols[] = $c;
                $p[$c] = $v[$c] === null ? null : Clock::db($v[$c]);
            }
        }
        if (array_key_exists('last_result', $v)) {
            $cols[] = 'last_result';
            $p['last_result'] = $v['last_result'] === null ? null : mb_substr((string)$v['last_result'], 0, 64);
        }
        if ($cols === []) {
            return;
        }
        Db::exec(
            'INSERT INTO meta_job (job_key, ' . implode(', ', $cols) . ') VALUES (:k, ' . implode(', ', array_map(static fn($c) => ':' . $c, $cols)) . ')
             ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn($c) => "$c = VALUES($c)", $cols)),
            $p
        );
    }

    /** The admin version (MetaStatus.version): bumped by every owner change on Settings › Meta connection. */
    public static function adminVersion(): int
    {
        return (int)(self::get('admin_version')['last_result'] ?? 1);
    }

    public static function bumpAdmin(): int
    {
        $v = self::adminVersion() + 1;
        self::set('admin_version', ['last_result' => (string)$v, 'last_at' => Clock::now()]);
        return $v;
    }
}
