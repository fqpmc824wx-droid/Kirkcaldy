<?php
declare(strict_types=1);

/**
 * 0026 (7 Dec, V1.2 B9): the "Hold – don't call" switch per person.
 *
 *   lead.hold_reason_enc  why they are on hold (required when it is switched on, e.g. "Hamza to decide",
 *                         "hearing impaired – text/email only"), bound encrypted (Crypto::BOUND) like the other notes.
 *   lead.hold_at          when it was switched on (UTC); NULL = not on hold. Held people never appear in Calls,
 *                         Ring today or Call-backs today (Queue, Lists, HomeController).
 *   lead.hold_by          who switched it on: the user's id (as lead.updated_by).
 *
 * All three are blanked on erasure (Erase::PLAN). Checks information_schema first, so a re-run is a no-op. SQL only.
 */

return (static function (): array {
    $has = static fn(string $c): bool => (int)KD\Core\Db::val(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lead' AND COLUMN_NAME = :c",
        ['c' => $c]
    ) > 0;
    $add = [];
    if (!$has('hold_reason_enc')) {
        $add[] = 'ADD COLUMN hold_reason_enc BLOB NULL';
    }
    if (!$has('hold_at')) {
        $add[] = 'ADD COLUMN hold_at DATETIME NULL';
    }
    if (!$has('hold_by')) {
        $add[] = 'ADD COLUMN hold_by VARCHAR(32) NULL';
    }
    return $add === [] ? [] : ['ALTER TABLE `lead` ' . implode(', ', $add)];
})();
