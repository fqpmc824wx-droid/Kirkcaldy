<?php
declare(strict_types=1);

/**
 * 0011 (16 Nov): no-password device links (CONTRACT §2.2, M30). The owner, 16 Nov: "I don't even want there to be a
 * password…"; he chose one-tap links: one per person, single use, 24 h; the device stays signed in for 90 days
 * (30 days unused signs it out).
 *
 * - user.sign_in_method      'password' (every existing user, and the installer's owner) or 'link'
 * - session.kind             'password' (every existing session) or 'device' (made by a device link)
 * - invite_link.purpose      gains 'device'; used_session_id records the session the link made (no foreign key:
 *                            the cron deletes old sessions)
 * - login_attempt.kind       gains 'link' (unknown-token misses, and device sign-ins; email_hmac always NULL)
 * - flag.kind                gains 'new_device', appended to the column's CURRENT type so 'meta_down' (0008) and
 *                            any later value are kept
 * - settings                 device_session_days = 90, device_idle_days = 30 (a changed value survives a re-run)
 *
 * Each step checks information_schema first (MySQL 8 has no ADD COLUMN IF NOT EXISTS), so a re-run, or a run after a
 * half-applied attempt, is a no-op on MariaDB 10.6+ and MySQL 8. A list of statements, not a callable: Migrator
 * wraps callables in a transaction and DDL auto-commits. Built inside a closure because `require` runs this file in
 * Migrator::run()'s own scope, where a variable named like one of its locals would corrupt its loop.
 */

return (static function (): array {
    $info = static function (string $table, string $column): ?string {
        $v = KD\Core\Db::val(
            'SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
            ['t' => $table, 'c' => $column]
        );
        return $v === null ? null : (string)$v;
    };
    $now = KD\Core\Clock::db();
    $sql = [];
    if ($info('user', 'sign_in_method') === null) {
        $sql[] = "ALTER TABLE `user` ADD COLUMN sign_in_method ENUM('password','link') NOT NULL DEFAULT 'password' AFTER role";
    }
    if ($info('session', 'kind') === null) {
        $sql[] = "ALTER TABLE session ADD COLUMN kind ENUM('password','device') NOT NULL DEFAULT 'password' AFTER state";
    }
    if (!str_contains((string)$info('invite_link', 'purpose'), "'device'")) {
        $sql[] = "ALTER TABLE invite_link MODIFY COLUMN purpose ENUM('invite','reset','device') NOT NULL";
    }
    if ($info('invite_link', 'used_session_id') === null) {
        $sql[] = 'ALTER TABLE invite_link ADD COLUMN used_session_id BIGINT UNSIGNED NULL AFTER used_at';
    }
    if (!str_contains((string)$info('login_attempt', 'kind'), "'link'")) {
        $sql[] = "ALTER TABLE login_attempt MODIFY COLUMN kind ENUM('password','totp','unlock','reauth','link') NOT NULL DEFAULT 'password'";
    }
    $flagKind = (string)$info('flag', 'kind'); // e.g. enum('ask_hamza',…,'meta_down')
    if ($flagKind !== '' && !str_contains($flagKind, "'new_device'")) {
        $sql[] = 'ALTER TABLE flag MODIFY kind ' . substr($flagKind, 0, -1) . ",'new_device') NOT NULL";
    }
    foreach (['device_session_days' => '90', 'device_idle_days' => '30'] as $key => $value) {
        $sql[] = "INSERT INTO setting (setting_key, value_json, version, updated_at, updated_by) VALUES ('$key', '$value', 1, '$now', 'system')
         ON DUPLICATE KEY UPDATE setting_key = setting_key";
    }
    return $sql;
})();
