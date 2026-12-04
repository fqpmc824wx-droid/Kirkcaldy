<?php
declare(strict_types=1);

namespace KD\Meta;

use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Log;
use KD\Domain\Flags;
use KD\Domain\Hours;
use KD\Domain\Settings;

/**
 * The Meta jobs (META_INTEGRATION §4). They ride on the existing `cron.php minute`, after the core jobs and
 * under their own non-blocking lock (storage/cron-meta.lock), stopping 50 s after the process started: no new
 * hPanel cron line (Hostinger's Single plan allows two, and both are in use). `cron.php meta` runs the same on
 * its own, for plans with more cron slots. Reports are counts only.
 *
 * Every minute: the erasure sweep; held → queued once instant sign-ups are on; due lead fetches; the safety
 * poll when due (every meta_poll_minutes); the hourly health check; the "not in the sheet" check; the Conversions
 * API scan and send. Nothing here sends a message to anyone (L10): no cron job, webhook handler or rule does.
 *
 * Each step runs on its own: one that throws is logged (class and place only) and raises one meta_down flag
 * (`job_error`), and the steps after it still run. The flag clears itself after a clean minute.
 */
final class Jobs
{
    public const BUDGET_SECONDS = 50.0;

    /** Is any part of the Meta link set up? If not, the minute job costs two quick queries. */
    public static function configured(): bool
    {
        return (int)Db::val('SELECT COUNT(*) FROM meta_secret') > 0 || (int)Db::val('SELECT COUNT(*) FROM meta_asset') > 0
            || (int)Db::val("SELECT COUNT(*) FROM meta_lead_intake WHERE status IN ('queued','failed','held')") > 0;
    }

    /** @return array<string,int|string|bool> */
    public static function minute(?float $processStart = null): array
    {
        $deadline = ($processStart ?? microtime(true)) + self::BUDGET_SECONDS;
        if (!self::configured()) {
            return ['meta' => 'not_set_up'];
        }
        $out = [];
        $errors = [];
        $step = static function (string $name, callable $fn) use (&$out, &$errors): void {
            try {
                foreach ($fn() as $k => $v) {
                    $out[$k] = $v;
                }
            } catch (\Throwable $e) {
                Log::exception($e, "cron_meta_$name");
                $errors[] = $name;
                $out["error_$name"] = (new \ReflectionClass($e))->getShortName();
            }
        };
        $prefix = static fn(string $p, array $a): array => array_combine(array_map(static fn($k) => $p . $k, array_keys($a)), array_values($a)) ?: [];
        $step('erasure', static fn() => ['erased' => Erasure::sweep()]);
        $step('release', static fn() => ['released' => Leadgen::releaseHeld()]);
        $step('leads', static fn() => $prefix('leads_', Leadgen::processDue(50, $deadline)));
        if (microtime(true) < $deadline && Settings::get('meta_leads_live', false) === true && JobState::due('poll')) {
            $step('poll', static fn() => $prefix('poll_', LeadPoll::run($deadline)));
        }
        if (microtime(true) < $deadline - 10) {
            $step('health', static fn() => $prefix('health_', Health::run()));
        }
        $step('sheet_lag', static fn() => ['sheet_lag' => self::sheetLag()]);
        if (microtime(true) < $deadline) {
            $step('capi_scan', static fn() => $prefix('capi_', Capi::scan($deadline)));
            $step('capi_send', static fn() => $prefix('capi_', Capi::send($deadline)));
        }
        try {
            if ($errors !== []) {
                $words = ['erasure' => 'erasure check', 'release' => 'sign-ups', 'leads' => 'sign-ups', 'poll' => '5-minute check', 'health' => 'health check',
                    'sheet_lag' => 'sheet check', 'capi_scan' => 'lead quality', 'capi_send' => 'lead quality'];
                $what = implode(', ', array_unique(array_map(static fn($e) => $words[$e] ?? $e, $errors)));
                Flags::raise('meta_down', ['assignee' => 'owner', 'dedupe_key' => 'job_error',
                    'text' => "Part of the Meta link stopped with an error ($what). Lead Desk keeps retrying every minute; check Settings › Meta connection."]);
            } else {
                Flags::resolveByKey('meta_down', 'job_error', 'The Meta jobs ran cleanly again');
            }
        } catch (\Throwable $e) {
            Log::exception($e, 'cron_meta_flag');
        }
        return $out;
    }

    /** Optional inline processing straight after answering Meta (meta_inline_process; §3.1.2 step 8). */
    public static function inline(int $max, float $seconds): void
    {
        Leadgen::processDue($max, microtime(true) + $seconds);
    }

    /**
     * §1.7.6 "not in the sheet": people the webhook created on the assumption that the sheet sent their
     * opener, upserted more than 45 minutes ago, that no Claude sheet row has matched although Claude has run
     * since (at least one run started after upserted_at + 15 min). One meta_down flag, never a send.
     */
    public static function sheetLag(): int
    {
        $now = Clock::now();
        $rows = Db::all(
            "SELECT i.upserted_at FROM meta_lead_intake i
              WHERE i.status = 'upserted' AND i.result IN ('created','duplicate_suspected') AND i.opener_assumed = 1
                AND i.sheet_matched_at IS NULL AND i.upserted_at <= :cut
                AND EXISTS (SELECT 1 FROM claude_run r WHERE r.started_at >= DATE_ADD(i.upserted_at, INTERVAL 15 MINUTE))
              ORDER BY i.upserted_at",
            ['cut' => Clock::db($now->modify('-45 minutes'))]
        );
        if ($rows === []) {
            Flags::resolveByKey('meta_down', 'sheet_lag', 'Every Facebook sign-up is in the sign-up sheet');
            return 0;
        }
        $first = Clock::fromDb((string)$rows[0]['upserted_at']);
        $n = count($rows);
        Flags::raise('meta_down', ['assignee' => 'owner', 'dedupe_key' => 'sheet_lag',
            'text' => "$n Facebook sign-up" . ($n === 1 ? '' : 's') . ' since ' . Hours::hm($first) . ' ' . ($n === 1 ? 'is' : 'are')
                . " in Lead Desk but not in the sign-up sheet, so the sheet's welcome text and email may not have gone. Check the sheet script."]);
        return $n;
    }

    /**
     * Daily (added to cron.php daily, §4.4): purges (counts audited as meta_purge), and the reminder about the
     * sheet script's Graph version.
     * @return array<string,int>
     */
    public static function daily(): array
    {
        $now = Clock::now();
        $out = [];
        // meta_event: done/ignored rows go after 30 days (never sooner than 9: a replay inside Meta's 7-day retry
        // window must still hit its dedupe key); failed/dead payloads are emptied after 7.
        $out['events'] = Db::exec("DELETE FROM meta_event WHERE status IN ('done','ignored') AND received_at < :t", ['t' => Clock::db($now->modify('-30 days'))]);
        $out['payloads'] = Db::exec("UPDATE meta_event SET payload_enc = NULL WHERE status IN ('failed','dead') AND payload_enc IS NOT NULL AND received_at < :t", ['t' => Clock::db($now->modify('-7 days'))]);
        // meta_lead_intake: 120 days, so erased rows stay well past Meta's ~90 days.
        $out['intake'] = Db::exec('DELETE FROM meta_lead_intake WHERE first_seen_at < :t', ['t' => Clock::db($now->modify('-120 days'))]);
        // Conversions API rows: SENT rows are kept as long as the person is (Meta's id and the stage only; they
        // are what keeps each stage to once, as Meta drops repeats for about 48 hours only; erasure deletes them).
        // Cancelled and dead rows go after 30 days, except too_old (kept so a later scan doesn't queue it again).
        $out['capi'] = Db::exec("DELETE FROM meta_capi_event WHERE status IN ('cancelled','dead') AND (cancel_reason IS NULL OR cancel_reason <> 'too_old') AND updated_at < :t",
            ['t' => Clock::db($now->modify('-30 days'))]);
        if (array_sum($out) > 0) {
            Audit::record('meta_purge', null, null, null, $out);
        }
        return $out;
    }
}
