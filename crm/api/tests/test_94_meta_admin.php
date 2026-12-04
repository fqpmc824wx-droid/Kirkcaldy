<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/MetaKit.php';

use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Meta\Secrets;
use KDTest\FakeGraph;
use KDTest\Harness;
use KDTest\Kit;
use KDTest\MetaKit;

/**
 * Settings › Meta connection (META_INTEGRATION §3.3, §6.3, §7.2, §8.3 test_94; CONTRACT §17.3): owner only,
 * re-auth for every change, write-only secrets (hint and check only, never the value, anywhere), the
 * instance-bound secret encryption, discovery that keeps only the Kirkcaldy assets, the owner's set-up flow end
 * to end against the fake Graph server, the health check (re-subscribe, "Require app secret", scopes, expiry).
 */

$owner = static function (): \KDTest\Client {
    $c = Kit::staff('owner');
    status(200, $c->reauth(Harness::$facts['owner']['password']));
    return $c;
};
$ver = static fn(\KDTest\Client $c): int => (int)$c->get('/api/meta/status')->json()['version'];

test('meta admin: a fresh connection shows every light as Not set up, and nothing secret', static function (): void {
    Kit::ensureStaff();
    Kit::at('2026-12-04T09:00:00Z');
    MetaKit::start();
    FakeGraph::reset();
    foreach (['meta_lead_intake', 'meta_event', 'meta_asset', 'meta_secret', 'meta_job', 'meta_capi_event'] as $t) {
        Db::exec("DELETE FROM $t");
    }
    // The seeded defaults (earlier Meta tests switched things on).
    foreach (['meta_leads_live' => false, 'meta_opener_by_sheet' => true, 'meta_poll_minutes' => 5, 'meta_inline_process' => false, 'meta_sheet_alerts' => false,
        'meta_capi_enabled' => false, 'meta_capi_dataset_id' => '1640383664300956'] as $k => $v) {
        Db::exec('UPDATE setting SET value_json = :v WHERE setting_key = :k', ['v' => json_encode($v), 'k' => $k]);
    }
    \KD\Domain\Settings::reset();
    $r = Kit::staff('owner')->get('/api/meta/status');
    status(200, $r);
    $st = $r->json();
    eq('v27.0', $st['graph_version']);
    eq(false, $st['send_live_on_server']);
    $lights = array_column($st['areas'], 'light', 'key');
    eq(['server' => 'ok', 'app' => 'off', 'leads' => 'off', 'tokens' => 'off', 'capi' => 'off', 'whatsapp' => 'off', 'messenger' => 'off', 'instagram' => 'off'], $lights);
    eq('Coming later', array_column($st['areas'], 'detail', 'key')['whatsapp']);
    eq([false, false, false, false, false], array_column($st['secrets'], 'set'));
    eq(['meta_leads_live' => false, 'meta_opener_by_sheet' => true, 'meta_poll_minutes' => 5, 'meta_inline_process' => false, 'meta_sheet_alerts' => false,
        'meta_capi_enabled' => false, 'meta_capi_dataset_id' => '1640383664300956'], $st['settings'], 'every switch starts off');
    eq(true, $st['server']['curl']);
});

test('meta admin: reception gets 403 on every /api/meta route; the owner needs a re-auth for every change', static function () use ($ver): void {
    $amy = Kit::staff('amy');
    foreach ([['GET', '/api/meta/status'], ['PUT', '/api/meta/secrets/app_secret'], ['DELETE', '/api/meta/secrets/app_secret'], ['POST', '/api/meta/verify-token'],
        ['POST', '/api/meta/discover'], ['PUT', '/api/meta/assets'], ['POST', '/api/meta/subscribe'], ['POST', '/api/meta/check'],
        ['PATCH', '/api/meta/settings'], ['POST', '/api/meta/capi/test']] as [$m, $p]) {
        status(403, $amy->req($m, $p, $m === 'GET' ? null : ['value' => 'x']), 'forbidden');
    }
    $o = Kit::staff('owner');
    Kit::advance('+6 minutes'); // any earlier re-auth has run out
    foreach ([['PUT', '/api/meta/secrets/app_secret', ['value' => str_repeat('a', 32)]], ['POST', '/api/meta/verify-token', []], ['PUT', '/api/meta/assets', []],
        ['POST', '/api/meta/subscribe', []], ['PATCH', '/api/meta/settings', ['meta_leads_live' => true, 'version' => $ver($o)]], ['DELETE', '/api/meta/secrets/app_secret', null]] as [$m, $p, $b]) {
        status(403, $o->req($m, $p, $b), 'reauth_required');
    }
    // Claude's token can't reach any of it either.
    $c = new \KDTest\Client();
    status(401, $c->get('/api/meta/status', ['Authorization' => 'Bearer ' . Harness::$facts['claude_token']]));
});

test('meta admin: the owner\'s set-up flow against the fake: app secret, token, Find my Page and forms (Kirkcaldy only), Live/Test, verify token, Connect Page, instant sign-ups on', static function () use ($owner, $ver): void {
    $o = $owner();
    $st = FakeGraph::state();
    $system = FakeGraph::token('SYSTEM_USER');
    // A bad paste is refused before anything is stored.
    status(400, $o->req('PUT', '/api/meta/secrets/app_secret', ['value' => 'not a secret']), 'validation_failed');
    status(404, $o->req('PUT', '/api/meta/secrets/page_token', ['value' => str_repeat('b', 40)]));
    status(400, $o->req('PUT', '/api/meta/secrets/wa_business_token', ['value' => str_repeat('b', 40)]), 'validation_failed');
    $r = $o->req('PUT', '/api/meta/secrets/app_secret', ['value' => $st['app']['secret']]);
    status(200, $r);
    eq(['app_secret', true, '…' . substr($st['app']['secret'], -4)], [$r->json()['key'], $r->json()['set'], $r->json()['hint']]);
    ok(!str_contains($r->body, $st['app']['secret']), 'the value is never returned');
    $r = $o->req('PUT', '/api/meta/secrets/system_user_token', ['value' => $system]);
    status(200, $r);
    eq('unknown', $r->json()['check']['status'], 'checked once the app id is in');
    // Find my Page and forms: only the Kirkcaldy Page, its forms and act_1207154818311419 are kept.
    $d = $o->post('/api/meta/discover');
    status(200, $d);
    $dj = $d->json();
    eq(['id' => FakeGraph::PAGE_ID, 'name' => 'Kirkcaldy Dental & Implant Center'], $dj['page']);
    eq(['id' => 'act_1207154818311419'], $dj['ad_account']);
    eq(['pages' => 1, 'ad_accounts' => 1, 'instagram' => 0], $dj['hidden']);
    $fids = array_column($dj['forms'], 'id');
    sort($fids, SORT_STRING);
    eq([FakeGraph::FORM_LIVE, FakeGraph::FORM_TEST], $fids);
    eq([true, true], array_column($dj['forms'], 'new'), 'new forms ask: Live, Test or Ignore?');
    eq(['ignored', 'ignored'], array_column($dj['forms'], 'mode'), 'nothing is fetched from a form until the owner picks Live');
    ok(!str_contains($d->body, FakeGraph::OTHER_PAGE_ID) && !str_contains($d->body, 'Another'), 'the other Page is never shown');
    eq(0, (int)Db::val('SELECT COUNT(*) FROM meta_asset WHERE external_id IN (:a, :b)', ['a' => FakeGraph::OTHER_PAGE_ID, 'b' => 'act_900000000000999']), '…nor stored');
    // Live / Test, and the app id.
    $a = $o->req('PUT', '/api/meta/assets', ['app_id' => FakeGraph::APP_ID, 'page_id' => FakeGraph::PAGE_ID, 'forms' => [['id' => FakeGraph::FORM_LIVE, 'mode' => 'live'], ['id' => FakeGraph::FORM_TEST, 'mode' => 'test']], 'version' => $ver($o)]);
    status(200, $a);
    $modes = array_column($a->json()['status']['forms'], 'mode', 'id');
    eq(['live', 'test'], [$modes[FakeGraph::FORM_LIVE] ?? null, $modes[FakeGraph::FORM_TEST] ?? null]);
    status(409, $o->req('PUT', '/api/meta/assets', ['app_id' => FakeGraph::APP_ID, 'page_id' => FakeGraph::PAGE_ID, 'forms' => [], 'version' => 1]), 'version_conflict');
    status(400, $o->req('PUT', '/api/meta/assets', ['app_id' => FakeGraph::APP_ID, 'page_id' => FakeGraph::OTHER_PAGE_ID, 'forms' => [], 'version' => $ver($o)]), 'validation_failed');
    $map = json_decode((string)Db::val("SELECT form_map_json FROM meta_asset WHERE kind = 'lead_form' AND external_id = :f", ['f' => FakeGraph::FORM_LIVE]), true);
    eq('phone', $map['phone_number'] ?? null, "the form's question keys are mapped (keys only)");
    // The token is now checked with the app token in the header.
    $o->req('PUT', '/api/meta/secrets/system_user_token', ['value' => $system]);
    $sec = array_column($o->get('/api/meta/status')->json()['secrets'], null, 'key');
    eq('ok', $sec['system_user_token']['check']['status']);
    eq('Never expires · 8 permissions', $sec['system_user_token']['check']['detail']);
    eq(true, $sec['page_token']['set'], 'the Page token was made from it');
    $dbg = MetaKit::graphCalls('/debug_token');
    ok($dbg !== [] && $dbg[0]['auth'] === 'app' && !in_array('access_token', $dbg[0]['query_keys'], true), 'debug_token: the app token in the header, never in the query');
    // The verify token: shown once.
    $v = $o->post('/api/meta/verify-token');
    status(200, $v);
    $vt = $v->json()['verify_token'];
    ok(preg_match('/^[0-9a-f]{64}$/', $vt) === 1, '32 random bytes as hex');
    ok(str_ends_with($v->json()['webhook_url'], '/api/meta/webhook'));
    ok(!str_contains($o->get('/api/meta/status')->body, $vt), 'never shown again');
    status(200, (new \KDTest\Client())->get('/api/meta/webhook?hub.mode=subscribe&hub.verify_token=' . $vt . '&hub.challenge=42'));
    // Connect Page: the full field list for the live phases (Phase A: leadgen).
    FakeGraph::clearLog();
    $s = $o->post('/api/meta/subscribe');
    status(200, $s);
    eq(['leadgen'], $s->json()['subscribed_fields']);
    $sub = MetaKit::graphCalls('/subscribed_apps');
    eq(['POST', 'page', 'leadgen'], [$sub[0]['method'], $sub[0]['auth'], $sub[0]['subscribed_fields'] ?? null]);
    // Instant sign-ups on, the opener stays with the sheet, chats are later, the daily limit is fixed.
    status(400, $o->req('PATCH', '/api/meta/settings', ['chat_daily_limit' => 2, 'version' => $ver($o)]), 'validation_failed');
    status(400, $o->req('PATCH', '/api/meta/settings', ['meta_wa_live' => true, 'version' => $ver($o)]), 'validation_failed');
    status(400, $o->req('PATCH', '/api/meta/settings', ['meta_poll_minutes' => 2, 'version' => $ver($o)]), 'validation_failed');
    status(422, $o->req('PATCH', '/api/meta/settings', ['meta_opener_by_sheet' => false, 'version' => $ver($o)]), 'not_allowed_now');
    status(422, $o->req('PATCH', '/api/meta/settings', ['meta_capi_enabled' => true, 'version' => $ver($o)]), 'not_allowed_now');
    $seq = (int)Db::val('SELECT MAX(seq) FROM audit');
    $p = $o->req('PATCH', '/api/meta/settings', ['meta_leads_live' => true, 'meta_poll_minutes' => 5, 'version' => $ver($o)]);
    status(200, $p);
    eq(true, $p->json()['settings']['meta_leads_live']);
    eq(1, (int)Db::val("SELECT COUNT(*) FROM audit WHERE action = 'setting_change' AND entity_id = 'meta_leads_live' AND seq > :s", ['s' => $seq]), 'audited once');
    eq(0, (int)Db::val("SELECT COUNT(*) FROM audit WHERE action = 'setting_change' AND entity_id = 'meta_poll_minutes' AND seq > :s", ['s' => $seq]), 'an unchanged value is not audited');
    $lights = array_column($o->get('/api/meta/status')->json()['areas'], 'light', 'key');
    eq(['ok', 'ok'], [$lights['leads'], $lights['tokens']], json_encode($lights));
    Harness::$facts['meta_system'] = $system;
});

test('meta admin: secrets are write-only: no value in status, settings, audit, audit_value, flags, meta_event or the logs, for EVERY fake secret handed out', static function () use ($owner): void {
    $o = $owner();
    $capi = FakeGraph::token('CAPI');
    status(200, $o->req('PUT', '/api/meta/secrets/capi_token', ['value' => $capi]));
    // Some traffic, so logs and events exist: a check, a webhook, a failed signature.
    Kit::advance('+2 minutes');
    status(200, $o->post('/api/meta/check'));
    status(429, $o->post('/api/meta/check'), 'rate_limited');
    $id = MetaKit::nextLeadId();
    MetaKit::fakeLead($id, ['full_name' => 'Callum Tulloch', 'phone_number' => '+447700900260']);
    status(200, MetaKit::post(MetaKit::leadgenBody([$id])));
    status(403, MetaKit::post(MetaKit::leadgenBody([$id]), 'nope'));
    MetaKit::cron();
    $st = FakeGraph::state();
    $secrets = array_values(array_filter(array_unique(array_merge($st['handed_out'], [$st['app']['secret'], (string)Secrets::get('verify_token')])), static fn($x) => strlen($x) >= 16));
    ok(count($secrets) >= 5, 'pasted token, derived Page tokens, CAPI token, app secret, verify token: ' . count($secrets));
    $hay = $o->get('/api/meta/status')->body . $o->get('/api/settings')->body;
    foreach (glob(Harness::$storageDir . '/logs/*') ?: [] as $f) {
        $hay .= file_get_contents($f);
    }
    foreach (Db::all('SELECT * FROM audit') as $a) {
        $hay .= $a['before_json'] . $a['after_json'] . $a['reason'];
    }
    foreach (Db::all('SELECT before_enc, after_enc FROM audit_value') as $v) {
        $hay .= Crypto::decrypt($v['before_enc']) . Crypto::decrypt($v['after_enc']);
    }
    foreach (Db::all('SELECT text_enc FROM flag WHERE text_enc IS NOT NULL') as $f) {
        $hay .= Crypto::decrypt($f['text_enc']);
    }
    foreach (Db::all('SELECT dedupe_key, error_code, payload_enc FROM meta_event') as $e) {
        $hay .= $e['dedupe_key'] . $e['error_code'] . ($e['payload_enc'] === null ? '' : Crypto::decrypt($e['payload_enc']));
    }
    $hay .= json_encode(Db::all('SELECT * FROM meta_job')) . json_encode(Db::all('SELECT secret_key, hint, check_detail, scopes FROM meta_secret'));
    foreach ($secrets as $s) {
        ok(!str_contains($hay, $s), 'a secret leaked: …' . substr($s, -4));
    }
    $aud = Db::one("SELECT after_json FROM audit WHERE action = 'meta_secret_set' AND entity_id = 'capi_token' ORDER BY seq DESC LIMIT 1");
    eq(['check', 'hint', 'key', 'source'], array_keys(json_decode($aud['after_json'], true)), 'the audit holds the key and hint only');
});

test('meta admin: the secret encryption is bound to the key name and the instance: a copied ciphertext or another app_url is refused', static function () use ($owner): void {
    $tok = Secrets::get('system_user_token');
    ok($tok !== null, 'set');
    $blob = Db::val("SELECT value_enc FROM meta_secret WHERE secret_key = 'system_user_token'");
    eq("\x02", substr((string)$blob, 0, 1), 'version byte 0x02');
    // Pasted into another key through the database: refused.
    Db::exec("UPDATE meta_secret SET value_enc = :v WHERE secret_key = 'capi_token'", ['v' => $blob]);
    eq(null, Secrets::get('capi_token'));
    // A patient value's ciphertext (0x01 secretbox) in a secret's place: refused.
    Db::exec("UPDATE meta_secret SET value_enc = :v WHERE secret_key = 'capi_token'", ['v' => Crypto::encrypt('+447700900261')]);
    eq(null, Secrets::get('capi_token'));
    // The same database on another app_url (a copied dump): nothing usable.
    $url = Config::get('app_url');
    Config::set('app_url', 'https://elsewhere.example');
    try {
        eq([null, null], [Secrets::get('system_user_token'), Secrets::get('app_secret')]);
    } finally {
        Config::set('app_url', $url);
    }
    eq($tok, Secrets::get('system_user_token'), 'still fine on its own instance');
    $o = $owner();
    $capi = FakeGraph::token('CAPI');
    status(200, $o->req('PUT', '/api/meta/secrets/capi_token', ['value' => $capi]));
    status(204, $o->req('DELETE', '/api/meta/secrets/capi_token'));
    eq(null, Secrets::row('capi_token'));
    eq(1, (int)Db::val("SELECT COUNT(*) FROM audit WHERE action = 'meta_secret_cleared' AND entity_id = 'capi_token'"));
});

test('meta admin: the health check re-subscribes a dropped Page (audited as system), warns when Require app secret is off, and flags missing scopes and a token about to end', static function () use ($owner): void {
    Kit::advance('+2 minutes');
    FakeGraph::update(static function (array $s): array {
        $s['subscribed'] = [];
        return $s;
    });
    FakeGraph::clearLog();
    $out = \KD\Meta\Health::run(true);
    eq('resubscribed', $out['subscription']);
    eq(1, count(array_filter(MetaKit::graphCalls('/subscribed_apps'), static fn($c) => $c['method'] === 'POST')));
    eq('system', Db::val("SELECT actor_type FROM audit WHERE action = 'meta_resubscribe' ORDER BY seq DESC LIMIT 1"));
    eq('on', $out['app_secret_required']);
    // "Require app secret" switched off in the fake: a call without appsecret_proof now succeeds → warn.
    FakeGraph::update(static function (array $s): array {
        $s['require_proof'] = false;
        return $s;
    });
    eq('off', \KD\Meta\Health::run(true)['app_secret_required']);
    $t = array_values(array_filter(Kit::staff('owner')->get('/api/meta/status')->json()['areas'], static fn($a) => $a['key'] === 'tokens'))[0];
    eq(['warn', 'Turn on Require app secret in the Meta app (Settings › Advanced).'], [$t['light'], $t['fix']]);
    FakeGraph::update(static function (array $s): array {
        $s['require_proof'] = true;
        return $s;
    });
    // A token that has lost leads_retrieval, then one ending within 14 days.
    $sys = (string)Secrets::get('system_user_token');
    FakeGraph::update(static function (array $s) use ($sys): array {
        $s['tokens'][$sys]['scopes'] = array_values(array_diff($s['tokens'][$sys]['scopes'], ['leads_retrieval']));
        return $s;
    });
    eq('scopes', \KD\Meta\Health::checkToken('system_user_token'));
    $f = Db::one("SELECT text_enc FROM flag WHERE kind = 'meta_down' AND dedupe_key = 'token' AND resolved_at IS NULL");
    ok(str_contains((string)Crypto::decrypt($f['text_enc']), "has lost 'leads_retrieval'"), 'the fix names the scope');
    FakeGraph::update(static function (array $s) use ($sys): array {
        $s['tokens'][$sys]['scopes'] = FakeGraph::SCOPES;
        $s['tokens'][$sys]['expires_at'] = Harness::$now->getTimestamp() + 10 * 86400;
        return $s;
    });
    eq('expiring', \KD\Meta\Health::checkToken('system_user_token'));
    ok(Db::val("SELECT id FROM flag WHERE kind = 'meta_down' AND dedupe_key = 'token_expiry' AND resolved_at IS NULL") !== null, 'token_expiry flag');
    FakeGraph::update(static function (array $s) use ($sys): array {
        $s['tokens'][$sys]['expires_at'] = 0;
        return $s;
    });
    eq('ok', \KD\Meta\Health::checkToken('system_user_token'));
    // Lead access revoked in Leads Access Manager → a flag with the fix.
    FakeGraph::update(static function (array $s): array {
        $s['lead_access'] = false;
        return $s;
    });
    \KD\Meta\JobState::set('lead_access', ['next_at' => null]);
    eq('no', \KD\Meta\Health::checkLeadAccess());
    $l = array_values(array_filter(Kit::staff('owner')->get('/api/meta/status')->json()['areas'], static fn($a) => $a['key'] === 'leads'))[0];
    eq('down', $l['light']);
    FakeGraph::update(static function (array $s): array {
        $s['lead_access'] = true;
        return $s;
    });
    \KD\Meta\JobState::set('lead_access', ['next_at' => null]);
    eq('ok', \KD\Meta\Health::checkLeadAccess());
    // A new form appears in Meta: listed as new and Ignored, never fetched.
    FakeGraph::update(static function (array $s): array {
        $s['forms'][FakeGraph::PAGE_ID][] = ['id' => FakeGraph::FORM_NEW, 'name' => 'Second form', 'status' => 'ACTIVE'];
        return $s;
    });
    \KD\Meta\Health::discoverForms();
    $forms = array_column(Kit::staff('owner')->get('/api/meta/status')->json()['forms'], null, 'id');
    eq(['ignored', true], [$forms[FakeGraph::FORM_NEW]['mode'], $forms[FakeGraph::FORM_NEW]['new']]);
});

test('meta admin: off production nothing leaves the server, and in production only the live host may send', static function (): void {
    // Production with the in-process fake: refused (a production instance never has a fake).
    \KD\Meta\Graph::useTransport(new \KD\Meta\Transport\FakeTransport(null));
    $env = Config::env();
    Config::set('env', 'production');
    try {
        $threw = null;
        try {
            \KD\Meta\SendGuard::check('capi', '/{dataset}/events');
        } catch (\KD\Core\Http\HttpError $e) {
            $threw = $e->errorCode;
        }
        eq('sending_off', $threw);
    } finally {
        Config::set('env', $env);
        \KD\Meta\Graph::useTransport(null);
    }
    // A message send is refused everywhere in this build (chats are not built).
    $threw = null;
    try {
        \KD\Meta\SendGuard::check('message', '/{pnid}/messages');
    } catch (\KD\Core\Http\HttpError $e) {
        $threw = $e->errorCode;
    }
    eq('sending_off', $threw);
    // Off production, a POST may go only to the loopback fake.
    ok(\KD\Meta\Graph::isLocal(), 'tests reach only the fake Graph server');
    eq(true, str_starts_with(\KD\Meta\Graph::base(), 'http://127.0.0.1:'));
});

test('meta foundations: logs scrub every token pattern; the after-send hook; the in-process fake uses the same routes; GETs retry 5xx, POSTs never; the daily purge keeps erased rows', static function (): void {
    // Log::write scrubs every context string (META_INTEGRATION §7.2 patterns).
    $sample = 'access_token=EAAB1234secretXYZ&appsecret_proof=' . str_repeat('ab', 32) . ' Bearer TEST_page_abc 123456|' . str_repeat('c', 32) . ' ' . str_repeat('d', 32) . ' hub.verify_token=zzz';
    \KD\Core\Log::write('info', 'scrub_check', ['detail' => $sample]);
    $log = (string)file_get_contents(Harness::$storageDir . '/logs/app-' . gmdate('Y-m-d') . '.log');
    $line = array_values(array_filter(explode("\n", $log), static fn($l) => str_contains($l, 'scrub_check')));
    $line = end($line);
    foreach (['EAAB1234secretXYZ', str_repeat('ab', 32), 'TEST_page_abc', str_repeat('c', 32), str_repeat('d', 32), 'zzz'] as $bad) {
        ok(!str_contains((string)$line, $bad), 'scrubbed: ' . substr($bad, 0, 8));
    }
    // Kernel::afterSend: queued work runs after the response (and a failure is only logged).
    $ran = [];
    \KD\Core\Http\Kernel::afterSend(static function () use (&$ran): void {
        $ran[] = 'a';
    });
    \KD\Core\Http\Kernel::afterSend(static function (): void {
        throw new RuntimeException('boom');
    });
    ok(\KD\Core\Http\Kernel::hasAfterSend());
    \KD\Core\Http\Kernel::runAfterSend();
    eq(['a'], $ran);
    ok(!\KD\Core\Http\Kernel::hasAfterSend());
    // The in-process FakeTransport answers from the same route table as the fake server.
    \KD\Meta\Graph::useTransport(new \KD\Meta\Transport\FakeTransport([FakeGraph::class, 'handle']));
    try {
        $forms = \KD\Meta\Graph::get('/{page}/leadgen_forms', ['page' => FakeGraph::PAGE_ID], ['fields' => 'id,name'], 'page')['data']['data'];
        ok(count($forms) >= 2, 'forms through the in-process fake');
        // A 5xx GET is retried (at most twice more); a POST never is.
        FakeGraph::update(static function (array $s): array {
            $s['fail']['GET /{id}/subscribed_apps'] = ['status' => 503, 'code' => 2];
            $s['fail']['POST /{id}/subscribed_apps'] = ['status' => 503, 'code' => 2];
            return $s;
        });
        FakeGraph::clearLog();
        try {
            \KD\Meta\Graph::get('/{page}/subscribed_apps', ['page' => FakeGraph::PAGE_ID], [], 'page');
        } catch (\KD\Meta\GraphError $e) {
            eq('graph:2', $e->code());
        }
        eq(3, count(MetaKit::graphCalls('/subscribed_apps')), 'GET: one try and two retries');
        FakeGraph::clearLog();
        try {
            \KD\Meta\Graph::post('/{page}/subscribed_apps', ['page' => FakeGraph::PAGE_ID], ['subscribed_fields' => 'leadgen'], null, 'page', 'config');
        } catch (\KD\Meta\GraphError) {
        }
        eq(1, count(MetaKit::graphCalls('/subscribed_apps')), 'POST: never retried');
        FakeGraph::update(static function (array $s): array {
            $s['fail'] = [];
            return $s;
        });
        // A path value that isn't an id never reaches a URL.
        $threw = false;
        try {
            \KD\Meta\Graph::get('/{lead}', ['lead' => '../me?x=1'], [], 'page');
        } catch (\InvalidArgumentException) {
            $threw = true;
        }
        ok($threw, 'bad path value refused');
    } finally {
        \KD\Meta\Graph::useTransport(null);
    }
    // Offline (no fake configured): a clear "can't reach Meta", never a real call.
    \KD\Meta\Graph::useTransport(new \KD\Meta\Transport\FakeTransport(null));
    try {
        \KD\Meta\Graph::get('/me', [], [], 'system');
        ok(false, 'should not answer');
    } catch (\KD\Meta\Transport\TransportError $e) {
        eq('offline', $e->kind);
    } finally {
        \KD\Meta\Graph::useTransport(null);
    }
    // The daily purge: receipts after 30 days, intake after 120; an erased row under 120 days stays.
    $old = Clock::db(Clock::now()->modify('-31 days'));
    Db::exec("INSERT INTO meta_event (received_at, app_key, object, field, dedupe_key, status, next_try_at) VALUES (:t, 'main', 'page', 'leadgen', 'lg:purge-test', 'done', :t2)", ['t' => $old, 't2' => $old]);
    Db::exec("INSERT INTO meta_lead_intake (leadgen_id, form_id, via, status, next_try_at, first_seen_at) VALUES ('700000000000901', '1', 'webhook', 'erased', :t, :t2)", ['t' => Clock::db(Clock::now()->modify('-100 days')), 't2' => Clock::db(Clock::now()->modify('-100 days'))]);
    Db::exec("INSERT INTO meta_lead_intake (leadgen_id, form_id, via, status, next_try_at, first_seen_at) VALUES ('700000000000902', '1', 'webhook', 'upserted', :t, :t2)", ['t' => Clock::db(Clock::now()->modify('-121 days')), 't2' => Clock::db(Clock::now()->modify('-121 days'))]);
    $rep = MetaKit::cron('daily');
    ok(($rep['meta_events'] ?? 0) >= 1 && ($rep['meta_intake'] ?? 0) >= 1, json_encode($rep));
    eq(null, Db::val("SELECT id FROM meta_event WHERE dedupe_key = 'lg:purge-test'"));
    eq('erased', MetaKit::intake('700000000000901')['status'] ?? null, 'erased rows stay well past Meta\'s ~90 days');
    eq(null, MetaKit::intake('700000000000902'));
});

test('meta: the real Page "Kirkcaldy Dental & Implant Clinic" (id 1421462957723791) is found by id or name; other Pages are not', static function (): void {
    $A = \KD\Meta\Assets::class;
    ok($A::isKirkcaldyPage(['id' => '1421462957723791', 'name' => 'Kirkcaldy Dental & Implant Clinic']));
    ok($A::isKirkcaldyPage(['id' => '1421462957723791', 'name' => 'Renamed later']), 'the id alone is enough');
    ok($A::isKirkcaldyPage(['id' => '900000000000777', 'name' => 'Kirkcaldy Dental & Implant Clinic']));
    ok($A::isKirkcaldyPage(['id' => '900000000000778', 'name' => 'Kirkcaldy Dental & Implant Center']), 'the old name still matches');
    ok(!$A::isKirkcaldyPage(['id' => '900000000000779', 'name' => 'Glenrothes Dental House']));
    ok(!$A::isKirkcaldyPage(['id' => 'abc', 'name' => 'Kirkcaldy Dental & Implant Clinic']), 'a non-numeric id never matches');
});
