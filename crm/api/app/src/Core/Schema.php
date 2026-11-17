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
    }
}
