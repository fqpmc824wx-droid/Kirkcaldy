<?php
declare(strict_types=1);

/**
 * 0018 (6 Dec): drops the old plain name columns that 0017 encrypts (CONTRACT M40; docs/NAME_ENCRYPTION.md):
 * lead.name, lead.first_name, lead.name_norm (with ix_lead_name), person.first_name, person.last_name,
 * person.name_norm (with ix_person_name).
 *
 * The checks come first. The columns are dropped only when
 *   - not one row still holds a plain name, and
 *   - every sign-up that is not erased has its encrypted name (a live sign-up with none would mean a name was lost).
 * Otherwise the migration WAITS: migrate.php stops here without recording it, says how many are left, and exits 3.
 * Run `php app/cron.php backfill` (it encrypts them), then `php app/migrate.php` again. On a fresh install there is
 * nothing to wait for. Lead Desk works in every state meanwhile (KD\Domain\Names reads *_enc, then the plain column).
 *
 * SQL only; a re-run after the drop is a no-op. Never names anyone: counts only.
 */

return (static function (): array {
    $has = static function (string $table, string $column): bool {
        return KD\Core\Db::val(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
            ['t' => $table, 'c' => $column]
        ) > 0;
    };
    $plain = [
        'lead' => ['name' => 'name_enc', 'first_name' => 'first_name_enc', 'name_norm' => 'name_hmac'],
        'person' => ['first_name' => 'first_name_enc', 'last_name' => 'last_name_enc', 'name_norm' => 'name_hmac'],
    ];
    $left = 0;
    $drop = [];
    foreach ($plain as $table => $cols) {
        $present = [];
        foreach ($cols as $c => $partner) {
            if (!$has($table, $c)) {
                continue;
            }
            if (!$has($table, $partner)) {
                throw new RuntimeException("$table.$partner is missing: migration 0017 must run first.");
            }
            $present[] = $c;
            $drop[$table][] = "DROP COLUMN `$c`";
        }
        if ($present !== []) {
            $left += (int)KD\Core\Db::val("SELECT COUNT(*) FROM `$table` WHERE " . implode(' OR ', array_map(static fn($c) => "`$c` IS NOT NULL", $present)));
        }
    }
    if ($drop === []) {
        return [];
    }
    if ($left > 0) {
        throw new KD\Core\MigrationWaiting("$left saved name" . ($left === 1 ? ' is' : 's are') . ' still in plain text. Run php app/cron.php backfill, then php app/migrate.php again.');
    }
    $lost = $has('lead', 'name_enc') ? (int)KD\Core\Db::val('SELECT COUNT(*) FROM `lead` WHERE erased_at IS NULL AND name_enc IS NULL') : 0;
    if ($lost > 0) {
        throw new KD\Core\MigrationWaiting("$lost sign-up" . ($lost === 1 ? ' has' : 's have') . ' no encrypted name: the plain columns are kept. Do not go on; tell Claude.');
    }
    $sql = [];
    foreach ($drop as $table => $parts) {
        $sql[] = "ALTER TABLE `$table` " . implode(', ', $parts);
    }
    return $sql;
})();
