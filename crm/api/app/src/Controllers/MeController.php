<?php
declare(strict_types=1);

namespace KD\Controllers;

use KD\Auth\ApiTokens;
use KD\Auth\Ctx;
use KD\Auth\LoginGuard;
use KD\Auth\OwnerTwoFactor;
use KD\Auth\Passwords;
use KD\Auth\Permissions;
use KD\Auth\Qr;
use KD\Auth\RecoveryCodes;
use KD\Auth\SessionManager;
use KD\Auth\Totp;
use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Request;
use KD\Core\Http\Response;
use KD\Domain\CallingWindow;
use KD\Domain\Settings;

/** The signed-in person: who am I, my account, my 2FA, my sessions (CONTRACT.md §5). */
final class MeController
{
    /** GET /api/me — any live session state, also while idle-locked. */
    public static function show(Request $req, Ctx $ctx): array
    {
        return self::payload($ctx->user, $ctx->session);
    }

    /** @param array<string,mixed> $user @param array<string,mixed> $session */
    public static function payload(array $user, array $session): array
    {
        $state = (string)$session['state'];
        if ($state === 'active' && OwnerTwoFactor::setupNeeded($user)) {
            // "Owner 2FA required" was turned on while this owner was signed in without a code: the session can
            // only set one up now (the SessionManager backstop), so the app shows the set-up screen, not a dead end.
            $state = 'totp_setup';
        } elseif ($state === 'active' && SessionManager::isIdle($session)) {
            $state = 'idle_locked';
        }
        $full = $state === 'active';
        $device = SessionManager::isDevice($session);
        $out = [
            'user' => [
                'id' => $user['public_id'],
                'name' => $user['name'],
                'role' => $user['role'],
                'sign_in_method' => (string)($user['sign_in_method'] ?? 'password'),
            ],
            'session' => [
                'state' => $state,
                'kind' => $device ? 'device' : 'password',
                'idle_lock' => !$device && !SessionManager::ownerStays($session),
                'csrf' => $session['csrf_token'],
                'expires_at' => Clock::isoOf(SessionManager::effectiveExpiry($session)),
                'idle_minutes' => (int)Config::get('session.idle_minutes', 30),
            ] + ($device ? ['device_idle_days' => SessionManager::deviceIdleDays()] : []),
            'server_time' => Clock::isoOf(Clock::now()),
        ];
        if (!$full) {
            return $out;
        }
        $out['user'] += [
            'email' => $user['email'],
            'totp_enabled' => (bool)$user['totp_enabled'],
            'recovery_codes_left' => (int)$user['totp_enabled'] ? RecoveryCodes::left((int)$user['id']) : 0,
            'rules_ack_at' => Clock::iso($user['rules_ack_at']),
            'practice_card_dismissed_at' => Clock::iso($user['practice_card_dismissed_at']),
        ];
        // A device (link) session never carries owner-level rights (Permissions::NEVER_ON_LINK, CONTRACT §2.2).
        $out['permissions'] = Ctx::effective((string)$user['role'], $session);
        $out['session'] += [
            'is_clinic_device' => $session['is_clinic_device'] === null ? null : (bool)$session['is_clinic_device'],
            'reauth_until' => SessionManager::hasRecentReauth($session)
                ? Clock::isoOf(Clock::fromDb($session['reauth_at'])->modify('+' . (int)Config::get('session.reauth_minutes', 5) . ' minutes'))
                : null,
        ];
        $out['practice'] = [
            'mode' => Settings::get('practice_mode', 'waiting_list'),
            'calling' => CallingWindow::status(),
            'last_callback_time' => Settings::get('last_callback_time', '20:45'),
            'claude_paused' => (bool)Settings::get('claude_paused', false),
        ];
        return $out;
    }

    /** POST /api/session/touch — user activity ping (keeps the idle lock away while reading). */
    public static function touch(Request $req, Ctx $ctx): ?array
    {
        SessionManager::markActive($ctx->session);
        return null;
    }

    /** POST /api/session/device {is_clinic_device} — the first-use WhatsApp question (§5.11). */
    public static function device(Request $req, Ctx $ctx): array
    {
        $v = (bool)$req->bool('is_clinic_device');
        Db::update('session', ['is_clinic_device' => $v ? 1 : 0], 'id = :id', ['id' => (int)$ctx->session['id']]);
        Audit::record('device_marked', 'session', (string)$ctx->session['id'], null, ['is_clinic_device' => $v]);
        return ['is_clinic_device' => $v];
    }

    /** POST /api/me/rules-ack — the house-rules card, once, logged with the time (§4.1). */
    public static function rulesAck(Request $req, Ctx $ctx): array
    {
        $u = $ctx->user;
        if ($u['rules_ack_at'] === null) {
            $now = Clock::db();
            Db::exec('UPDATE `user` SET rules_ack_at = :t WHERE id = :id AND rules_ack_at IS NULL', ['t' => $now, 'id' => (int)$u['id']]);
            Audit::record('rules_ack', 'user', (string)$u['public_id'], null, ['rules_ack_at' => $now]);
            return ['rules_ack_at' => Clock::iso($now)];
        }
        return ['rules_ack_at' => Clock::iso($u['rules_ack_at'])];
    }

    /** POST /api/me/practice-card — dismiss the Practice Patient card on Today. */
    public static function practiceCard(Request $req, Ctx $ctx): array
    {
        $now = Clock::db();
        Db::exec('UPDATE `user` SET practice_card_dismissed_at = :t WHERE id = :id', ['t' => $now, 'id' => (int)$ctx->user['id']]);
        return ['practice_card_dismissed_at' => Clock::iso($now)];
    }

    /**
     * POST /api/me/password {current, new}. A wrong current password counts like a wrong re-auth (V40): the per-IP
     * limit, and the 5th wrong try signs this session out. A token manager's change also turns off Claude's tokens (B6).
     */
    public static function password(Request $req, Ctx $ctx): array
    {
        $u = $ctx->user;
        $current = (string)$req->str('current', true, 200);
        $new = (string)$req->str('new', true, 200);
        LoginGuard::ipCheck($req->ip);
        if (!Passwords::verify($current, $u['password_hash'])) {
            LoginGuard::sessionFail($ctx->session, LoginGuard::emailKey((string)$u['email']), $req->ip, $u, 'reauth');
            throw new HttpError(401, 'bad_credentials', 'Your current password isn\'t right.');
        }
        LoginGuard::sessionOk($ctx->session);
        $weak = Passwords::weakness($new, (string)$u['email'], (string)$u['name']);
        if ($weak !== null) {
            throw new HttpError(422, 'weak_password', $weak, ['fields' => ['new' => $weak]]);
        }
        $tokens = Db::tx(static function () use ($u, $new, $ctx): int {
            Db::exec(
                'UPDATE `user` SET password_hash = :h, password_changed_at = :t, version = version + 1, updated_at = :t, updated_by = :b WHERE id = :id',
                ['h' => Passwords::hash($new), 't' => Clock::db(), 'b' => (string)$u['id'], 'id' => (int)$u['id']]
            );
            SessionManager::revokeAll((int)$u['id'], 'password_change', (int)$ctx->session['id']);
            Audit::record('password_change', 'user', (string)$u['public_id'], null, ['password' => '(changed)']);
            return ApiTokens::revokeOnPasswordChange($u, 'password_change');
        });
        return ['ok' => true, 'other_sessions_signed_out' => true, 'api_tokens_revoked' => $tokens];
    }

    /**
     * POST /api/me/totp/setup — a new secret + QR (states active or totp_setup). Always needs a re-auth (V35: a stolen
     * session must not be able to enrol its own authenticator). A totp_setup session gets one at sign-in.
     */
    public static function totpSetup(Request $req, Ctx $ctx): array
    {
        $u = $ctx->user;
        self::requireSetupReauth($ctx);
        $secret = Totp::newSecret();
        Db::update('user', ['totp_pending_enc' => Crypto::encrypt($secret)], 'id = :id', ['id' => (int)$u['id']]);
        $uri = Totp::uri($secret, (string)$u['email']);
        return [
            'secret' => Totp::pretty($secret),
            'otpauth_uri' => $uri,
            'qr_svg_data_uri' => Qr::dataUri($uri),
        ];
    }

    /**
     * POST /api/me/totp/enable {code} — confirms the pending secret (re-auth, like the set-up). Upgrades a totp_setup
     * session. Makes ten new recovery codes and returns them, once, as recovery_codes.
     */
    public static function totpEnable(Request $req, Ctx $ctx): Response
    {
        $u = $ctx->user;
        self::requireSetupReauth($ctx);
        $code = (string)$req->str('code', true, 12);
        $pending = Crypto::decrypt($u['totp_pending_enc']);
        if ($pending === null) {
            throw HttpError::rule('not_allowed_now', 'Start the set-up first.');
        }
        $step = Totp::verify($pending, $code);
        if ($step === null) {
            throw new HttpError(401, 'bad_code', 'That code didn\'t work. Check the time on your phone and try the newest code.');
        }
        $codes = Db::tx(static function () use ($u, $step): array {
            Db::update('user', [
                'totp_secret_enc' => Crypto::encrypt(Crypto::decrypt($u['totp_pending_enc'])),
                'totp_pending_enc' => null,
                'totp_enabled' => 1,
                'totp_last_step' => $step,
                'updated_at' => Clock::db(),
                'updated_by' => (string)$u['id'],
            ], 'id = :id', ['id' => (int)$u['id']]);
            Audit::record('totp_enable', 'user', (string)$u['public_id'], ['totp_enabled' => (bool)$u['totp_enabled']], ['totp_enabled' => true]);
            return RecoveryCodes::generate((int)$u['id']);
        });
        $fresh = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => (int)$u['id']]);
        // A totp_setup session, or an active one the switch turned into a set-up (MeController::payload), is
        // upgraded with a fresh cookie and CSRF token, exactly as at sign-in.
        if ($ctx->session['state'] === 'totp_setup' || OwnerTwoFactor::setupNeeded($u)) {
            $res = new Response(200);
            $up = SessionManager::upgrade($ctx->session, 'active', $req, $res);
            Db::update('user', ['last_login_at' => Clock::db()], 'id = :id', ['id' => (int)$u['id']]);
            $out = Response::json(['state' => 'active', 'csrf' => $up['csrf'], 'me' => self::payload($fresh, $up['row']), 'recovery_codes' => $codes]);
            $out->cookies = $res->cookies;
            return $out;
        }
        return Response::json(['state' => 'active', 'totp_enabled' => true, 'recovery_codes' => $codes]);
    }

    /**
     * POST /api/me/recovery-codes (re-auth) — ten new recovery codes, shown once; the old ones stop working. Only while
     * the 6-digit code is on.
     */
    public static function recoveryCodes(Request $req, Ctx $ctx): array
    {
        $u = $ctx->user;
        if (!(int)$u['totp_enabled']) {
            throw HttpError::rule('not_allowed_now', 'Turn the 6-digit code on first.');
        }
        if (!\KD\Core\Schema::accessReady()) {
            throw new HttpError(503, 'updating', 'Lead Desk is updating. Try again in a minute.', ['retry_after' => 60], ['Retry-After' => '60']);
        }
        $codes = Db::tx(static function () use ($u): array {
            $c = RecoveryCodes::generate((int)$u['id']);
            Audit::record('recovery_codes_new', 'user', (string)$u['public_id'], null, ['count' => count($c)]);
            return $c;
        });
        return ['recovery_codes' => $codes];
    }

    /**
     * The re-auth before the code is set up or moved (V35). A session that "owner 2FA required" turned into a set-up
     * shows only the set-up screen, which has no re-auth box: after 5 minutes it is told to sign in again.
     */
    private static function requireSetupReauth(Ctx $ctx): void
    {
        $forced = $ctx->session['state'] === 'totp_setup' || OwnerTwoFactor::setupNeeded($ctx->user);
        SessionManager::requireReauth($ctx->session, $forced
            ? 'For safety, sign out and sign in again, then set up your code.'
            : 'Enter your password or code to change your authenticator.');
    }

    /** POST /api/me/totp/disable {code} — reception only. An owner's code, once on, stays on (§10.2), switch or not. */
    public static function totpDisable(Request $req, Ctx $ctx): array
    {
        $u = $ctx->user;
        if ($u['role'] === 'owner') {
            throw HttpError::forbidden('The owner login must keep 2FA on.');
        }
        $code = (string)$req->str('code', true, 12);
        $secret = Crypto::decrypt($u['totp_secret_enc']);
        if ($secret === null || Totp::verify($secret, $code, $u['totp_last_step'] === null ? null : (int)$u['totp_last_step']) === null) {
            throw new HttpError(401, 'bad_code', 'That code didn\'t work.');
        }
        Db::update('user', ['totp_secret_enc' => null, 'totp_enabled' => 0, 'totp_last_step' => null], 'id = :id', ['id' => (int)$u['id']]);
        RecoveryCodes::clear((int)$u['id']);
        Audit::record('totp_disable', 'user', (string)$u['public_id'], ['totp_enabled' => true], ['totp_enabled' => false]);
        return ['totp_enabled' => false];
    }

    /** GET /api/me/sessions */
    public static function sessions(Request $req, Ctx $ctx): array
    {
        $rows = Db::all(
            'SELECT * FROM session WHERE user_id = :u AND revoked_at IS NULL AND expires_at > :now AND state = \'active\'
              ORDER BY last_seen_at DESC',
            ['u' => $ctx->userId(), 'now' => Clock::db()]
        );
        $rows = array_filter($rows, static fn($r) => SessionManager::effectiveExpiry($r) > Clock::now() && !SessionManager::deviceUnused($r));
        return ['sessions' => array_values(array_map(static fn($r) => SessionManager::view($r, (int)$ctx->session['id']), $rows))];
    }

    /** POST /api/me/sessions/revoke-others — "Sign out other devices". */
    public static function revokeOthers(Request $req, Ctx $ctx): array
    {
        $n = SessionManager::revokeAll($ctx->userId(), 'user_signed_out_others', (int)$ctx->session['id']);
        Audit::record('session_revoke', 'user', (string)$ctx->user['public_id'], null, ['count' => $n, 'scope' => 'others']);
        return ['signed_out' => $n];
    }
}
