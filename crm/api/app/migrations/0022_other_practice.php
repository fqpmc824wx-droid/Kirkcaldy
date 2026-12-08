<?php
declare(strict_types=1);

/**
 * 0022 (6 Dec, Calls redesign; first numbered 0016, renumbered as 0016–0019 are kept for another branch): lead.other_practice_enc, an optional staff-only line such as
 * "Also a patient at Glenrothes Dental House". Stored only encrypted, as a bound value (Crypto::BOUND, like the 0013 notes since 0016), shown to signed-in
 * staff on the Calls screen when it is set, edited through PATCH /api/leads/{id} {other_practice}, audited as a
 * personal field, blanked on erasure, never sent to Claude, the change feed or a text.
 *
 * Checks information_schema first, so a re-run is a no-op (a test database that ran it as 0016 runs it again
 * harmlessly as 0022). SQL only.
 */

return (static function (): array {
    $has = (int)KD\Core\Db::val(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lead' AND COLUMN_NAME = 'other_practice_enc'"
    ) > 0;
    return $has ? [] : ['ALTER TABLE `lead` ADD COLUMN other_practice_enc BLOB NULL AFTER background_notes_enc'];
})();
