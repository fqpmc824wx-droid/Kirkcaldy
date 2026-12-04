<?php
declare(strict_types=1);

namespace KD\Meta;

use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Kernel;
use KD\Core\Http\Request;
use KD\Core\Http\Response;
use KD\Core\Json;
use KD\Core\RateLimiter;
use KD\Domain\Flags;
use KD\Domain\Settings;

/**
 * POST /api/meta/webhook (META_INTEGRATION §3.1.2). Must answer in under a second, so it only checks and
 * stores; the minute cron does the work.
 *
 *  1. Content-Type and X-Hub-Signature-256 are checked before the body is read (Request::fromGlobals), and the
 *     body is capped (413 when too big, never a false signature failure).
 *  2. No app secret yet → 503, so Meta retries later.
 *  3. HMAC-SHA256 over the raw bytes exactly as received, compared with hash_equals, before any rate limit:
 *     a valid signature is never blocked. Failures are counted per IP (30 in 10 minutes); past that they stop
 *     writing rate-limit rows and raise one meta_down flag (sig_fail).
 *  4. json_decode with JSON_BIGINT_AS_STRING (lead ids are 15–17 digits).
 *  5. One item per entry[].changes[] (and per messaging[]/standby[] element, which this build only receipts).
 *  6. Per item: known asset (the Kirkcaldy Page, a known form), fresh (not over 8 days old, not over 10 minutes
 *     in the future), then stored in one transaction: meta_event rows with HMAC dedupe keys (a leadgen row is a
 *     receipt only), and meta_lead_intake rows (queued / held / ignored_form; an erased row is left alone).
 *  7. 200 text/plain EVENT_RECEIVED, only once the rows are stored (a failed transaction is a 500: Meta retries).
 *  8. Optional inline processing after the response (meta_inline_process; off by default).
 */
final class Webhook
{
    public const SIG_LIMIT = 30;
    public const SIG_WINDOW = 600;
    public const MAX_AGE_SECONDS = 8 * 86400;
    public const MAX_FUTURE_SECONDS = 600;
    /** Objects each endpoint accepts. WhatsApp shares the main app only with wa_on_main (Phase B; not built). */
    public const OBJECTS = ['main' => ['page', 'instagram']];

    public static function receive(Request $req, string $appKey = 'main'): Response
    {
        if ($req->body === Request::UNREAD) {
            self::signatureFailed($req);
        }
        $cap = Request::capFor($req->path);
        if ($req->body === "\0too_large" || strlen($req->body) > $cap) {
            throw new HttpError(413, 'too_large', 'That request is too big.');
        }
        $secret = Secrets::get('app_secret');
        if ($secret === null) {
            throw new HttpError(503, 'meta_unavailable', 'Lead Desk is not connected to Meta yet.', [], ['Retry-After' => '600']);
        }
        $sig = strtolower((string)$req->header('x-hub-signature-256'));
        if (!hash_equals(hash_hmac('sha256', $req->body, $secret), substr($sig, 7))) {
            self::signatureFailed($req);
        }
        try {
            $data = json_decode($req->body, true, 64, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpError(400, 'invalid_json', 'The request body is not valid JSON.');
        }
        if (!is_array($data)) {
            throw new HttpError(400, 'invalid_json', 'The request body must be a JSON object.');
        }
        $items = self::split($data);
        $stored = Db::tx(static fn() => self::store($items, $appKey));
        if ($stored['queued'] > 0 && Settings::get('meta_inline_process', false) === true && Kernel::finishRequestAvailable()) {
            Kernel::afterSend(static fn() => Jobs::inline(5, 3.0));
        }
        return new Response(200, 'EVENT_RECEIVED', ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /** @return never */
    private static function signatureFailed(Request $req): void
    {
        $key = 'metasig:' . $req->ip;
        $now = Clock::now()->getTimestamp();
        $window = gmdate('Y-m-d H:i:s', $now - ($now % self::SIG_WINDOW));
        $hits = (int)(Db::val('SELECT hits FROM rate_limit WHERE rl_key = :k AND window_start = :w', ['k' => $key, 'w' => $window]) ?? 0);
        if ($hits <= self::SIG_LIMIT) {
            [, $hits] = RateLimiter::hit($key, self::SIG_LIMIT, self::SIG_WINDOW);
            if ($hits > self::SIG_LIMIT) {
                Flags::raise('meta_down', [
                    'assignee' => 'owner', 'dedupe_key' => 'sig_fail',
                    'text' => 'Lead Desk is receiving badly signed webhook calls. Check the app secret.',
                ]);
            }
        }
        throw new HttpError(403, 'signature_failed', 'Signature check failed.');
    }

    /**
     * One item per change (or messaging element), with the entry's id and time.
     * @return list<array{object:string, field:string, entry_id:?string, entry_time:?int, value:mixed}>
     */
    public static function split(array $data): array
    {
        $object = is_string($data['object'] ?? null) ? $data['object'] : 'other';
        $items = [];
        foreach ((array)($data['entry'] ?? []) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $eid = isset($entry['id']) && (is_string($entry['id']) || is_int($entry['id'])) ? (string)$entry['id'] : null;
            $etime = isset($entry['time']) && is_numeric($entry['time']) ? (int)$entry['time'] : null;
            foreach ((array)($entry['changes'] ?? []) as $ch) {
                if (is_array($ch)) {
                    $items[] = ['object' => $object, 'field' => is_string($ch['field'] ?? null) ? mb_substr($ch['field'], 0, 40) : 'unknown', 'entry_id' => $eid, 'entry_time' => $etime, 'value' => $ch['value'] ?? null];
                }
            }
            foreach (['messaging', 'standby'] as $kind) {
                foreach ((array)($entry[$kind] ?? []) as $m) {
                    if (is_array($m)) {
                        $items[] = ['object' => $object, 'field' => $kind, 'entry_id' => $eid, 'entry_time' => $etime, 'value' => $m];
                    }
                }
            }
        }
        return $items;
    }

    /** prefix:hex(HMAC(natural key)): only the prefix is readable (§3.1.3). */
    public static function dedupeKey(string $prefix, string $natural): string
    {
        $k = $prefix . ':' . bin2hex(Crypto::blindIndex('meta_dedupe', $natural));
        return strlen($k) > 190 ? 'h:' . hash('sha256', $k) : $k;
    }

    /**
     * Check and store every item in the caller's transaction.
     * @param list<array{object:string, field:string, entry_id:?string, entry_time:?int, value:mixed}> $items
     * @return array{events:int, queued:int}
     */
    public static function store(array $items, string $appKey): array
    {
        $now = Clock::now();
        $nowDb = Clock::db($now);
        $page = Assets::page();
        $forms = [];
        foreach (Assets::forms() as $f) {
            $forms[(string)$f['external_id']] = (string)$f['mode'];
        }
        $leadsLive = Settings::get('meta_leads_live', false) === true;
        $events = [];
        $intake = [];
        $queued = 0;
        foreach ($items as $it) {
            $object = in_array($it['object'], ['page', 'instagram', 'whatsapp_business_account', 'partner'], true) ? $it['object'] : 'other';
            $ev = ['object' => $object, 'field' => $it['field'], 'entry_id' => $it['entry_id'] === null ? null : mb_substr($it['entry_id'], 0, 64),
                'event_at' => null, 'payload' => null, 'status' => 'ignored', 'error' => null, 'dedupe' => null];
            $v = is_array($it['value']) ? $it['value'] : [];
            if (!in_array($object, self::OBJECTS[$appKey] ?? [], true)) {
                $ev['error'] = 'object';
                $ev['dedupe'] = self::dedupeKey('raw', hash('sha256', $object . '|' . $it['field'] . '|' . Json::canonical($it['value'])));
                $events[] = $ev;
                continue;
            }
            if ($object === 'page' && $it['field'] === 'leadgen') {
                $lg = self::str($v['leadgen_id'] ?? null);
                $formId = self::str($v['form_id'] ?? null);
                $pageId = self::str($v['page_id'] ?? null);
                $ts = isset($v['created_time']) && is_numeric($v['created_time']) ? (int)$v['created_time'] : $it['entry_time'];
                $ev['event_at'] = $ts === null ? null : Clock::db((new \DateTimeImmutable('@' . $ts))->setTimezone(Clock::utc()));
                if ($lg === null || $formId === null) {
                    $ev['error'] = 'bad_item';
                    $ev['dedupe'] = self::dedupeKey('raw', hash('sha256', 'page|leadgen|' . Json::canonical($it['value'])));
                    $events[] = $ev;
                    continue;
                }
                $ev['dedupe'] = self::dedupeKey('lg', $lg);
                if ($page === null || $pageId !== (string)$page['external_id'] || ($it['entry_id'] !== null && $it['entry_id'] !== (string)$page['external_id'])) {
                    $ev['error'] = 'unknown_asset';
                    $events[] = $ev;
                    continue;
                }
                if ($ts === null || $ts < $now->getTimestamp() - self::MAX_AGE_SECONDS || $ts > $now->getTimestamp() + self::MAX_FUTURE_SECONDS) {
                    $ev['error'] = 'stale';
                    $events[] = $ev;
                    continue;
                }
                $mode = $forms[$formId] ?? null;
                if ($mode === null) {
                    $ev['error'] = 'unknown_asset';
                    $status = 'ignored_form';
                } else {
                    $ev['status'] = 'done'; // a receipt: meta_lead_intake is the work queue
                    $status = $mode === 'ignored' ? 'ignored_form' : ($leadsLive ? 'queued' : 'held');
                }
                if ($status === 'queued') {
                    $queued++;
                }
                $intake[$lg] = [
                    'leadgen_id' => $lg, 'form_id' => $formId, 'page_id' => $pageId,
                    'ad_id' => self::str($v['ad_id'] ?? null), 'adgroup_id' => self::str($v['adgroup_id'] ?? null),
                    'created_time' => $ev['event_at'], 'status' => $status,
                ];
                $events[] = $ev;
                continue;
            }
            // Messenger, Instagram and other Page fields: Phase B/C (not built). Kept as a receipt without payload.
            $ev['error'] = 'field';
            $ev['dedupe'] = self::dedupeKey('raw', hash('sha256', $object . '|' . $it['field'] . '|' . Json::canonical($it['value'])));
            $events[] = $ev;
        }
        foreach (array_chunk($events, 100) as $chunk) {
            $rows = [];
            $p = [];
            foreach ($chunk as $i => $e) {
                $rows[] = "(:r$i, :a$i, :o$i, :f$i, :d$i, :e$i, :t$i, NULL, 0, :s$i, :n$i, :pr$i, :c$i)";
                $p += ["r$i" => $nowDb, "a$i" => $appKey, "o$i" => $e['object'], "f$i" => $e['field'], "d$i" => $e['dedupe'], "e$i" => $e['entry_id'],
                    "t$i" => $e['event_at'], "s$i" => $e['status'], "n$i" => $nowDb, "pr$i" => $e['status'] === 'new' ? null : $nowDb, "c$i" => $e['error']];
            }
            Db::exec('INSERT INTO meta_event (received_at, app_key, object, field, dedupe_key, entry_id, event_at, payload_enc, payload_bytes, status, next_try_at, processed_at, error_code)
                      VALUES ' . implode(', ', $rows) . ' ON DUPLICATE KEY UPDATE id = id', $p);
        }
        foreach (array_chunk(array_values($intake), 100) as $chunk) {
            $rows = [];
            $p = [];
            foreach ($chunk as $i => $r) {
                $rows[] = "(:l$i, :f$i, :pg$i, :ad$i, :ag$i, :ct$i, 'webhook', :s$i, 0, :n$i, :fs$i)";
                $p += ["l$i" => $r['leadgen_id'], "f$i" => $r['form_id'], "pg$i" => $r['page_id'], "ad$i" => $r['ad_id'], "ag$i" => $r['adgroup_id'],
                    "ct$i" => $r['created_time'], "s$i" => $r['status'], "n$i" => $nowDb, "fs$i" => $nowDb];
            }
            Db::exec("INSERT INTO meta_lead_intake (leadgen_id, form_id, page_id, ad_id, adgroup_id, created_time, via, status, attempts, next_try_at, first_seen_at)
                      VALUES " . implode(', ', $rows) . " ON DUPLICATE KEY UPDATE via = CONCAT_WS(',', via, 'webhook')", $p);
        }
        $app = Assets::app();
        if ($app !== null) {
            Assets::touch((int)$app['id'], ['last_event_at' => $nowDb]);
        }
        if ($page !== null && $intake !== []) {
            Assets::touch((int)$page['id'], ['last_event_at' => $nowDb]);
        }
        JobState::set('webhook_last', ['last_at' => $now, 'last_result' => count($events) . ' items']);
        return ['events' => count($events), 'queued' => $queued];
    }

    /** A business id as a string of digits (never a JS number), or null. */
    private static function str(mixed $v): ?string
    {
        if (is_int($v)) {
            $v = (string)$v;
        }
        return is_string($v) && preg_match('/^\d{1,32}$/', $v) ? $v : null;
    }
}
