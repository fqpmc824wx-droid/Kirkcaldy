<?php
declare(strict_types=1);

namespace KD\Core;

/**
 * Thrown by a migration that must not run yet (e.g. 0014 while plain notes are left for `cron.php backfill`).
 * Migrator stops there without recording it or failing; migrate.php prints the message and exits 3.
 */
final class MigrationWaiting extends \RuntimeException
{
}
