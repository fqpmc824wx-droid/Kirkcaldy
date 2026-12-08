<?php
declare(strict_types=1);

/**
 * 0024 (6 Dec, integration review): drops person.phone_hmac where an earlier 0020 made it.
 *
 * It was a keyed index of a family member's own number on the same 'phone' subkey as lead.phone_hmac. Nothing read
 * it (no duplicate check uses family numbers), and in a database copy alone it showed which family member had the
 * same number as another sign-up. The number itself stays only as person.phone_enc (a bound value). If a duplicate
 * check on family numbers is ever wanted, it gets its own column on purpose (CONTRACT M42).
 *
 * Checks information_schema first: a no-op on a fresh install (0020 no longer adds it) and on a re-run. SQL only.
 */

return (static function (): array {
    $has = (int)KD\Core\Db::val(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'person' AND COLUMN_NAME = 'phone_hmac'"
    ) > 0;
    return $has ? ['ALTER TABLE person DROP COLUMN phone_hmac'] : [];
})();
