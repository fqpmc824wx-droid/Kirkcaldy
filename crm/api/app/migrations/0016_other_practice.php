<?php
declare(strict_types=1);

/**
 * 0016 (6 Dec, Calls redesign): lead.other_practice_enc, an optional staff-only line such as
 * "Also a patient at Glenrothes Dental House". Stored only encrypted (like the 0013 notes), shown to signed-in
 * staff on the Calls screen when it is set, edited through PATCH /api/leads/{id} {other_practice}, audited as a
 * personal field, blanked on erasure, never sent to Claude, the change feed or a text.
 *
 * Checks information_schema first, so a re-run is a no-op. SQL only.
 */

return (static function (): array {
    $has = (int)KD\Core\Db::val(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lead' AND COLUMN_NAME = 'other_practice_enc'"
    ) > 0;
    return $has ? [] : ['ALTER TABLE `lead` ADD COLUMN other_practice_enc BLOB NULL AFTER background_notes_enc'];
})();
