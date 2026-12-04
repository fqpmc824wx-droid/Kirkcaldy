<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/MetaKit.php';

use KD\Core\Db;
use KD\Meta\Secrets;
use KDTest\Client;
use KDTest\FakeGraph;
use KDTest\Harness;
use KDTest\Kit;
use KDTest\MetaKit;

/**
 * The public Meta webhook (META_INTEGRATION §3.1, §8.3 test_90; CONTRACT §17.1) against the fake Graph server:
 * the GET handshake, the signature (raw bytes, constant time, before any rate limit), body caps, known
 * assets, freshness, dedupe, the 1000-item batch, the failure counter and its one flag, and a DB failure → 500.
 * Synthetic ids only.
 */

$counts = static fn(): array => [
    'events' => (int)Db::val('SELECT COUNT(*) FROM meta_event'),
    'intake' => (int)Db::val('SELECT COUNT(*) FROM meta_lead_intake'),
];

test('meta webhook GET: the right verify token returns the challenge as text/plain; anything else is 403', static function (): void {
    Kit::ensureStaff();
    Kit::at('2026-12-02T09:00:00Z');
    $k = MetaKit::setUp();
    $c = new Client();
    $ok = $c->get('/api/meta/webhook?hub.mode=subscribe&hub.verify_token=' . $k['verify'] . '&hub.challenge=1158201444');
    eq(200, $ok->status, (string)$ok);
    eq('1158201444', $ok->body);
    ok(str_starts_with((string)$ok->header('content-type'), 'text/plain'), 'text/plain');
    eq('no-store', $ok->header('cache-control'));
    foreach ([
        'hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1',
        'hub.mode=unsubscribe&hub.verify_token=' . $k['verify'] . '&hub.challenge=1',
        'hub.mode=subscribe&hub.challenge=1',
        'hub.mode=subscribe&hub.verify_token=' . $k['verify'] . '&hub.challenge=%3Cscript%3E',
        'hub.mode=subscribe&hub.verify_token=' . $k['verify'] . '&hub.challenge=abc',
    ] as $q) {
        status(403, $c->get('/api/meta/webhook?' . $q));
    }
    Secrets::clear('verify_token', false);
    status(403, $c->get('/api/meta/webhook?hub.mode=subscribe&hub.verify_token=' . $k['verify'] . '&hub.challenge=1'));
    $log = (string)@file_get_contents(Harness::$storageDir . '/logs/app-' . gmdate('Y-m-d') . '.log');
    ok(!str_contains($log, $k['verify']), 'the verify token is never logged');
    status(404, $c->get('/api/meta/webhook/xyz'));
    status(404, (new Client())->post('/api/meta/webhook/xyz', '{}', ['Content-Type' => 'application/json']));
    // Refusals are logged as a capped counter: at most 30 lines per IP per 10 minutes, so nobody can fill the disk.
    $lines = static function (): int {
        $n = 0;
        foreach (glob(Harness::$storageDir . '/logs/app-*.log') ?: [] as $f) {
            $n += substr_count((string)file_get_contents($f), 'meta_webhook_verify_refused');
        }
        return $n;
    };
    Kit::advance('+10 minutes');
    $before = $lines();
    for ($i = 0; $i < 60; $i++) {
        status(403, $c->get('/api/meta/webhook?hub.mode=subscribe&hub.verify_token=x&hub.challenge=1'));
    }
    eq(30, $lines() - $before, 'capped at 30 lines');
    eq(30, (int)Db::val("SELECT MAX(hits) FROM rate_limit WHERE rl_key LIKE 'metaverify:%'"), 'and no more rate-limit writes after that');
});

test('meta webhook POST: a good signature stores the receipt and the intake row (ids only) and answers EVENT_RECEIVED in under 300 ms', static function () use ($counts): void {
    Kit::advance('+1 minute');
    MetaKit::setUp();
    $id = MetaKit::nextLeadId();
    $raw = MetaKit::fixture('leadgen_single.json', ['LEAD_ID' => $id]);
    $t0 = microtime(true);
    $r = MetaKit::post($raw);
    $ms = (microtime(true) - $t0) * 1000;
    eq(200, $r->status, (string)$r);
    eq('EVENT_RECEIVED', $r->body);
    ok(str_starts_with((string)$r->header('content-type'), 'text/plain'), 'text/plain');
    ok($ms < 300, "answered in $ms ms");
    $ev = Db::one('SELECT * FROM meta_event');
    eq(['page', 'leadgen', 'done', null], [$ev['object'], $ev['field'], $ev['status'], $ev['payload_enc']], 'a receipt, no payload');
    ok(str_starts_with($ev['dedupe_key'], 'lg:') && !str_contains($ev['dedupe_key'], $id), 'the dedupe key is an HMAC, never the id');
    $in = MetaKit::intake($id);
    eq(['queued', 'webhook', FakeGraph::FORM_LIVE, FakeGraph::PAGE_ID], [$in['status'], $in['via'], $in['form_id'], $in['page_id']]);
    eq(0, count(MetaKit::graphCalls()), 'the webhook itself calls nobody');
    // The same body again (Meta retries): nothing new.
    $before = $counts();
    status(200, MetaKit::post($raw));
    eq($before, $counts(), 'a replay is a no-op');
    // Origin is absent (Meta sends none): fine. The legacy sha1 header is ignored.
    $sha1 = MetaKit::post($raw, false, ['X-Hub-Signature' => 'sha1=' . hash_hmac('sha1', $raw, MetaKit::appSecret())]);
    status(403, $sha1, 'signature_failed');
});

test('meta webhook POST: bad, missing, sha1-only and wrong-secret signatures and the wrong Content-Type are 403 and store nothing', static function () use ($counts): void {
    Kit::advance('+1 minute');
    MetaKit::setUp();
    $raw = MetaKit::fixture('leadgen_single.json', ['LEAD_ID' => MetaKit::nextLeadId()]);
    $before = $counts();
    status(403, MetaKit::post($raw, 'wrong-secret-wrong-secret'), 'signature_failed');
    status(403, MetaKit::post($raw, false), 'signature_failed');
    status(403, MetaKit::post($raw, null, ['X-Hub-Signature-256' => 'sha256=' . str_repeat('0', 64)]), 'signature_failed');
    status(403, MetaKit::post($raw, null, ['X-Hub-Signature-256' => 'sha1=' . hash_hmac('sha1', $raw, MetaKit::appSecret())]), 'signature_failed');
    status(403, MetaKit::post($raw, null, ['Content-Type' => 'text/plain']), 'signature_failed');
    status(403, MetaKit::post($raw, null, ['Content-Type' => 'application/x-www-form-urlencoded']), 'signature_failed');
    $tampered = str_replace('"created_time"', '"created_time" ', $raw);
    status(403, MetaKit::post($tampered, null, ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', $raw, MetaKit::appSecret())]), 'signature_failed');
    eq($before, $counts(), 'nothing stored');
    $r = MetaKit::post($raw, null, ['X-Hub-Signature-256' => 'sha256=' . str_repeat('0', 64)]);
    ok(!str_contains($r->body, 'leadgen'), 'no body echoed');
    // No app secret yet: 503, so Meta retries later.
    Secrets::clear('app_secret', false);
    status(503, MetaKit::post($raw, 'anything'));
});

test('meta webhook POST: unicode escapes are signed over the raw bytes; a batch of 3 makes 3 rows; invalid JSON is 400', static function () use ($counts): void {
    Kit::advance('+1 minute');
    MetaKit::setUp();
    $raw = MetaKit::fixture('unicode_escapes.json', ['LEAD_ID' => MetaKit::nextLeadId()]);
    ok(str_contains($raw, 'ä'), 'the fixture keeps the escaped form');
    status(200, MetaKit::post($raw));
    $ids = [MetaKit::nextLeadId(), MetaKit::nextLeadId(), MetaKit::nextLeadId()];
    $before = $counts();
    status(200, MetaKit::post(MetaKit::fixture('leadgen_batch3.json', ['L1' => $ids[0], 'L2' => $ids[1], 'L3' => $ids[2]])));
    eq(['events' => $before['events'] + 3, 'intake' => $before['intake'] + 3], $counts());
    status(400, MetaKit::post('{"object":"page","entry":[', null), 'invalid_json');
});

test('meta webhook POST: unknown Page or form → ignored as unknown_asset, no Graph call; stale and future items ignored; other objects ignored', static function () use ($counts): void {
    Kit::advance('+1 minute');
    MetaKit::setUp();
    $a = MetaKit::nextLeadId();
    status(200, MetaKit::post(MetaKit::fixture('leadgen_unknown_page.json', ['LEAD_ID' => $a])));
    eq(null, MetaKit::intake($a), 'another business\'s lead is never kept');
    $b = MetaKit::nextLeadId();
    status(200, MetaKit::post(MetaKit::fixture('leadgen_unknown_form.json', ['LEAD_ID' => $b])));
    eq('ignored_form', MetaKit::intake($b)['status'], 'an unknown form of our Page: ids kept, nothing fetched');
    eq(2, (int)Db::val("SELECT COUNT(*) FROM meta_event WHERE status = 'ignored' AND error_code = 'unknown_asset' AND payload_enc IS NULL"));
    status(200, MetaKit::post(MetaKit::fixture('leadgen_dashboard_sample.json')));
    MetaKit::minute();
    eq(0, count(MetaKit::graphCalls('/' . $a)) + count(MetaKit::graphCalls('/' . $b)) + count(MetaKit::graphCalls('/444444444444')), 'zero calls in fake-graph.log');
    // Freshness: 9 days old, and 11 minutes in the future.
    $old = MetaKit::nextLeadId();
    $future = MetaKit::nextLeadId();
    $now = Harness::$now->getTimestamp();
    status(200, MetaKit::post(MetaKit::leadgenBody([$old], null, $now - 9 * 86400)));
    status(200, MetaKit::post(MetaKit::leadgenBody([$future], null, $now + 11 * 60)));
    eq([null, null], [MetaKit::intake($old), MetaKit::intake($future)]);
    eq(2, (int)Db::val("SELECT COUNT(*) FROM meta_event WHERE error_code = 'stale'"));
    // An object this endpoint doesn't take (WhatsApp shares the main app only with wa_on_main) and a Page field
    // this build doesn't use: stored without payload as ignored.
    $before = $counts();
    status(200, MetaKit::post('{"object":"whatsapp_business_account","entry":[{"id":"900000000000555","changes":[{"field":"messages","value":{"messaging_product":"whatsapp"}}]}]}'));
    status(200, MetaKit::post('{"object":"page","entry":[{"id":"' . FakeGraph::PAGE_ID . '","time":' . $now . ',"messaging":[{"sender":{"id":"900000000000666"},"timestamp":' . ($now * 1000) . ',"message":{"mid":"m_fake","text":"hello"}}]}]}'));
    eq(['events' => $before['events'] + 2, 'intake' => $before['intake']], $counts());
    eq(1, (int)Db::val("SELECT COUNT(*) FROM meta_event WHERE error_code = 'object' AND object = 'whatsapp_business_account' AND payload_enc IS NULL"));
    eq(0, (int)Db::val('SELECT COUNT(*) FROM meta_event WHERE payload_enc IS NOT NULL'), 'no payload is kept for anything in this build');
    // Dedupe keys never contain an id or a fixture number.
    foreach (Db::all('SELECT dedupe_key FROM meta_event') as $r) {
        ok((bool)preg_match('/^[a-z:]+:[0-9a-f]{64}$/', $r['dedupe_key']), 'dedupe key is prefix + HMAC hex');
        foreach ([$a, $b, $old, $future, '444444444444', '447700900', FakeGraph::PAGE_ID] as $digits) {
            ok(!str_contains($r['dedupe_key'], $digits), 'no id in a dedupe key');
        }
    }
});

test('meta webhook POST: a 1000-item batch answers in under 2 s; a body over 1 MiB is 413 (with or without Content-Length)', static function () use ($counts): void {
    Kit::advance('+1 minute');
    MetaKit::setUp();
    $ids = [];
    for ($i = 0; $i < 1000; $i++) {
        $ids[] = MetaKit::nextLeadId();
    }
    $raw = MetaKit::leadgenBody($ids);
    $t0 = microtime(true);
    $r = MetaKit::post($raw);
    $s = microtime(true) - $t0;
    eq(200, $r->status, (string)$r);
    ok($s < 2.0, "1000 items in $s s");
    eq(1000, (int)Db::val("SELECT COUNT(*) FROM meta_lead_intake WHERE status = 'queued'"));
    $big = '{"object":"page","entry":[],"pad":"' . str_repeat('x', 2 * 1048576) . '"}';
    $before = $counts();
    status(413, MetaKit::post($big), 'too_large');
    $chunked = MetaKit::post($big, null, ['Transfer-Encoding' => 'chunked']);
    ok(in_array($chunked->status, [413, 400], true) && $chunked->code() !== 'signature_failed', 'no Content-Length over the cap: 413, not a false signature failure (' . $chunked->status . ')');
    eq($before, $counts());
});

test('meta webhook POST: 31 failed signatures raise one sig_fail flag and stop writing rate-limit rows; a good signature still gets 200', static function (): void {
    Kit::advance('+10 minutes');
    MetaKit::setUp();
    Db::exec("DELETE FROM flag WHERE kind = 'meta_down'");
    $raw = MetaKit::fixture('leadgen_single.json', ['LEAD_ID' => MetaKit::nextLeadId()]);
    for ($i = 0; $i < 31; $i++) {
        status(403, MetaKit::post($raw, 'not-the-secret'), 'signature_failed');
    }
    eq(1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'meta_down' AND dedupe_key = 'sig_fail' AND resolved_at IS NULL"));
    $hits = (int)Db::val("SELECT MAX(hits) FROM rate_limit WHERE rl_key = 'metasig:127.0.0.1'");
    for ($i = 0; $i < 5; $i++) {
        status(403, MetaKit::post($raw, 'not-the-secret'), 'signature_failed');
    }
    eq($hits, (int)Db::val("SELECT MAX(hits) FROM rate_limit WHERE rl_key = 'metasig:127.0.0.1'"), 'no further rate-limit writes');
    eq(1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'meta_down' AND dedupe_key = 'sig_fail'"), 'still one flag');
    status(200, MetaKit::post($raw)); // a valid signature is never blocked
    $st = Kit::staff('owner')->get('/api/meta/status')->json();
    $app = array_values(array_filter($st['areas'], static fn($a) => $a['key'] === 'app'))[0];
    ok(str_contains($app['detail'], '31 failed signature checks today'), $app['detail']);
});

test('meta webhook POST: a database failure is a 500 (Meta retries); never 200 before the rows are stored', static function (): void {
    Kit::advance('+1 minute');
    MetaKit::setUp();
    $id = MetaKit::nextLeadId();
    Db::exec('RENAME TABLE meta_lead_intake TO meta_lead_intake_gone');
    try {
        $r = MetaKit::post(MetaKit::fixture('leadgen_single.json', ['LEAD_ID' => $id]));
    } finally {
        Db::exec('RENAME TABLE meta_lead_intake_gone TO meta_lead_intake');
    }
    status(500, $r, 'server_error');
    eq(0, (int)Db::val('SELECT COUNT(*) FROM meta_event'), 'the receipt rolled back with it');
    status(200, MetaKit::post(MetaKit::fixture('leadgen_single.json', ['LEAD_ID' => $id]))); // the retry works
    eq('queued', MetaKit::intake($id)['status']);
});
