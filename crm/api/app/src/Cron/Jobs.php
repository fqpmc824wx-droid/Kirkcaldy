<?php
declare(strict_types=1);

namespace KD\Cron;

use KD\Core\Audit;
use KD\Core\ChangeFeed;
use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Http\Idempotency;
use KD\Core\RateLimiter;
use KD\Domain\Callbacks;
use KD\Domain\Flags;
use KD\Domain\Household;
use KD\Domain\Names;
use KD\Domain\Hours;
use KD\Domain\Leads;
use KD\Domain\Rules;
use KD\Domain\Views;

/**
 * hPanel cron entry points (§13):
 *   * * * * *  php app/cron.php minute
 *   30 7 * * * php app/cron.php daily
 * Each job returns a small report (counts only, no patient values).
 */
final class Jobs
{
    /** @return array<string,int|string|bool> */
    public static function minute(): array
    {
        $out = [];
        $out['claude_down'] = self::claudeHeartbeat();
        $out['missed_callbacks'] = self::missedCallbacks();
        $out['missed_settled'] = Callbacks::settleMissed(); // V1.2 D5: moved, done or cleared call-backs drop off Needs you
        $out['dials_no_outcome'] = self::finishThese();
        $out['locks_expired'] = self::expireLocks();
        $out['r5_to_call'] = self::dueToCall();
        return $out;
    }

    /** @return array<string,int|string|bool> */
    public static function daily(): array
    {
        $out = [];
        $v = Audit::verify(true);
        $out['audit_ok'] = $v['ok'];
        $out['audit_checked'] = $v['checked'];
        if (!$v['ok']) {
            Flags::raise('audit_broken', [
                'text' => 'The audit log check failed at entry ' . $v['broken_at'] . ' (' . $v['problem'] . ').',
                'dedupe_key' => 'audit_broken',
                'assignee' => 'owner',
            ]);
        } elseif (($v['guard'] ?? null) === 'missing') {
            // The chain still checks out, but the database triggers that refuse edits and deletes are gone.
            Flags::raise('audit_broken', [
                'text' => 'The audit log\'s append-only guard (two database triggers) is missing. Someone with database access may have removed it. Tell Claude.',
                'dedupe_key' => 'audit_guard',
                'assignee' => 'owner',
            ]);
        } elseif (($v['anchor'] ?? null) === 'created' && Audit::anchor() !== null) {
            // Runs were anchored before, yet the outside copy (storage folder) was missing: a restore, or files lost.
            Flags::alert('security', 'audit_anchor_file', 'Lead Desk\'s outside copy of the audit log\'s end was missing and has been made again. '
                . 'Expected after moving or restoring the files; otherwise tell Claude.');
        }
        $out['audit_guard'] = (string)($v['guard'] ?? 'unknown');
        $out['change_log_purged'] = ChangeFeed::purge();
        $out['idempotency_purged'] = Idempotency::purge();
        $out['rate_limit_purged'] = RateLimiter::purge();
        $out['api_call_log_purged'] = Db::exec('DELETE FROM api_call_log WHERE at < :t', ['t' => Clock::db(Clock::now()->modify('-14 days'))]);
        $out['login_attempt_purged'] = Db::exec('DELETE FROM login_attempt WHERE at < :t', ['t' => Clock::db(Clock::now()->modify('-90 days'))]);
        $out['sessions_purged'] = Db::exec('DELETE FROM session WHERE expires_at < :t', ['t' => Clock::db(Clock::now()->modify('-30 days'))]);
        $out += self::deviceSessions();
        $out['logs_deleted'] = self::purgeLogs();
        $out['retention_review'] = self::retentionReview();
        $out['token_warnings'] = self::tokenExpiryWarnings();
        // Week 3: R16 hard limit 12 months after booking_mode_started_at (not in Monday's scope).
        return $out;
    }

    /**
     * B6: every API token scope ends (ApiTokens). 14 days before a live Claude or intake token's first scope ends
     * (import:write aside: it is meant to end), the owner is told once, so Claude doesn't stop syncing by surprise.
     */
    public static function tokenExpiryWarnings(): int
    {
        $n = 0;
        $soon = Clock::now()->modify('+14 days');
        foreach (Db::all('SELECT * FROM api_token WHERE revoked_at IS NULL') as $t) {
            $first = null;
            foreach (array_keys(\KD\Core\Json::decode((string)$t['scopes']) ?: []) as $scope) {
                if ($scope === 'import:write' || !\KD\Auth\ApiTokens::hasScope($t, (string)$scope)) {
                    continue;
                }
                $end = \KD\Auth\ApiTokens::scopeExpiry($t, (string)$scope);
                if ($end !== null && ($first === null || $end < $first)) {
                    $first = $end;
                }
            }
            if ($first === null || $first > $soon) {
                continue;
            }
            $f = Flags::alert('security', 'token_end:' . $t['public_id'] . ':' . $first->format('Ymd'), 'API token "' . $t['name'] . '" stops working on '
                . Clock::london($first)->format('D j M') . '. Settings › Claude & API › Rotate, then give Claude the new one.');
            $n += $f !== null && $f['created'] ? 1 : 0;
        }
        return $n;
    }

    /** How long storage/logs keeps a file (V18). */
    public const LOG_DAYS = 60;

    /**
     * Delete log files older than LOG_DAYS (V18): app-YYYY-MM-DD.log and php-error-YYYY-MM-DD.log by the date in
     * the name, any other *.log by when it was last written. PHP's own php-error.log is appended to for ever, so
     * every day it is first renamed php-error-<today>.log (the next PHP error starts a new file) and then ages out
     * by name like the others; one already untouched for LOG_DAYS is simply deleted. Only files directly in
     * storage/logs; nothing else is touched.
     */
    public static function purgeLogs(): int
    {
        $dir = \KD\Core\Config::storageDir() . '/logs';
        // Real time, not Clock::now(): Log names files by the real date (gmdate), and test time travel must not
        // delete today's logs.
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $cutoff = $now->modify('-' . self::LOG_DAYS . ' days');
        $n = 0;
        $php = $dir . '/php-error.log';
        if (is_file($php) && !is_link($php)) {
            $mtime = @filemtime($php);
            if ($mtime !== false && $mtime < $cutoff->getTimestamp()) {
                $n += @unlink($php) ? 1 : 0;
            } elseif (@filesize($php) > 0) {
                $dest = $dir . '/php-error-' . $now->format('Y-m-d') . '.log';
                if (is_file($dest)) {
                    // A second run the same day: add to today's file.
                    $data = @file_get_contents($php);
                    if ($data !== false && @file_put_contents($dest, $data, FILE_APPEND | LOCK_EX) !== false) {
                        @unlink($php);
                    }
                } else {
                    @rename($php, $dest);
                }
            }
        }
        foreach (glob($dir . '/*.log') ?: [] as $f) {
            if (!is_file($f) || is_link($f)) {
                continue;
            }
            if (preg_match('/^(?:app|php-error)-(\d{4}-\d{2}-\d{2})\.log$/', basename($f), $m)) {
                $old = $m[1] < $cutoff->format('Y-m-d');
            } else {
                $mtime = @filemtime($f);
                $old = $mtime !== false && $mtime < $cutoff->getTimestamp();
            }
            if ($old && @unlink($f)) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * No-password devices (CONTRACT §2.2): sign out the ones unused for device_idle_days (the request path refuses them
     * too; this tidies the Devices list), and close new_device flags the owner hasn't opened within 7 days.
     * Both skip until migration 0011 has run.
     * @return array<string,int>
     */
    public static function deviceSessions(): array
    {
        if (!\KD\Core\Schema::deviceLinksReady()) {
            return ['device_unused_revoked' => 0, 'new_device_flags_closed' => 0];
        }
        $cut = Clock::db(Clock::now()->modify('-' . \KD\Auth\SessionManager::deviceIdleDays() . ' days'));
        $n = Db::exec(
            "UPDATE session SET revoked_at = :t, revoked_reason = 'device_unused' WHERE kind = 'device' AND revoked_at IS NULL AND last_active_at <= :c",
            ['t' => Clock::db(), 'c' => $cut]
        );
        if ($n > 0) {
            Audit::record('session_revoke', 'session', null, null, ['count' => $n, 'scope' => 'device_unused']);
        }
        $closed = 0;
        $old = Clock::db(Clock::now()->modify('-7 days'));
        foreach (Db::all("SELECT id, public_id FROM flag WHERE kind = 'new_device' AND resolved_at IS NULL AND created_at < :o", ['o' => $old]) as $f) {
            Flags::resolve((int)$f['id'], (string)$f['public_id'], 'Closed after 7 days');
            $closed++;
        }
        return ['device_unused_revoked' => $n, 'new_device_flags_closed' => $closed];
    }

    /** R17: no claude_run start in 75 minutes, inside 07:00–22:00 UK time → claude_down flag. */
    public static function claudeHeartbeat(): string
    {
        $local = Clock::london();
        $hm = $local->format('H:i');
        if ($hm < '07:00' || $hm >= '22:00') {
            return 'quiet_hours';
        }
        $last = Db::val('SELECT MAX(started_at) FROM claude_run');
        $limit = Clock::now()->modify('-75 minutes');
        if ($last !== null && Clock::fromDb((string)$last) > $limit) {
            return 'ok';
        }
        // Before Claude has ever run (fresh install) there is nothing to be late for.
        if ($last === null) {
            return 'never_run';
        }
        $since = Clock::london(Clock::fromDb((string)$last))->format('H:i');
        $f = Flags::raise('claude_down', [
            'text' => "Claude hasn't checked in since $since.",
            'dedupe_key' => 'claude_down',
            'assignee' => 'owner',
        ]);
        return $f['created'] ? 'flag_raised' : 'flag_open';
    }

    /**
     * R11: a call-back 30 minutes past its time with no outcome on that person since
     * 10 minutes before it → a missed_callback flag on Needs you (once per call-back).
     * The −10 reminder and the +15 "late" state are computed on read (Today, queue, shell).
     */
    public static function missedCallbacks(): int
    {
        if (!Rules::enabled('R11')) {
            return 0;
        }
        $now = Clock::now();
        $rows = Names::leads(Db::all(
            "SELECT * FROM `lead` WHERE next_step_type = 'callback' AND next_step_at <= :cut AND next_step_at > :floor
               AND stage IN ('new','awaiting','tocall','callback') AND is_practice = 0 AND erased_at IS NULL AND stop_all = 0 AND stop_call = 0",
            ['cut' => Clock::db($now->modify('-' . Callbacks::MISSED_MIN . ' minutes')), 'floor' => Clock::db($now->modify('-3 days'))]
        ));
        $n = 0;
        foreach ($rows as $l) {
            $at = Clock::fromDb($l['next_step_at']);
            $acted = (int)Db::val(
                "SELECT COUNT(*) FROM activity WHERE lead_id = :l AND kind IN ('call_out','call_in','whatsapp') AND undone_at IS NULL AND at >= :a",
                ['l' => (int)$l['id'], 'a' => Clock::db($at->modify('-10 minutes'))]
            );
            if ($acted > 0) {
                continue;
            }
            $who = Views::user($l['next_step_user_id'] === null ? null : (int)$l['next_step_user_id']);
            $f = Flags::raise('missed_callback', [
                'lead_id' => (int)$l['id'],
                'user_id' => $who === null ? null : (int)$who['id'],
                'assignee' => 'owner',
                'dedupe_key' => 'cb:' . $l['public_id'] . ':' . $at->format('YmdHi'),
                'text' => 'Missed call-back · ' . Household::initials($l['name']) . ' ' . Hours::hm($at) . ($who ? ' · ' . $who['name'] : ''),
                'suggested' => ['kind' => 'callback', 'at' => Clock::isoOf($at)],
            ]);
            if ($f['created']) {
                Rules::fired('R11', (int)$l['id']);
                $n++;
            }
        }
        return $n;
    }

    /** Dials open 10 minutes with no outcome → no_outcome: the person goes to her "Finish these" (§5.1.1 step 9). */
    public static function finishThese(): int
    {
        $cut = Clock::db(Clock::now()->modify('-10 minutes'));
        $rows = Db::all("SELECT id, lead_id, user_id FROM dial WHERE status = 'open' AND started_at <= :c", ['c' => $cut]);
        foreach ($rows as $d) {
            Db::update('dial', ['status' => 'no_outcome'], 'id = :id AND status = \'open\'', ['id' => (int)$d['id']]);
            Db::exec('UPDATE `lead` SET lock_user_id = NULL, lock_session_id = NULL, lock_token = NULL, lock_expires_at = NULL, lock_since = NULL
                       WHERE id = :l AND lock_user_id = :u AND lock_expires_at <= :n', ['l' => (int)$d['lead_id'], 'u' => (int)$d['user_id'], 'n' => Clock::db()]);
        }
        return count($rows);
    }

    /** Expired locks are cleared (cosmetic: an expired lock already counts as free). */
    public static function expireLocks(): int
    {
        return Db::exec('UPDATE `lead` SET lock_user_id = NULL, lock_session_id = NULL, lock_token = NULL, lock_expires_at = NULL, lock_since = NULL
                          WHERE lock_expires_at IS NOT NULL AND lock_expires_at < :n', ['n' => Clock::db()]);
    }

    /** R5: Waiting for reply whose ring next step has fallen due → To call (also evaluated on read). */
    public static function dueToCall(): int
    {
        $rows = Db::all("SELECT id FROM `lead` WHERE stage = 'awaiting' AND next_step_type IN ('ring','check_reply') AND next_step_at <= :n
                           AND is_practice = 0 AND erased_at IS NULL", ['n' => Clock::db()]);
        $n = 0;
        foreach ($rows as $r) {
            $n += Db::tx(static function () use ($r): int {
                $l = Leads::byId((int)$r['id'], true);
                return Rules::dueToCall($l)['stage'] === 'tocall' && $l['stage'] === 'awaiting' ? 1 : 0;
            });
        }
        return $n;
    }

    /** R15: Not going ahead for 6 months → a retention_review flag ("Erase or keep?"), owner. */
    public static function retentionReview(): int
    {
        if (!Rules::enabled('R15')) {
            return 0;
        }
        $rows = Names::leads(Db::all("SELECT * FROM `lead` WHERE stage = 'lost' AND retention_review_at IS NOT NULL AND retention_review_at <= :n
                           AND erased_at IS NULL AND is_practice = 0", ['n' => Clock::db()]));
        $n = 0;
        foreach ($rows as $l) {
            $f = Flags::raise('retention_review', [
                'lead_id' => (int)$l['id'], 'assignee' => 'owner', 'dedupe_key' => 'lead:' . $l['public_id'],
                'text' => 'Not going ahead for 6 months · ' . Household::initials($l['name']) . ' · erase or keep?',
            ]);
            if ($f['created']) {
                Rules::fired('R15', (int)$l['id']);
                $n++;
            }
        }
        return $n;
    }
}
