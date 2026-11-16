<?php
declare(strict_types=1);

namespace KD\Auth;

use KD\Domain\Settings;

/**
 * The one switch "owner 2FA required" (setting `owner_2fa_required`, CONTRACT §4.0, DESIGN §10.2).
 *
 * The owner, 15 Nov: "Forget all this two factor right, that can be done later. I just want it live for the caller."
 *
 * - The code's built-in default is ON (required). Only an explicit JSON `false` in the setting turns it off:
 *   a missing row, `null` or anything else counts as required.
 * - Migration 0010 seeds the row ON, so an install that existed before this update keeps today's behaviour.
 * - The installer records it OFF when it finishes (whether the owner skips the 2-step code or sets it up).
 * - The owner turns it on or off in Settings › Team & logins (PATCH /api/settings, re-auth, audited). No redeploy.
 *
 * What it changes, and nothing else:
 *   OFF  an owner without TOTP signs in straight to an `active` session with email + password, and making
 *        someone an owner no longer needs their 2FA first. Anyone who has TOTP turned on is still asked for
 *        the code: an enabled code is never skipped.
 *   ON   exactly as before: an owner without TOTP gets a `totp_setup` session that can only set it up.
 *        An owner who was already signed in without a code when it was turned on is moved to that same
 *        set-up (SessionManager backstop, MeController::payload), never locked out.
 */
final class OwnerTwoFactor
{
    public const KEY = 'owner_2fa_required';
    /** Safe and explicit: required unless the setting says otherwise. */
    public const DEFAULT = true;

    public static function required(): bool
    {
        return Settings::get(self::KEY, self::DEFAULT) !== false;
    }

    /** An owner who must set up TOTP before anything else: only while the switch is ON. */
    public static function setupNeeded(array $user): bool
    {
        return ($user['role'] ?? '') === 'owner' && !(int)($user['totp_enabled'] ?? 0) && self::required();
    }
}
