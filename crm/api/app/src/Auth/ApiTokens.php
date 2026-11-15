<?php
declare(strict_types=1);

namespace KD\Auth;

use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Request;
use KD\Core\Json;
use KD\Core\Ulid;

/**
 * Scoped API tokens for Claude (and, later in week 1, the create-only intake
 * token). "Authorization: Bearer kd_..." over HTTPS only. Stored as SHA-256.
 * scopes JSON: {"leads:write": null, "import:write": "2026-11-16T12:00:00Z"}
 * (null = no expiry).
 */
final class ApiTokens
{
    /** §8.2 scopes. */
    public const ALL_SCOPES = [
        'leads:write', 'leads:read', 'details:write', 'dentally:write', 'outbox:run',
        'replies:write', 'stop:write', 'metrics:write', 'runs:write', 'import:write', 'erase:run',
        'intake:create',
    ];

    /** The scopes the installer gives the Claude token. import:write expires Mon 16 Nov 12:00. */
    public static function claudeScopes(): array
    {
        $scopes = [];
        foreach (self::ALL_SCOPES as $s) {
            if ($s !== 'intake:create') {
                $scopes[$s] = null;
            }
        }
        $exp = Db::val("SELECT value_json FROM setting WHERE setting_key = 'import_scope_expires_at'");
        $scopes['import:write'] = $exp ? Json::decode((string)$exp) : '2026-11-16T12:00:00Z';
        return $scopes;
    }

    /**
     * @param array<string,?string> $scopes
     * @return array{id:int, public_id:string, token:string}
     */
    public static function create(string $name, string $kind, array $scopes, ?string $createdBy): array
    {
        foreach (array_keys($scopes) as $s) {
            if (!in_array($s, self::ALL_SCOPES, true)) {
                throw new \InvalidArgumentException("Unknown scope $s");
            }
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
        return $row;
    }

    public static function hasScope(array $token, string $scope): bool
    {
        $scopes = Json::decode((string)$token['scopes']);
        if (!is_array($scopes) || !array_key_exists($scope, $scopes)) {
            return false;
        }
        $exp = $scopes[$scope];
        if ($exp === null) {
            return true;
        }
        try {
            return Clock::now() < Clock::parseIso((string)$exp);
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array{token:string} new secret, shown once; the old one stops working at once. */
    public static function rotate(int $id): array
    {
        $token = 'kd_' . Crypto::token(32);
        $n = Db::update('api_token', [
            'token_hash' => Crypto::sha256($token),
            'token_hint' => substr($token, 0, 9) . '…',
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
        foreach ($scopes as $s => $exp) {
            $list[] = ['scope' => $s, 'expires_at' => $exp, 'active' => self::hasScope($row, $s)];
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
