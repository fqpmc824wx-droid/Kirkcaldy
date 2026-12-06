<?php
declare(strict_types=1);

namespace KD\Core;

/**
 * Applies app/migrations/NNNN_name.php in order, once each.
 *
 * A migration file returns one of:
 *   - list<string>                         SQL statements
 *   - callable(): void                     PHP (uses Db::*)
 *   - ['optional' => bool, 'up' => list<string>|callable]
 *
 * MySQL DDL auto-commits, so each migration is applied statement by statement
 * and recorded only when all statements succeed. A failed (non-optional)
 * migration stops the run; fix it and re-run (statements already applied in
 * that migration may need dropping by hand on a real server; locally, re-create
 * the database).
 *
 * A migration that is not ready yet throws MigrationWaiting (0014 while plain notes
 * are left for `cron.php backfill`): the run stops there, nothing of it is recorded,
 * and the report ends with status 'waiting' and the message. Run it again later.
 */
final class Migrator
{
    /**
     * An error message fit to print or store (migrate.php's output, schema_migration.note): the database quotes the
     * values it complains about ("Duplicate entry '…' for key", "Incorrect string value: '…'"), and on a populated
     * install such a value can be a patient's name, so every quoted literal becomes '?'. Table and column names
     * (backticks), versions and counts stay.
     */
    public static function safeMessage(string $m): string
    {
        $m = preg_replace("/'(?:[^'\\\\]|\\\\.)*'/s", "'?'", $m) ?? '';
        $m = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/s', '"?"', $m) ?? '';
        return Log::scrubSecrets($m);
    }

    /** @return list<array{version:string,status:string,note?:string}> */
    public static function run(?callable $log = null): array
    {
        $log ??= static function (string $m): void {
        };
        Db::exec('CREATE TABLE IF NOT EXISTS schema_migration (
            version VARCHAR(64) NOT NULL PRIMARY KEY,
            status VARCHAR(16) NOT NULL,
            note VARCHAR(255) NULL,
            applied_at DATETIME(3) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

        $done = array_column(Db::all('SELECT version FROM schema_migration'), 'version');
        $files = glob(KD_APP_DIR . '/migrations/[0-9][0-9][0-9][0-9]_*.php') ?: [];
        sort($files, SORT_STRING);
        $report = [];
        foreach ($files as $file) {
            $version = basename($file, '.php');
            if (in_array($version, $done, true)) {
                continue;
            }
            try {
                $def = require $file;
            } catch (MigrationWaiting $w) {
                $log("waiting $version: " . $w->getMessage());
                $report[] = ['version' => $version, 'status' => 'waiting', 'note' => $w->getMessage()];
                break;
            }
            $optional = false;
            $up = $def;
            if (is_array($def) && array_key_exists('up', $def)) {
                $optional = (bool)($def['optional'] ?? false);
                $up = $def['up'];
            }
            $status = 'applied';
            $note = null;
            try {
                if (is_callable($up)) {
                    Db::tx(static fn() => $up());
                } else {
                    foreach ($up as $sql) {
                        Db::pdo()->exec($sql);
                    }
                }
            } catch (\Throwable $e) {
                if (!$optional) {
                    $log("FAILED $version: " . self::safeMessage($e->getMessage()));
                    throw $e;
                }
                $status = 'skipped';
                $note = substr(preg_replace('/\s+/', ' ', self::safeMessage($e->getMessage())) ?? '', 0, 250);
            }
            Db::insert('schema_migration', [
                'version' => $version,
                'status' => $status,
                'note' => $note,
                'applied_at' => Clock::db(),
            ]);
            $log("$status $version" . ($note ? " ($note)" : ''));
            $report[] = ['version' => $version, 'status' => $status] + ($note ? ['note' => $note] : []);
        }
        Schema::reset(); // what the schema has just changed
        return $report;
    }

    public static function pending(): int
    {
        try {
            $done = array_column(Db::all('SELECT version FROM schema_migration'), 'version');
        } catch (\PDOException) {
            $done = [];
        }
        $files = glob(KD_APP_DIR . '/migrations/[0-9][0-9][0-9][0-9]_*.php') ?: [];
        return count(array_diff(array_map(static fn($f) => basename($f, '.php'), $files), $done));
    }
}
