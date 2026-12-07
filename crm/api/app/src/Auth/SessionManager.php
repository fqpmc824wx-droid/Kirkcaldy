<?php
declare(strict_types=1);

namespace KD\Auth;

use KD\Core\Actor;
use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Request;
use KD\Core\Http\Response;
use KD\Domain\Settings;

/**
 * Server-side sessions (§10.2).
 *
 * Cookie: __Host-kd=<random 32 bytes, base64url>; Secure; HttpOnly; SameSite=Strict; Path=/
 * The database keeps only SHA-256(cookie value) in session.id_hash.
 *
 * States:
 *   mfa_pending  password accepted, TOTP code still needed (5 minutes)
 *   totp_setup   owner without TOTP while "owner 2FA required" is ON: may only set it up (OwnerTwoFactor)
 *   active       fully signed in (an owner without TOTP too, while the switch is OFF)
 * Idle lock: an active session with last_active_at older than 30 minutes answers
 * 401 idle_locked until POST /api/auth/unlock. Requests with the header
 * X-KD-Background: 1 (polls, lock heartbeats) never refresh last_active_at.
 * Absolute lifetime 12 hours from sign-in, then 401 session_expired.
 *
 * Device sessions (kind = 'device', CONTRACT §2.2): made by a no-password one-tap link. Never idle-locked and never
 * re-authed (there is no password); they last device_session_days (default 90, lowering it applies at once) and sign
 * themselves out after device_idle_days (default 30) without non-background activity. A password path never writes
 * session.kind (the column default covers it), so the old schema keeps working until migration 0011 runs.
 */
final class SessionManager
{
    /** How long a device cookie outlives its session (less than the cron's 30-day purge of ended rows). */
    public const DEVICE_COOKIE_GRACE_DAYS = 14;

    /** Owner password sessions (Hamza's own laptop): no 30-minute idle lock, last this many days, survive closing the browser. */
    public const OWNER_SESSION_DAYS = 30;

    /** Is this user the owner? */
    public static function isOwnerUser(int $userId): bool
    {
        return (string)Db::val('SELECT role FROM `user` WHERE id = :id', ['id' => $userId]) === 'owner';
    }

    /** An owner's password session: never idle-locked, OWNER_SESSION_DAYS long, persistent cookie. */
    public static function ownerStays(array $s): bool
    {
        return !self::isDevice($s) && self::isOwnerUser((int)$s['user_id']);
    }

    /** Full-session lifetime in seconds for this user (owner: OWNER_SESSION_DAYS, others: absolute_hours). */
    private static function activeLifetime(int $userId): int
    {
        return self::isOwnerUser($userId)
            ? self::OWNER_SESSION_DAYS * 86400
            : (int)Config::get('session.absolute_hours', 12) * 3600;
    }

    public static function cookieName(): string
    {
        return (string)Config::get('session.cookie', '__Host-kd');
    }

    /** Secure cookies everywhere except plain-http local dev. */
    public static function cookieSecure(Request $req): bool
    {
        if ($req->https) {
            return true;
        }
        return Config::isProduction();
    }

    /**
     * Create a session and set the cookie on $res.
     * @return array{row:array<string,mixed>, csrf:string}
     */
    public static function create(int $userId, string $state, Request $req, Response $res): array
    {
        $raw = Crypto::token(32);
        $csrf = bin2hex(random_bytes(32));
        $now = Clock::now();
        $lifetime = $state === 'mfa_pending'
            ? (int)Config::get('session.mfa_pending_minutes', 5) * 60
            : self::activeLifetime($userId);
        $owner = $state !== 'mfa_pending' && self::isOwnerUser($userId);
        $row = [
            'id_hash' => Crypto::sha256($raw),
            'user_id' => $userId,
            'state' => $state,
            'created_at' => Clock::db($now),
            'last_seen_at' => Clock::db($now),
            'last_active_at' => Clock::db($now),
            'expires_at' => Clock::db($now->modify("+$lifetime seconds")),
            'ip' => $req->ip,
            'user_agent' => $req->userAgent(),
            'device_label' => mb_substr(DeviceName::of((string)$req->userAgent()), 0, 80),
            'csrf_token' => $csrf,
        ];
        if ($state === 'totp_setup') {
            // The password was typed a moment ago: it counts as the re-auth the code's set-up needs (V35), for 5 minutes.
            $row['reauth_at'] = Clock::db($now);
        }
        $row['id'] = Db::insert('session', $row);
        // The columns the insert left to their defaults, so callers see a complete row.
        $row += ['kind' => 'password', 'reauth_at' => null, 'revoked_at' => null, 'revoked_reason' => null,
            'is_clinic_device' => null, 'is_handset' => 0, 'paired_with_session_id' => null, 'mfa_failures' => 0];
        // A browser-session cookie (no Max-Age, V25): closing the browser ends it; the server still enforces
        // the 12 hours and the 30-minute idle lock.
        // The owner's cookie is persistent so closing the laptop's browser doesn't sign Hamza out.
        self::setCookie($res, $req, $raw, $owner ? $lifetime : null);
        return ['row' => $row, 'csrf' => $csrf];
    }

    /** device_session_days, clamped to 1–90. */
    public static function deviceDays(): int
    {
        return max(1, min(90, (int)Settings::get('device_session_days', 90)));
    }

    /** device_idle_days, clamped to 1–90. */
    public static function deviceIdleDays(): int
    {
        return max(1, min(90, (int)Settings::get('device_idle_days', 30)));
    }

    /**
     * A no-password device session (a one-tap link was used): active at once, never re-authed, a persistent cookie.
     * Callers check Schema::deviceLinksReady() first.
     * @return array{row:array<string,mixed>, csrf:string}
     */
    public static function createDevice(int $userId, Request $req, Response $res): array
    {
        $raw = Crypto::token(32);
        $csrf = bin2hex(random_bytes(32));
        $now = Clock::now();
        $lifetime = self::deviceDays() * 86400;
        $row = [
            'id_hash' => Crypto::sha256($raw),
            'user_id' => $userId,
            'state' => 'active',
            'kind' => 'device',
            'created_at' => Clock::db($now),
            'last_seen_at' => Clock::db($now),
            'last_active_at' => Clock::db($now),
            'expires_at' => Clock::db($now->modify("+$lifetime seconds")),
            'ip' => $req->ip,
            'user_agent' => $req->userAgent(),
            'device_label' => mb_substr(DeviceName::of((string)$req->userAgent()), 0, 80),
            'csrf_token' => $csrf,
        ];
        $row['id'] = Db::insert('session', $row);
        $row += ['reauth_at' => null, 'revoked_at' => null, 'revoked_reason' => null,
            'is_clinic_device' => null, 'is_handset' => 0, 'paired_with_session_id' => null, 'mfa_failures' => 0];
        // The cookie outlives the session by DEVICE_COOKIE_GRACE_DAYS: the server enforces the end (effectiveExpiry),
        // and a cookie still sent after it gets session_expired with sign_in:"link", so the device shows "Ask Hamza
        // for a new link" instead of a password form. The cron keeps the row 30 days past its end.
        self::setCookie($res, $req, $raw, $lifetime + self::DEVICE_COOKIE_GRACE_DAYS * 86400);
        return ['row' => $row, 'csrf' => $csrf];
    }

    public static function isDevice(array $s): bool
    {
        return ($s['kind'] ?? 'password') === 'device';
    }

    /** When the session ends: for a device session min(expires_at, created_at + the CURRENT device_session_days). */
    public static function effectiveExpiry(array $s): \DateTimeImmutable
    {
        $exp = Clock::fromDb((string)$s['expires_at']);
        if (self::isDevice($s)) {
            $cap = Clock::fromDb((string)$s['created_at'])->modify('+' . self::deviceDays() . ' days');
            if ($cap < $exp) {
                return $cap;
            }
        }
        return $exp;
    }

    /** A device session that has gone device_idle_days without non-background activity. */
    public static function deviceUnused(array $s): bool
    {
        return self::isDevice($s)
            && Clock::fromDb((string)$s['last_active_at']) <= Clock::now()->modify('-' . self::deviceIdleDays() . ' days');
    }

    /**
     * Would this session let someone in (any state)? Not revoked, not past its effective expiry or the idle days,
     * the person still on. Enforces nothing (used by the public device-link screen).
     */
    public static function isLive(?array $s): bool
    {
        if ($s === null || $s['revoked_at'] !== null || self::effectiveExpiry($s) <= Clock::now() || self::deviceUnused($s)) {
            return false;
        }
        return (int)Db::val('SELECT active FROM `user` WHERE id = :id', ['id' => (int)$s['user_id']]) === 1;
    }

    /** @return list<array<string,mixed>> a person's live device sessions, least recently active first */
    public static function liveDevices(int $userId): array
    {
        $rows = Db::all(
            "SELECT * FROM session WHERE user_id = :u AND kind = 'device' AND revoked_at IS NULL AND expires_at > :n ORDER BY last_active_at, id",
            ['u' => $userId, 'n' => Clock::db()]
        );
        return array_values(array_filter($rows, static fn($r) => self::effectiveExpiry($r) > Clock::now() && !self::deviceUnused($r)));
    }

    /** At most session.device_max live device sessions: revoke the least recently active ones to make room for one more. */
    public static function enforceDeviceLimit(int $userId, string $userPub): void
    {
        $max = max(1, (int)Config::get('session.device_max', 5));
        $live = self::liveDevices($userId);
        while (count($live) >= $max) {
            $old = array_shift($live);
            self::revoke((int)$old['id'], 'device_limit');
            Audit::record('session_revoke', 'user', $userPub, null, ['count' => 1, 'scope' => 'device_limit', 'session' => (string)$old['id'], 'device' => $old['device_label']]);
        }
    }

    /** The shared session row for GET /api/me/sessions and GET /api/users/{id}/sessions. @return array<string,mixed> */
    public static function view(array $r, int $currentId): array
    {
        return [
            'id' => (string)$r['id'],
            'current' => (int)$r['id'] === $currentId,
            'kind' => (string)($r['kind'] ?? 'password'),
            'device' => DeviceName::of((string)$r['user_agent']),
            'created_at' => Clock::iso($r['created_at']),
            'last_active_at' => Clock::iso($r['last_active_at']),
            'last_seen_at' => Clock::iso($r['last_seen_at']),
            'expires_at' => Clock::isoOf(self::effectiveExpiry($r)),
            'ip' => $r['ip'],
            'is_clinic_device' => $r['is_clinic_device'] === null ? null : (bool)$r['is_clinic_device'],
            'is_handset' => (bool)$r['is_handset'],
        ];
    }

    /**
     * The re-auth check for sensitive actions (the Kernel's 'reauth' option and the three in-handler sites).
     * A device (link) session has no password to re-check: 403 ask_owner, never reauth_required.
     */
    public static function requireReauth(array $s, string $detail): void
    {
        if (self::isDevice($s)) {
            throw new HttpError(403, 'ask_owner', 'Only Hamza can do this. Ask Hamza.');
        }
        if (!self::hasRecentReauth($s)) {
            throw new HttpError(403, 'reauth_required', $detail);
        }
    }

    /**
     * Move a session to a new state with a fresh cookie and CSRF token (session-fixation defence).
     * @return array{row:array<string,mixed>, csrf:string}
     */
    public static function upgrade(array $session, string $state, Request $req, Response $res): array
    {
        $raw = Crypto::token(32);
        $csrf = bin2hex(random_bytes(32));
        $now = Clock::now();
        $set = [
            'id_hash' => Crypto::sha256($raw),
            'state' => $state,
            'csrf_token' => $csrf,
            'last_seen_at' => Clock::db($now),
            'last_active_at' => Clock::db($now),
        ];
        $lifetime = self::activeLifetime((int)$session['user_id']);
        if ($state === 'active' && ($session['state'] ?? '') !== 'active') {
            // The 12-hour lifetime starts at full sign-in.
            $set['expires_at'] = Clock::db($now->modify("+$lifetime seconds"));
            $set['reauth_at'] = Clock::db($now);
        }
        Db::update('session', $set, 'id = :id', ['id' => (int)$session['id']]);
        $remaining = isset($set['expires_at']) ? $lifetime
            : max(60, Clock::fromDb($session['expires_at'])->getTimestamp() - $now->getTimestamp());
        // Password sessions keep a browser-session cookie (V25); a device session keeps its persistent one.
        $persist = self::isDevice($session) || ($state !== 'mfa_pending' && self::ownerStays($session));
        self::setCookie($res, $req, $raw, $persist ? $remaining : null);
        return ['row' => array_merge($session, $set), 'csrf' => $csrf];
    }

    /** Look up the session from the cookie without enforcing anything. */
    public static function fromRequest(Request $req): ?array
    {
        $raw = $req->cookies[self::cookieName()] ?? null;
        if (!is_string($raw) || $raw === '' || strlen($raw) > 100) {
            return null;
        }
        return Db::one('SELECT * FROM session WHERE id_hash = :h', ['h' => Crypto::sha256($raw)]);
    }

    /**
     * Enforce the session rules for a route.
     * @param list<string> $states allowed states
     * @return array{session:array<string,mixed>, user:array<string,mixed>}
     */
    public static function authenticate(Request $req, array $states, bool $idleOk, bool $background): array
    {
        $s = self::fromRequest($req);
        if ($s === null) {
            throw new HttpError(401, 'unauthenticated', 'Please sign in.');
        }
        $device = self::isDevice($s);
        $link = $device ? ['sign_in' => 'link'] : [];
        if ($s['revoked_at'] !== null) {
            throw new HttpError(401, 'unauthenticated', $device ? 'You\'ve been signed out on this device. Ask Hamza for a new link.' : 'Please sign in.', $link);
        }
        $now = Clock::now();
        if (self::effectiveExpiry($s) <= $now) {
            throw $device
                ? new HttpError(401, 'session_expired', 'This device has been signed in for ' . self::deviceDays() . ' days, so it has signed itself out. Ask Hamza for a new link.', $link)
                : new HttpError(401, 'session_expired', 'Your session has ended. Please sign in again.');
        }
        $user = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => (int)$s['user_id']]);
        if ($user === null || !(int)$user['active']) {
            throw new HttpError(401, 'unauthenticated', 'This login has been turned off. Ask Hamza.', $link);
        }
        // Backstop (M30): a device session only for a link user whose role may use links; a password session never
        // for a link user. Anything else (a method switch or a role change the owner's routes would have revoked,
        // or a row forced in the database) is signed out here.
        $method = (string)($user['sign_in_method'] ?? 'password');
        if (($device && ($method !== 'link' || !Permissions::linkAllowed((string)$user['role']))) || (!$device && $method === 'link')) {
            self::revoke((int)$s['id'], 'sign_in_changed');
            Audit::record('session_revoke', 'user', (string)$user['public_id'], null, ['count' => 1, 'scope' => 'sign_in_changed', 'session' => (string)$s['id']]);
            throw new HttpError(401, 'unauthenticated', 'You\'ve been signed out on this device. Ask Hamza for a new link.', $method === 'link' ? ['sign_in' => 'link'] : []);
        }
        if (self::deviceUnused($s)) {
            self::revoke((int)$s['id'], 'device_unused');
            Audit::record('session_revoke', 'user', (string)$user['public_id'], null, ['count' => 1, 'scope' => 'device_unused', 'session' => (string)$s['id'], 'device' => $s['device_label'] ?? null]);
            throw new HttpError(401, 'session_expired', 'This device hasn\'t been used for ' . self::deviceIdleDays() . ' days, so it has signed itself out. Ask Hamza for a new link.', $link);
        }
        if (!in_array($s['state'], $states, true)) {
            if ($s['state'] === 'mfa_pending') {
                throw new HttpError(401, 'mfa_required', 'Enter the 6-digit code from your authenticator app.');
            }
            if ($s['state'] === 'totp_setup') {
                throw new HttpError(403, 'totp_setup_required', 'Set up your authenticator app first.');
            }
            throw new HttpError(401, 'unauthenticated', 'Please sign in.');
        }
        // Backstop for §10.2: while "owner 2FA required" is ON, an owner without 2FA may only set it up, whatever
        // state the session is in. This also catches an owner who was signed in without a code when the switch was
        // turned on: the routes that allow totp_setup (GET /api/me, the set-up itself, sign-out) still answer.
        $setupNeeded = $s['state'] === 'active' && OwnerTwoFactor::setupNeeded($user);
        if ($setupNeeded && !in_array('totp_setup', $states, true)) {
            throw new HttpError(403, 'totp_setup_required', 'Set up your authenticator app first.');
        }
        // Like a totp_setup session, that set-up is never idle-locked (the unlock route is closed to it).
        $idle = self::isIdle($s) && !$setupNeeded;
        if ($idle && !$idleOk) {
            throw new HttpError(401, 'idle_locked', 'Locked after 30 minutes. Enter your password to carry on.');
        }
        // Touch (throttled to one write per 15 s), never while idle-locked.
        $lastSeen = Clock::fromDb($s['last_seen_at']);
        $set = [];
        if ($now->getTimestamp() - $lastSeen->getTimestamp() >= 15) {
            $set['last_seen_at'] = Clock::db($now);
        }
        if (!$background && !$idle) {
            $lastActive = Clock::fromDb($s['last_active_at']);
            if ($now->getTimestamp() - $lastActive->getTimestamp() >= 15) {
                $set['last_active_at'] = Clock::db($now);
            }
        }
        if ($set !== []) {
            Db::update('session', $set, 'id = :id', ['id' => (int)$s['id']]);
            $s = array_merge($s, $set);
            if (isset($set['last_seen_at'])) {
                Db::exec('UPDATE `user` SET last_seen_at = :t WHERE id = :id', ['t' => $set['last_seen_at'], 'id' => (int)$user['id']]);
            }
        }
        return ['session' => $s, 'user' => $user];
    }

    public static function isIdle(array $s): bool
    {
        // No idle lock on a device session: there is no password to unlock it with (the phone's own lock is the guard).
        if ($s['state'] !== 'active' || self::isDevice($s)) {
            return false;
        }
        // No idle lock for the owner either (Hamza, 7 Dec: leaves his laptop running Claude, doesn't want to re-sign in).
        if (self::ownerStays($s)) {
            return false;
        }
        $idleSeconds = (int)Config::get('session.idle_minutes', 30) * 60;
        return Clock::now()->getTimestamp() - Clock::fromDb($s['last_active_at'])->getTimestamp() >= $idleSeconds;
    }

    public static function markActive(array $s): void
    {
        Db::update('session', ['last_active_at' => Clock::db(), 'last_seen_at' => Clock::db()], 'id = :id', ['id' => (int)$s['id']]);
    }

    public static function markReauth(array $s): void
    {
        Db::update('session', ['reauth_at' => Clock::db(), 'last_active_at' => Clock::db()], 'id = :id', ['id' => (int)$s['id']]);
    }

    public static function hasRecentReauth(array $s): bool
    {
        if ($s['reauth_at'] === null) {
            return false;
        }
        $window = (int)Config::get('session.reauth_minutes', 5) * 60;
        return Clock::now()->getTimestamp() - Clock::fromDb($s['reauth_at'])->getTimestamp() < $window;
    }

    public static function revoke(int $sessionId, string $reason): void
    {
        Db::exec(
            'UPDATE session SET revoked_at = :t, revoked_reason = :r WHERE id = :id AND revoked_at IS NULL',
            ['t' => Clock::db(), 'r' => $reason, 'id' => $sessionId]
        );
    }

    /** Revoke every session of a user, optionally keeping one. Returns how many. */
    public static function revokeAll(int $userId, string $reason, ?int $exceptSessionId = null): int
    {
        return Db::exec(
            'UPDATE session SET revoked_at = :t, revoked_reason = :r
              WHERE user_id = :u AND revoked_at IS NULL AND id <> :keep',
            ['t' => Clock::db(), 'r' => $reason, 'u' => $userId, 'keep' => $exceptSessionId ?? 0]
        );
    }

    public static function clearCookie(Response $res, Request $req): void
    {
        $res->cookie(self::cookieName(), '', ['maxAge' => 0, 'secure' => self::cookieSecure($req)]);
    }

    /** $maxAge null: a browser-session cookie (password sign-ins); a number: persistent (device sessions only). */
    private static function setCookie(Response $res, Request $req, string $raw, ?int $maxAge): void
    {
        $o = ['secure' => self::cookieSecure($req), 'httpOnly' => true, 'sameSite' => 'Strict'];
        if ($maxAge !== null) {
            $o['maxAge'] = $maxAge;
        }
        $res->cookie(self::cookieName(), $raw, $o);
    }
}
