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
use KD\Domain\Flags;

/**
 * Sign-in limits (§4.1, §10.2):
 *  - 5 sign-in failures (password or 2FA code) for one account FROM ONE CONNECTION (IP) in 15 minutes
 *    locks NEW sign-ins to that account from that connection for 15 minutes and raises a login_lockout flag for the
 *    owner. Someone who knows the owner's email can't lock her out from her own connection by guessing wrong from
 *    theirs (red-team R13), and every 15 minutes of wrong guesses still tells the owner.
 *  - login.account_max (default 30) failures for one account from ANY connections in the window lock the whole
 *    account (locked_until), so guessing spread over many connections is still stopped.
 *  - 20 failures from one IP in 15 minutes: 429 for that IP.
 *  - Inside a session she already has open (the idle curtain, re-auth), the account lock does not
 *    apply, so a guesser on the sign-in page can't throw Amy off mid-call. Those tries are counted
 *    on the session instead: 5 wrong ones sign that session out (sessionFail).
 * Counting is by email blind index, so an unknown email behaves exactly like
 * a known one (no account enumeration).
 * One-tap device links (CONTRACT §2.2): an unknown token is a 'link' failure for the per-IP limit only, and a device
 * sign-in is a 'link' ok row. Both always store email_hmac NULL, so a device sign-in never restarts the password
 * failure window (recentFailures only counts from a password or code success).
 */
final class LoginGuard
{
    public static function emailKey(string $email): string
    {
        return (string)Crypto::emailIndex($email);
    }

    /** Throws 429 when one connection has failed too often (any kind of try). */
    public static function ipCheck(string $ip): void
    {
        $window = (int)Config::get('login.window_minutes', 15);
        $since = Clock::db(Clock::now()->modify("-$window minutes"));
        $ipFails = (int)Db::val('SELECT COUNT(*) FROM login_attempt WHERE ip = :ip AND ok = 0 AND at > :s', ['ip' => $ip, 's' => $since]);
        if ($ipFails >= (int)Config::get('login.ip_max', 20)) {
            throw new HttpError(429, 'rate_limited', 'Too many tries from this connection. Wait 15 minutes.', ['retry_after' => $window * 60], ['Retry-After' => (string)($window * 60)]);
        }
    }

    /** Throws 429 / 403 account_locked before any sign-in password check. */
    public static function precheck(string $emailKey, string $ip, ?array $user): void
    {
        $now = Clock::now();
        self::ipCheck($ip);
        if ($user !== null && $user['locked_until'] !== null && Clock::fromDb($user['locked_until']) > $now) {
            throw self::lockedError($user['locked_until']);
        }
        // From this connection: 5 in the window. From all connections together: login.account_max.
        foreach ([[$ip, self::maxFailures()], [null, self::accountMax()]] as [$from, $max]) {
            if (self::recentFailures($emailKey, $from) >= $max) {
                $until = self::lastFailureAt($emailKey, $from)?->modify('+' . (int)Config::get('login.lock_minutes', 15) . ' minutes');
                if ($until !== null && $until > $now) {
                    throw self::lockedError(Clock::db($until));
                }
            }
        }
    }

    private static function maxFailures(): int
    {
        return max(1, (int)Config::get('login.max_failures', 5));
    }

    /** Failures from every connection together that lock the whole account (never fewer than the per-connection 5). */
    private static function accountMax(): int
    {
        return max(self::maxFailures(), (int)Config::get('login.account_max', 30));
    }

    /** Sign-in failures for this email in the window (since its last success); $ip: from that connection only. */
    public static function recentFailures(string $emailKey, ?string $ip = null): int
    {
        $window = (int)Config::get('login.window_minutes', 15);
        $since = Clock::now()->modify("-$window minutes");
        $lastOk = Db::val("SELECT MAX(at) FROM login_attempt WHERE email_hmac = :h AND ok = 1 AND kind IN ('password','totp')", ['h' => $emailKey]);
        if ($lastOk !== null && Clock::fromDb((string)$lastOk) > $since) {
            $since = Clock::fromDb((string)$lastOk);
        }
        // Sign-in tries only: in-session typos (unlock, re-auth) never feed the account lock.
        $p = ['h' => $emailKey, 's' => Clock::db($since)] + ($ip === null ? [] : ['ip' => $ip]);
        return (int)Db::val("SELECT COUNT(*) FROM login_attempt WHERE email_hmac = :h AND ok = 0 AND at > :s AND kind IN ('password','totp')"
            . ($ip === null ? '' : ' AND ip = :ip'), $p);
    }

    private static function lastFailureAt(string $emailKey, ?string $ip = null): ?\DateTimeImmutable
    {
        $v = Db::val("SELECT MAX(at) FROM login_attempt WHERE email_hmac = :h AND ok = 0 AND kind IN ('password','totp')" . ($ip === null ? '' : ' AND ip = :ip'),
            ['h' => $emailKey] + ($ip === null ? [] : ['ip' => $ip]));
        return $v === null ? null : Clock::fromDb((string)$v);
    }

    /** Record a failure; lock the account (and flag the owner) on the 5th. */
    public static function fail(string $emailKey, string $ip, ?array $user, string $kind = 'password'): void
    {
        Db::insert('login_attempt', [
            'email_hmac' => $emailKey,
            'ip' => $ip,
            'at' => Clock::db(),
            'ok' => 0,
            'kind' => $kind,
            'user_id' => $user['id'] ?? null,
        ]);
        Audit::record('login_fail', 'user', $user['public_id'] ?? null, null, ['kind' => $kind]);
        if ($user === null) {
            return;
        }
        Db::exec('UPDATE `user` SET failed_logins = failed_logins + 1 WHERE id = :id', ['id' => (int)$user['id']]);
        $fromHere = self::recentFailures($emailKey, $ip) >= self::maxFailures();
        $everywhere = self::recentFailures($emailKey) >= self::accountMax();
        if ($fromHere || $everywhere) {
            $until = Clock::db(Clock::now()->modify('+' . (int)Config::get('login.lock_minutes', 15) . ' minutes'));
            // New sign-ins are blocked (from this connection; from every one when the guesses come from many); sessions
            // already open stay (a guesser must not be able to throw Amy off mid-call). The owner can sign a user out
            // everywhere from Team.
            if ($everywhere) {
                Db::exec('UPDATE `user` SET locked_until = :u WHERE id = :id', ['u' => $until, 'id' => (int)$user['id']]);
            }
            Audit::record('login_lockout', 'user', (string)$user['public_id'], null, ['locked_until' => $until, 'scope' => $everywhere ? 'account' : 'connection']);
            $name = (string)$user['name'];
            Flags::raise('login_lockout', [
                'user_id' => (int)$user['id'],
                // A one-tap-link user has no password: the lock only stops password sign-in, their devices still work.
                'text' => ($user['sign_in_method'] ?? 'password') === 'link'
                    ? "Someone tried to sign in as $name with a password 5 times. $name uses a one-tap link, so their devices still work. Not expected? Check Team & logins › Devices."
                    : "$name's login is locked for 15 minutes after 5 wrong tries.",
                'dedupe_key' => 'user:' . $user['id'],
                'assignee' => 'owner',
            ]);
        }
    }

    /**
     * A wrong password or code inside an open session (idle curtain, re-auth). Recorded for the log and the
     * per-IP limit, counted on the session; the 5th signs that session out. The account lock is untouched.
     */
    public static function sessionFail(array $session, string $emailKey, string $ip, array $user, string $kind): void
    {
        Db::insert('login_attempt', [
            'email_hmac' => $emailKey, 'ip' => $ip, 'at' => Clock::db(), 'ok' => 0, 'kind' => $kind, 'user_id' => (int)$user['id'],
        ]);
        Audit::record('login_fail', 'user', (string)$user['public_id'], null, ['kind' => $kind]);
        Db::exec('UPDATE session SET mfa_failures = mfa_failures + 1 WHERE id = :id', ['id' => (int)$session['id']]);
        $n = (int)Db::val('SELECT mfa_failures FROM session WHERE id = :id', ['id' => (int)$session['id']]);
        if ($n >= (int)Config::get('login.max_failures', 5)) {
            SessionManager::revoke((int)$session['id'], 'too_many_reauth_failures');
            Audit::record('session_revoke', 'user', (string)$user['public_id'], null, ['reason' => 'too_many_reauth_failures']);
            throw new HttpError(401, 'unauthenticated', 'Too many wrong tries. Please sign in again.');
        }
    }

    public static function sessionOk(array $session): void
    {
        Db::exec('UPDATE session SET mfa_failures = 0 WHERE id = :id', ['id' => (int)$session['id']]);
    }

    public static function succeed(string $emailKey, string $ip, array $user, string $kind = 'password'): void
    {
        Db::insert('login_attempt', [
            'email_hmac' => $emailKey,
            'ip' => $ip,
            'at' => Clock::db(),
            'ok' => 1,
            'kind' => $kind,
            'user_id' => (int)$user['id'],
        ]);
        Db::exec('UPDATE `user` SET failed_logins = 0, locked_until = NULL WHERE id = :id', ['id' => (int)$user['id']]);
    }

    /** An unknown device-link token (bad format or no match): counts toward the per-IP limit only. */
    public static function linkFail(string $ip): void
    {
        Db::insert('login_attempt', [
            'email_hmac' => null, 'ip' => $ip, 'at' => Clock::db(), 'ok' => 0,
            // Before migration 0011 the kind has no 'link' (the update window): a NULL-email password row counts the same.
            'kind' => \KD\Core\Schema::deviceLinksReady() ? 'link' : 'password',
            'user_id' => null,
        ]);
        Audit::record('login_fail', 'user', null, null, ['kind' => 'link']);
    }

    /** A device sign-in through a one-tap link. Never touches failed_logins, locked_until or the password window. */
    public static function linkOk(array $user, string $ip): void
    {
        Db::insert('login_attempt', [
            'email_hmac' => null, 'ip' => $ip, 'at' => Clock::db(), 'ok' => 1, 'kind' => 'link', 'user_id' => (int)$user['id'],
        ]);
    }

    /** Owner clears a lockout early (Team › Unlock). */
    public static function clear(array $user): void
    {
        Db::exec('UPDATE `user` SET failed_logins = 0, locked_until = NULL WHERE id = :id', ['id' => (int)$user['id']]);
        // An ok row resets the failure window for this email.
        Db::insert('login_attempt', [
            'email_hmac' => self::emailKey((string)$user['email']),
            'ip' => Actor::current()->ip ?? '0.0.0.0',
            'at' => Clock::db(),
            'ok' => 1,
            'kind' => 'password',
            'user_id' => (int)$user['id'],
        ]);
        Flags::resolveByKey('login_lockout', 'user:' . $user['id'], 'Unlocked by the owner');
        Audit::record('login_unlock', 'user', (string)$user['public_id']);
    }

    private static function lockedError(string $untilDb): HttpError
    {
        return new HttpError(403, 'account_locked', 'Too many tries. Try again in 15 minutes, or ask Hamza.', ['locked_until' => Clock::iso($untilDb)]);
    }
}
