<?php
declare(strict_types=1);

namespace KD\Auth;

use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Request;
use KD\Core\Http\Response;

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
 */
final class SessionManager
{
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
            : (int)Config::get('session.absolute_hours', 12) * 3600;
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
            'csrf_token' => $csrf,
        ];
        $row['id'] = Db::insert('session', $row);
        // The columns the insert left to their defaults, so callers see a complete row.
        $row += ['reauth_at' => null, 'revoked_at' => null, 'revoked_reason' => null, 'device_label' => null,
            'is_clinic_device' => null, 'is_handset' => 0, 'paired_with_session_id' => null, 'mfa_failures' => 0];
        self::setCookie($res, $req, $raw, $lifetime);
        return ['row' => $row, 'csrf' => $csrf];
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
        $lifetime = (int)Config::get('session.absolute_hours', 12) * 3600;
        if ($state === 'active' && ($session['state'] ?? '') !== 'active') {
            // The 12-hour lifetime starts at full sign-in.
            $set['expires_at'] = Clock::db($now->modify("+$lifetime seconds"));
            $set['reauth_at'] = Clock::db($now);
        }
        Db::update('session', $set, 'id = :id', ['id' => (int)$session['id']]);
        $remaining = isset($set['expires_at']) ? $lifetime
            : max(60, Clock::fromDb($session['expires_at'])->getTimestamp() - $now->getTimestamp());
        self::setCookie($res, $req, $raw, $remaining);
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
        if ($s === null || $s['revoked_at'] !== null) {
            throw new HttpError(401, 'unauthenticated', 'Please sign in.');
        }
        $now = Clock::now();
        if (Clock::fromDb($s['expires_at']) <= $now) {
            throw new HttpError(401, 'session_expired', 'Your session has ended. Please sign in again.');
        }
        $user = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => (int)$s['user_id']]);
        if ($user === null || !(int)$user['active']) {
            throw new HttpError(401, 'unauthenticated', 'This login has been turned off. Ask Hamza.');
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
        if ($s['state'] !== 'active') {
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

    private static function setCookie(Response $res, Request $req, string $raw, int $maxAge): void
    {
        $res->cookie(self::cookieName(), $raw, ['maxAge' => $maxAge, 'secure' => self::cookieSecure($req), 'httpOnly' => true, 'sameSite' => 'Strict']);
    }
}
