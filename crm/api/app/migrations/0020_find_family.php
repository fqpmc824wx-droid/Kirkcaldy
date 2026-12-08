<?php
declare(strict_types=1);

/**
 * 0020 (6 Dec, finding people and family fields; runs after 0016 (re-seal) and 0017/0018 (encrypted names)):
 *  - lead.family_more_asked_at / family_more_answer: when a caller asked "anyone else at home?" and what they said
 *    (no_one | added). A household leaves the Calls categories "Anyone else in the family?" and "Never asked about
 *    family" once this is set (POST /api/leads/{id}/family-asked, or adding a family member).
 *  - person.relationship (partner | child | parent | sibling | other, optional) and the family member's phone:
 *    phone_same (1 = uses the main person's number, 0 = their own or none, NULL = not asked), phone_enc
 *    (a bound value, Crypto::BOUND, like every other number; blanked on erasure). No keyed index of that number: an
 *    earlier version added person.phone_hmac, which nothing read and which linked a family member to any sign-up with
 *    the same number in a database copy; 0024 drops it where it was made.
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
        // After the surname: last_name until 0018 drops it (an update in progress), last_name_enc from 0017 on.
        $after = $has('person', 'last_name_enc') ? 'last_name_enc' : 'last_name';
        $sql[] = "ALTER TABLE person ADD COLUMN relationship ENUM('partner','child','parent','sibling','other') NULL AFTER $after,
            ADD COLUMN phone_same TINYINT(1) NULL AFTER relationship,
            ADD COLUMN phone_enc VARBINARY(255) NULL AFTER phone_same";
    }
    return $sql;
})();
