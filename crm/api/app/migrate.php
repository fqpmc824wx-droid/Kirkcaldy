<?php
declare(strict_types=1);

/**
 * php app/migrate.php
 *
 * Applies any pending migrations to the database in config/secret.php.
 * Safe to run repeatedly. CLI only.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';

use KD\Core\Config;
use KD\Core\Migrator;

if (!Config::hasSecret()) {
    fwrite(STDERR, "config/secret.php is missing. Run the web installer first (it runs the migrations too).\n");
    exit(1);
}

try {
    $report = Migrator::run(static function (string $m): void {
        echo $m, "\n";
    });
    $last = $report === [] ? null : $report[count($report) - 1];
    if (($last['status'] ?? '') === 'waiting') {
        // Not a failure: a later step (e.g. 0014) waits for `php app/cron.php backfill`. Exit 3 so it is noticed.
        echo "Not finished yet: {$last['version']} is waiting. {$last['note']}\n";
        exit(3);
    }
    echo $report === [] ? "Nothing to do: the schema is up to date.\n" : "Done.\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . get_class($e) . ': ' . Migrator::safeMessage($e->getMessage()) . "\n");
    exit(1);
}
