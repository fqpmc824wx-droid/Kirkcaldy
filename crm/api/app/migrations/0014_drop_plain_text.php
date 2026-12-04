<?php
declare(strict_types=1);

/**
 * 0014 (17 Nov): drops the old plain columns of the notes that 0013 encrypts (security hardening B2; CONTRACT M32).
 *
 * The check comes first: the columns are dropped only when not one row still holds a plain value. If any does,
 * the migration WAITS: migrate.php stops here without recording it, says how many values are left, and exits 3.
 * Run `php app/cron.php backfill` (it encrypts them), then `php app/migrate.php` again. On a fresh install there
 * is nothing to wait for. Lead Desk works in every state meanwhile (FreeText reads *_enc, then the plain column).
 *
 * SQL only; a re-run after the drop is a no-op.
 */

return (static function (): array {
    $has = static function (string $table, string $column): bool {
        return KD\Core\Db::val(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
            ['t' => $table, 'c' => $column]
        ) > 0;
    };
    $plain = ['lead' => ['alt_contact_name', 'next_step_note', 'callback_said', 'stop_reason', 'lost_note'], 'flag' => ['resolution_note']];
    $left = 0;
    $drop = [];
    foreach ($plain as $table => $cols) {
        foreach ($cols as $c) {
            if (!$has($table, $c)) {
                continue;
            }
            if (!$has($table, $c . '_enc')) {
                throw new RuntimeException("$table.{$c}_enc is missing: migration 0013 must run first.");
            }
            $left += (int)KD\Core\Db::val("SELECT COUNT(*) FROM `$table` WHERE `$c` IS NOT NULL");
            $drop[$table][] = "DROP COLUMN `$c`";
        }
    }
    if ($left > 0) {
        throw new KD\Core\MigrationWaiting("$left saved note" . ($left === 1 ? ' is' : 's are') . ' still in plain text. Run php app/cron.php backfill, then php app/migrate.php again.');
    }
    $sql = [];
    foreach ($drop as $table => $parts) {
        $sql[] = "ALTER TABLE `$table` " . implode(', ', $parts);
    }
    return $sql;
})();
