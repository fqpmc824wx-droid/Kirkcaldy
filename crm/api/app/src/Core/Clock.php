<?php
declare(strict_types=1);

namespace KD\Core;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The one clock. Every rule (calling window, cool-off, lockout, idle lock,
 * lock expiry) MUST read time from here and bind it into SQL as a parameter.
 * Never use NOW() / CURRENT_TIMESTAMP in SQL: the tests time-travel through
 * Clock::set(), and the server clock is the only clock that counts (§5.1.1).
 *
 * Storage: DATETIME(3) in UTC ("Y-m-d H:i:s.v"). API: ISO-8601 UTC with "Z".
 */
final class Clock
{
    private static ?DateTimeImmutable $fixed = null;
    private static ?DateTimeZone $utc = null;
    private static ?DateTimeZone $london = null;

    public static function utc(): DateTimeZone
    {
        return self::$utc ??= new DateTimeZone('UTC');
    }

    public static function londonTz(): DateTimeZone
    {
        return self::$london ??= new DateTimeZone('Europe/London');
    }

    public static function now(): DateTimeImmutable
    {
        if (self::$fixed !== null) {
            return self::$fixed;
        }
        return new DateTimeImmutable('now', self::utc());
    }

    /** Freeze time (tests, and X-KD-Test-Now in dev/test env only). Null unfreezes. */
    public static function set(?DateTimeImmutable $t): void
    {
        self::$fixed = $t?->setTimezone(self::utc());
    }

    public static function isFrozen(): bool
    {
        return self::$fixed !== null;
    }

    /** Current time (or $t) formatted for a DATETIME(3) column. */
    public static function db(?DateTimeImmutable $t = null): string
    {
        return ($t ?? self::now())->setTimezone(self::utc())->format('Y-m-d H:i:s.v');
    }

    public static function fromDb(?string $v): ?DateTimeImmutable
    {
        if ($v === null || $v === '') {
            return null;
        }
        return new DateTimeImmutable($v, self::utc());
    }

    /** DB value -> API value ("2026-11-16T09:31:00.000Z"). */
    public static function iso(?string $dbValue): ?string
    {
        $t = self::fromDb($dbValue);
        return $t?->format('Y-m-d\TH:i:s.v\Z');
    }

    public static function isoOf(?DateTimeImmutable $t): ?string
    {
        return $t?->setTimezone(self::utc())->format('Y-m-d\TH:i:s.v\Z');
    }

    /** Parse an API timestamp (ISO-8601 with offset or Z). Throws on garbage. */
    public static function parseIso(string $v): DateTimeImmutable
    {
        $v = trim($v);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})$/', $v)) {
            throw new \InvalidArgumentException('Timestamp must be ISO-8601 with an offset');
        }
        return (new DateTimeImmutable($v))->setTimezone(self::utc());
    }

    public static function london(?DateTimeImmutable $t = null): DateTimeImmutable
    {
        return ($t ?? self::now())->setTimezone(self::londonTz());
    }

    public static function plusMinutes(int $m, ?DateTimeImmutable $t = null): DateTimeImmutable
    {
        return ($t ?? self::now())->modify(($m >= 0 ? '+' : '') . $m . ' minutes');
    }
}
