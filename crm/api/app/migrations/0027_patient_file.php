<?php
declare(strict_types=1);

/**
 * 0027 (7 Dec, V1.2 E2/E3/E5): the patient file's open questions, form answers and family hints.
 *
 *   activity.answered_at     when staff pressed "Answered" on an open question (a "They asked", a reply Claude read as
 *   activity.answered_by     a question, or an imported row tagged as one); who did ('claude' or the user's id). Not
 *                            personal: the question's words stay in text_enc and go on erasure as before.
 *   lead.form_answers_enc    what they actually typed on the sign-up form (who for, the exact number of people, any
 *                            names or message) as a JSON list of {label, value}, bound encrypted (Crypto::BOUND).
 *   lead.family_hints_enc    short hints for family members we don't have a name for yet ("Son, 9"), a JSON list,
 *                            bound encrypted; set by Claude or the import.
 *
 * Both lead columns are blanked on erasure (Erase::PLAN) and in the single-person export. Checks information_schema
 * first, so a re-run is a no-op (another branch's migration may take this number: the merger renumbers). SQL only.
 */

return (static function (): array {
    $has = static fn(string $t, string $c): bool => (int)KD\Core\Db::val(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
        ['t' => $t, 'c' => $c]
    ) > 0;
    $sql = [];
    $act = [];
    if (!$has('activity', 'answered_at')) {
        $act[] = 'ADD COLUMN answered_at DATETIME NULL';
    }
    if (!$has('activity', 'answered_by')) {
        $act[] = 'ADD COLUMN answered_by VARCHAR(32) NULL';
    }
    if ($act !== []) {
        $sql[] = 'ALTER TABLE `activity` ' . implode(', ', $act);
    }
    $lead = [];
    if (!$has('lead', 'form_answers_enc')) {
        $lead[] = 'ADD COLUMN form_answers_enc BLOB NULL';
    }
    if (!$has('lead', 'family_hints_enc')) {
        $lead[] = 'ADD COLUMN family_hints_enc BLOB NULL';
    }
    if ($lead !== []) {
        $sql[] = 'ALTER TABLE `lead` ' . implode(', ', $lead);
    }
    return $sql;
})();
