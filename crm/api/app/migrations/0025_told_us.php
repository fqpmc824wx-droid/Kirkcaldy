<?php
declare(strict_types=1);

/**
 * 0025 (7 Dec, V1.2 F1/F3): "What they've told us" and the old tracker's checks.
 *
 *   lead.told_us_enc         one short note of what the patient has told us, kept current (overwritten), bound
 *                            encrypted (Crypto::BOUND) like the other notes; set by staff (PATCH /api/leads/{id}
 *                            {told_us}) or by Claude (upsert/import field told_us).
 *   lead.told_us_at          when it was last set (UTC).
 *   lead.told_us_by          who set it: 'claude' or the user's id (as lead.updated_by).
 *   lead.tracker_checks_enc  the old tracker's "needs" items the Lead Desk can't work out itself (a JSON list,
 *                            bound encrypted), shown under Still needed until staff clear them.
 *
 * All four are blanked on erasure (Erase::PLAN). Checks information_schema first, so a re-run is a no-op. SQL only.
 */

return (static function (): array {
    $has = static fn(string $c): bool => (int)KD\Core\Db::val(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lead' AND COLUMN_NAME = :c",
        ['c' => $c]
    ) > 0;
    $add = [];
    if (!$has('told_us_enc')) {
        $add[] = 'ADD COLUMN told_us_enc BLOB NULL';
    }
    if (!$has('told_us_at')) {
        $add[] = 'ADD COLUMN told_us_at DATETIME NULL';
    }
    if (!$has('told_us_by')) {
        $add[] = 'ADD COLUMN told_us_by VARCHAR(32) NULL';
    }
    if (!$has('tracker_checks_enc')) {
        $add[] = 'ADD COLUMN tracker_checks_enc BLOB NULL';
    }
    return $add === [] ? [] : ['ALTER TABLE `lead` ' . implode(', ', $add)];
})();
