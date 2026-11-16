<?php
declare(strict_types=1);

namespace KD\Controllers;

use KD\Auth\Ctx;
use KD\Auth\LoginGuard;
use KD\Auth\OwnerTwoFactor;
use KD\Auth\Passwords;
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

        if ($user === null || !Passwords::verify($password, $user['password_hash'])) {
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

    /** POST /api/auth/totp {code}  (session state mfa_pending) */
    public static function totp(Request $req, Ctx $ctx): Response
    {
        $code = (string)$req->str('code', true, 12);
        $user = $ctx->user;
        $session = $ctx->session;
        $key = LoginGuard::emailKey((string)$user['email']);
        LoginGuard::precheck($key, $req->ip, $user);

        $secret = Crypto::decrypt($user['totp_secret_enc']);
        $step = $secret === null ? null : Totp::verify($secret, $code, $user['totp_last_step'] === null ? null : (int)$user['totp_last_step']);
        if ($step === null) {
            LoginGuard::fail($key, $req->ip, $user, 'totp');
            Db::exec('UPDATE session SET mfa_failures = mfa_failures + 1 WHERE id = :id', ['id' => (int)$session['id']]);
            LoginGuard::precheck($key, $req->ip, Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => (int)$user['id']]));
            throw new HttpError(401, 'bad_code', 'That code didn\'t work. Check the time on your phone and try the newest code.');
        }
        Db::update('user', ['totp_last_step' => $step, 'last_login_at' => Clock::db()], 'id = :id', ['id' => (int)$user['id']]);
        LoginGuard::succeed($key, $req->ip, $user, 'totp');
        $res = new Response(200);
        $up = SessionManager::upgrade($session, 'active', $req, $res);
        Audit::record('login', 'user', (string)$user['public_id'], null, ['via' => 'password+totp', 'state' => 'active']);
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

    /** POST /api/auth/reauth {password} or {code}: opens a 5-minute window for sensitive actions. */
    public static function reauth(Request $req, Ctx $ctx): array
    {
        $user = $ctx->user;
        $key = LoginGuard::emailKey((string)$user['email']);
        LoginGuard::ipCheck($req->ip);
        $password = $req->str('password', false, 200);
        $code = $req->str('code', false, 12);
        $ok = false;
        if ($code !== null && (int)$user['totp_enabled']) {
            $secret = Crypto::decrypt($user['totp_secret_enc']);
            $step = $secret === null ? null : Totp::verify($secret, $code, $user['totp_last_step'] === null ? null : (int)$user['totp_last_step']);
            if ($step !== null) {
                Db::update('user', ['totp_last_step' => $step], 'id = :id', ['id' => (int)$user['id']]);
                $ok = true;
            }
        } elseif ($password !== null) {
            $ok = Passwords::verify($password, $user['password_hash']);
        } else {
            throw HttpError::validation(['password' => 'Enter your password or a code.']);
        }
        if (!$ok) {
            LoginGuard::sessionFail($ctx->session, $key, $req->ip, $user, 'reauth');
            throw new HttpError(401, $code !== null ? 'bad_code' : 'bad_credentials', $code !== null ? 'That code didn\'t work.' : 'That password isn\'t right.');
        }
        LoginGuard::sessionOk($ctx->session);
        SessionManager::markReauth($ctx->session);
        Audit::record('reauth', 'user', (string)$user['public_id'], null, ['via' => $code !== null ? 'totp' : 'password']);
        $until = Clock::now()->modify('+' . (int)Config::get('session.reauth_minutes', 5) . ' minutes');
        return ['reauth_until' => Clock::isoOf($until)];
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

    /** GET /api/invite/{token}  (public) */
    public static function inviteInfo(Request $req, Ctx $ctx): array
    {
        [$link, $user] = self::findLink($req->param('token'));
        return [
            'purpose' => $link['purpose'],
            'name' => $user['name'],
            'email' => $user['email'],
            'expires_at' => Clock::iso($link['expires_at']),
            'password_rules' => ['min_length' => Passwords::MIN_LENGTH],
        ];
    }

    /** POST /api/invite/{token} {password}  (public): set the password, then sign in. */
    public static function inviteAccept(Request $req, Ctx $ctx): Response
    {
        [$link, $user] = self::findLink($req->param('token'));
        $password = (string)$req->str('password', true, 200);
        $weak = Passwords::weakness($password, (string)$user['email'], (string)$user['name']);
        if ($weak !== null) {
            throw new HttpError(422, 'weak_password', $weak, ['fields' => ['password' => $weak]]);
        }
        Actor::set(new Actor('user', (int)$user['id'], null, null, $req->ip, $req->userAgent()));
        Db::tx(static function () use ($link, $user, $password): void {
            $n = Db::exec('UPDATE invite_link SET used_at = :t WHERE id = :id AND used_at IS NULL', ['t' => Clock::db(), 'id' => (int)$link['id']]);
            if ($n !== 1) {
                throw new HttpError(404, 'invite_invalid', 'This link has expired or has already been used. Ask Hamza for a new one.');
            }
            Db::exec(
                'UPDATE `user` SET password_hash = :h, password_changed_at = :t, failed_logins = 0, locked_until = NULL, version = version + 1, updated_at = :t, updated_by = :b WHERE id = :id',
                ['h' => Passwords::hash($password), 't' => Clock::db(), 'b' => (string)$user['id'], 'id' => (int)$user['id']]
            );
            SessionManager::revokeAll((int)$user['id'], 'password_set');
            Audit::record($link['purpose'] === 'invite' ? 'invite_used' : 'reset_used', 'user', (string)$user['public_id'], null, ['password' => '(set)']);
        });
        $fresh = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => (int)$user['id']]);
        return self::startSession($req, $fresh, $link['purpose']);
    }

    /** @return array{0:array<string,mixed>,1:array<string,mixed>} */
    private static function findLink(string $token): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{20,100}$/', $token)) {
            throw new HttpError(404, 'invite_invalid', 'This link has expired or has already been used. Ask Hamza for a new one.');
        }
        $link = Db::one('SELECT * FROM invite_link WHERE token_hash = :h', ['h' => Crypto::sha256($token)]);
        $now = Clock::now();
        if ($link === null || $link['used_at'] !== null || $link['revoked_at'] !== null || Clock::fromDb($link['expires_at']) <= $now) {
            throw new HttpError(404, 'invite_invalid', 'This link has expired or has already been used. Ask Hamza for a new one.');
        }
        $user = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => (int)$link['user_id']]);
        if ($user === null || !(int)$user['active']) {
            throw new HttpError(404, 'invite_invalid', 'This link has expired or has already been used. Ask Hamza for a new one.');
        }
        return [$link, $user];
    }
}
