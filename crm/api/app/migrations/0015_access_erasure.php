<?php
declare(strict_types=1);

/**
 * 0015 (17 Nov): sign-in, token, erasure and bulk-read hardening (security hardening B5–B8,
 * docs/SECURITY-HARDENING-PLAN-2026-11-17.md; CONTRACT M35–M38).
 *
 * - recovery_code      single-use 2FA recovery codes (B5, V35): only an HMAC of each code is kept (Crypto::blindIndex
 *                      'recovery', so a database reader cannot try the 10^12 codes offline); used_at marks one used.
 * - api_token_ip       the connections each API token has been used from (an HMAC of the IP, never the IP), so a use
 *                      from a new one raises an owner flag (B6, V37).
 * - flag.kind          gains 'security' (a new token, a new login, a sign-in from a new device or connection, a token
 *                      used from a new connection, a token about to end, tokens turned off by a password change) and
 *                      'bulk_access' (a session or Claude read too many records, B8), appended to the column's CURRENT
 *                      type so every earlier value is kept.
 *
 * No backfill: an older token whose scopes have no end date is read as ending api.token_days after it was made
 * (ApiTokens::scopeExpiry), so nothing has to be rewritten. Each step checks information_schema first, so a re-run is
 * a no-op. SQL only, like 0011–0014.
 */

return (static function (): array {
    $table = static function (string $t): bool {
        return KD\Core\Db::val(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t',
            ['t' => $t]
        ) > 0;
    };
    $T = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $sql = [];
    if (!$table('recovery_code')) {
        $sql[] = 'CREATE TABLE recovery_code (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            code_hmac BINARY(32) NOT NULL,
            created_at DATETIME(3) NOT NULL,
            used_at DATETIME(3) NULL,
            UNIQUE KEY uq_recovery_code (user_id, code_hmac),
            CONSTRAINT fk_recovery_user FOREIGN KEY (user_id) REFERENCES `user` (id)
        )' . $T;
    }
    if (!$table('api_token_ip')) {
        $sql[] = 'CREATE TABLE api_token_ip (
            token_id BIGINT UNSIGNED NOT NULL,
            ip_hmac BINARY(32) NOT NULL,
            first_seen_at DATETIME(3) NOT NULL,
            last_seen_at DATETIME(3) NOT NULL,
            PRIMARY KEY (token_id, ip_hmac),
            CONSTRAINT fk_token_ip_token FOREIGN KEY (token_id) REFERENCES api_token (id)
        )' . $T;
    }
    $flagKind = (string)(KD\Core\Db::val(
        "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'flag' AND COLUMN_NAME = 'kind'"
    ) ?? '');
    $add = array_values(array_filter(['security', 'bulk_access'], static fn($k) => $flagKind !== '' && !str_contains($flagKind, "'$k'")));
    if ($add !== []) {
        $sql[] = 'ALTER TABLE flag MODIFY kind ' . substr($flagKind, 0, -1) . ",'" . implode("','", $add) . "') NOT NULL";
    }
    return $sql;
})();
