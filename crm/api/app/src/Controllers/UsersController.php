<?php
declare(strict_types=1);

namespace KD\Controllers;

use KD\Auth\Ctx;
use KD\Auth\LoginGuard;
use KD\Auth\OwnerTwoFactor;
use KD\Auth\SessionManager;
use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Request;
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
            return self::view($u) + ['open_link' => $link ? ['purpose' => $link['purpose'], 'expires_at' => Clock::iso($link['expires_at'])] : null];
        }, $rows)];
    }

    /** POST /api/users {name, email, role} (re-auth) → the user plus a 24 h invite link to send by WhatsApp or email. */
    public static function create(Request $req, Ctx $ctx): array
    {
        $name = trim((string)$req->str('name', true, 80));
        $email = mb_strtolower(trim((string)$req->str('email', true, 190)));
        $role = (string)$req->str('role', true, 32);
        $errors = [];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'That doesn\'t look like an email address.';
        }
        if (Db::val('SELECT COUNT(*) FROM role WHERE role_key = :r AND is_human = 1', ['r' => $role]) == 0) {
            $errors['role'] = 'Choose Owner or Reception.';
        }
        if ($errors === [] && Db::val('SELECT COUNT(*) FROM `user` WHERE email = :e', ['e' => $email]) > 0) {
            $errors['email'] = 'Someone already uses that email.';
        }
        if ($errors !== []) {
            throw HttpError::validation($errors);
        }
        return Db::tx(static function () use ($name, $email, $role, $ctx): array {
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
            ]);
            Audit::record('user_create', 'user', $pub, null, ['name' => $name, 'email' => $email, 'role' => $role]);
            $link = self::makeLink($id, $pub, 'invite', $ctx->userId());
            $u = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => $id]);
            return ['user' => self::view($u), 'link' => $link];
        });
    }

    /** POST /api/users/{id}/link {purpose: invite|reset} (re-auth) → a fresh one-time link; older open links stop working. */
    public static function link(Request $req, Ctx $ctx): array
    {
        $u = self::find($req->param('id'));
        $purpose = (string)$req->str('purpose', true, 10);
        if (!in_array($purpose, ['invite', 'reset'], true)) {
            throw HttpError::validation(['purpose' => 'invite or reset']);
        }
        if (!(int)$u['active']) {
            throw HttpError::rule('not_allowed_now', 'Turn this login back on first.');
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
        return Db::tx(static function () use ($u, $set, $version, $ctx, $roleChanged): array {
            $now = Clock::db();
            $n = Db::exec(
                'UPDATE `user` SET ' . implode(', ', array_map(static fn($k) => "`$k` = :$k", array_keys($set)))
                . ', version = version + 1, updated_at = :now, updated_by = :by WHERE id = :id AND version = :v',
                $set + ['now' => $now, 'by' => (string)$ctx->userId(), 'id' => (int)$u['id'], 'v' => $version]
            );
            $fresh = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => (int)$u['id']]);
            if ($n !== 1) {
                throw HttpError::conflict(self::view($fresh));
            }
            $before = array_intersect_key($u, $set);
            Audit::record('user_update', 'user', (string)$u['public_id'], $before, $set);
            if ($roleChanged) {
                // Rights are read live on every request, so open sessions would carry the new role at once.
                SessionManager::revokeAll((int)$u['id'], 'role_change');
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
        Audit::record('session_revoke', 'user', (string)$u['public_id'], null, ['count' => $n, 'scope' => 'everywhere']);
        return ['signed_out' => $n];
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

    /** @return array{url:string, purpose:string, expires_at:string} */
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
        Audit::record($purpose === 'invite' ? 'invite_link_create' : 'reset_link_create', 'user', $userPub, null, ['expires_at' => Clock::isoOf($expires)]);
        $base = rtrim((string)(Config::get('app_url') ?? ''), '/');
        return ['url' => $base . '/invite/' . $token, 'purpose' => $purpose, 'expires_at' => (string)Clock::isoOf($expires)];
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
