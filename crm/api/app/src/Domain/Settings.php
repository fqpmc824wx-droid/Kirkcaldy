<?php
declare(strict_types=1);

namespace KD\Domain;

use KD\Auth\OwnerTwoFactor;
use KD\Core\Actor;
use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Json;

/** Key-value settings (§6.10) with validation of the owner-editable ones. */
final class Settings
{
    /** @var array<string,mixed>|null */
    private static ?array $cache = null;

    /** Keys any signed-in user may read (reception sees calling hours and rules read-only). */
    public const PUBLIC_KEYS = [
        'calling_window_start', 'calling_window_end', 'last_callback_time', 'practice_mode',
        'claude_paused', 'hold_text_minutes', 'cooloff_hours',
    ];

    /** Keys the owner may change through PATCH /api/settings. */
    public const EDITABLE = [
        'calling_window_start', 'calling_window_end', 'last_callback_time', 'hold_text_minutes',
        'cooloff_hours', 'text_cost_pence', 'import_scope_expires_at', 'owner_2fa_required',
        'device_session_days', 'device_idle_days',
        // Numbers targets (redesign): owner only, audited like every setting; null clears a target.
        'target_patients_day', 'target_complete_pct', 'target_calls_day', 'target_details_day', 'goal_total', 'goal_date',
    ];
    /** Changing these also needs a password or code in the last 5 minutes (AdminController::updateSettings). */
    public const REAUTH_KEYS = ['import_scope_expires_at', 'owner_2fa_required', 'device_session_days', 'device_idle_days'];
    /** Claude's import permission is a one-off: it can be moved, but never more than 14 days ahead. */
    public const IMPORT_MAX_DAYS = 14;

    public static function get(string $key, mixed $default = null): mixed
    {
        self::load();
        return array_key_exists($key, self::$cache) ? self::$cache[$key] : $default;
    }

    /** @return array<string,mixed> */
    public static function all(): array
    {
        self::load();
        return self::$cache;
    }

    /** Write one setting and audit it. Callers validate first (or use update()). */
    public static function put(string $key, mixed $value, ?string $reason = null): void
    {
        $before = self::get($key);
        $now = Clock::db();
        Db::exec(
            'INSERT INTO setting (setting_key, value_json, version, updated_at, updated_by) VALUES (:k, :v, 1, :t, :b)
             ON DUPLICATE KEY UPDATE value_json = VALUES(value_json), version = version + 1, updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)',
            ['k' => $key, 'v' => Json::encode($value), 't' => $now, 'b' => Actor::current()->tag()]
        );
        Audit::record('setting_change', 'setting', $key, [$key => $before], [$key => $value], ['reason' => $reason]);
        self::$cache = null;
    }

    /**
     * Validate and apply owner changes. Narrow-only window, cool-off never below 3 h.
     * @param array<string,mixed> $changes
     * @return array<string,mixed> the new values
     */
    public static function update(array $changes): array
    {
        $errors = [];
        foreach (array_keys($changes) as $k) {
            if (!in_array($k, self::EDITABLE, true)) {
                $errors[$k] = 'Not editable here.';
            }
        }
        $start = $changes['calling_window_start'] ?? self::get('calling_window_start', '08:00');
        $end = $changes['calling_window_end'] ?? self::get('calling_window_end', '21:00');
        $last = $changes['last_callback_time'] ?? self::get('last_callback_time', '20:45');
        foreach (['calling_window_start' => $start, 'calling_window_end' => $end, 'last_callback_time' => $last] as $k => $v) {
            if (!is_string($v) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) {
                $errors[$k] = 'Use a 24-hour time like 08:30.';
            }
        }
        if ($errors === []) {
            if ($start < '08:00') {
                $errors['calling_window_start'] = 'Calls can\'t start before 08:00.';
            }
            if ($end > '21:00') {
                $errors['calling_window_end'] = 'Calls can\'t go past 21:00.';
            }
            if ($start >= $end) {
                $errors['calling_window_end'] = 'The end must be after the start.';
            }
            if ($last > $end || $last < $start) {
                $errors['last_callback_time'] = 'The last call-back must be inside calling hours.';
            }
        }
        if (array_key_exists('cooloff_hours', $changes)) {
            $v = $changes['cooloff_hours'];
            if (!is_int($v) || $v < 3 || $v > 48) {
                $errors['cooloff_hours'] = 'At least 3 hours (it can be raised, never lowered).';
            }
        }
        if (array_key_exists('hold_text_minutes', $changes)) {
            $v = $changes['hold_text_minutes'];
            if (!is_int($v) || $v < 0 || $v > 240) {
                $errors['hold_text_minutes'] = 'Between 0 and 240 minutes.';
            }
        }
        if (array_key_exists('text_cost_pence', $changes)) {
            $v = $changes['text_cost_pence'];
            if ($v !== null && (!is_int($v) || $v < 0 || $v > 1000)) {
                $errors['text_cost_pence'] = 'Pence, for example 4.';
            }
        }
        // How long a no-password device stays signed in, and how long it may go unused (CONTRACT §2.2). Both apply at
        // once, to the sessions already open too (SessionManager::effectiveExpiry, deviceUnused).
        foreach (['device_session_days', 'device_idle_days'] as $k) {
            if (array_key_exists($k, $changes) && (!is_int($changes[$k]) || $changes[$k] < 1 || $changes[$k] > 90)) {
                $errors[$k] = 'Between 1 and 90 days.';
            }
        }
        foreach (['target_patients_day' => 500, 'target_calls_day' => 1000, 'target_details_day' => 500, 'goal_total' => 100000, 'target_complete_pct' => 100] as $k => $max) {
            if (array_key_exists($k, $changes) && $changes[$k] !== null && (!is_int($changes[$k]) || $changes[$k] < 1 || $changes[$k] > $max)) {
                $errors[$k] = $k === 'target_complete_pct' ? 'A percentage from 1 to 100.' : "A whole number from 1 to $max.";
            }
        }
        if (array_key_exists('goal_date', $changes) && $changes['goal_date'] !== null) {
            $v = $changes['goal_date'];
            $ok = is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4));
            if (!$ok) {
                $errors['goal_date'] = 'A date like 2027-01-31.';
            }
        }
        if (array_key_exists(OwnerTwoFactor::KEY, $changes) && !is_bool($changes[OwnerTwoFactor::KEY])) {
            $errors[OwnerTwoFactor::KEY] = 'On (true) or off (false).';
        }
        if (array_key_exists('import_scope_expires_at', $changes)) {
            $v = $changes['import_scope_expires_at'];
            try {
                $t = is_string($v) ? Clock::parseIso($v) : null;
            } catch (\Throwable) {
                $t = null;
            }
            if ($t === null) {
                $errors['import_scope_expires_at'] = 'A date and time, like 2026-11-23T12:00:00Z.';
            } elseif ($t <= Clock::now()) {
                $errors['import_scope_expires_at'] = 'That time has already passed.';
            } elseif ($t > Clock::now()->modify('+' . self::IMPORT_MAX_DAYS . ' days')) {
                $errors['import_scope_expires_at'] = 'At most ' . self::IMPORT_MAX_DAYS . ' days ahead: the import is a one-off.';
            } else {
                $changes['import_scope_expires_at'] = $t->setTimezone(Clock::utc())->format('Y-m-d\TH:i:s\Z');
            }
        }
        if ($errors !== []) {
            throw HttpError::validation($errors);
        }
        Db::tx(static function () use ($changes): void {
            foreach ($changes as $k => $v) {
                if (self::get($k) !== $v) {
                    self::put($k, $v, $k === OwnerTwoFactor::KEY
                        ? ($v ? 'Owner 2FA required: every owner needs a code' : 'Owner 2FA not required for now')
                        : null);
                    if ($k === 'import_scope_expires_at') {
                        \KD\Auth\ApiTokens::moveImportExpiry((string)$v); // Claude's live token follows the setting
                    }
                }
            }
        });
        return self::all();
    }

    public static function reset(): void
    {
        self::$cache = null;
    }

    private static function load(): void
    {
        if (self::$cache !== null) {
            return;
        }
        self::$cache = [];
        foreach (Db::all('SELECT setting_key, value_json FROM setting') as $r) {
            self::$cache[(string)$r['setting_key']] = Json::decode($r['value_json']);
        }
    }
}
