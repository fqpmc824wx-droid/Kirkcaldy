<?php
declare(strict_types=1);

namespace KD\Domain;

use DateTimeImmutable;
use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Http\HttpError;

/**
 * The rota (§6.3 shift_pattern): "staffed hours", call-back routing, the
 * evening band and capacity all read from here. Times are Europe/London.
 */
final class Shifts
{
    /**
     * Users rostered at $t (London time), as user rows (id, name, role).
     * @return list<array<string,mixed>>
     */
    public static function onShiftAt(?DateTimeImmutable $t = null): array
    {
        $l = Clock::london($t);
        return Db::all(
            'SELECT u.id, u.public_id, u.name, u.role, s.start_time, s.end_time
               FROM shift_pattern s JOIN `user` u ON u.id = s.user_id
              WHERE u.active = 1 AND s.weekday = :wd AND s.start_time <= :tm AND s.end_time > :tm
                AND s.valid_from <= :d AND (s.valid_to IS NULL OR s.valid_to >= :d)
              ORDER BY s.start_time, u.id',
            ['wd' => (int)$l->format('N'), 'tm' => $l->format('H:i:s'), 'd' => $l->format('Y-m-d')]
        );
    }

    public static function staffedAt(?DateTimeImmutable $t = null): bool
    {
        return self::onShiftAt($t) !== [];
    }

    /**
     * Shift rows (user + times) on a London date, valid that day.
     * @return list<array<string,mixed>>
     */
    public static function onDate(string $londonDate): array
    {
        $wd = (int)(new DateTimeImmutable($londonDate, Clock::londonTz()))->format('N');
        return Db::all(
            'SELECT u.id, u.public_id, u.name, u.role, s.start_time, s.end_time
               FROM shift_pattern s JOIN `user` u ON u.id = s.user_id
              WHERE u.active = 1 AND s.weekday = :wd AND s.valid_from <= :d AND (s.valid_to IS NULL OR s.valid_to >= :d)
              ORDER BY s.start_time, u.id',
            ['wd' => $wd, 'd' => $londonDate]
        );
    }

    /** Is anyone rostered at some point between $start and $end (HH:MM) on that London date? */
    public static function staffedBetween(string $londonDate, string $start, string $end): bool
    {
        foreach (self::onDate($londonDate) as $s) {
            if (substr((string)$s['start_time'], 0, 5) < $end && substr((string)$s['end_time'], 0, 5) > $start) {
                return true;
            }
        }
        return false;
    }

    /** The evening band (C) is used only when someone is rostered in it (§5.1.4). */
    public static function eveningStaffed(string $londonDate): bool
    {
        return self::staffedBetween($londonDate, '17:00', '20:45');
    }

    /** A user's shift on a London date: ['start' => 'HH:MM', 'end' => 'HH:MM'] or null. */
    public static function shiftOf(int $userId, string $londonDate): ?array
    {
        $out = null;
        foreach (self::onDate($londonDate) as $s) {
            if ((int)$s['id'] === $userId) {
                $st = substr((string)$s['start_time'], 0, 5);
                $en = substr((string)$s['end_time'], 0, 5);
                $out = $out === null ? ['start' => $st, 'end' => $en]
                    : ['start' => min($out['start'], $st), 'end' => max($out['end'], $en)];
            }
        }
        return $out;
    }

    /** The first rostered shift start today at or after $t within $minutes (R2 "the hour before a shift"). */
    public static function shiftStartWithin(DateTimeImmutable $t, int $minutes): ?DateTimeImmutable
    {
        $d = Clock::london($t)->format('Y-m-d');
        $best = null;
        foreach (self::onDate($d) as $s) {
            $start = Hours::at($d, substr((string)$s['start_time'], 0, 5));
            if ($start > $t && $start->getTimestamp() - $t->getTimestamp() <= $minutes * 60) {
                $best = $best === null || $start < $best ? $start : $best;
            }
        }
        return $best;
    }

    /** The owner who catches anything nobody is rostered for ("otherwise Hamza"). */
    public static function fallbackOwner(): ?array
    {
        return Db::one("SELECT id, public_id, name, role FROM `user` WHERE role = 'owner' AND active = 1 ORDER BY id LIMIT 1");
    }

    /**
     * Weekly patterns valid today, grouped by user.
     * @return list<array{user_id:string, name:string, patterns:list<array{weekday:int,start:string,end:string}>}>
     */
    public static function current(): array
    {
        $d = Clock::london()->format('Y-m-d');
        $rows = Db::all(
            'SELECT u.public_id, u.name, s.weekday, s.start_time, s.end_time
               FROM shift_pattern s JOIN `user` u ON u.id = s.user_id
              WHERE s.valid_from <= :d AND (s.valid_to IS NULL OR s.valid_to >= :d)
              ORDER BY u.name, s.weekday, s.start_time',
            ['d' => $d]
        );
        $out = [];
        foreach ($rows as $r) {
            $k = (string)$r['public_id'];
            $out[$k] ??= ['user_id' => $k, 'name' => (string)$r['name'], 'patterns' => []];
            $out[$k]['patterns'][] = [
                'weekday' => (int)$r['weekday'],
                'start' => substr((string)$r['start_time'], 0, 5),
                'end' => substr((string)$r['end_time'], 0, 5),
            ];
        }
        return array_values($out);
    }

    /**
     * Replace a user's weekly rota from today (London). Old rows are closed
     * (valid_to = yesterday), never deleted, so history stays readable.
     * @param list<array{weekday:int,start:string,end:string}> $patterns
     */
    public static function replace(int $userId, string $userPublicId, array $patterns): void
    {
        $errors = [];
        foreach ($patterns as $i => $p) {
            $wd = $p['weekday'] ?? null;
            $s = $p['start'] ?? null;
            $e = $p['end'] ?? null;
            if (!is_int($wd) || $wd < 1 || $wd > 7) {
                $errors["patterns.$i.weekday"] = '1 (Mon) to 7 (Sun).';
            }
            foreach (['start' => $s, 'end' => $e] as $k => $v) {
                if (!is_string($v) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) {
                    $errors["patterns.$i.$k"] = 'Use a 24-hour time like 09:00.';
                }
            }
            if (is_string($s) && is_string($e) && $s >= $e) {
                $errors["patterns.$i.end"] = 'The end must be after the start.';
            }
        }
        if ($errors !== []) {
            throw HttpError::validation($errors);
        }
        $today = Clock::london()->format('Y-m-d');
        $yesterday = Clock::london()->modify('-1 day')->format('Y-m-d');
        Db::tx(static function () use ($userId, $userPublicId, $patterns, $today, $yesterday): void {
            $before = self::forUser($userId);
            Db::exec('DELETE FROM shift_pattern WHERE user_id = :u AND valid_from = :d', ['u' => $userId, 'd' => $today]);
            Db::exec(
                'UPDATE shift_pattern SET valid_to = :y, updated_at = :t WHERE user_id = :u AND (valid_to IS NULL OR valid_to >= :d)',
                ['y' => $yesterday, 't' => Clock::db(), 'u' => $userId, 'd' => $today]
            );
            foreach ($patterns as $p) {
                Db::insert('shift_pattern', [
                    'user_id' => $userId,
                    'weekday' => $p['weekday'],
                    'start_time' => $p['start'] . ':00',
                    'end_time' => $p['end'] . ':00',
                    'valid_from' => $today,
                    'valid_to' => null,
                    'created_at' => Clock::db(),
                    'updated_at' => Clock::db(),
                    'updated_by' => \KD\Core\Actor::current()->tag(),
                ]);
            }
            Audit::record('shift_change', 'user', $userPublicId, ['patterns' => $before], ['patterns' => $patterns]);
        });
    }

    /** @return list<array{weekday:int,start:string,end:string}> */
    private static function forUser(int $userId): array
    {
        $d = Clock::london()->format('Y-m-d');
        return array_map(static fn($r) => [
            'weekday' => (int)$r['weekday'],
            'start' => substr((string)$r['start_time'], 0, 5),
            'end' => substr((string)$r['end_time'], 0, 5),
        ], Db::all(
            'SELECT weekday, start_time, end_time FROM shift_pattern
              WHERE user_id = :u AND valid_from <= :d AND (valid_to IS NULL OR valid_to >= :d) ORDER BY weekday, start_time',
            ['u' => $userId, 'd' => $d]
        ));
    }
}
