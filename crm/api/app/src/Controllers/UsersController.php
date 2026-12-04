<?php
declare(strict_types=1);

namespace KD\Controllers;

use KD\Auth\Ctx;
use KD\Auth\LoginGuard;
use KD\Auth\OwnerTwoFactor;
use KD\Auth\Permissions;
use KD\Auth\SessionManager;
use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Request;
use KD\Core\Schema;
use KD\Domain\Flags;
use KD\Domain\Shifts;
use KD\Core\Ulid;

/** Settings › Team & logins (owner). Users are never deleted, only turned off (§4.14). */
final class UsersController
{
    /** GET /api/users */
    public static function index(Request $req, Ctx $ctx): array
    {
        $rows = Db::all('SELECT * FROM `user` ORDER BY role = \'owner\' DESC, name');
        $now = Clock::db();
        return ['users' => array_map(static function ($u) use ($now) {
            $link = Db::one(
                'SELECT purpose, expires_at FROM invite_link WHERE user_id = :u AND used_at IS NULL AND revoked_at IS NULL AND expires_at > :n ORDER BY id DESC LIMIT 1',
                ['u' => (int)$u['id'], 'n' => $now]
            );
            return self::view($u) + [
                'open_link' => $link ? ['purpose' => $link['purpose'], 'expires_at' => Clock::iso($link['expires_at'])] : null,
                // Live no-password device sessions (0 until migration 0011 has run).
                'devices' => Schema::deviceLinksReady() ? count(SessionManager::liveDevices((int)$u['id'])) : 0,
            ];
        }, $rows)];
    }

    /**
     * POST /api/users {name, email, role, sign_in_method?} (re-auth) → the user plus a 24 h link to send by WhatsApp:
     * an invite (set a password) or, for sign_in_method "link", a one-tap device link (CONTRACT §2.2). Left out, the
     * method is "password" (D-B: older callers are unchanged); the web form always sends it.
     */
    public static function create(Request $req, Ctx $ctx): array
    {
        $name = trim((string)$req->str('name', true, 80));
        $email = mb_strtolower(trim((string)$req->str('email', true, 190)));
        $role = (string)$req->str('role', true, 32);
        $method = $req->json()['sign_in_method'] ?? 'password';
        $errors = [];
        if (!in_array($method, ['password', 'link'], true)) {
            $errors['sign_in_method'] = 'Choose a one-tap link or a password.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'That doesn\'t look like an email address.';
        }
        if (Db::val('SELECT COUNT(*) FROM role WHERE role_key = :r AND is_human = 1', ['r' => $role]) == 0) {
            $errors['role'] = 'Choose Owner or Reception.';
        }
        if (!isset($errors['role']) && $method === 'link' && !Permissions::linkAllowed($role)) {
            $errors['sign_in_method'] = 'Owners sign in with a password.';
        }
        if ($errors === [] && Db::val('SELECT COUNT(*) FROM `user` WHERE email = :e', ['e' => $email]) > 0) {
            $errors['email'] = 'Someone already uses that email.';
        }
        if ($errors !== []) {
            throw HttpError::validation($errors);
        }
        if ($method === 'link') {
            Schema::requireDeviceLinks();
        }
        return Db::tx(static function () use ($name, $email, $role, $method, $ctx): array {
            $now = Clock::db();
            $pub = Ulid::new();
            $id = Db::insert('user', [
                'public_id' => $pub,
                'name' => $name,
                'email' => $email,
                'role' => $role,
                'active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
                'updated_by' => (string)$ctx->userId(),
            ] + ($method === 'link' ? ['sign_in_method' => 'link'] : [])); // a password user leaves the column to its default (old schema too)
            Audit::record('user_create', 'user', $pub, null, ['name' => $name, 'email' => $email, 'role' => $role, 'sign_in_method' => $method]);
            $link = self::makeLink($id, $pub, $method === 'link' ? 'device' : 'invite', $ctx->userId());
            // Every new login is an owner alert (B6, V34), even one he made himself: a stolen session could add one.
            Flags::alert('security', 'user_new:' . $pub, ($ctx->user['name'] ?? 'Someone') . " added a login: $name ($role), "
                . Clock::london(Clock::now())->format('D j M H:i') . '. Not expected? Team & logins.', ['user_id' => $id]);
            $u = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => $id]);
            return ['user' => self::view($u), 'link' => $link];
        });
    }

    /**
     * POST /api/users/{id}/link {purpose: invite|reset|device} (re-auth) → a fresh one-time link; older open links
     * stop working. A device link (one tap, no password) only for a link user; invite/reset only for a password user.
     */
    public static function link(Request $req, Ctx $ctx): array
    {
        $u = self::find($req->param('id'));
        $purpose = (string)$req->str('purpose', true, 10);
        if (!in_array($purpose, ['invite', 'reset', 'device'], true)) {
            throw HttpError::validation(['purpose' => 'invite, reset or device']);
        }
        if (!(int)$u['active']) {
            throw HttpError::rule('not_allowed_now', 'Turn this login back on first.');
        }
        $method = (string)($u['sign_in_method'] ?? 'password');
        if ($purpose === 'device') {
            Schema::requireDeviceLinks();
            if ($method !== 'link') {
                throw HttpError::rule('not_allowed_now', 'They sign in with a password. Switch them to a one-tap link first.');
            }
            if (!Permissions::linkAllowed((string)$u['role'])) {
                throw HttpError::rule('not_allowed_now', 'Owners sign in with a password.');
            }
        } elseif ($method === 'link') {
            throw HttpError::rule('not_allowed_now', 'They sign in with a one-tap link, so there\'s no password to set. Make a sign-in link instead.');
        }
        return Db::tx(static fn() => ['link' => self::makeLink((int)$u['id'], (string)$u['public_id'], $purpose, $ctx->userId())]);
    }

    /** PATCH /api/users/{id} {version, name?, role?, active?} (re-auth) */
    public static function update(Request $req, Ctx $ctx): array
    {
        $u = self::find($req->param('id'));
        $body = $req->json();
        $version = $req->int('version');
        $set = [];
        if (array_key_exists('name', $body)) {
            $set['name'] = trim((string)$req->str('name', true, 80));
        }
        if (array_key_exists('role', $body)) {
            $role = (string)$req->str('role', true, 32);
            if (Db::val('SELECT COUNT(*) FROM role WHERE role_key = :r AND is_human = 1', ['r' => $role]) == 0) {
                throw HttpError::validation(['role' => 'Choose Owner or Reception.']);
            }
            $set['role'] = $role;
        }
        if (array_key_exists('active', $body)) {
            $set['active'] = $req->bool('active') ? 1 : 0;
        }
        $oldMethod = (string)($u['sign_in_method'] ?? 'password');
        if (array_key_exists('sign_in_method', $body)) {
            $m = $body['sign_in_method'];
            if (!in_array($m, ['password', 'link'], true)) {
                throw HttpError::validation(['sign_in_method' => 'Choose a one-tap link or a password.']);
            }
            if ($m !== $oldMethod) {
                Schema::requireDeviceLinks();
                $set['sign_in_method'] = $m;
            }
        }
        $methodChanged = isset($set['sign_in_method']);
        // The resulting role and method are checked together (by permission, not the role's name: roles are data).
        if (($set['sign_in_method'] ?? $oldMethod) === 'link') {
            if (!Permissions::linkAllowed((string)($set['role'] ?? $u['role']))) {
                throw HttpError::rule('not_allowed_now', $methodChanged ? 'Owners sign in with a password.' : 'Owners sign in with a password. Switch them to password sign-in first.');
            }
            if ($methodChanged && (int)$u['id'] === $ctx->userId()) {
                throw HttpError::rule('not_allowed_now', 'You can\'t switch your own login to a one-tap link.');
            }
        }
        if ((int)$u['id'] === $ctx->userId() && (isset($set['role']) && $set['role'] !== 'owner' || (isset($set['active']) && !$set['active']))) {
            throw HttpError::rule('not_allowed_now', 'You can\'t turn off or demote your own owner login.');
        }
        $roleChanged = isset($set['role']) && $set['role'] !== $u['role'];
        if ($roleChanged && $set['role'] === 'owner' && !(int)$u['totp_enabled'] && OwnerTwoFactor::required()) {
            // §10.2: while "owner 2FA required" is ON, owner rights need a second factor. Promotion would hand them
            // to sessions opened with a password only. While it is OFF an owner may sign in without one anyway.
            throw HttpError::rule('not_allowed_now', 'Ask them to turn on 2FA first.');
        }
        if ($set === []) {
            return ['user' => self::view($u)];
        }
        return Db::tx(static function () use ($u, $set, $version, $ctx, $roleChanged, $methodChanged): array {
            $now = Clock::db();
            $n = Db::exec(
                'UPDATE `user` SET ' . implode(', ', array_map(static fn($k) => "`$k` = :$k", array_keys($set)))
                . ', version = version + 1, updated_at = :now, updated_by = :by WHERE id = :id AND version = :v',
                $set + ['now' => $now, 'by' => (string)$ctx->userId(), 'id' => (int)$u['id'], 'v' => $version]
            );
            if ($n !== 1) {
                throw HttpError::conflict(self::view(Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => (int)$u['id']])));
            }
            $before = array_intersect_key($u, $set);
            $after = $set;
            if ($methodChanged && $set['sign_in_method'] === 'link') {
                // A separate statement, never through $set: the audit row (append-only, exportable) must never hold
                // the password hash or the TOTP ciphertext. Only "(removed)" is recorded.
                Db::exec(
                    'UPDATE `user` SET password_hash = NULL, password_changed_at = NULL, totp_secret_enc = NULL, totp_pending_enc = NULL,
                            totp_last_step = NULL, totp_enabled = 0 WHERE id = :id',
                    ['id' => (int)$u['id']]
                );
                if ($u['password_hash'] !== null) {
                    $after['password'] = '(removed)';
                }
                if ((int)$u['totp_enabled'] || $u['totp_secret_enc'] !== null || $u['totp_pending_enc'] !== null) {
                    $after['totp'] = '(removed)';
                }
            }
            $fresh = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => (int)$u['id']]);
            Audit::record('user_update', 'user', (string)$u['public_id'], $before, $after);
            if ($methodChanged) {
                // Either way round, every session and open link of the old kind stops at once.
                $n = SessionManager::revokeAll((int)$u['id'], 'sign_in_changed');
                Audit::record('session_revoke', 'user', (string)$u['public_id'], null, ['count' => $n, 'scope' => 'sign_in_changed']);
                Db::exec('UPDATE invite_link SET revoked_at = :t WHERE user_id = :u AND used_at IS NULL AND revoked_at IS NULL', ['t' => $now, 'u' => (int)$u['id']]);
            }
            if ($roleChanged) {
                // Rights are read live on every request, so open sessions would carry the new role at once.
                SessionManager::revokeAll((int)$u['id'], 'role_change');
                if ($set['role'] === 'owner') {
                    Flags::alert('security', 'user_owner:' . $u['public_id'] . ':' . $now, ($ctx->user['name'] ?? 'Someone') . ' made ' . $u['name']
                        . ' an owner, ' . Clock::london(Clock::now())->format('D j M H:i') . '. Not expected? Team & logins.', ['user_id' => (int)$u['id']]);
                }
            }
            if (isset($set['active']) && !$set['active']) {
                SessionManager::revokeAll((int)$u['id'], 'turned_off');
                Db::exec('UPDATE invite_link SET revoked_at = :t WHERE user_id = :u AND used_at IS NULL AND revoked_at IS NULL', ['t' => $now, 'u' => (int)$u['id']]);
            }
            return ['user' => self::view($fresh)];
        });
    }

    /** POST /api/users/{id}/sign-out-everywhere */
    public static function signOutEverywhere(Request $req, Ctx $ctx): array
    {
        $u = self::find($req->param('id'));
        $keep = (int)$u['id'] === $ctx->userId() ? (int)$ctx->session['id'] : null;
        $n = SessionManager::revokeAll((int)$u['id'], 'owner_signed_out', $keep);
        // A lost phone may still hold an unused one-tap link (WhatsApp): it dies too.
        $links = self::cancelOpenLinks((int)$u['id']);
        Audit::record('session_revoke', 'user', (string)$u['public_id'], null, ['count' => $n, 'scope' => 'everywhere', 'links_cancelled' => $links]);
        return ['signed_out' => $n, 'links_cancelled' => $links];
    }

    /** Cancel every unused, unrevoked invite/reset/device link of a person. Returns how many. */
    private static function cancelOpenLinks(int $userId): int
    {
        return Db::exec(
            'UPDATE invite_link SET revoked_at = :t WHERE user_id = :u AND used_at IS NULL AND revoked_at IS NULL',
            ['t' => Clock::db(), 'u' => $userId]
        );
    }

    /**
     * GET /api/users/{id}/sessions (7.21): that person's live sessions, most recently used first. Opening it (the
     * Devices sheet) resolves their open new_device flags: the owner has seen them.
     */
    public static function sessions(Request $req, Ctx $ctx): array
    {
        $u = self::find($req->param('id'));
        Schema::requireDeviceLinks();
        $rows = Db::all(
            "SELECT * FROM session WHERE user_id = :u AND state = 'active' AND revoked_at IS NULL AND expires_at > :n ORDER BY last_active_at DESC, id DESC",
            ['u' => (int)$u['id'], 'n' => Clock::db()]
        );
        $rows = array_filter($rows, static fn($r) => SessionManager::effectiveExpiry($r) > Clock::now() && !SessionManager::deviceUnused($r));
        foreach (Db::all("SELECT id, public_id FROM flag WHERE kind = 'new_device' AND user_id = :u AND resolved_at IS NULL", ['u' => (int)$u['id']]) as $f) {
            Flags::resolve((int)$f['id'], (string)$f['public_id'], 'Seen by the owner');
        }
        return ['sessions' => array_values(array_map(static fn($r) => SessionManager::view($r, (int)$ctx->session['id']), $rows))];
    }

    /** POST /api/users/{id}/sessions/{sid}/revoke (7.22): sign one device out at once. No re-auth (D-C): it only removes access. */
    public static function revokeSession(Request $req, Ctx $ctx): array
    {
        $u = self::find($req->param('id'));
        Schema::requireDeviceLinks();
        $sid = $req->param('sid');
        $row = ctype_digit($sid) && strlen($sid) < 19
            ? Db::one('SELECT * FROM session WHERE id = :id AND user_id = :u AND revoked_at IS NULL', ['id' => (int)$sid, 'u' => (int)$u['id']])
            : null;
        if ($row === null || SessionManager::effectiveExpiry($row) <= Clock::now()) {
            throw HttpError::notFound('No such device.');
        }
        if ((int)$row['id'] === (int)$ctx->session['id']) {
            throw HttpError::rule('not_allowed_now', 'That\'s the device you\'re using. Use Sign out instead.');
        }
        SessionManager::revoke((int)$row['id'], 'owner_signed_out_device');
        // The lost device may hold an unused one-tap link too (a WhatsApp message): cancel it as well. A device that
        // still needs one gets a fresh link (Make sign-in link).
        $links = self::cancelOpenLinks((int)$u['id']);
        $device = \KD\Auth\DeviceName::of((string)$row['user_agent']);
        Audit::record('session_revoke', 'user', (string)$u['public_id'], null, ['count' => 1, 'scope' => 'device', 'session' => (string)$row['id'], 'device' => $device, 'links_cancelled' => $links]);
        return ['signed_out' => 1, 'links_cancelled' => $links];
    }

    /**
     * POST /api/users/{id}/reset-2fa (re-auth, B5/V35): someone else lost their phone. Their 6-digit code, any half-made
     * set-up and their recovery codes are removed and every session of theirs is signed out. They sign in with their
     * password and set the code up again (an owner is asked to at once while "owner 2FA required" is on). Not for
     * yourself: use a recovery code, or the recovery script (php app/reset-2fa.php).
     */
    public static function reset2fa(Request $req, Ctx $ctx): array
    {
        $u = self::find($req->param('id'));
        if ((int)$u['id'] === $ctx->userId()) {
            throw HttpError::rule('not_allowed_now', 'You can\'t reset your own code here. Sign in with a recovery code and move the code to your new phone in My account.');
        }
        if (!(int)$u['totp_enabled'] && $u['totp_pending_enc'] === null && \KD\Auth\RecoveryCodes::left((int)$u['id']) === 0) {
            throw HttpError::rule('not_allowed_now', $u['name'] . ' doesn\'t have the 6-digit code turned on.');
        }
        return Db::tx(static function () use ($u): array {
            $n = self::clear2fa($u, 'owner_reset_2fa');
            return ['user' => self::view(Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => (int)$u['id']])), 'signed_out' => $n];
        });
    }

    /**
     * Remove a person's 2FA (the owner's reset and the CLI recovery script): the secret, a pending set-up and the
     * recovery codes in a separate statement (never through the audit), every session signed out. Returns how many.
     */
    public static function clear2fa(array $u, string $why): int
    {
        Db::exec(
            'UPDATE `user` SET totp_secret_enc = NULL, totp_pending_enc = NULL, totp_last_step = NULL, totp_enabled = 0,
                    version = version + 1, updated_at = :t WHERE id = :id',
            ['t' => Clock::db(), 'id' => (int)$u['id']]
        );
        \KD\Auth\RecoveryCodes::clear((int)$u['id']);
        $n = SessionManager::revokeAll((int)$u['id'], $why);
        Audit::record('totp_reset', 'user', (string)$u['public_id'], ['totp_enabled' => (bool)$u['totp_enabled']], ['totp_enabled' => false, 'reason' => $why, 'count' => $n]);
        return $n;
    }

    /** POST /api/users/{id}/unlock — clear a sign-in lockout early. */
    public static function unlock(Request $req, Ctx $ctx): array
    {
        $u = self::find($req->param('id'));
        LoginGuard::clear($u);
        return ['user' => self::view(Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => (int)$u['id']]))];
    }

    /** GET /api/shifts */
    public static function shifts(Request $req, Ctx $ctx): array
    {
        return ['shifts' => Shifts::current()];
    }

    /** PUT /api/shifts/{id} {patterns:[{weekday,start,end}]} — replace one person's weekly rota from today. */
    public static function putShifts(Request $req, Ctx $ctx): array
    {
        $u = self::find($req->param('id'));
        $patterns = $req->json()['patterns'] ?? null;
        if (!is_array($patterns) || !array_is_list($patterns)) {
            throw HttpError::validation(['patterns' => 'A list of {weekday, start, end}.']);
        }
        Shifts::replace((int)$u['id'], (string)$u['public_id'], $patterns);
        return ['shifts' => Shifts::current()];
    }

    /** @return array<string,mixed> */
    public static function view(array $u): array
    {
        return [
            'id' => $u['public_id'],
            'name' => $u['name'],
            'email' => $u['email'],
            'role' => $u['role'],
            'sign_in_method' => (string)($u['sign_in_method'] ?? 'password'),
            'active' => (bool)$u['active'],
            'has_password' => $u['password_hash'] !== null,
            'totp_enabled' => (bool)$u['totp_enabled'],
            'locked_until' => ($u['locked_until'] !== null && Clock::fromDb($u['locked_until']) > Clock::now()) ? Clock::iso($u['locked_until']) : null,
            'last_login_at' => Clock::iso($u['last_login_at']),
            'last_seen_at' => Clock::iso($u['last_seen_at']),
            'rules_ack_at' => Clock::iso($u['rules_ack_at']),
            'version' => (int)$u['version'],
        ];
    }

    /** @return array{url:string, purpose:string, expires_at:string, device_days?:int, device_idle_days?:int} */
    private static function makeLink(int $userId, string $userPub, string $purpose, int $by): array
    {
        $now = Clock::now();
        Db::exec('UPDATE invite_link SET revoked_at = :t WHERE user_id = :u AND used_at IS NULL AND revoked_at IS NULL', ['t' => Clock::db($now), 'u' => $userId]);
        $token = Crypto::token(32);
        $expires = $now->modify('+' . (int)Config::get('invite_hours', 24) . ' hours');
        Db::insert('invite_link', [
            'user_id' => $userId,
            'purpose' => $purpose,
            'token_hash' => Crypto::sha256($token),
            'created_by' => $by,
            'created_at' => Clock::db($now),
            'expires_at' => Clock::db($expires),
        ]);
        Audit::record(match ($purpose) {
            'invite' => 'invite_link_create',
            'device' => 'device_link_create',
            default => 'reset_link_create',
        }, 'user', $userPub, null, ['expires_at' => Clock::isoOf($expires)]);
        $base = rtrim((string)(Config::get('app_url') ?? ''), '/');
        $out = ['url' => $base . '/invite/' . $token, 'purpose' => $purpose, 'expires_at' => (string)Clock::isoOf($expires)];
        // A device link says how long the device it signs in will last (the Team screen words it from these).
        return $purpose === 'device'
            ? $out + ['device_days' => SessionManager::deviceDays(), 'device_idle_days' => SessionManager::deviceIdleDays()]
            : $out;
    }

    /** @return array<string,mixed> */
    private static function find(string $publicId): array
    {
        $u = Db::one('SELECT * FROM `user` WHERE public_id = :p', ['p' => $publicId]);
        if ($u === null) {
            throw HttpError::notFound('No such person.');
        }
        return $u;
    }
}
