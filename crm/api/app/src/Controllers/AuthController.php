<?php
declare(strict_types=1);

namespace KD\Controllers;

use KD\Auth\ApiTokens;
use KD\Auth\Ctx;
use KD\Auth\LoginGuard;
use KD\Auth\OwnerTwoFactor;
use KD\Auth\Passwords;
use KD\Auth\Permissions;
use KD\Auth\RecoveryCodes;
use KD\Auth\SessionManager;
use KD\Auth\Totp;
use KD\Core\Actor;
use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Request;
use KD\Core\Http\Response;
use KD\Core\RateLimiter;
use KD\Core\Schema;
use KD\Domain\Flags;

/** Sign-in, 2FA step, idle unlock, re-auth, sign-out, invite/reset links (CONTRACT.md §4). */
final class AuthController
{
    /** POST /api/auth/login {email, password} */
    public static function login(Request $req, Ctx $ctx): Response
    {
        $email = mb_strtolower(trim((string)$req->str('email', true, 190)));
        $password = (string)$req->str('password', true, 200);
        $key = LoginGuard::emailKey($email);
        $user = Db::one('SELECT * FROM `user` WHERE email = :e', ['e' => $email]);

        LoginGuard::precheck($key, $req->ip, $user);

        // The hash check always runs once, before any branching, so an unknown email, a link user (NULL hash: the
        // fixed dummy hash is checked instead) and a password user take the same time. A one-tap-link user never
        // signs in with a password (CONTRACT §2.2): exactly the answer an unknown email gets. A forced hash changes nothing.
        $passwordOk = Passwords::verify($password, $user['password_hash'] ?? null);
        $linkUser = $user !== null && ($user['sign_in_method'] ?? 'password') === 'link';
        if ($user === null || !$passwordOk || $linkUser) {
            LoginGuard::fail($key, $req->ip, $user, 'password');
            // The 5th failure locks: say so straight away.
            LoginGuard::precheck($key, $req->ip, $user === null ? null : Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => (int)$user['id']]));
            throw new HttpError(401, 'bad_credentials', 'Email or password not right.');
        }
        if (!(int)$user['active']) {
            throw new HttpError(403, 'account_inactive', 'This login has been turned off. Ask Hamza.');
        }
        if (Passwords::needsRehash((string)$user['password_hash'])) {
            Db::update('user', ['password_hash' => Passwords::hash($password)], 'id = :id', ['id' => (int)$user['id']]);
        }
        return self::startSession($req, $user, 'password');
    }

    /**
     * Shared by login and invite acceptance: picks the session state and records success.
     * Anyone with TOTP turned on is always asked for the code (mfa_pending), whatever the switch says.
     * An owner without TOTP gets a totp_setup session (it can only set it up) while "owner 2FA required" is ON;
     * while it is OFF (OwnerTwoFactor) the owner signs in straight to an active session, like reception.
     */
    public static function startSession(Request $req, array $user, string $how): Response
    {
        $state = (int)$user['totp_enabled'] ? 'mfa_pending' : (OwnerTwoFactor::setupNeeded($user) ? 'totp_setup' : 'active');
        $res = new Response(200);
        $s = SessionManager::create((int)$user['id'], $state, $req, $res);
        Actor::set(new Actor('user', (int)$user['id'], null, (int)$s['row']['id'], $req->ip, $req->userAgent()));
        if ($state === 'mfa_pending') {
            Audit::record('login_password_ok', 'user', (string)$user['public_id'], null, ['via' => $how]);
        } else {
            LoginGuard::succeed(LoginGuard::emailKey((string)$user['email']), $req->ip, $user);
            Db::update('user', ['last_login_at' => Clock::db()], 'id = :id', ['id' => (int)$user['id']]);
            // An owner let in without a second step (the switch is off) says so in the audit log.
            $noCode = $user['role'] === 'owner' && $state === 'active' ? ['owner_2fa_required' => false] : [];
            Audit::record('login', 'user', (string)$user['public_id'], null, ['via' => $how, 'state' => $state] + $noCode);
            self::newPlaceAlert($user, $req, (int)$s['row']['id']);
        }
        $body = ['state' => $state, 'csrf' => $s['csrf']];
        if ($state !== 'mfa_pending') {
            $fresh = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => (int)$user['id']]);
            $body['me'] = MeController::payload($fresh, $s['row'] + ['csrf_token' => $s['csrf']]);
        }
        $json = Response::json($body);
        $json->cookies = $res->cookies;
        return $json;
    }

    /** POST /api/auth/totp {code}  (session state mfa_pending). A 12-digit recovery code works once instead (B5). */
    public static function totp(Request $req, Ctx $ctx): Response
    {
        $code = (string)$req->str('code', true, 20);
        $user = $ctx->user;
        $session = $ctx->session;
        $key = LoginGuard::emailKey((string)$user['email']);
        LoginGuard::precheck($key, $req->ip, $user);

        $via = self::checkSecondStep($user, $code);
        if ($via === null) {
            LoginGuard::fail($key, $req->ip, $user, 'totp');
            Db::exec('UPDATE session SET mfa_failures = mfa_failures + 1 WHERE id = :id', ['id' => (int)$session['id']]);
            LoginGuard::precheck($key, $req->ip, Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => (int)$user['id']]));
            throw new HttpError(401, 'bad_code', 'That code didn\'t work. Check the time on your phone and try the newest code.');
        }
        Db::update('user', ['last_login_at' => Clock::db()], 'id = :id', ['id' => (int)$user['id']]);
        LoginGuard::succeed($key, $req->ip, $user, 'totp');
        $res = new Response(200);
        $up = SessionManager::upgrade($session, 'active', $req, $res);
        Audit::record('login', 'user', (string)$user['public_id'], null, ['via' => $via === 'recovery' ? 'password+recovery' : 'password+totp', 'state' => 'active']);
        self::newPlaceAlert($user, $req, (int)$session['id']);
        $fresh = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => (int)$user['id']]);
        $out = Response::json(['state' => 'active', 'csrf' => $up['csrf'], 'me' => MeController::payload($fresh, $up['row'])]);
        $out->cookies = $res->cookies;
        return $out;
    }

    /** POST /api/auth/unlock {password}  (idle lock curtain) */
    public static function unlock(Request $req, Ctx $ctx): array
    {
        $password = (string)$req->str('password', true, 200);
        $user = $ctx->user;
        $key = LoginGuard::emailKey((string)$user['email']);
        // Her own open session: only the per-IP limit applies, never the sign-in page's account lock.
        LoginGuard::ipCheck($req->ip);
        if (!Passwords::verify($password, $user['password_hash'])) {
            LoginGuard::sessionFail($ctx->session, $key, $req->ip, $user, 'unlock');
            throw new HttpError(401, 'bad_credentials', 'That password isn\'t right.');
        }
        LoginGuard::sessionOk($ctx->session);
        SessionManager::markActive($ctx->session);
        Audit::record('unlock', 'user', (string)$user['public_id']);
        return ['ok' => true];
    }

    /**
     * POST /api/auth/reauth {password} or {code}: opens a 5-minute window for sensitive actions.
     * With the 6-digit code on, only a code proves it (V36: a password alone is refused, not counted, so a watched or
     * reused password can't open the window): the authenticator's code, or one of the recovery codes (used up).
     */
    public static function reauth(Request $req, Ctx $ctx): array
    {
        $user = $ctx->user;
        $key = LoginGuard::emailKey((string)$user['email']);
        LoginGuard::ipCheck($req->ip);
        $password = $req->str('password', false, 200);
        $code = $req->str('code', false, 20);
        $totpOn = (int)$user['totp_enabled'] === 1;
        if ($totpOn && $code === null && $password !== null && RecoveryCodes::looksLike($password)) {
            $code = $password; // the app's one box sends a 12-digit recovery code as the "password"
        }
        if ($totpOn && $code === null) {
            throw HttpError::validation(['code' => self::CODE_ONLY], self::CODE_ONLY);
        }
        if (!$totpOn && $password === null) {
            throw HttpError::validation(['password' => 'Enter your password or a code.'], 'Enter your password.');
        }
        $via = $totpOn ? self::checkSecondStep($user, (string)$code) : (Passwords::verify((string)$password, $user['password_hash']) ? 'password' : null);
        if ($via === null) {
            LoginGuard::sessionFail($ctx->session, $key, $req->ip, $user, 'reauth');
            throw new HttpError(401, $totpOn ? 'bad_code' : 'bad_credentials', $totpOn ? 'That code didn\'t work.' : 'That password isn\'t right.');
        }
        LoginGuard::sessionOk($ctx->session);
        SessionManager::markReauth($ctx->session);
        Audit::record('reauth', 'user', (string)$user['public_id'], null, ['via' => $via]);
        $until = Clock::now()->modify('+' . (int)Config::get('session.reauth_minutes', 5) . ' minutes');
        return ['reauth_until' => Clock::isoOf($until)];
    }

    private const CODE_ONLY = 'Your 2-step code is on, so enter the 6-digit code from your authenticator app (or one of your recovery codes), not your password.';

    /**
     * The second step: the authenticator's 6-digit code (replay-protected) or, shaped like one, a recovery code (used
     * up, audited, and the owner told). Returns 'totp', 'recovery' or null.
     */
    public static function checkSecondStep(array $user, string $code): ?string
    {
        if (RecoveryCodes::looksLike($code)) {
            if (!RecoveryCodes::consume((int)$user['id'], $code)) {
                return null;
            }
            $left = RecoveryCodes::left((int)$user['id']);
            Audit::record('recovery_code_used', 'user', (string)$user['public_id'], null, ['count' => $left]);
            Flags::alert('security', 'recovery:' . $user['public_id'] . ':' . $left, $user['name'] . ' used a recovery code, '
                . Clock::london(Clock::now())->format('D j M H:i') . " ($left left). Not them? Team & logins › Reset 2FA.");
            return 'recovery';
        }
        $secret = Crypto::decrypt($user['totp_secret_enc']);
        $step = $secret === null ? null : Totp::verify($secret, $code, $user['totp_last_step'] === null ? null : (int)$user['totp_last_step']);
        if ($step === null) {
            return null;
        }
        Db::update('user', ['totp_last_step' => $step], 'id = :id', ['id' => (int)$user['id']]);
        return 'totp';
    }

    /**
     * A password sign-in from a device or connection this person hasn't signed in from before (in the sessions kept,
     * about the last 30 days) raises a new_device flag for the owner (B6, V34). The first sign-in ever says nothing
     * (the owner just made the login); one-tap links raise their own flag (deviceAccept).
     */
    private static function newPlaceAlert(array $user, Request $req, int $sessionId): void
    {
        if (!Schema::deviceLinksReady()) {
            return;
        }
        $label = mb_substr(\KD\Auth\DeviceName::of((string)$req->userAgent()), 0, 80);
        $earlier = Db::all("SELECT device_label, ip FROM session WHERE user_id = :u AND id <> :s AND state = 'active'", ['u' => (int)$user['id'], 's' => $sessionId]);
        if ($earlier === []) {
            return;
        }
        $newDevice = !in_array($label, array_column($earlier, 'device_label'), true);
        $newIp = !in_array($req->ip, array_column($earlier, 'ip'), true);
        if (!$newDevice && !$newIp) {
            return;
        }
        Audit::record('login_new_place', 'user', (string)$user['public_id'], null, ['session' => (string)$sessionId, 'device' => $label, 'kind' => $newDevice ? 'device' : 'connection']);
        Flags::raise('new_device', [
            'user_id' => (int)$user['id'],
            'assignee' => 'owner',
            // One open flag per person (a phone on mobile data changes address often): it stays until he looks.
            'dedupe_key' => 'signin:' . $user['id'],
            'suggested' => ['kind' => 'devices', 'user_id' => (string)$user['public_id'], 'name' => (string)$user['name']],
            'text' => $user['name'] . ' signed in ' . ($newDevice ? 'on a new device: ' . $label : 'from a new connection: ' . $label) . ', '
                . Clock::london(Clock::now())->format('D j M H:i') . '. Not expected? Team & logins › Devices.',
        ]);
    }

    /** POST /api/auth/logout */
    public static function logout(Request $req, Ctx $ctx): Response
    {
        SessionManager::revoke((int)$ctx->session['id'], 'logout');
        Audit::record('logout', 'user', (string)$ctx->user['public_id']);
        $res = Response::empty(204);
        SessionManager::clearCookie($res, $req);
        $res->headers['Clear-Site-Data'] = '"cache", "storage"';
        return $res;
    }

    private const LINK_DEAD = 'This link has expired or was already used. Ask Hamza for a new one.';

    /** GET /api/invite/{token}  (public). Never uses the link up. */
    public static function inviteInfo(Request $req, Ctx $ctx): array
    {
        LoginGuard::ipCheck($req->ip);
        [$link, $user] = self::findLink($req->param('token'), $req->ip, false);
        if ($link['purpose'] === 'device') {
            // No email and no password rules for a device link; say who is signed in on this browser, if anyone.
            [$here, $hereName] = self::here($req, $user);
            return [
                'purpose' => 'device',
                'name' => $user['name'],
                'expires_at' => Clock::iso($link['expires_at']),
                'device_days' => SessionManager::deviceDays(),
                'here' => $here,
            ] + ($hereName !== null ? ['here_name' => $hereName] : []);
        }
        return [
            'purpose' => $link['purpose'],
            'name' => $user['name'],
            'email' => $user['email'],
            'expires_at' => Clock::iso($link['expires_at']),
            'password_rules' => ['min_length' => Passwords::MIN_LENGTH],
        ];
    }

    /** POST /api/invite/{token} {password} (invite/reset) or {sign_in:true} (device)  (public): sign in. */
    public static function inviteAccept(Request $req, Ctx $ctx): Response
    {
        LoginGuard::ipCheck($req->ip);
        [$link, $user] = self::findLink($req->param('token'), $req->ip, true);
        if ($link['purpose'] === 'device') {
            return self::deviceAccept($req, $link, $user);
        }
        $password = (string)$req->str('password', true, 200);
        $weak = Passwords::weakness($password, (string)$user['email'], (string)$user['name']);
        if ($weak !== null) {
            throw new HttpError(422, 'weak_password', $weak, ['fields' => ['password' => $weak]]);
        }
        Actor::set(new Actor('user', (int)$user['id'], null, null, $req->ip, $req->userAgent()));
        Db::tx(static function () use ($link, $user, $password): void {
            $n = Db::exec('UPDATE invite_link SET used_at = :t WHERE id = :id AND used_at IS NULL', ['t' => Clock::db(), 'id' => (int)$link['id']]);
            if ($n !== 1) {
                throw new HttpError(404, 'invite_invalid', self::LINK_DEAD);
            }
            Db::exec(
                'UPDATE `user` SET password_hash = :h, password_changed_at = :t, failed_logins = 0, locked_until = NULL, version = version + 1, updated_at = :t, updated_by = :b WHERE id = :id',
                ['h' => Passwords::hash($password), 't' => Clock::db(), 'b' => (string)$user['id'], 'id' => (int)$user['id']]
            );
            SessionManager::revokeAll((int)$user['id'], 'password_set');
            Audit::record($link['purpose'] === 'invite' ? 'invite_used' : 'reset_used', 'user', (string)$user['public_id'], null, ['password' => '(set)']);
            if ($link['purpose'] === 'reset') {
                ApiTokens::revokeOnPasswordChange($user, 'password_reset'); // B6: like a password change
            }
        });
        $fresh = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => (int)$user['id']]);
        return self::startSession($req, $fresh, $link['purpose']);
    }

    /**
     * A one-tap device link (CONTRACT §2.2, 6.8): {sign_in:true} only. Never on a browser that holds a live session
     * (409, nothing used up); otherwise the link is burnt atomically and a fresh 90-day device session is made.
     */
    private static function deviceAccept(Request $req, array $link, array $user): Response
    {
        Schema::requireDeviceLinks();
        $b = $req->json();
        if (array_key_exists('password', $b)) {
            throw HttpError::validation(['password' => 'This link doesn\'t use a password.']);
        }
        if (($b['sign_in'] ?? null) !== true) {
            throw HttpError::validation(['sign_in' => 'Tap "Sign in on this device".']);
        }
        [$here, $hereName] = self::here($req, $user);
        if ($here !== null) {
            throw new HttpError(409, 'signed_in_here', $here === 'you'
                ? 'You\'re already signed in on this device.'
                : $hereName . ' is signed in on this device. This link is for ' . $user['name'] . ': open it on their own phone or laptop.',
                ['here' => $here, 'here_name' => $hereName]);
        }
        Actor::set(new Actor('user', (int)$user['id'], null, null, $req->ip, $req->userAgent()));
        $res = new Response(200);
        $s = Db::tx(static function () use ($req, $res, $link, $user): array {
            $now = Clock::db();
            $n = Db::exec(
                'UPDATE invite_link SET used_at = :t WHERE id = :id AND used_at IS NULL AND revoked_at IS NULL AND expires_at > :t',
                ['t' => $now, 'id' => (int)$link['id']]
            );
            if ($n !== 1) {
                throw new HttpError(404, 'invite_invalid', self::LINK_DEAD);
            }
            SessionManager::enforceDeviceLimit((int)$user['id'], (string)$user['public_id']);
            $s = SessionManager::createDevice((int)$user['id'], $req, $res);
            $sid = (int)$s['row']['id'];
            Actor::set(new Actor('user', (int)$user['id'], null, $sid, $req->ip, $req->userAgent()));
            Db::exec('UPDATE invite_link SET used_session_id = :s WHERE id = :id', ['s' => $sid, 'id' => (int)$link['id']]);
            LoginGuard::linkOk($user, $req->ip);
            Db::update('user', ['last_login_at' => $now], 'id = :id', ['id' => (int)$user['id']]);
            $device = (string)$s['row']['device_label'];
            // lock_ack: the screen says, right above the button, that tapping confirms the phone or laptop locks.
            Audit::record('device_link_used', 'user', (string)$user['public_id'], null, ['session' => (string)$sid, 'device' => $device, 'lock_ack' => true]);
            Audit::record('login', 'user', (string)$user['public_id'], null, ['via' => 'device_link', 'state' => 'active', 'kind' => 'device']);
            Flags::raise('new_device', [
                'user_id' => (int)$user['id'],
                'assignee' => 'owner',
                'dedupe_key' => 'session:' . $sid,
                'suggested' => ['kind' => 'devices', 'user_id' => (string)$user['public_id'], 'name' => (string)$user['name']],
                'text' => $user['name'] . ' signed in on a new device: ' . $device . ', ' . Clock::london(Clock::now())->format('D j M H:i')
                    . '. Not expected? Team & logins › Devices › Sign out.',
            ]);
            return $s;
        });
        $fresh = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => (int)$user['id']]);
        $out = Response::json(['state' => 'active', 'csrf' => $s['csrf'], 'me' => MeController::payload($fresh, $s['row'] + ['csrf_token' => $s['csrf']])]);
        $out->cookies = $res->cookies;
        return $out;
    }

    /**
     * Who holds a live session on this browser (any state), without enforcing anything. A dead cookie (revoked or
     * expired) counts as nobody, and the new device cookie overwrites it.
     * @return array{0:null|'you'|'someone_else', 1:?string}
     */
    private static function here(Request $req, array $user): array
    {
        $s = SessionManager::fromRequest($req);
        if (!SessionManager::isLive($s)) {
            return [null, null];
        }
        $who = Db::one('SELECT name FROM `user` WHERE id = :id', ['id' => (int)$s['user_id']]);
        return [(int)$s['user_id'] === (int)$user['id'] ? 'you' : 'someone_else', (string)($who['name'] ?? '')];
    }

    /**
     * The link behind a token, or 404 invite_invalid (the same body for every miss). Only an UNKNOWN token counts
     * toward the per-IP limit: a known one can only be presented by someone who holds it (re-tapping last week's
     * WhatsApp link must never lock the clinic out). A known device link refused on POST is audited with the reason.
     * @return array{0:array<string,mixed>,1:array<string,mixed>}
     */
    private static function findLink(string $token, string $ip, bool $isPost): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{20,100}$/', $token)) {
            LoginGuard::linkFail($ip);
            throw new HttpError(404, 'invite_invalid', self::LINK_DEAD);
        }
        $link = Db::one('SELECT * FROM invite_link WHERE token_hash = :h', ['h' => Crypto::sha256($token)]);
        if ($link === null) {
            LoginGuard::linkFail($ip);
            throw new HttpError(404, 'invite_invalid', self::LINK_DEAD);
        }
        $user = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => (int)$link['user_id']]);
        $reason = match (true) {
            $link['used_at'] !== null => 'used',
            $link['revoked_at'] !== null => 'revoked',
            Clock::fromDb($link['expires_at']) <= Clock::now() => 'expired',
            $user === null || !(int)$user['active'] => 'turned_off',
            default => null,
        };
        if ($reason === null) {
            $method = (string)($user['sign_in_method'] ?? 'password');
            $ok = $link['purpose'] === 'device'
                // Re-checked at the moment of use: a link user, a role that may use links, no code, no password.
                ? $method === 'link' && Permissions::linkAllowed((string)$user['role']) && !(int)$user['totp_enabled'] && $user['password_hash'] === null
                : $method === 'password';
            $reason = $ok ? null : 'mismatch';
        }
        if ($reason !== null) {
            // At most one audit row per link and reason per day: re-posting a known dead link (it never counts toward
            // the per-IP limit) must not be able to grow the audit log without end.
            if ($isPost && $link['purpose'] === 'device'
                && RateLimiter::hit('devlink_refused:' . (int)$link['id'] . ':' . $reason, 1, 86400)[0]) {
                Audit::record('device_link_refused', 'user', $user['public_id'] ?? null, null, ['reason' => $reason]);
            }
            throw new HttpError(404, 'invite_invalid', self::LINK_DEAD);
        }
        return [$link, $user];
    }
}
