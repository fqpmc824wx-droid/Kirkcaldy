<?php
declare(strict_types=1);

/**
 * 0012 (17 Nov): the audit allow-list and encrypted error text (security hardening B1 and B9/V14,
 * docs/SECURITY-HARDENING-PLAN-2026-11-17.md; CONTRACT M31).
 *
 * - audit.ctx_json             the value hashes of the request context ({"reason":{"$v":…},"ip":…,"user_agent":…}).
 *                              The values themselves are encrypted in audit_value ("@reason", "@ip", "@user_agent").
 *                              Rows written from now on use the kd-audit-v3 hash and leave ip, user_agent and reason
 *                              NULL; older rows keep their v2 hash and still verify.
 * - person.dentally_error_enc  what Dentally said, encrypted (it can name the patient). dentally_error stays for older
 *                              rows and is written NULL from now on.
 * - claude_run.errors_enc      Claude's per-run errors, encrypted; error_count is what non-owners see.
 * - flag.kind                  gains 'unreadable' (a stored value that no longer decrypts; V17), appended to the column's
 *                              CURRENT type so every earlier value is kept.
 *
 * No backfill: go-live is a fresh install after this migration (the plan's general rules), so no test-era plain value
 * stays in the chain. Each step checks information_schema first, so a re-run is a no-op. SQL only, like 0011.
 */

return (static function (): array {
    $has = static function (string $table, string $column): bool {
        return KD\Core\Db::val(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
            ['t' => $table, 'c' => $column]
        ) > 0;
    };
    $sql = [];
    if (!$has('audit', 'ctx_json')) {
        $sql[] = 'ALTER TABLE audit ADD COLUMN ctx_json JSON NULL AFTER reason';
    }
    if (!$has('person', 'dentally_error_enc')) {
        $sql[] = 'ALTER TABLE person ADD COLUMN dentally_error_enc BLOB NULL AFTER dentally_error';
    }
    if (!$has('claude_run', 'errors_enc')) {
        $sql[] = 'ALTER TABLE claude_run ADD COLUMN errors_enc BLOB NULL AFTER errors_json';
    }
    if (!$has('claude_run', 'error_count')) {
        $sql[] = 'ALTER TABLE claude_run ADD COLUMN error_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER errors_enc';
    }
    $flagKind = (string)(KD\Core\Db::val(
        "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'flag' AND COLUMN_NAME = 'kind'"
    ) ?? '');
    if ($flagKind !== '' && !str_contains($flagKind, "'unreadable'")) {
        $sql[] = 'ALTER TABLE flag MODIFY kind ' . substr($flagKind, 0, -1) . ",'unreadable') NOT NULL";
    }
    return $sql;
})();
