<?php
declare(strict_types=1);

namespace KD\Auth;

use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Request;
use KD\Core\Json;
use KD\Core\Schema;
use KD\Core\Ulid;
use KD\Domain\Flags;

/**
 * Scoped API tokens for Claude (and, later in week 1, the create-only intake
 * token). "Authorization: Bearer kd_..." over HTTPS only. Stored as SHA-256.
 * scopes JSON: {"leads:write": "2027-02-15T10:00:00Z", "import:write": "2026-11-23T12:00:00Z"}
 *
 * Every scope ends (security hardening B6, V34/V37; CONTRACT M36): a new token's scopes end api.token_days (default
 * 90) after it is made or rotated, import:write at its own setting. A scope stored with no end (null, a token made
 * before this change) is read as ending api.token_days after the token was made, so nothing has to be rewritten.
 * erase:run is not given to anyone until Claude's half of an erasure exists (NOT_YET). The connections a token is
 * used from are remembered as HMACs (api_token_ip); a new one raises an owner flag.
 */
final class ApiTokens
{
    /** §8.2 scopes. */
    public const ALL_SCOPES = [
        'leads:write', 'leads:read', 'details:write', 'dentally:write', 'outbox:run',
        'replies:write', 'stop:write', 'metrics:write', 'runs:write', 'import:write', 'erase:run',
        'intake:create',
    ];

    /** Scopes nobody is given yet: Claude's half of an erasure (POST /api/v1/erasures/{id}/complete) is still 🔧. */
    public const NOT_YET = ['erase:run'];

    /** How long a scope lasts from when its token is made or rotated (config api.token_days, 7–365, default 90). */
    public static function tokenDays(): int
    {
        return max(7, min(365, (int)Config::get('api.token_days', 90)));
    }

    /** The end for a token made or rotated now (to the minute). */
    public static function defaultExpiry(): string
    {
        return Clock::now()->modify('+' . self::tokenDays() . ' days')->format('Y-m-d\TH:i:00\Z');
    }

    /** The default end of Claude's one-off import permission: Mon 14 Dec 12:00 UTC (the go-live moved to December, 2 Dec).
     *  An install after it still gets 48 hours; the owner can change it in Settings. */
    public const IMPORT_EXPIRY_DEFAULT = '2026-12-14T12:00:00Z';
    /** At install, the import always stays open at least this long, so a late install can still move the prototype across. */
    public const IMPORT_MIN_HOURS_AT_INSTALL = 48;

    /**
     * The scopes the installer gives the Claude token. import:write expires at the setting
     * import_scope_expires_at (default Mon 23 Nov 12:00 UTC; the owner can change it in
     * Settings › Claude & API, which also moves it on Claude's live token). If that time is less
     * than 48 hours away when the installer runs, the installer moves it to install time + 48 h.
     */
    public static function claudeScopes(bool $atInstall = false): array
    {
        $scopes = [];
        $end = self::defaultExpiry();
        foreach (self::ALL_SCOPES as $s) {
            if ($s !== 'intake:create' && !in_array($s, self::NOT_YET, true)) {
                $scopes[$s] = $end;
            }
        }
        $exp = Db::val("SELECT value_json FROM setting WHERE setting_key = 'import_scope_expires_at'");
        $exp = $exp ? (string)Json::decode((string)$exp) : self::IMPORT_EXPIRY_DEFAULT;
        if ($atInstall) {
            $min = Clock::now()->modify('+' . self::IMPORT_MIN_HOURS_AT_INSTALL . ' hours');
            try {
                $late = Clock::parseIso($exp) < $min;
            } catch (\Throwable) {
                $late = true;
            }
            if ($late) {
                $exp = $min->setTime((int)$min->format('H'), 0)->modify('+1 hour')->format('Y-m-d\TH:i:s\Z');
                \KD\Domain\Settings::put('import_scope_expires_at', $exp, 'Install after the default: the import stays open for 48 hours');
            }
        }
        $scopes['import:write'] = $exp;
        return $scopes;
    }

    /**
     * Move import:write on every live Claude token to $iso (the owner's setting change).
     * @return int tokens changed
     */
    public static function moveImportExpiry(string $iso): int
    {
        $n = 0;
        foreach (Db::all("SELECT id, scopes FROM api_token WHERE kind = 'claude' AND revoked_at IS NULL") as $t) {
            $scopes = Json::decode((string)$t['scopes']) ?? [];
            if (!is_array($scopes) || !array_key_exists('import:write', $scopes)) {
                continue;
            }
            $scopes['import:write'] = $iso;
            Db::update('api_token', ['scopes' => Json::encode((object)$scopes)], 'id = :id', ['id' => (int)$t['id']]);
            $n++;
        }
        return $n;
    }

    /**
     * @param array<string,?string> $scopes
     * @return array{id:int, public_id:string, token:string}
     */
    public static function create(string $name, string $kind, array $scopes, ?string $createdBy): array
    {
        foreach ($scopes as $s => $exp) {
            if (!in_array($s, self::ALL_SCOPES, true) || in_array($s, self::NOT_YET, true)) {
                throw new \InvalidArgumentException("Unknown scope $s");
            }
            $scopes[$s] = $exp ?? self::defaultExpiry();
        }
        $token = 'kd_' . Crypto::token(32);
        $publicId = Ulid::new();
        $id = Db::insert('api_token', [
            'public_id' => $publicId,
            'name' => $name,
            'kind' => $kind,
            'token_hash' => Crypto::sha256($token),
            'token_hint' => substr($token, 0, 9) . '…',
            'scopes' => Json::encode((object)$scopes),
            'created_at' => Clock::db(),
            'created_by' => $createdBy,
        ]);
        return ['id' => $id, 'public_id' => $publicId, 'token' => $token];
    }

    /** @return array<string,mixed> the api_token row */
    public static function authenticate(Request $req): array
    {
        if (!$req->https && (bool)Config::get('api.require_https', true) && Config::isProduction()) {
            throw new HttpError(403, 'https_required', 'API tokens only work over HTTPS.');
        }
        $h = (string)$req->header('authorization');
        if (!preg_match('/^Bearer\s+(kd_[A-Za-z0-9_-]{20,100})$/', trim($h), $m)) {
            throw new HttpError(401, 'token_invalid', 'Send Authorization: Bearer <token>.', [], ['WWW-Authenticate' => 'Bearer']);
        }
        $row = Db::one('SELECT * FROM api_token WHERE token_hash = :h', ['h' => Crypto::sha256($m[1])]);
        if ($row === null || $row['revoked_at'] !== null) {
            throw new HttpError(401, 'token_invalid', 'API token not valid.', [], ['WWW-Authenticate' => 'Bearer']);
        }
        $now = Clock::now();
        $last = Clock::fromDb($row['last_used_at']);
        if ($last === null || $now->getTimestamp() - $last->getTimestamp() >= 30) {
            Db::update('api_token', ['last_used_at' => Clock::db($now), 'last_used_ip' => $req->ip], 'id = :id', ['id' => (int)$row['id']]);
        }
        self::noteConnection($row, $req->ip);
        return $row;
    }

    /**
     * Remember the connection a token is used from (an HMAC of the IP, never the IP). The first one is just recorded;
     * any later new one raises one owner flag per token until he looks (B6, V37).
     */
    public static function noteConnection(array $token, string $ip): void
    {
        if (!Schema::accessReady()) {
            return;
        }
        $h = Crypto::blindIndex('token_ip', $ip);
        $now = Clock::db();
        $n = Db::exec('UPDATE api_token_ip SET last_seen_at = :t WHERE token_id = :k AND ip_hmac = :h', ['t' => $now, 'k' => (int)$token['id'], 'h' => $h]);
        if ($n > 0) {
            return;
        }
        $known = (int)Db::val('SELECT COUNT(*) FROM api_token_ip WHERE token_id = :k', ['k' => (int)$token['id']]);
        Db::exec('INSERT IGNORE INTO api_token_ip (token_id, ip_hmac, first_seen_at, last_seen_at) VALUES (:k, :h, :t, :t)', ['k' => (int)$token['id'], 'h' => $h, 't' => $now]);
        if ($known > 0) {
            Audit::record('api_token_new_ip', 'api_token', (string)$token['public_id']);
            Flags::alert('security', 'token_ip:' . $token['public_id'], 'API token "' . $token['name'] . '" was used from a new connection, '
                . Clock::london(Clock::now())->format('D j M H:i') . '. Not expected? Settings › Claude & API › Revoke.');
        }
    }

    /** When a scope ends: its stored end, or (stored without one, before B6) api.token_days after the token was made. */
    public static function scopeExpiry(array $token, string $scope): ?\DateTimeImmutable
    {
        $scopes = Json::decode((string)$token['scopes']);
        if (!is_array($scopes) || !array_key_exists($scope, $scopes)) {
            return null;
        }
        $exp = $scopes[$scope];
        if ($exp === null) {
            return Clock::fromDb((string)$token['created_at'])?->modify('+' . self::tokenDays() . ' days');
        }
        try {
            return Clock::parseIso((string)$exp);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function hasScope(array $token, string $scope): bool
    {
        if (in_array($scope, self::NOT_YET, true)) {
            return false;
        }
        $end = self::scopeExpiry($token, $scope);
        return $end !== null && Clock::now() < $end;
    }

    /**
     * A token manager's password was changed or reset: every live Claude token is turned off too (B6, V34), so a
     * suspected break-in can be shut with one step. The create-only intake token (the website form) is kept: it
     * can only add sign-ups and turning it off would stop them. Returns how many were turned off.
     */
    public static function revokeOnPasswordChange(array $user, string $why): int
    {
        if (!in_array('api_tokens.manage', Permissions::forRole((string)$user['role']), true)) {
            return 0;
        }
        $rows = Db::all("SELECT id, public_id, name FROM api_token WHERE kind = 'claude' AND revoked_at IS NULL");
        foreach ($rows as $t) {
            Db::exec('UPDATE api_token SET revoked_at = :t WHERE id = :id AND revoked_at IS NULL', ['t' => Clock::db(), 'id' => (int)$t['id']]);
            Audit::record('api_token_revoke', 'api_token', (string)$t['public_id'], null, ['reason' => $why]);
        }
        if ($rows !== []) {
            Flags::alert('security', 'tokens_revoked:' . Clock::db(), $user['name'] . '\'s password changed, so Claude\'s API token was turned off. Make a new one: Settings › Claude & API.');
        }
        return count($rows);
    }

    /** @return array{token:string} new secret, shown once; the old one stops working at once. */
    public static function rotate(int $id): array
    {
        $token = 'kd_' . Crypto::token(32);
        // A new secret starts a new term: every scope but import:write (its own setting) ends api.token_days from now.
        $row = Db::one('SELECT scopes FROM api_token WHERE id = :id', ['id' => $id]);
        $scopes = $row === null ? [] : (Json::decode((string)$row['scopes']) ?: []);
        $end = self::defaultExpiry();
        foreach (array_keys($scopes) as $s) {
            if (in_array($s, self::NOT_YET, true)) {
                unset($scopes[$s]);
            } elseif ($s !== 'import:write') {
                $scopes[$s] = $end;
            }
        }
        $n = Db::update('api_token', [
            'token_hash' => Crypto::sha256($token),
            'token_hint' => substr($token, 0, 9) . '…',
            'scopes' => Json::encode((object)$scopes),
        ], 'id = :id AND revoked_at IS NULL', ['id' => $id]);
        if ($n === 0) {
            throw HttpError::notFound('No such token, or it has been revoked.');
        }
        return ['token' => $token];
    }

    /** Public view for Settings › Claude & API (never the hash). */
    public static function view(array $row): array
    {
        $scopes = Json::decode((string)$row['scopes']) ?: [];
        $list = [];
        foreach (array_keys($scopes) as $s) {
            $end = self::scopeExpiry($row, (string)$s);
            $list[] = ['scope' => $s, 'expires_at' => $end === null ? null : Clock::isoOf($end), 'active' => self::hasScope($row, (string)$s)];
        }
        return [
            'id' => $row['public_id'],
            'name' => $row['name'],
            'kind' => $row['kind'],
            'hint' => $row['token_hint'],
            'scopes' => $list,
            'created_at' => Clock::iso($row['created_at']),
            'last_used_at' => Clock::iso($row['last_used_at']),
            'revoked_at' => Clock::iso($row['revoked_at']),
        ];
    }
}
