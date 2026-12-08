<?php
declare(strict_types=1);

/**
 * 0010 (15 Nov): the switch "owner 2FA required" (owner_2fa_required; KD\Auth\OwnerTwoFactor, CONTRACT §4.0).
 *
 * Seeded ON, the same as the code's built-in default, so an install that existed before this update keeps asking
 * every owner for a code until the owner turns it off in Settings. A fresh install runs this too, and the installer
 * then records the owner's decision (15 Nov: off for now) when it finishes.
 */

$now = KD\Core\Clock::db();

return [
    "INSERT INTO setting (setting_key, value_json, version, updated_at, updated_by) VALUES ('owner_2fa_required', 'true', 1, '$now', 'system')
     ON DUPLICATE KEY UPDATE setting_key = setting_key",
];
