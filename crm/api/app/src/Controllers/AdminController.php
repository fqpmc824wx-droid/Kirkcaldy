<?php
declare(strict_types=1);

namespace KD\Controllers;

use KD\Auth\ApiTokens;
use KD\Auth\Ctx;
use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Request;
use KD\Core\Json;
use KD\Domain\Flags;
use KD\Domain\Settings;

/** Audit viewer, settings, Claude tokens / status / pause (owner screens; CONTRACT.md §6). */
final class AdminController
{
    /** GET /api/audit?before={seq}&limit=50&entity=&entity_id= — Monday's basic viewer. No personal values. */
    public static function audit(Request $req, Ctx $ctx): array
    {
        $limit = max(1, min(200, (int)($req->query['limit'] ?? 50)));
        $where = ['1=1'];
        $p = [];
        if (isset($req->query['before']) && ctype_digit((string)$req->query['before'])) {
            $where[] = 'a.seq < :before';
            $p['before'] = (int)$req->query['before'];
        }
        // V1.2 C9: ?hide_locks=1 leaves out the call locks (lock_claim / lock_release), which otherwise fill the page.
        if (($req->query['hide_locks'] ?? '') === '1') {
            $where[] = "a.action NOT IN ('lock_claim','lock_release')";
        }
        foreach (['entity', 'entity_id', 'action'] as $f) {
            if (isset($req->query[$f]) && is_string($req->query[$f]) && $req->query[$f] !== '') {
                $where[] = "a.$f = :$f";
                $p[$f] = $req->query[$f];
            }
        }
        $rows = Db::all(
            'SELECT a.seq, a.at, a.actor_type, a.actor_id, a.action, a.entity, a.entity_id, a.before_json, a.after_json, a.reason, a.hash,
                    u.name AS user_name
               FROM audit a LEFT JOIN `user` u ON a.actor_type = \'user\' AND u.id = a.actor_id
              WHERE ' . implode(' AND ', $where) . ' ORDER BY a.seq DESC LIMIT ' . $limit,
            $p
        );
        $items = [];
        // The reason is encrypted since B1 (audit_value "@reason"); the owner's viewer shows it decrypted.
        $ctx = Audit::context(array_map(static fn($r) => (int)$r['seq'], $rows));
        foreach ($rows as $r) {
            $before = Json::decode($r['before_json']) ?? [];
            $after = Json::decode($r['after_json']) ?? [];
            $changes = [];
            foreach (array_unique(array_merge(array_keys((array)$before), array_keys((array)$after))) as $f) {
                $b = $before[$f] ?? null;
                $a = $after[$f] ?? null;
                $hidden = self::hasValueRef($b) || self::hasValueRef($a);
                $changes[] = $hidden
                    ? ['field' => $f, 'hidden' => true]
                    : ['field' => $f, 'before' => $b, 'after' => $a];
            }
            $items[] = [
                'seq' => (int)$r['seq'],
                'at' => Clock::iso($r['at']),
                'who' => match ($r['actor_type']) {
                    'user' => $r['user_name'] ?? 'Unknown',
                    'claude' => 'Claude',
                    'patient' => 'Patient (link)',
                    'installer' => 'Installer',
                    default => 'System',
                },
                'actor_type' => $r['actor_type'],
                'action' => $r['action'],
                'entity' => $r['entity'],
                'entity_id' => $r['entity_id'],
                'changes' => $changes,
                'reason' => $ctx[(int)$r['seq']]['reason'] ?? null,
            ];
        }
        $next = $items === [] ? null : end($items)['seq'];
        return ['items' => $items, 'next_before' => count($items) === $limit ? $next : null, 'head' => Audit::head()];
    }

    /** A value (or a container holding one) that the audit layer replaced by {"$v": hash}. */
    private static function hasValueRef(mixed $v): bool
    {
        if (!is_array($v)) {
            return false;
        }
        if (isset($v['$v'])) {
            return true;
        }
        foreach ($v as $x) {
            if (self::hasValueRef($x)) {
                return true;
            }
        }
        foreach (array_keys($v) as $k) {
            if (str_starts_with((string)$k, '$k')) {
                return true;
            }
        }
        return false;
    }

    /** GET /api/audit/verify */
    public static function verify(Request $req, Ctx $ctx): array
    {
        return Audit::verify(true);
    }

    /** GET /api/settings — public keys for everyone; owner sees all. */
    public static function settings(Request $req, Ctx $ctx): array
    {
        $all = Settings::all();
        unset($all['installed_at']);
        if (!$ctx->can('settings.manage')) {
            $all = array_intersect_key($all, array_flip(Settings::PUBLIC_KEYS));
        }
        return ['settings' => $all, 'editable' => $ctx->can('settings.manage') ? Settings::EDITABLE : []];
    }

    /** PATCH /api/settings {key: value, ...} */
    public static function updateSettings(Request $req, Ctx $ctx): array
    {
        $changes = $req->json();
        if ($changes === [] || array_is_list($changes)) {
            throw HttpError::validation(['_' => 'Send an object of setting => value.']);
        }
        if (array_intersect(array_keys($changes), Settings::REAUTH_KEYS) !== []) {
            \KD\Auth\SessionManager::requireReauth((array)$ctx->session, match (true) {
                array_key_exists(\KD\Auth\OwnerTwoFactor::KEY, $changes) => 'Enter your password or code to change whether owners need a code.',
                array_key_exists('import_scope_expires_at', $changes) => 'Enter your password or code to change Claude\'s import permission.',
                default => 'Enter your password or code to change how long devices stay signed in.',
            });
        }
        Settings::update($changes);
        return self::settings($req, $ctx);
    }

    /** GET /api/claude/status — the heartbeat line (rail, Overview, Claude & rules). */
    public static function claudeStatus(Request $req, Ctx $ctx): array
    {
        $last = Db::one('SELECT * FROM claude_run ORDER BY started_at DESC LIMIT 1');
        $runs = Db::all('SELECT * FROM claude_run ORDER BY started_at DESC LIMIT 20');
        $late = true;
        if ($last !== null) {
            $late = Clock::now()->getTimestamp() - Clock::fromDb($last['started_at'])->getTimestamp() >= 75 * 60;
        }
        return [
            'heartbeat' => $last === null ? 'never' : ($late ? 'late' : 'ok'),
            // Claude's error text is for the owner; everyone else sees only how many (V14).
            'last_run' => $last === null ? null : self::runView($last, $ctx->isOwner()),
            'next_expected_at' => $last === null ? null : Clock::iso($last['next_expected_at']),
            'paused' => (bool)Settings::get('claude_paused', false),
            'runs' => array_map(static fn($r) => self::runView($r, $ctx->isOwner()), $runs),
        ];
    }

    /**
     * A Claude run. $withErrors: the errors themselves (owner, and Claude's own run reply); otherwise [] and the count.
     * @return array<string,mixed>
     */
    public static function runView(array $r, bool $withErrors = false): array
    {
        $legacy = Json::decode($r['errors_json'] ?? null);
        $count = is_array($legacy) ? count($legacy) : (int)($r['error_count'] ?? 0);
        return [
            'id' => $r['public_id'],
            'started_at' => Clock::iso($r['started_at']),
            'finished_at' => Clock::iso($r['finished_at']),
            'next_expected_at' => Clock::iso($r['next_expected_at']),
            'status' => $r['status'],
            'counts' => Json::decode($r['counts_json']) ?? (object)[],
            'errors' => $withErrors ? self::runErrors($r) : [],
            'error_count' => $count,
        ];
    }

    /** The run's errors: encrypted since 0012 (errors_enc), older rows from errors_json. @return list<mixed> */
    public static function runErrors(array $r): array
    {
        if (($r['errors_enc'] ?? null) !== null) {
            $plain = \KD\Domain\Views::open($r['errors_enc'], 'Claude run errors', null, null);
            $list = $plain === null ? null : Json::decode($plain);
            return is_array($list) ? array_values($list) : [];
        }
        $list = Json::decode($r['errors_json'] ?? null);
        return is_array($list) ? array_values($list) : [];
    }

    /** POST /api/claude/pause {paused} (owner, re-auth: "asks for your code") — P1. */
    public static function pause(Request $req, Ctx $ctx): array
    {
        $paused = (bool)$req->bool('paused');
        Db::tx(static function () use ($paused): void {
            Settings::put('claude_paused', $paused, $paused ? 'Paused all Claude messages' : 'Resumed Claude messages');
            Db::exec('UPDATE rule SET enabled = :e, version = version + 1, updated_at = :t WHERE rule_key = \'P1\'', ['e' => $paused ? 1 : 0, 't' => Clock::db()]);
        });
        return ['paused' => $paused];
    }

    /** GET /api/claude/tokens */
    public static function tokens(Request $req, Ctx $ctx): array
    {
        return ['tokens' => array_map([ApiTokens::class, 'view'], Db::all('SELECT * FROM api_token ORDER BY id'))];
    }

    /** POST /api/claude/tokens {name, kind, scopes[]} (re-auth) → {token} shown once. */
    public static function createToken(Request $req, Ctx $ctx): array
    {
        $name = (string)$req->str('name', true, 80);
        $kind = (string)($req->str('kind', false, 10) ?? 'claude');
        $scopes = $req->json()['scopes'] ?? null;
        if (!in_array($kind, ['claude', 'intake'], true) || !is_array($scopes) || $scopes === []) {
            throw HttpError::validation(['scopes' => 'A list of scopes.', 'kind' => 'claude or intake']);
        }
        if ($kind === 'intake' && array_values($scopes) !== ['intake:create']) {
            throw HttpError::validation(['scopes' => 'An intake token may only have intake:create.']);
        }
        $map = [];
        foreach ($scopes as $s) {
            if (!is_string($s) || !in_array($s, ApiTokens::ALL_SCOPES, true) || in_array($s, ApiTokens::NOT_YET, true)) {
                throw HttpError::validation(['scopes' => 'Unknown scope.']);
            }
            // Every scope ends (B6): import:write at its setting, the rest api.token_days from now (ApiTokens::create).
            $map[$s] = $s === 'import:write' ? (string)Settings::get('import_scope_expires_at') : null;
        }
        $t = ApiTokens::create($name, $kind, $map, (string)$ctx->userId());
        Audit::record('api_token_create', 'api_token', $t['public_id'], null, ['name' => $name, 'kind' => $kind, 'scopes' => array_keys($map)]);
        // The owner is told about every new token (B6, V34), even his own: a stolen session could make one.
        Flags::alert('security', 'token_new:' . $t['public_id'], ($ctx->user['name'] ?? 'Someone') . ' made API token "' . $name . '", '
            . Clock::london(Clock::now())->format('D j M H:i') . '. Not you? Settings › Claude & API › Revoke.');
        $row = Db::one('SELECT * FROM api_token WHERE id = :id', ['id' => $t['id']]);
        return ['token' => $t['token'], 'details' => ApiTokens::view($row)];
    }

    /** POST /api/claude/tokens/{id}/rotate (re-auth) */
    public static function rotateToken(Request $req, Ctx $ctx): array
    {
        $row = self::findToken($req->param('id'));
        $r = ApiTokens::rotate((int)$row['id']);
        Audit::record('api_token_rotate', 'api_token', (string)$row['public_id']);
        return ['token' => $r['token'], 'details' => ApiTokens::view(Db::one('SELECT * FROM api_token WHERE id = :id', ['id' => (int)$row['id']]))];
    }

    /** POST /api/claude/tokens/{id}/revoke (re-auth) */
    public static function revokeToken(Request $req, Ctx $ctx): array
    {
        $row = self::findToken($req->param('id'));
        Db::exec('UPDATE api_token SET revoked_at = :t WHERE id = :id AND revoked_at IS NULL', ['t' => Clock::db(), 'id' => (int)$row['id']]);
        Audit::record('api_token_revoke', 'api_token', (string)$row['public_id']);
        return ['details' => ApiTokens::view(Db::one('SELECT * FROM api_token WHERE id = :id', ['id' => (int)$row['id']]))];
    }

    /** GET /api/claude/calls — the last 50 API calls (no bodies). */
    public static function calls(Request $req, Ctx $ctx): array
    {
        $rows = Db::all('SELECT c.*, t.name AS token_name FROM api_call_log c LEFT JOIN api_token t ON t.id = c.token_id ORDER BY c.id DESC LIMIT 50');
        return ['calls' => array_map(static fn($r) => [
            'at' => Clock::iso($r['at']),
            'token' => $r['token_name'],
            'method' => $r['method'],
            'path' => $r['path'],
            'status' => (int)$r['status'],
            'ms' => (int)$r['ms'],
        ], $rows), 'feed_head' => (int)(Db::val('SELECT MAX(seq) FROM change_log') ?? 0)];
    }

    /** @return array<string,mixed> */
    private static function findToken(string $publicId): array
    {
        $row = Db::one('SELECT * FROM api_token WHERE public_id = :p', ['p' => $publicId]);
        if ($row === null) {
            throw HttpError::notFound('No such token.');
        }
        return $row;
    }
}
