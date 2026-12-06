<?php
declare(strict_types=1);

/**
 * 0020 (6 Dec, finding people and family fields; 0016–0019 are kept for another branch):
 *  - lead.family_more_asked_at / family_more_answer: when a caller asked "anyone else at home?" and what they said
 *    (no_one | added). A household leaves the Calls categories "Anyone else in the family?" and "Never asked about
 *    family" once this is set (POST /api/leads/{id}/family-asked, or adding a family member).
 *  - person.relationship (partner | child | parent | sibling | other, optional) and the family member's phone:
 *    phone_same (1 = uses the main person's number, 0 = their own or none, NULL = not asked), phone_enc / phone_hmac
 *    (encrypted like every other number; blanked on erasure).
 *
 * Checks information_schema first, so a re-run is a no-op. SQL only.
 */

return (static function (): array {
    $has = static fn(string $t, string $c): bool => (int)KD\Core\Db::val(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
        ['t' => $t, 'c' => $c]
    ) > 0;
    $sql = [];
    if (!$has('lead', 'family_more_asked_at')) {
        $sql[] = "ALTER TABLE `lead` ADD COLUMN family_more_asked_at DATETIME(3) NULL AFTER family_closed,
            ADD COLUMN family_more_answer ENUM('no_one','added') NULL AFTER family_more_asked_at";
        // A household already marked "That's everyone" has answered the question.
        $sql[] = "UPDATE `lead` SET family_more_asked_at = updated_at, family_more_answer = 'no_one' WHERE family_closed = 1 AND family_more_asked_at IS NULL";
    }
    if (!$has('person', 'relationship')) {
        $sql[] = "ALTER TABLE person ADD COLUMN relationship ENUM('partner','child','parent','sibling','other') NULL AFTER last_name,
            ADD COLUMN phone_same TINYINT(1) NULL AFTER relationship,
            ADD COLUMN phone_enc VARBINARY(255) NULL AFTER phone_same,
            ADD COLUMN phone_hmac BINARY(32) NULL AFTER phone_enc";
    }
    return $sql;
})();
