<?php
declare(strict_types=1);

namespace KD\Core;

/**
 * What the database already has, for the minute between unpacking an update and running migrate.php
 * (DEPLOY "Updating later"): new code must keep working on the old schema.
 */
final class Schema
{
    private static ?bool $deviceLinks = null;
    private static ?bool $auditCtx = null;
    /** @var array<string,bool> "table.column" => exists */
    private static array $cols = [];
    /** @var array<string,bool> table => exists */
    private static array $tables = [];

    /** Migration 0015 (B5–B8: recovery codes, token connections, the security and bulk_access flags) has run. */
    public static function accessReady(): bool
    {
        return self::hasTable('recovery_code');
    }

    public static function hasTable(string $table): bool
    {
        if (!isset(self::$tables[$table])) {
            try {
                self::$tables[$table] = Db::val(
                    'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t',
                    ['t' => $table]
                ) > 0;
            } catch (\Throwable) {
                return false; // not memoised: the next call asks again
            }
        }
        return self::$tables[$table];
    }

    /** Migration 0013 (encrypted free text, B2) has run: lead.next_step_note_enc exists. Memoised per request. */
    public static function freeTextEncReady(): bool
    {
        return self::hasColumn('lead', 'next_step_note_enc');
    }

    /** Migration 0014 has not run yet: the old plain free-text columns (lead.next_step_note and the rest) still exist. */
    public static function freeTextPlainExists(): bool
    {
        return self::hasColumn('lead', 'next_step_note');
    }

    /** Migration 0017 (encrypted patient names, M40) has run: lead.name_enc exists. Memoised per request. */
    public static function namesEncReady(): bool
    {
        return self::hasColumn('lead', 'name_enc');
    }

    /** Migration 0018 has not run yet: the old plain name columns (lead.name and the rest) still exist. */
    public static function namesPlainExists(): bool
    {
        return self::hasColumn('lead', 'name');
    }

    public static function hasColumn(string $table, string $column): bool
    {
        $k = "$table.$column";
        if (!isset(self::$cols[$k])) {
            try {
                self::$cols[$k] = Db::val(
                    'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
                    ['t' => $table, 'c' => $column]
                ) > 0;
            } catch (\Throwable) {
                return false; // not memoised: the next call asks again
            }
        }
        return self::$cols[$k];
    }

    /** Migration 0012 (audit allow-list, B1) has run: audit.ctx_json exists. Memoised per request. */
    public static function auditCtxReady(): bool
    {
        if (self::$auditCtx === null) {
            try {
                self::$auditCtx = Db::val(
                    "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit' AND COLUMN_NAME = 'ctx_json'"
                ) > 0;
            } catch (\Throwable) {
                self::$auditCtx = false;
            }
        }
        return self::$auditCtx;
    }

    /** Migration 0011 (no-password device links) has run: session.kind exists. Memoised per request. */
    public static function deviceLinksReady(): bool
    {
        if (self::$deviceLinks === null) {
            try {
                self::$deviceLinks = Db::val(
                    "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'session' AND COLUMN_NAME = 'kind'"
                ) > 0;
            } catch (\Throwable) {
                self::$deviceLinks = false;
            }
        }
        return self::$deviceLinks;
    }

    /** Throws 503 updating when a device path is called before migration 0011. */
    public static function requireDeviceLinks(): void
    {
        if (!self::deviceLinksReady()) {
            throw new Http\HttpError(503, 'updating', 'Lead Desk is updating. Try again in a minute.', ['retry_after' => 60], ['Retry-After' => '60']);
        }
    }

    public static function reset(): void
    {
        self::$deviceLinks = null;
        self::$auditCtx = null;
        self::$cols = [];
        self::$tables = [];
    }
}
