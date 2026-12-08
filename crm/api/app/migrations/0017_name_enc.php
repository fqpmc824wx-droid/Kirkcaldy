<?php
declare(strict_types=1);

/**
 * 0017 (6 Dec): patient names are stored encrypted (security hardening S2, names; CONTRACT M40;
 * docs/NAME_ENCRYPTION.md).
 *
 * - lead.name_enc, lead.first_name_enc, person.first_name_enc, person.last_name_enc: bound values (Crypto::BOUND
 *   and Crypto::NAMES; format 0x03 of 0016_bind_field_encryption, padded to 64 bytes, bound to table, column and row).
 *   Runs after 0016's re-seal, which skips these columns: names are only ever written bound.
 * - lead.name_hmac, person.name_hmac: the one exact-match index of the normalised full name (Crypto::nameIndex),
 *   used only for "same name and postcode" (R18) and the name + date-of-birth duplicate check. There is no
 *   partial-name index: search decrypts and checks in PHP (KD\Domain\Names::search).
 * - The old plain columns (lead.name, first_name, name_norm; person.first_name, last_name, name_norm) become NULL-able:
 *   from now on Lead Desk writes only the encrypted columns and sets the plain ones to NULL (KD\Domain\Names). Names
 *   saved before this migration are encrypted by `php app/cron.php backfill` (a migration only returns SQL, so it
 *   cannot encrypt). 0018 then drops the plain columns, and only once none of them holds a value.
 *
 * The three states (Lead Desk works in each): before 0017 plain only; after 0017 encrypted, else plain for rows not
 * yet backfilled; after 0018 encrypted only. Each step checks information_schema first, so a re-run is a no-op.
 * SQL only.
 */

return (static function (): array {
    $col = static function (string $table, string $column): ?array {
        $r = KD\Core\Db::one(
            'SELECT IS_NULLABLE, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
            ['t' => $table, 'c' => $column]
        );
        return $r ?: null;
    };
    $key = static function (string $table, string $name): bool {
        return KD\Core\Db::val(
            'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :k',
            ['t' => $table, 'k' => $name]
        ) > 0;
    };
    $plan = [
        'lead' => [
            'add' => ['name_enc' => ['VARBINARY(1024)', 'name'], 'first_name_enc' => ['VARBINARY(512)', 'first_name'], 'name_hmac' => ['BINARY(32)', 'name_norm']],
            'nullable' => ['name' => 'VARCHAR(160)', 'first_name' => 'VARCHAR(80)', 'name_norm' => 'VARCHAR(160)'],
            'key' => 'ix_lead_name_hmac',
        ],
        'person' => [
            'add' => ['first_name_enc' => ['VARBINARY(512)', 'first_name'], 'last_name_enc' => ['VARBINARY(512)', 'last_name'], 'name_hmac' => ['BINARY(32)', 'name_norm']],
            'nullable' => ['name_norm' => 'VARCHAR(160)'],
            'key' => 'ix_person_name_hmac',
        ],
    ];
    $sql = [];
    foreach ($plan as $table => $p) {
        $parts = [];
        foreach ($p['add'] as $c => [$type, $after]) {
            if ($col($table, $c) === null) {
                $parts[] = "ADD COLUMN `$c` $type NULL" . ($col($table, $after) !== null ? " AFTER `$after`" : '');
            }
        }
        foreach ($p['nullable'] as $c => $type) {
            $cur = $col($table, $c);
            if ($cur !== null && $cur['IS_NULLABLE'] === 'NO') {
                $parts[] = "MODIFY `$c` $type NULL DEFAULT NULL";
            }
        }
        if ($parts !== []) {
            $sql[] = "ALTER TABLE `$table` " . implode(', ', $parts);
        }
        if (!$key($table, $p['key'])) {
            $sql[] = "ALTER TABLE `$table` ADD KEY `{$p['key']}` (name_hmac)";
        }
    }
    return $sql;
})();
