<?php
declare(strict_types=1);

/**
 * hPanel cron (DESIGN.md §13):
 *   * * * * *  php /home/uXXX/domains/team.kirkcaldydental.co.uk/app/cron.php minute
 *   30 7 * * * php /home/uXXX/domains/team.kirkcaldydental.co.uk/app/cron.php daily
 * CLI only. One run of each job at a time (file lock in storage/).
 *
 * The Meta jobs (META_INTEGRATION §4) ride on `minute`: the core jobs run first, under their own lock, exactly
 * as before; then, under a separate non-blocking lock (storage/cron-meta.lock), KD\Meta\Jobs::minute() runs with
 * a budget ending 50 s after this process started. No new hPanel cron line is needed (Hostinger's Single plan
 * allows two and both are in use). `cron.php meta` runs only the Meta part, for plans with more cron slots.
 *
 * `cron.php backfill` is run by hand (or as a one-off cron job) after an update whose migration adds encrypted
 * columns: it encrypts values an older version stored in plain (KD\Cron\Backfill), prints what it did and how many
 * plain values remain, and is safe to re-run. When 0 remain, run migrate.php again so 0014 / 0018 can drop the old
 * columns (0017/0018: patient names, CONTRACT M40).
 *
 * `cron.php restored --yes` is run by hand once, only after the database was restored from a backup on purpose
 * (DEPLOY "Restoring a backup"): it lets the storage folder's re-seal marker and audit anchor follow the restored
 * database (the anchor only if the restored log checks out on its own), instead of reading it as tampering.
 */
$processStart = microtime(true);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';

use KD\Core\Actor;
use KD\Core\Config;
use KD\Core\Json;
use KD\Core\Log;
use KD\Cron\Backfill;
use KD\Cron\Jobs;
use KD\Meta\Jobs as MetaJobs;

$job = $argv[1] ?? '';
if (!in_array($job, ['minute', 'daily', 'meta', 'backfill', 'restored'], true)) {
    fwrite(STDERR, "Usage: php app/cron.php minute|daily|meta|backfill|restored [--print] [--adopt-plain-names] [--yes]\n");
    exit(2);
}
if (!Config::hasSecret()) {
    fwrite(STDERR, "Not installed yet.\n");
    exit(1);
}

// Test-only, like the X-KD-Test-Now header: KD_TEST_NOW=<ISO> moves the clock for this run, and only
// when secret.php has env dev/test and allow_time_travel on. Production ignores it.
$testNow = getenv('KD_TEST_NOW');
if (is_string($testNow) && $testNow !== '' && Config::get('allow_time_travel') && in_array(Config::env(), ['dev', 'test'], true)) {
    KD\Core\Clock::set(KD\Core\Clock::parseIso($testNow));
}
Actor::set(Actor::system());

$print = in_array('--print', array_slice($argv, 2), true);
$report = [];
$rc = 0;

if ($job === 'backfill') {
    $fh = @fopen(Config::storageDir() . '/cron-backfill.lock', 'c');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) {
        fwrite(STDERR, "Another backfill is still running.\n");
        exit(1);
    }
    try {
        // --adopt-plain-names: a name conflict (old code renamed someone after 0017) keeps the plain, newer name.
        $r = Backfill::run(Backfill::BATCH, in_array('--adopt-plain-names', array_slice($argv, 2), true));
        Log::write('info', 'cron_backfill', $r);
        echo $print ? Json::encode($r) . "\n" : match ($r['status']) {
            'waiting_for_migration' => "Run php app/migrate.php first (migrations 0013 and 0017 add the encrypted columns).\n",
            'nothing_to_do' => "Nothing to do: the old plain columns are already gone.\n",
            default => "Encrypted {$r['encrypted']} saved notes and {$r['names']['encrypted']} names"
                . (($cl = $r['cleared'] + $r['names']['cleared']) > 0 ? " (and removed $cl leftover plain copies, erased people included)" : '')
                . ($r['names']['upgraded'] > 0 ? "; rewrote {$r['names']['upgraded']} encrypted names in the current format" : '')
                . ". Still in plain text: {$r['remaining']}."
                . ($r['names']['conflicts'] > 0 ? " {$r['names']['conflicts']} of them hold a name that differs from the encrypted one (changed by an older Lead Desk after the update): each sign-up has an owner flag, and the screens show the newer name. To keep the names the screens show, run php app/cron.php backfill --adopt-plain-names; to use another name, edit it in Lead Desk." : '')
                . ($r['remaining'] === 0 ? ' Now run php app/migrate.php again.' : '') . "\n",
        };
        exit($r['status'] === 'done' && $r['remaining'] > 0 ? 1 : 0);
    } catch (Throwable $e) {
        Log::exception($e, 'cron_backfill');
        fwrite(STDERR, 'backfill failed: ' . get_class($e) . "\n");
        exit(1);
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

if ($job === 'restored') {
    // Run once, by hand, right after the database was restored from a backup ON PURPOSE (DEPLOY "Restoring a
    // backup"). The storage folder still remembers the newer database: the re-seal marker (0016) and the audit
    // log's outside anchor. Only someone with the server (not just the database) can run this.
    if (!in_array('--yes', array_slice($argv, 2), true)) {
        fwrite(STDERR, "Only after restoring the database from a backup on purpose. Run again with --yes.\n");
        exit(2);
    }
    $out = [];
    $resealed = KD\Core\Db::val('SELECT 1 FROM schema_migration WHERE version = :v', ['v' => KD\Core\Crypto::RESEAL_MIGRATION]) !== null;
    if (!$resealed && is_file(KD\Core\Crypto::resealMarkerPath())) {
        // The restored database is from before 0016: its values are in the old format until migrate.php re-seals them.
        @unlink(KD\Core\Crypto::resealMarkerPath());
        KD\Core\Crypto::resetCache();
        $out[] = 'The restored database is from before the re-seal (0016): run php app/migrate.php now.';
    }
    $v = KD\Core\Audit::reanchorAfterRestore();
    if (!$v['ok']) {
        Log::write('error', 'restored_audit_broken', ['broken_at' => $v['broken_at'], 'problem' => $v['problem']]);
        fwrite(STDERR, "The restored audit log does not check out on its own ({$v['problem']} at {$v['broken_at']}): nothing changed in it. Tell Claude.\n");
        exit(1);
    }
    $out[] = "The audit log checks out ({$v['checked']} rows); its outside anchor now points at the restored end (row {$v['head_seq']}). Tell Claude, so its sheet anchor starts again from here.";
    echo implode("\n", $out) . "\n";
    exit(0);
}

if ($job !== 'meta') {
    $lockFile = Config::storageDir() . "/cron-$job.lock";
    $fh = @fopen($lockFile, 'c');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) {
        exit(0); // the previous run is still going
    }
    try {
        $report = $job === 'minute' ? Jobs::minute() : Jobs::daily();
        Log::write('info', "cron_$job", array_map(static fn($v) => is_bool($v) ? ($v ? 'true' : 'false') : $v, $report));
    } catch (Throwable $e) {
        Log::exception($e, "cron_$job");
        fwrite(STDERR, "cron $job failed: " . get_class($e) . "\n");
        $rc = 1;
    } finally {
        flock($fh, LOCK_UN); // released before the Meta part, so a slow Meta run never delays the next core run
        fclose($fh);
    }
}

if ($job === 'minute' || $job === 'meta' || $job === 'daily') {
    $mh = @fopen(Config::storageDir() . '/cron-meta.lock', 'c');
    $gotMeta = $mh !== false && flock($mh, LOCK_EX | LOCK_NB);
    if ($mh !== false && !$gotMeta && $job === 'daily') {
        // The daily purge waits for a minute run that holds the lock (it stops within its 50 s budget plus
        // HTTP timeouts), for up to 3 minutes, rather than being skipped for the day without a word.
        for ($i = 0; $i < 180 && !$gotMeta; $i++) {
            usleep(1000000);
            $gotMeta = flock($mh, LOCK_EX | LOCK_NB);
        }
        if (!$gotMeta) {
            Log::write('warn', 'cron_meta_daily_skipped', ['reason' => 'lock_held']);
            $report['meta_daily'] = 'skipped_lock_held';
        }
    }
    if ($gotMeta) {
        try {
            $meta = $job === 'daily' ? MetaJobs::daily() : MetaJobs::minute($processStart);
            Log::write('info', $job === 'daily' ? 'cron_meta_daily' : 'cron_meta', array_map(static fn($v) => is_bool($v) ? ($v ? 'true' : 'false') : $v, $meta));
            foreach ($meta as $k => $v) {
                $report["meta_$k"] = $v;
            }
        } catch (Throwable $e) {
            // A Meta failure never touches the core jobs' result.
            Log::exception($e, 'cron_meta');
            fwrite(STDERR, "cron meta failed: " . get_class($e) . "\n");
            $rc = $job === 'meta' ? 1 : $rc;
        } finally {
            flock($mh, LOCK_UN);
            fclose($mh);
        }
    }
}

if ($print) {
    echo Json::encode($report), "\n";
}
exit($rc);
