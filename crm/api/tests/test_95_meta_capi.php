<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/MetaKit.php';

use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Db;
use KD\Meta\Capi;
use KD\Meta\Erasure;
use KDTest\FakeGraph;
use KDTest\Harness;
use KDTest\Kit;
use KDTest\MetaKit;

/**
 * "Share lead quality with Meta" (META_INTEGRATION §11, CONTRACT §17.6), against the fake Graph server:
 * default OFF; switching on (re-auth, audited) backfills each sign-up's stage history once; live changes queue
 * "Signed up", "Details complete", "Not interested", "Wrong number"; ONLY Meta's lead id and the stage leave the
 * server (no name, number, email, date of birth, address or note); deterministic event ids; batches, backoff,
 * dead-lettering; never for test data, the Practice Patient, people without a Meta lead id, or erased people
 * (whose queued events go when they are erased); events over 7 days old are not sent; "Send test event".
 */

$owner = static function (): \KDTest\Client {
    $c = Kit::staff('owner');
    status(200, $c->reauth(Harness::$facts['owner']['password']));
    return $c;
};
$ver = static fn(\KDTest\Client $c): int => (int)$c->get('/api/meta/status')->json()['version'];
$sentEvents = static function (): array {
    $out = [];
    foreach (MetaKit::graphCalls('/events') as $c) {
        if ($c['method'] === 'POST' && !isset($c['body']['test_event_code'])) {
            foreach ((array)($c['body']['data'] ?? []) as $ev) {
                $out[] = $ev;
            }
        }
    }
    return $out;
};
$webhookPerson = static function (string $name, string $phone, string $email): array {
    $id = MetaKit::nextLeadId();
    MetaKit::fakeLead($id, ['full_name' => $name, 'phone_number' => $phone, 'email' => $email, 'post_code' => 'KY1 3QQ']);
    status(200, MetaKit::post(MetaKit::leadgenBody([$id])));
    return [$id];
};

test('capi: off by default: sign-ups and their changes queue nothing and nothing goes to /events', static function () use ($webhookPerson, $sentEvents): void {
    Kit::ensureStaff();
    Kit::at('2026-12-05T09:00:00Z');
    MetaKit::setUp();
    [$id] = $webhookPerson('Morven Gourlay', '+447700900270', 'morven.capi@example.test');
    MetaKit::minute();
    ok(MetaKit::leadByMeta($id) !== null, 'the person came in');
    eq(0, (int)Db::val('SELECT COUNT(*) FROM meta_capi_event'));
    eq([], $sentEvents());
    $st = Kit::staff('owner')->get('/api/meta/status')->json();
    eq(['off', 'Off'], [array_column($st['areas'], 'light', 'key')['capi'], array_column($st['areas'], 'detail', 'key')['capi']]);
    eq(false, $st['capi']['enabled']);
    eq('1640383664300956', $st['capi']['dataset_id']);
    Harness::$facts['capi_first'] = $id;
});

test('capi: switching on needs the token (checked against the dataset) and a re-auth, is audited, and backfills each sign-up\'s history once with ONLY the lead id and the stage', static function () use ($owner, $ver, $sentEvents): void {
    Kit::advance('+1 minute');
    $o = $owner();
    status(422, $o->req('PATCH', '/api/meta/settings', ['meta_capi_enabled' => true, 'version' => $ver($o)]), 'not_allowed_now');
    $tok = FakeGraph::token('CAPI');
    $r = $o->req('PUT', '/api/meta/secrets/capi_token', ['value' => $tok]);
    status(200, $r);
    eq(['ok', 'Dataset Kirkcaldy Dental – website'], [$r->json()['check']['status'], $r->json()['check']['detail']]);
    $chk = MetaKit::graphCalls('/' . FakeGraph::DATASET);
    eq(['GET', 'capi', false], [$chk[0]['method'], $chk[0]['auth'], $chk[0]['proof']], "Events Manager's token belongs to Meta's own app: no appsecret_proof");
    $seq = (int)Db::val('SELECT MAX(seq) FROM audit');
    status(200, $o->req('PATCH', '/api/meta/settings', ['meta_capi_enabled' => true, 'version' => $ver($o)]));
    eq(1, (int)Db::val("SELECT COUNT(*) FROM audit WHERE action = 'setting_change' AND entity_id = 'meta_capi_enabled' AND seq > :s", ['s' => $seq]), 'the switch change is audited');
    eq('running', $o->get('/api/meta/status')->json()['capi']['backfill']);
    // A person with details already, one Not going ahead, one with a non-Meta id, the Practice Patient.
    $first = MetaKit::leadByMeta(Harness::$facts['capi_first']);
    Db::exec("UPDATE person SET dob_enc = :d, address_line1_enc = :a, details_taken_at = :t WHERE lead_id = :l AND role = 'main'",
        ['d' => \KD\Core\Crypto::encrypt('1984-08-12'), 'a' => \KD\Core\Crypto::encrypt('14 Example Road'), 't' => Clock::db(Clock::now()->modify('-30 seconds')), 'l' => (int)$first['id']]);
    $lost = Kit::lead(['meta_lead_id' => MetaKit::nextLeadId(), 'name' => 'Fenella Gourlay', 'ad_id' => '120200000000001', 'stage' => 'lost', 'lost_reason' => 'has_dentist', 'lost_at' => Clock::db(Clock::now()->modify('-2 hours'))]);
    $dupe = Kit::lead(['meta_lead_id' => MetaKit::nextLeadId(), 'name' => 'Roddy Mathieson', 'ad_id' => '120200000000001', 'stage' => 'lost', 'lost_reason' => 'duplicate', 'lost_at' => Clock::db()]);
    $noMeta = Kit::lead(['meta_lead_id' => 'm-not-a-meta-id', 'name' => 'Callum Gourlay']);
    $none = Kit::lead(['name' => 'Euan Gourlay']);
    FakeGraph::clearLog();
    Kit::advance('+1 minute');
    $rep = MetaKit::minute();
    ok(($rep['capi_backfill'] ?? 0) > 0, 'backfill queued: ' . json_encode($rep));
    Kit::advance('+1 minute');
    MetaKit::minute();
    $ev = $sentEvents();
    $byLead = [];
    foreach ($ev as $e) {
        $byLead[(string)$e['user_data']['lead_id']][] = $e['event_name'];
    }
    eq(['Signed up', 'Details complete'], $byLead[Harness::$facts['capi_first']] ?? null, 'her history: signed up, then details complete');
    eq(['Signed up', 'Not interested'], $byLead[$lost['meta_lead_id']] ?? null);
    eq(['Signed up'], $byLead[$dupe['meta_lead_id']] ?? null, 'a duplicate is not "Not interested"');
    ok(!isset($byLead['0']) && !str_contains(json_encode($ev), 'm-not-a-meta-id'), 'no event without a real Meta lead id');
    // Exactly the allowed shape, nothing personal.
    foreach ($ev as $e) {
        $keys = array_keys($e);
        sort($keys);
        eq(['action_source', 'custom_data', 'event_id', 'event_name', 'event_time', 'user_data'], $keys, 'event keys');
        eq(['lead_id'], array_keys($e['user_data']));
        ok(is_int($e['user_data']['lead_id']), 'lead_id is an integer');
        eq(['event_source' => 'crm', 'lead_event_source' => 'Kirkcaldy Lead Desk'], $e['custom_data']);
        eq('system_generated', $e['action_source']);
        eq(Capi::eventId((string)$e['user_data']['lead_id'], array_search($e['event_name'], Capi::EVENTS, true)), $e['event_id'], 'deterministic event_id');
    }
    $wire = json_encode(MetaKit::graphCalls('/events'));
    foreach (Db::all('SELECT id FROM `lead`') as $row) {
        $l = \KD\Domain\Leads::byId((int)$row['id']);
        foreach ([$l['name'], $l['first_name'], \KD\Domain\Leads::phone($l), \KD\Domain\Leads::email($l), $l['postcode']] as $v) {
            if (is_string($v) && strlen($v) >= 4) {
                ok(!str_contains($wire, $v) && !str_contains($wire, json_encode($v)), 'no personal value goes to Meta');
            }
        }
    }
    // Whole personal values only: the wire is all integers and hex, so a short digit run like "1984" can turn up
    // in a random lead id or event_id by chance. The key and shape checks above are the strict part.
    $wireRaw = json_encode(MetaKit::graphCalls('/events'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    foreach (['1984-08-12', '12/08/1984', '12 August 1984', 'Example Road', '447700900', '07700 900', 'example.test'] as $v) {
        ok(!str_contains($wireRaw, $v), "no $v on the wire");
    }
    // Every string on the wire is one of the few allowed values.
    $allowed = array_merge(array_values(Capi::EVENTS), ['system_generated', 'crm', 'Kirkcaldy Lead Desk']);
    foreach ($ev as $e) {
        array_walk_recursive($e, static function ($v, $k) use ($allowed): void {
            if (is_string($v) && $k !== 'event_id') {
                ok(in_array($v, $allowed, true), "only allowed strings on the wire: $k");
            }
        });
    }
    $calls = array_values(array_filter(MetaKit::graphCalls('/events'), static fn($c) => $c['method'] === 'POST'));
    eq(['capi', false], [$calls[0]['auth'], $calls[0]['proof']]);
    ok(count($calls) <= 2, 'sent in batches, not one call per event');
    // Once only: another minute sends nothing again.
    $n = count($ev);
    Kit::advance('+1 minute');
    MetaKit::minute();
    eq($n, count($sentEvents()), 'nothing is sent twice');
    eq('done', Kit::staff('owner')->get('/api/meta/status')->json()['capi']['backfill']);
    Harness::$facts['capi_lost'] = $lost['meta_lead_id'];
});

test('capi: live changes: a new sign-up is "Signed up" in the same minute; Got details → "Details complete"; Wrong number; Not interested — each once, at the time it happened', static function () use ($webhookPerson, $sentEvents): void {
    Kit::advance('+1 minute');
    FakeGraph::clearLog();
    [$id] = $webhookPerson('Kirstin Gourlay', '+447700900271', 'kirstin.capi@example.test');
    MetaKit::minute();
    $names = static fn(string $id) => array_values(array_map(static fn($e) => $e['event_name'], array_filter($sentEvents(), static fn($e) => (string)$e['user_data']['lead_id'] === $id)));
    eq(['Signed up'], $names($id), 'created and shared in the same cron run');
    $l = MetaKit::leadByMeta($id);
    $signed = Clock::fromDb($l['signed_up_at'])->getTimestamp();
    eq($signed, array_values(array_filter($sentEvents(), static fn($e) => (string)$e['user_data']['lead_id'] === $id))[0]['event_time'], 'event_time = when she signed up');
    // Got details on the person page (the main person's own DOB and first line).
    Kit::advance('+3 minutes');
    $amy = Kit::staff('amy');
    $page = $amy->get('/api/leads/' . $l['public_id'])->json();
    $main = $page['persons'][0];
    $r = $amy->post('/api/leads/' . $l['public_id'] . '/details', ['version' => $page['lead']['version'], 'confirmed_read_back' => true, 'source' => 'staff_form',
        'persons' => [['id' => $main['id'], 'role' => 'main', 'first_name' => 'Kirstin', 'last_name' => 'Gourlay', 'dob' => '1990-05-04', 'address_line1' => '3 Example Wynd', 'postcode' => 'KY1 3QQ']]]);
    status(200, $r);
    $detailsAt = Harness::$now->getTimestamp();
    Kit::advance('+1 minute');
    MetaKit::minute();
    eq(['Signed up', 'Details complete'], $names($id));
    $dc = array_values(array_filter($sentEvents(), static fn($e) => $e['event_name'] === 'Details complete' && (string)$e['user_data']['lead_id'] === $id))[0];
    ok(abs($dc['event_time'] - $detailsAt) <= 1, 'event_time = when the details were taken');
    // Wrong number (the tag), then Not going ahead.
    [$id2] = $webhookPerson('Callum Laing', '+447700900272', 'callum.capi@example.test');
    MetaKit::minute();
    $l2 = MetaKit::leadByMeta($id2);
    Kit::advance('+2 minutes');
    status(200, $amy->post('/api/leads/' . $l2['public_id'] . '/tags', ['tag_key' => 'wrong_number', 'version' => (int)MetaKit::leadByMeta($id2)['version']]));
    Kit::advance('+1 minute');
    status(200, $amy->post('/api/leads/' . $l2['public_id'] . '/stage', ['stage' => 'lost', 'lost_reason' => 'by_mistake', 'version' => (int)MetaKit::leadByMeta($id2)['version']]));
    Kit::advance('+1 minute');
    MetaKit::minute();
    eq(['Signed up', 'Wrong number', 'Not interested'], $names($id2));
    // Idempotent: the scan finds nothing new.
    $before = (int)Db::val('SELECT COUNT(*) FROM meta_capi_event');
    \KD\Meta\JobState::set('capi_scan', ['last_at' => Clock::now()->modify('-1 day')]);
    Kit::advance('+1 minute');
    MetaKit::minute();
    eq($before, (int)Db::val('SELECT COUNT(*) FROM meta_capi_event'), 'one row per person and stage, ever');
    $st = Kit::staff('owner')->get('/api/meta/status')->json();
    eq('ok', array_column($st['areas'], 'light', 'key')['capi']);
    eq(0, $st['capi']['waiting']);
    ok($st['capi']['last_sent_at'] !== null && $st['capi']['sent_24h'] >= 7, 'status lights: last sent, events waiting');
});

test('capi: never for test data, the Practice Patient or someone erased: erasing removes her queued (and sent) events, and nothing more goes', static function () use ($sentEvents): void {
    Kit::advance('+1 minute');
    FakeGraph::clearLog();
    // An organic sign-up with an example.com address and no ad: Meta's test pattern (A5), via Claude's sheet row.
    $tid = MetaKit::nextLeadId();
    $r = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'sheet:t1', 'meta_lead_id' => $tid, 'signed_up_at' => Harness::nowIso(), 'source' => 'facebook',
        'name' => 'Test Person', 'email' => 'test@example.com', 'consent' => ['source' => 'meta_form', 'at' => Harness::nowIso()]]]]);
    eq('created', $r->json()['results'][0]['result']);
    $pp = Db::one('SELECT * FROM `lead` WHERE is_practice = 1');
    eq('practice', Capi::excluded($pp + ['meta_lead_id' => '700000000000001']));
    // Someone queued but not sent yet (the minute hasn't run), then erased.
    $eid = MetaKit::nextLeadId();
    MetaKit::fakeLead($eid, ['full_name' => 'Islay Laing', 'phone_number' => '+447700900273', 'email' => 'islay.capi@example.test']);
    status(200, MetaKit::post(MetaKit::leadgenBody([$eid])));
    \KD\Meta\Leadgen::processDue(10, microtime(true) + 10);
    $l = MetaKit::leadByMeta($eid);
    Capi::queueLead($l, 'live');
    eq(1, (int)Db::val('SELECT COUNT(*) FROM meta_capi_event WHERE lead_id = :l', ['l' => (int)$l['id']]), 'queued');
    Db::exec('UPDATE `lead` SET erased_at = :t, name_enc = NULL, first_name_enc = NULL, name_hmac = NULL WHERE id = :id', ['t' => Clock::db(), 'id' => (int)$l['id']]);
    $sw = Erasure::sweep();
    ok($sw >= 1, 'the minute sweep picks up an erasure made by any path');
    eq(0, (int)Db::val('SELECT COUNT(*) FROM meta_capi_event WHERE lead_id = :l', ['l' => (int)$l['id']]), 'her events are gone');
    eq('erased', MetaKit::intake($eid)['status']);
    Kit::advance('+1 minute');
    MetaKit::minute();
    $wire = json_encode($sentEvents());
    ok(!str_contains($wire, (string)$tid), 'no event for test data');
    ok(!str_contains($wire, (string)$eid), 'no event for someone erased');
    // A queued event whose person was erased before it went is cancelled at send time too.
    $x = Kit::lead(['meta_lead_id' => MetaKit::nextLeadId(), 'name' => 'Roddy Laing', 'ad_id' => '120200000000001']);
    Capi::queueLead($x, 'live');
    Db::exec('UPDATE `lead` SET erased_at = :t, name_enc = NULL, first_name_enc = NULL, name_hmac = NULL WHERE id = :id', ['t' => Clock::db(), 'id' => (int)$x['id']]);
    Capi::send(microtime(true) + 10);
    ok(!str_contains(json_encode($sentEvents()), (string)$x['meta_lead_id']), 'checked again at send time');
});

test('capi: retries with backoff, dead after 8 tries (a flag); a refused token flags; over 7 days old is not sent; switched off nothing goes; off production the guard keeps it here', static function () use ($sentEvents): void {
    Kit::advance('+1 minute');
    Db::exec("UPDATE flag SET resolved_at = :t WHERE kind = 'meta_down' AND resolved_at IS NULL", ['t' => Clock::db()]);
    $l = Kit::lead(['meta_lead_id' => MetaKit::nextLeadId(), 'name' => 'Fenella Laing', 'ad_id' => '120200000000001']);
    FakeGraph::update(static function (array $s): array {
        $s['fail']['POST /{id}/events'] = ['status' => 500, 'code' => 2];
        return $s;
    });
    Capi::queueLead($l, 'live');
    $row = static fn() => Db::one('SELECT * FROM meta_capi_event WHERE lead_id = :l', ['l' => (int)$l['id']]);
    Capi::send(microtime(true) + 5);
    eq(['failed', 1, 'graph:2'], [$row()['status'], (int)$row()['attempts'], $row()['last_error']]);
    eq(Clock::db(Clock::now()->modify('+1 minute')), $row()['next_try_at'], 'backoff: 1 minute');
    $st = Kit::staff('owner')->get('/api/meta/status')->json();
    eq('warn', array_column($st['areas'], 'light', 'key')['capi'], 'last error shown');
    eq('graph:2', $st['capi']['last_error']['code']);
    foreach ([1, 5, 15, 60, 240, 360, 360] as $min) {
        Kit::advance("+$min minutes");
        Capi::send(microtime(true) + 5);
    }
    eq(['dead', 8], [$row()['status'], (int)$row()['attempts']]);
    ok(Db::val("SELECT id FROM flag WHERE kind = 'meta_down' AND dedupe_key = 'capi_dead' AND resolved_at IS NULL") !== null, 'dead-lettered with one flag');
    // A refused token: a flag in plain words.
    FakeGraph::update(static function (array $s): array {
        $s['fail']['POST /{id}/events'] = ['status' => 400, 'code' => 190];
        return $s;
    });
    $l2 = Kit::lead(['meta_lead_id' => MetaKit::nextLeadId(), 'name' => 'Euan Laing', 'ad_id' => '120200000000001']);
    Capi::queueLead($l2, 'live');
    Capi::send(microtime(true) + 5);
    ok(Db::val("SELECT id FROM flag WHERE kind = 'meta_down' AND dedupe_key = 'capi_token' AND resolved_at IS NULL") !== null, 'capi_token flag');
    FakeGraph::update(static function (array $s): array {
        $s['fail'] = [];
        return $s;
    });
    // Over 7 days old: not sent.
    $old = Kit::lead(['meta_lead_id' => MetaKit::nextLeadId(), 'name' => 'Morven Laing', 'ad_id' => '120200000000001', 'signed_up_at' => Clock::db(Clock::now()->modify('-8 days'))]);
    Capi::queueLead($old, 'backfill');
    Kit::advance('+6 hours');
    Capi::send(microtime(true) + 5);
    eq(['cancelled', 'too_old'], array_values(Db::one('SELECT status, cancel_reason FROM meta_capi_event WHERE lead_id = :l', ['l' => (int)$old['id']])));
    eq('sent', Db::val('SELECT status FROM meta_capi_event WHERE lead_id = :l', ['l' => (int)$l2['id']]), 'the retry went once the token worked');
    // Switched off: queued events wait; nothing leaves.
    MetaKit::setting('meta_capi_enabled', false);
    $l3 = Kit::lead(['meta_lead_id' => MetaKit::nextLeadId(), 'name' => 'Callum Mathieson', 'ad_id' => '120200000000001']);
    MetaKit::setting('meta_capi_enabled', true);
    Capi::queueLead($l3, 'live');
    MetaKit::setting('meta_capi_enabled', false);
    FakeGraph::clearLog();
    eq(['send' => 'off'], Capi::send(microtime(true) + 5));
    eq([], $sentEvents());
    MetaKit::setting('meta_capi_enabled', true);
    // A production instance with no live host (a staging copy left at env production): the guard keeps it here.
    \KD\Meta\Graph::useTransport(new \KD\Meta\Transport\FakeTransport(null));
    $env = Config::env();
    Config::set('env', 'production');
    try {
        Capi::send(microtime(true) + 5);
    } finally {
        Config::set('env', $env);
        \KD\Meta\Graph::useTransport(null);
    }
    eq('queued', Db::val('SELECT status FROM meta_capi_event WHERE lead_id = :l', ['l' => (int)$l3['id']]), 'still waiting');
    ok(str_starts_with((string)\KD\Meta\JobState::get('capi_error')['last_result'], 'guard:'), 'the guard is shown as the last error');
    Capi::send(microtime(true) + 5);
    eq('sent', Db::val('SELECT status FROM meta_capi_event WHERE lead_id = :l', ['l' => (int)$l3['id']]));
});

test('capi: "Send test event" uses Meta\'s test_event_code with a made-up lead id, works while the switch is off, and needs the token', static function () use ($owner): void {
    Kit::advance('+1 minute');
    MetaKit::setting('meta_capi_enabled', false);
    FakeGraph::clearLog();
    $o = Kit::staff('owner');
    status(400, $o->post('/api/meta/capi/test', ['test_event_code' => 'no spaces!']), 'validation_failed');
    $r = $o->post('/api/meta/capi/test', ['test_event_code' => 'TEST12345']);
    status(200, $r);
    eq(1, $r->json()['received']);
    $call = MetaKit::graphCalls('/events')[0];
    eq('TEST12345', $call['body']['test_event_code']);
    eq([100000000000000, 'Signed up', 'system_generated'], [$call['body']['data'][0]['user_data']['lead_id'], $call['body']['data'][0]['event_name'], $call['body']['data'][0]['action_source']]);
    eq(1, (int)Db::val("SELECT COUNT(*) FROM audit WHERE action = 'meta_capi_test'"));
    ok(str_starts_with((string)$o->get('/api/meta/status')->json()['capi']['last_test']['result'], 'received:1'));
    $o2 = $owner();
    status(204, $o2->req('DELETE', '/api/meta/secrets/capi_token'));
    status(422, $o->post('/api/meta/capi/test', ['test_event_code' => 'TEST12345']), 'not_allowed_now');
});

test('capi: a refused test event shows Meta\'s own words and the fbtrace; a given test lead id is used; a token that can\'t read the dataset is not called refused', static function () use ($owner): void {
    Kit::advance('+11 minutes');
    $o = $owner();
    status(200, $o->req('PUT', '/api/meta/secrets/capi_token', ['value' => FakeGraph::token('CAPI')]));
    FakeGraph::update(static function (array $s): array { $s['refuse_lead_ids'] = ['100000000000000']; $s['dataset_get_refused'] = true; return $s; });
    $r = $o->post('/api/meta/capi/test', ['test_event_code' => 'TEST7455']);
    status(422, $r, 'meta_refused');
    $d = (string)$r->json()['detail'];
    ok(str_contains($d, 'graph:100/2804036') && str_contains($d, 'Lead ID not found') && str_contains($d, 'does not belong') && str_contains($d, 'fbtrace FAKE'), $d);
    ok(str_contains($d, 'Meta did not like the event itself'), 'a 100 is not blamed on the token');
    status(400, $o->post('/api/meta/capi/test', ['test_event_code' => 'TEST7455', 'lead_id' => '12345']), 'validation_failed');
    FakeGraph::clearLog();
    status(200, $o->post('/api/meta/capi/test', ['test_event_code' => 'TEST7455', 'lead_id' => '4870424886525810']));
    eq(4870424886525810, MetaKit::graphCalls('/events')[0]['body']['data'][0]['user_data']['lead_id']);
    // "Check now": the dataset GET is refused with 100, but the token isn't called refused (and the good test keeps it ok).
    eq('ok', \KD\Meta\Capi::checkToken());
    eq('ok', Db::val("SELECT check_status FROM meta_secret WHERE secret_key = 'capi_token'"));
    \KD\Meta\JobState::set('capi_test', ['last_result' => null]);
    eq('unchecked', \KD\Meta\Capi::checkToken());
    eq('unknown', Db::val("SELECT check_status FROM meta_secret WHERE secret_key = 'capi_token'"));
    FakeGraph::update(static function (array $s): array { unset($s['refuse_lead_ids'], $s['dataset_get_refused']); return $s; });
    $logs = trim((string)shell_exec('grep -rl --include="app-*.log" "does not belong" ' . escapeshellarg(Harness::$tmp) . ' 2>/dev/null'));
    eq('', $logs, "Meta's words never reach the log");
});

// ------------------------------------------------------------------ review fixes (15 Nov)
$capiOn = static function (): void {
    Db::tx(static function (): void {
        \KD\Meta\Secrets::put('capi_token', FakeGraph::token('CAPI'), 'pasted', ['status' => 'ok'], false);
        \KD\Domain\Settings::put('meta_capi_enabled', true);
    });
    \KD\Domain\Settings::reset();
};
$namesFor = static function (string $id) use ($sentEvents): array {
    return array_values(array_map(static fn($e) => $e['event_name'], array_filter($sentEvents(), static fn($e) => (string)$e['user_data']['lead_id'] === $id)));
};

test('capi: only a real Meta lead id goes (15–17 digits, no leading zero): a phone number, a date of birth or sheet-row digits in the Lead ID field never reach Meta', static function () use ($capiOn): void {
    Kit::advance('+1 minute');
    $capiOn();
    FakeGraph::clearLog();
    // A sheet column mix-up: the Lead ID cell holds her mobile (national, E.164 and 00 forms), a DOB, a row number.
    $bad = ['07700900131', '447700900132', '00447700900133', '19840812', '1234'];
    $rows = [];
    foreach ($bad as $i => $mid) {
        $rows[] = ['ref' => "sheet:digits$i", 'meta_lead_id' => $mid, 'signed_up_at' => Harness::nowIso(), 'source' => 'facebook', 'ad_id' => '120200000000001',
            'name' => "Isla Digits$i", 'phone' => '07700 90013' . (1 + $i), 'consent' => ['source' => 'meta_form', 'at' => Harness::nowIso()]];
    }
    status(200, Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => $rows]));
    Kit::advance('+1 minute');
    MetaKit::minute();
    Kit::advance('+1 minute');
    MetaKit::minute();
    $wire = json_encode(MetaKit::graphCalls('/events'));
    foreach (['7700900131', '447700900132', '447700900133', '19840812'] as $v) {
        ok(!str_contains($wire, $v), "$v never on the wire");
    }
    eq(0, (int)Db::val("SELECT COUNT(*) FROM meta_capi_event WHERE meta_lead_id IN ('" . implode("','", $bad) . "')"), 'nothing queued for them');
    $threw = false;
    try {
        Capi::payload('07700900131', 'signed_up', Clock::now(), 'x');
    } catch (\LogicException) {
        $threw = true;
    }
    ok($threw, 'payload() itself refuses anything that is not a Meta lead id');
    ok(preg_match(Capi::LEAD_ID_RE, '100000000000000') === 1 && preg_match(Capi::LEAD_ID_RE, '7310000000004242') === 1 && preg_match(Capi::LEAD_ID_RE, '12345678901234567') === 1, '15, 16 and 17 digits pass');
});

test('capi: an outcome undone within the 10 seconds never reaches Meta, even when the minute runs inside the window; one queued earlier is cancelled `undone`; if it really happens later it goes once', static function () use ($webhookPerson, $namesFor): void {
    Kit::advance('+1 minute');
    FakeGraph::clearLog();
    [$id] = $webhookPerson('Ailsa Undotest', '+447700900274', 'ailsa.undo@example.test');
    MetaKit::minute();
    eq(['Signed up'], $namesFor($id));
    $l = MetaKit::leadByMeta($id);
    $amy = Kit::staff('amy');
    Kit::advance('+1 minute');
    $mv = $amy->post('/api/leads/' . $l['public_id'] . '/stage', ['stage' => 'lost', 'lost_reason' => 'moved_away', 'version' => (int)MetaKit::leadByMeta($id)['version']]);
    status(200, $mv);
    Kit::advance('+4 seconds');
    MetaKit::minute(); // the scan and the send, inside Undo's window
    eq(0, (int)Db::val("SELECT COUNT(*) FROM meta_capi_event WHERE lead_id = :l AND stage = 'not_interested'", ['l' => (int)$l['id']]), 'held while Undo can still take it back');
    Kit::advance('+3 seconds');
    status(200, $amy->post('/api/activity/' . $mv->json()['activity_id'] . '/undo', []));
    Kit::advance('+1 minute');
    MetaKit::minute();
    eq(['Signed up'], $namesFor($id), 'undone: no "Not interested"');
    // A row queued before the undo (an older scan, a slow minute): checked again at send time.
    $mv2 = $amy->post('/api/leads/' . $l['public_id'] . '/stage', ['stage' => 'lost', 'lost_reason' => 'moved_away', 'version' => (int)MetaKit::leadByMeta($id)['version']]);
    status(200, $mv2);
    Kit::advance('+2 seconds');
    $eid = Capi::eventId($id, 'not_interested');
    Db::exec("INSERT INTO meta_capi_event (event_id, lead_id, meta_lead_id, stage, event_time, origin, status, attempts, next_try_at, created_at, updated_at)
              VALUES (:e, :l, :m, 'not_interested', :t, 'live', 'queued', 0, :t2, :t3, :t4)",
        ['e' => $eid, 'l' => (int)$l['id'], 'm' => $id, 't' => Clock::db(), 't2' => Clock::db(), 't3' => Clock::db(), 't4' => Clock::db()]);
    Kit::advance('+3 seconds');
    status(200, $amy->post('/api/activity/' . $mv2->json()['activity_id'] . '/undo', []));
    Kit::advance('+1 minute');
    MetaKit::minute();
    eq(['cancelled', 'undone'], array_values(Db::one('SELECT status, cancel_reason FROM meta_capi_event WHERE event_id = :e', ['e' => $eid])));
    eq(['Signed up'], $namesFor($id));
    // Not going ahead for real, later: it goes, once.
    Kit::advance('+5 minutes');
    status(200, $amy->post('/api/leads/' . $l['public_id'] . '/stage', ['stage' => 'lost', 'lost_reason' => 'has_dentist', 'version' => (int)MetaKit::leadByMeta($id)['version']]));
    Kit::advance('+1 minute');
    MetaKit::minute();
    Kit::advance('+1 minute');
    MetaKit::minute();
    eq(['Signed up', 'Not interested'], $namesFor($id), 'sent once, when it really happened');
});

test('capi: the daily purge keeps sent rows, so a details edit 31 days later never sends "Details complete" twice', static function () use ($webhookPerson, $namesFor): void {
    Kit::advance('+1 minute');
    FakeGraph::clearLog();
    [$id] = $webhookPerson('Kirsty Purgetest', '+447700900275', 'kirsty.purge@example.test');
    MetaKit::minute();
    $l = MetaKit::leadByMeta($id);
    $amy = Kit::staff('amy');
    $page = $amy->get('/api/leads/' . $l['public_id'])->json();
    status(200, $amy->post('/api/leads/' . $l['public_id'] . '/details', ['version' => $page['lead']['version'], 'confirmed_read_back' => true, 'source' => 'staff_form',
        'persons' => [['id' => $page['persons'][0]['id'], 'role' => 'main', 'first_name' => 'Kirsty', 'last_name' => 'Purgetest', 'dob' => '1991-02-03', 'address_line1' => '5 Example Close', 'postcode' => 'KY1 3QQ']]]));
    Kit::advance('+1 minute');
    MetaKit::minute();
    eq(['Signed up', 'Details complete'], $namesFor($id));
    Kit::advance('+31 days');
    MetaKit::minute();
    \KD\Meta\Jobs::daily();
    eq(2, (int)Db::val("SELECT COUNT(*) FROM meta_capi_event WHERE lead_id = :l AND status = 'sent'", ['l' => (int)$l['id']]), 'sent rows kept');
    $main = Db::one("SELECT public_id, version FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$l['id']]);
    $amy = Kit::staff('amy'); // a month later: a fresh sign-in
    status(200, $amy->req('PATCH', '/api/persons/' . $main['public_id'], ['version' => (int)$main['version'], 'postcode' => 'KY1 2XX']));
    Kit::advance('+1 minute');
    MetaKit::minute();
    Kit::advance('+1 minute');
    MetaKit::minute();
    eq(['Signed up', 'Details complete'], $namesFor($id), 'still exactly one "Details complete"');
    // Cancelled rows do go after 30 days (except too_old).
    Db::exec("UPDATE meta_capi_event SET status = 'cancelled', cancel_reason = 'undone', updated_at = :t WHERE lead_id = :l AND stage = 'signed_up'",
        ['t' => Clock::db(Clock::now()->modify('-31 days')), 'l' => (int)$l['id']]);
    \KD\Meta\Jobs::daily();
    eq(['details_complete'], array_column(Db::all('SELECT stage FROM meta_capi_event WHERE lead_id = :l', ['l' => (int)$l['id']]), 'stage'));
});

test('capi: Meta says "rate limited": the send stops at the first refusal, holds 15 minutes, and uses up no try', static function () use ($sentEvents): void {
    Kit::advance('+1 minute');
    Db::exec("UPDATE meta_capi_event SET status = 'cancelled', cancel_reason = 'test' WHERE status IN ('queued','failed')");
    $ids = [];
    for ($i = 0; $i < 25; $i++) {
        $x = Kit::lead(['meta_lead_id' => MetaKit::nextLeadId(), 'name' => "Morag Throttle$i", 'ad_id' => '120200000000001']);
        Capi::queueLead($x, 'live');
        $ids[] = (int)$x['id'];
    }
    FakeGraph::update(static function (array $s): array {
        $s['fail']['POST /{id}/events'] = ['status' => 400, 'code' => 4];
        return $s;
    });
    FakeGraph::clearLog();
    $out = Capi::send(microtime(true) + 5);
    eq(1, count(array_filter(MetaKit::graphCalls('/events'), static fn($c) => $c['method'] === 'POST')), 'one POST, then it stops');
    eq(20, $out['throttled'] ?? null);
    $in = implode(',', $ids);
    eq(['queued' => 25], array_column(Db::all("SELECT status, COUNT(*) n FROM meta_capi_event WHERE lead_id IN ($in) GROUP BY status"), 'n', 'status'));
    eq(0, (int)Db::val("SELECT MAX(attempts) FROM meta_capi_event WHERE lead_id IN ($in)"), 'no try used up');
    Kit::advance('+1 minute');
    eq(['send' => 'throttled'], Capi::send(microtime(true) + 5), 'held for 15 minutes');
    FakeGraph::update(static function (array $s): array {
        $s['fail'] = [];
        return $s;
    });
    Kit::advance('+15 minutes');
    Capi::send(microtime(true) + 5);
    eq(25, (int)Db::val("SELECT COUNT(*) FROM meta_capi_event WHERE lead_id IN ($in) AND status = 'sent'"), 'all sent once the hold ended');
});

test('capi: Meta\'s Lead Ads Testing Tool values (via the sheet) are test data; "Booked" waits for booking mode; an imported person\'s import-stamped stages are not sent', static function () use ($capiOn, $namesFor): void {
    Kit::advance('+1 minute');
    $capiOn();
    FakeGraph::clearLog();
    $tid = MetaKit::nextLeadId();
    $r = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'sheet:tt1', 'meta_lead_id' => $tid, 'signed_up_at' => Harness::nowIso(), 'source' => 'facebook', 'ad_id' => '120200000000001',
        'name' => '<test lead: dummy data for full_name>', 'email' => 'test@fb.com', 'consent' => ['source' => 'meta_form', 'at' => Harness::nowIso()]]]]);
    eq('created', $r->json()['results'][0]['result']);
    eq('test', Capi::excluded(MetaKit::leadByMeta($tid)));
    // Booked in while the practice is still a waiting list (what the import writes for a prototype "Booked in").
    $bid = MetaKit::nextLeadId();
    Kit::lead(['meta_lead_id' => $bid, 'name' => 'Morag Booktest', 'ad_id' => '120200000000001', 'stage' => 'booked', 'stage_entered_at' => Clock::db(Clock::now()->modify('-1 minute')),
        'signed_up_at' => Clock::db(Clock::now()->modify('-2 days'))]);
    // Imported from the prototype: Not going ahead and Wrong number stamped at the import.
    $iid = MetaKit::nextLeadId();
    $imp = Kit::lead(['meta_lead_id' => $iid, 'name' => 'Euan Importtest', 'ad_id' => '120200000000001', 'import_ref' => 'proto-capi-1', 'stage' => 'lost', 'lost_reason' => 'has_dentist',
        'lost_at' => Clock::db(), 'stage_entered_at' => Clock::db(), 'signed_up_at' => Clock::db(Clock::now()->modify('-2 days'))]);
    Db::exec("INSERT INTO lead_tag (lead_id, tag_key, created_at, created_by) VALUES (:l, 'wrong_number', :t, 'claude')", ['l' => (int)$imp['id'], 't' => Clock::db()]);
    Kit::advance('+1 minute');
    MetaKit::minute();
    Kit::advance('+1 minute');
    MetaKit::minute();
    eq([], $namesFor($tid), 'no event for a testing-tool lead');
    eq(['Signed up'], $namesFor($bid), 'no "Booked" before booking mode');
    eq(['Signed up'], $namesFor($iid), 'only "Signed up" for an imported person');
    // Booking mode on: a booking made after it started goes.
    MetaKit::setting('practice_mode', 'booking');
    Kit::advance('+1 minute');
    $b2 = MetaKit::nextLeadId();
    Kit::lead(['meta_lead_id' => $b2, 'name' => 'Fenella Booktest', 'ad_id' => '120200000000001', 'stage' => 'booked', 'stage_entered_at' => Clock::db(Clock::now()->modify('-1 minute')),
        'signed_up_at' => Clock::db(Clock::now()->modify('-2 days'))]);
    Kit::advance('+1 minute');
    MetaKit::minute();
    eq(['Signed up', 'Booked'], $namesFor($b2));
    eq(['Signed up'], $namesFor($bid), 'the earlier "Booked in" (before booking mode) still not');
    MetaKit::setting('practice_mode', 'waiting_list');
});

test('cron.php daily waits for a minute run that holds the Meta lock (no silent skip of the purge)', static function (): void {
    Kit::advance('+1 minute');
    $old = Clock::db(Clock::now()->modify('-40 days'));
    $eid = str_repeat('b', 32);
    Db::exec("INSERT INTO meta_capi_event (event_id, lead_id, meta_lead_id, stage, event_time, origin, status, attempts, next_try_at, cancel_reason, created_at, updated_at)
              VALUES (:e, 1, '7000000000000002', 'signed_up', :t, 'live', 'cancelled', 0, :t2, 'undone', :t3, :t4)", ['e' => $eid, 't' => $old, 't2' => $old, 't3' => $old, 't4' => $old]);
    $lock = Harness::$storageDir . '/cron-meta.lock';
    $p = proc_open([PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "L\n"; sleep(3);', $lock], [1 => ['pipe', 'w']], $pipes);
    ok(is_resource($p) && trim((string)fgets($pipes[1])) === 'L', 'another process holds the Meta lock');
    $t0 = microtime(true);
    $rep = MetaKit::cron('daily');
    $waited = microtime(true) - $t0;
    proc_close($p);
    ok($waited >= 1.5, sprintf('daily waited %.1f s', $waited));
    ok(array_key_exists('meta_capi', $rep), 'the Meta purge ran: ' . json_encode(array_keys($rep)));
    eq(0, (int)Db::val('SELECT COUNT(*) FROM meta_capi_event WHERE event_id = :e', ['e' => $eid]));
});
