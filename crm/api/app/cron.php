<?php
declare(strict_types=1);

/**
 * hPanel cron (DESIGN.md §13):
 *   * * * * *  php /home/uXXX/domains/team.kirkcaldydental.co.uk/app/cron.php minute
 *   30 7 * * * php /home/uXXX/domains/team.kirkcaldydental.co.uk/app/cron.php daily
 * CLI only. One run of each job at a time (file lock in storage/).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';

use KD\Core\Actor;
use KD\Core\Config;
use KD\Core\Json;
use KD\Core\Log;
use KD\Cron\Jobs;

$job = $argv[1] ?? '';
if (!in_array($job, ['minute', 'daily'], true)) {
    fwrite(STDERR, "Usage: php app/cron.php minute|daily\n");
    exit(2);
}
if (!Config::hasSecret()) {
    fwrite(STDERR, "Not installed yet.\n");
    exit(1);
}

$lockFile = Config::storageDir() . "/cron-$job.lock";
$fh = @fopen($lockFile, 'c');
if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) {
    exit(0); // the previous run is still going
}

// Test-only, like the X-KD-Test-Now header: KD_TEST_NOW=<ISO> moves the clock for this run, and only
// when secret.php has env dev/test and allow_time_travel on. Production ignores it.
$testNow = getenv('KD_TEST_NOW');
if (is_string($testNow) && $testNow !== '' && Config::get('allow_time_travel') && in_array(Config::env(), ['dev', 'test'], true)) {
    KD\Core\Clock::set(KD\Core\Clock::parseIso($testNow));
}

Actor::set(Actor::system());
try {
    $report = $job === 'minute' ? Jobs::minute() : Jobs::daily();
    Log::write('info', "cron_$job", array_map(static fn($v) => is_bool($v) ? ($v ? 'true' : 'false') : $v, $report));
    if (($argv[2] ?? '') === '--print') {
        echo Json::encode($report), "\n";
    }
    exit(0);
} catch (Throwable $e) {
    Log::exception($e, "cron_$job");
    fwrite(STDERR, "cron $job failed: " . get_class($e) . "\n");
    exit(1);
} finally {
    flock($fh, LOCK_UN);
    fclose($fh);
}
