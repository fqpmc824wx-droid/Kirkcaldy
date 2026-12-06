<?php
declare(strict_types=1);

namespace KD\Controllers;

use KD\Auth\Ctx;
use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Request;
use KD\Core\Json;
use KD\Core\Schema;
use KD\Core\Ulid;
use KD\Domain\CallingWindow;
use KD\Domain\Flags;
use KD\Domain\Settings;
use KD\Domain\Shifts;

/**
 * Claude heartbeat (§8.3 POST /runs, /runs/{id}/finish) — the reference
 * implementation of a token endpoint. The rest of /api/v1 is the domain
 * engineer's: SyncController.
 */
final class SyncRunsController
{
    /** GET /api/v1/ping — token check for Claude's set-up. */
    public static function ping(Request $req, Ctx $ctx): array
    {
        $scopes = Json::decode((string)$ctx->token['scopes']) ?: [];
        return [
            'ok' => true,
            'token' => $ctx->token['name'],
            'scopes' => array_values(array_filter(array_keys($scopes), static fn($s) => $ctx->hasScope($s))),
            'server_time' => Clock::isoOf(Clock::now()),
        ];
    }

    /** POST /api/v1/runs {started_at?} → run id + the run settings. */
    public static function start(Request $req, Ctx $ctx): array
    {
        $body = $req->json();
        $started = Clock::now();
        if (isset($body['started_at'])) {
            try {
                $started = Clock::parseIso((string)$body['started_at']);
            } catch (\Throwable) {
                throw HttpError::validation(['started_at' => 'ISO-8601 with an offset.']);
            }
        }
        $pub = Ulid::new();
        Db::tx(static function () use ($pub, $started, $ctx): void {
            Db::insert('claude_run', [
                'public_id' => $pub,
                'token_id' => (int)$ctx->token['id'],
                'started_at' => Clock::db($started),
                'next_expected_at' => Clock::db($started->modify('+60 minutes')),
                'status' => 'running',
            ]);
            Audit::record('claude_run_start', 'claude_run', $pub);
            // R17: Claude is back, so the "Claude down" flag closes itself.
            Flags::resolveByKey('claude_down', 'claude_down', 'Claude checked in');
        });
        // §10.4: Claude appends this to the sheet's log tab every run, so the history is anchored outside the database.
        $anchor = Db::tx(static fn() => Audit::anchorHead());
        return ['run_id' => $pub] + self::runSettings() + ['audit_head' => $anchor];
    }

    /** POST /api/v1/runs/{id}/finish {counts, errors[], next_expected_at} */
    public static function finish(Request $req, Ctx $ctx): array
    {
        $run = Db::one('SELECT * FROM claude_run WHERE public_id = :p', ['p' => $req->param('id')]);
        if ($run === null) {
            throw HttpError::notFound('No such run.');
        }
        $body = $req->json();
        $counts = $body['counts'] ?? [];
        $errors = $body['errors'] ?? [];
        if (!is_array($counts) || !is_array($errors) || !array_is_list($errors)) {
            throw HttpError::validation(['counts' => 'An object of name => number.', 'errors' => 'A list.']);
        }
        foreach ($counts as $k => $v) {
            if (!is_string($k) || !is_int($v)) {
                throw HttpError::validation(['counts' => 'An object of name => whole number.']);
            }
        }
        $next = null;
        if (isset($body['next_expected_at'])) {
            try {
                $next = Clock::parseIso((string)$body['next_expected_at']);
            } catch (\Throwable) {
                throw HttpError::validation(['next_expected_at' => 'ISO-8601 with an offset.']);
            }
        }
        // Errors are short codes/messages about records, by public id: never patient values.
        $errors = array_slice(array_map(static fn($e) => is_array($e) ? array_slice($e, 0, 6) : mb_substr((string)$e, 0, 200), $errors), 0, 100);
        $status = $errors === [] ? 'ok' : 'errors';
        Db::tx(static function () use ($run, $counts, $errors, $next, $status): void {
            // The errors are Claude's own words about records: stored encrypted (V14). Only the owner (and Claude's own
            // reply) sees them; everyone else sees how many.
            $set = [
                'finished_at' => Clock::db(),
                'next_expected_at' => $next === null ? $run['next_expected_at'] : Clock::db($next),
                'counts_json' => Json::encode((object)$counts),
                'status' => $status,
            ];
            $set += Schema::auditCtxReady()
                ? ['errors_json' => null, 'errors_enc' => $errors === [] ? null : Crypto::encrypt(Json::encode($errors)), 'error_count' => count($errors)]
                : ['errors_json' => Json::encode($errors)];
            Db::update('claude_run', $set, 'id = :id', ['id' => (int)$run['id']]);
            Audit::record('claude_run_finish', 'claude_run', (string)$run['public_id'], null, ['status' => $status, 'counts' => $counts, 'error_count' => count($errors)]);
        });
        $anchor = Db::tx(static fn() => Audit::anchorHead());
        return ['run' => AdminController::runView(Db::one('SELECT * FROM claude_run WHERE id = :id', ['id' => (int)$run['id']]), true), 'audit_head' => $anchor];
    }

    /** @return array<string,mixed> */
    public static function runSettings(): array
    {
        $templates = [];
        foreach (Db::all("SELECT template_key, subject, body, version FROM template WHERE status = 'approved' AND template_key IN ('C1','T1','E1','E2','E3','E4') ORDER BY template_key") as $t) {
            $templates[(string)$t['template_key']] = ['subject' => $t['subject'], 'body' => $t['body'], 'version' => (int)$t['version']];
        }
        $win = CallingWindow::windowStatus();
        return [
            'server_time' => Clock::isoOf(Clock::now()),
            'paused' => (bool)Settings::get('claude_paused', false),
            'calling_window' => ['start' => $win['start'], 'end' => $win['end'], 'open' => $win['open'], 'timezone' => 'Europe/London'],
            'staffed_now' => Shifts::staffedAt(),
            'hold_text_minutes' => (int)Settings::get('hold_text_minutes', 60),
            'templates' => $templates,
            'feed_head' => (int)(Db::val('SELECT MAX(seq) FROM change_log') ?? 0),
        ];
    }
}
