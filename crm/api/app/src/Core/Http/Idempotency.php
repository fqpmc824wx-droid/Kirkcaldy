<?php
declare(strict_types=1);

namespace KD\Core\Http;

use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;

/**
 * Idempotency-Key handling for API-token writes (§8.1).
 *  - Same key + same request (method, path, body)  -> the stored response is replayed
 *    with header "Idempotent-Replayed: true"; nothing runs twice.
 *  - Same key + different request                  -> 409 idempotency_conflict.
 *  - Same key while the first is still running     -> 409 idempotency_conflict (retry later).
 *  - 5xx responses are not stored, so a retry runs again.
 * Stored bodies are encrypted; rows are purged after 7 days.
 */
final class Idempotency
{
    public static function begin(Request $req, array $token): ?Response
    {
        $key = (string)$req->header('idempotency-key');
        if ($key === '') {
            throw new HttpError(400, 'bad_request', 'Send an Idempotency-Key header with every write.');
        }
        if (!preg_match('/^[A-Za-z0-9._:\-]{8,128}$/', $key)) {
            throw new HttpError(400, 'bad_request', 'Idempotency-Key must be 8–128 characters of A–Z, a–z, 0–9, . _ : -');
        }
        $hash = hash('sha256', $req->method . "\n" . $req->path . "\n" . $req->body);
        $row = Db::one('SELECT * FROM idempotency WHERE token_id = :t AND idem_key = :k', ['t' => (int)$token['id'], 'k' => $key]);
        if ($row !== null) {
            if (!hash_equals((string)$row['request_hash'], $hash)) {
                throw new HttpError(409, 'idempotency_conflict', 'This Idempotency-Key was already used for a different request.');
            }
            if ($row['response_status'] === null) {
                $age = Clock::now()->getTimestamp() - Clock::fromDb($row['created_at'])->getTimestamp();
                if ($age < 120) {
                    throw new HttpError(409, 'idempotency_conflict', 'The first request with this key is still running. Retry shortly.');
                }
                Db::exec('DELETE FROM idempotency WHERE id = :id', ['id' => (int)$row['id']]);
            } else {
                $body = Crypto::decrypt($row['response_enc']) ?? '';
                $res = new Response((int)$row['response_status'], $body, ['Content-Type' => 'application/json; charset=utf-8']);
                if ((int)$row['response_status'] >= 400) {
                    $res->headers['Content-Type'] = 'application/problem+json; charset=utf-8';
                }
                $res->headers['Idempotent-Replayed'] = 'true';
                return $res;
            }
        }
        try {
            Db::insert('idempotency', [
                'token_id' => (int)$token['id'],
                'idem_key' => $key,
                'method' => $req->method,
                'path' => mb_substr($req->path, 0, 190),
                'request_hash' => $hash,
                'created_at' => Clock::db(),
            ]);
        } catch (\PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                throw new HttpError(409, 'idempotency_conflict', 'The first request with this key is still running. Retry shortly.');
            }
            throw $e;
        }
        return null;
    }

    public static function finish(Request $req, array $token, Response $res): void
    {
        $key = (string)$req->header('idempotency-key');
        if ($res->status >= 500) {
            Db::exec('DELETE FROM idempotency WHERE token_id = :t AND idem_key = :k', ['t' => (int)$token['id'], 'k' => $key]);
            return;
        }
        Db::exec(
            'UPDATE idempotency SET response_status = :s, response_enc = :b WHERE token_id = :t AND idem_key = :k',
            ['s' => $res->status, 'b' => Crypto::encrypt($res->body), 't' => (int)$token['id'], 'k' => $key]
        );
    }

    public static function purge(): int
    {
        return Db::exec('DELETE FROM idempotency WHERE created_at < :t', ['t' => Clock::db(Clock::now()->modify('-7 days'))]);
    }
}
