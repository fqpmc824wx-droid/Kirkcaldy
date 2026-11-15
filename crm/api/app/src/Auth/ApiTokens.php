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
 * scopes JSON: {"leads:write": null, "import:write": "2026-11-23T12:00:00Z"}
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

    /** The default end of Claude's one-off import permission: Mon 23 Nov 12:00 UTC (covers the Thu 19 Nov switch and the Mon 23 fallback). */
    public const IMPORT_EXPIRY_DEFAULT = '2026-11-23T12:00:00Z';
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
        foreach (self::ALL_SCOPES as $s) {
            if ($s !== 'intake:create') {
                $scopes[$s] = null;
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
