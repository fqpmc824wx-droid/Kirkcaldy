<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/MetaKit.php';

use KD\Core\Clock;
use KD\Core\Db;
use KD\Domain\SignupBusy;
use KD\Domain\Signups;
use KD\Meta\Erasure;
use KD\Meta\Leadgen;
use KDTest\FakeGraph;
use KDTest\Harness;
use KDTest\Kit;
use KDTest\MetaKit;

/**
 * Phase A, instant sign-ups (META_INTEGRATION §1.5, §1.7, §8.3 test_91; CONTRACT §17.2), against the fake
 * Graph server: a leadgen webhook becomes a person within the minute cron, with the sheet's opener assumed
 * (no C1, no text); Claude's sheet row for her matches (no duplicate person, no second opener); the sign-up
 * lock; the 1062 fallback; opener reconciliation; "not in the sheet"; test, sample, ignored and held forms;
 * erased people; the 5-minute poll (cursor paging, never paging.next, throttling); 190; H18 hold.
 */

$person = static function (string $metaId): array {
    $l = MetaKit::leadByMeta($metaId);
    ok($l !== null, "a person for lead $metaId");
    return $l;
};
$sheetRow = static fn(string $metaId, array $over = []): array => $over + [
    'ref' => 'sheet:' . substr($metaId, -5), 'meta_lead_id' => $metaId, 'sheet_row' => (int)substr($metaId, -5),
    'signed_up_at' => Harness::nowIso(), 'source' => 'facebook', 'ad_name' => 'Ad A',
    'name' => 'Morven Tulloch', 'phone' => '07700 900210', 'email' => 'morag.meta@example.test', 'postcode' => 'KY1 2XX',
    'consent' => ['source' => 'meta_form', 'at' => Harness::nowIso()],
];

test('meta leads: a leadgen webhook becomes a person in the minute cron: meta_form consent, the ad, no C1 and no text (the sheet sends the opener)', static function () use ($person): void {
    Kit::ensureStaff();
    Kit::at('2026-12-03T09:00:00Z');
    MetaKit::setUp();
    $id = MetaKit::nextLeadId();
    MetaKit::fakeLead($id, [], json_decode(MetaKit::fixture('lead_full.json', ['LEAD_ID' => $id]), true));
    status(200, MetaKit::post(MetaKit::leadgenBody([$id])));
    eq(null, MetaKit::leadByMeta($id), 'nothing is created by the webhook request itself');
    Kit::advance('+40 seconds');
    $rep = MetaKit::cron();
    eq(1, $rep['meta_leads_upserted'] ?? null, 'cron.php minute fetched and upserted her: ' . json_encode($rep));
    $l = $person($id);
    eq(['facebook', 'meta_form', FakeGraph::FORM_LIVE, '120200000000001', 'Ad A – family', 1, 3, 'family', 'new'],
        [$l['source'], $l['consent_source'], $l['consent_text_version'], $l['ad_id'], $l['ad_name'], (int)$l['marketing_opt_in'], (int)$l['form_people'], $l['form_who_for'], $l['stage']]);
    eq('+447700900210', \KD\Domain\Leads::phone($l));
    eq($l['signed_up_at'], $l['first_email_sent_at'], "the sheet's opener email is assumed at sign-up");
    $ob = Db::all('SELECT action, status, cancel_reason FROM outbox WHERE lead_id = :l ORDER BY id', ['l' => (int)$l['id']]);
    eq([['send_text', 'cancelled', 'opener_sent_by_sheet']], array_map('array_values', $ob), 'R1 takes the text slot and queues nothing');
    $in = MetaKit::intake($id);
    eq(['upserted', 'created', 1, (int)$l['id']], [$in['status'], $in['result'], (int)$in['opener_assumed'], (int)$in['lead_id']]);
    eq('name,phone,email,postcode,form_people,form_who_for', $in['mapped_fields']);
    $aud = Db::one("SELECT seq, actor_type, reason FROM audit WHERE action = 'lead_create' AND entity_id = :p", ['p' => $l['public_id']]);
    eq(['system', 'meta_webhook'], [$aud['actor_type'], \KD\Core\Audit::reasonOf((int)$aud['seq'])]);
    eq(1, (int)Db::val("SELECT COUNT(*) FROM rule_fire WHERE rule_key = 'R21' AND lead_id = :l", ['l' => (int)$l['id']]), 'R21 fired');
    eq(1, (int)Db::val("SELECT COUNT(*) FROM change_log WHERE entity = 'lead' AND entity_id = :p AND op = 'create'", ['p' => $l['public_id']]), 'Claude sees the new sign-up in the feed');
    // Only the fetch went to Graph: a GET of that lead with the Page token and its appsecret_proof. No send.
    $calls = MetaKit::graphCalls('/' . $id);
    eq(1, count($calls));
    eq(['GET', 'page', true], [$calls[0]['method'], $calls[0]['auth'], $calls[0]['proof']]);
    eq([], array_values(array_filter(MetaKit::graphCalls(), static fn($c) => $c['method'] === 'POST')), 'nothing POSTed to Meta');
    Harness::$facts['meta_morag'] = $id;
});

test('meta leads: Claude\'s sheet row with the same meta_lead_id → updated (sheet_row filled), sheet_matched_at set, no second person or opener', static function () use ($person, $sheetRow): void {
    $id = Harness::$facts['meta_morag'];
    $l = $person($id);
    Kit::advance('+12 minutes');
    $r = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [$sheetRow($id, ['signed_up_at' => Clock::iso($l['signed_up_at']), 'consent' => ['source' => 'meta_form', 'at' => Clock::iso($l['signed_up_at'])]])]]);
    status(200, $r);
    $res = $r->json()['results'][0];
    eq([$l['public_id'], 'updated'], [$res['id'], $res['result']]);
    eq(1, (int)Db::val('SELECT COUNT(*) FROM `lead` WHERE meta_lead_id = :m', ['m' => $id]), 'one person');
    $l2 = $person($id);
    eq((int)substr($id, -5), (int)$l2['sheet_row'], 'sheet_row filled');
    ok(MetaKit::intake($id)['sheet_matched_at'] !== null, 'sheet_matched_at set');
    eq(0, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND action IN ('send_email','send_text') AND status IN ('queued','claimed')", ['l' => (int)$l['id']]), 'no opener from Lead Desk');
    eq('unchanged', Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [$sheetRow($id, ['signed_up_at' => Clock::iso($l['signed_up_at'])])]])->json()['results'][0]['result']);
});

test('meta leads: Claude first, then the webhook → unchanged (one person); webhook + poll for the same lead → one person', static function () use ($sheetRow): void {
    Kit::advance('+1 minute');
    $id = MetaKit::nextLeadId();
    MetaKit::fakeLead($id, ['full_name' => 'Callum Imrie', 'phone_number' => '+447700900230', 'email' => 'calum.meta@example.test', 'post_code' => 'KY2 6BB']);
    $c = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [$sheetRow($id, ['name' => 'Callum Imrie', 'phone' => '07700 900230', 'email' => 'calum.meta@example.test', 'postcode' => 'KY2 6BB'])]]);
    eq('created', $c->json()['results'][0]['result']);
    status(200, MetaKit::post(MetaKit::leadgenBody([$id])));
    MetaKit::minute();
    $in = MetaKit::intake($id);
    eq(['upserted', 0], [$in['status'], (int)$in['opener_assumed']], 'matched, and no opener assumed: the sheet had her first');
    ok(in_array($in['result'], ['unchanged', 'updated'], true), 'blanks filled at most (the ad id): ' . $in['result']);
    eq(1, (int)Db::val('SELECT COUNT(*) FROM `lead` WHERE meta_lead_id = :m', ['m' => $id]));
    // Webhook and poll for one lead: one intake row, one person, one GET at most.
    $id2 = MetaKit::nextLeadId();
    MetaKit::fakeLead($id2, ['full_name' => 'Kirstin Laing', 'phone_number' => '+447700900231', 'email' => 'kirsty.meta@example.test']);
    status(200, MetaKit::post(MetaKit::leadgenBody([$id2])));
    \KD\Meta\JobState::set('poll', ['next_at' => null]);
    MetaKit::minute();
    eq(1, (int)Db::val('SELECT COUNT(*) FROM `lead` WHERE meta_lead_id = :m', ['m' => $id2]));
    eq('webhook,poll', MetaKit::intake($id2)['via']);
    ok(count(MetaKit::graphCalls('/' . $id2)) <= 1, 'never fetched twice');
});

test('meta leads: Claude\'s row without meta_lead_id matches by phone within ±10 min → sheet_matched_at set, no sheet_lag flag', static function (): void {
    Kit::advance('+1 minute');
    $id = MetaKit::nextLeadId();
    MetaKit::fakeLead($id, ['full_name' => 'Euan Mathieson', 'phone_number' => '+447700900232', 'email' => 'ewan.meta@example.test']);
    status(200, MetaKit::post(MetaKit::leadgenBody([$id])));
    MetaKit::minute();
    $l = MetaKit::leadByMeta($id);
    $signed = Clock::fromDb($l['signed_up_at']);
    Kit::advance('+5 minutes');
    $r = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'sheet:e1', 'sheet_row' => 99001, 'signed_up_at' => Clock::isoOf($signed->modify('+3 minutes')), 'source' => 'facebook',
        'name' => 'Euan Mathieson', 'phone' => '07700 900232', 'consent' => ['source' => 'meta_form', 'at' => Clock::isoOf($signed)]]]])->json()['results'][0];
    eq([$l['public_id'], 'updated'], [$r['id'], $r['result']]);
    ok(MetaKit::intake($id)['sheet_matched_at'] !== null, 'matched by phone within ±10 minutes');
    // Not a Facebook row, or too far apart: no match recorded.
    $id2 = MetaKit::nextLeadId();
    MetaKit::fakeLead($id2, ['full_name' => 'Fenella Carnegie', 'phone_number' => '+447700900233']);
    status(200, MetaKit::post(MetaKit::leadgenBody([$id2])));
    MetaKit::minute();
    $l2 = MetaKit::leadByMeta($id2);
    Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'sheet:f1', 'signed_up_at' => Clock::isoOf(Clock::fromDb($l2['signed_up_at'])->modify('+30 minutes')), 'source' => 'facebook',
        'name' => 'Fenella Carnegie', 'phone' => '07700 900233', 'consent' => ['source' => 'meta_form', 'at' => Harness::nowIso()]]]]);
    eq(null, MetaKit::intake($id2)['sheet_matched_at'], '30 minutes apart is not the same sheet row');
    Db::exec('UPDATE meta_lead_intake SET sheet_matched_at = :t WHERE leadgen_id = :g', ['t' => Clock::db(), 'g' => $id2]);
});

test('meta leads: opener reconciliation: the sheet says its email did not go → one C1 decision, never a text (deferred to 08:00 if contacted today); a time replaces the assumed one', static function () use ($sheetRow): void {
    Kit::advance('+1 minute');
    $id = MetaKit::nextLeadId();
    MetaKit::fakeLead($id, ['full_name' => 'Islay Gourlay', 'phone_number' => '+447700900234', 'email' => 'isla.recon@example.test']);
    status(200, MetaKit::post(MetaKit::leadgenBody([$id])));
    MetaKit::minute();
    $l = MetaKit::leadByMeta($id);
    $row = $sheetRow($id, ['name' => 'Islay Gourlay', 'phone' => '07700 900234', 'email' => 'isla.recon@example.test', 'signed_up_at' => Clock::iso($l['signed_up_at']), 'first_email_sent_at' => null]);
    Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [$row]]);
    $l = MetaKit::leadByMeta($id);
    eq(null, $l['first_email_sent_at'], 'the assumed time is cleared');
    $ob = Db::all("SELECT action, template_key, status FROM outbox WHERE lead_id = :l AND action IN ('send_email','send_text') ORDER BY id", ['l' => (int)$l['id']]);
    eq([['send_text', 'T1', 'cancelled'], ['send_email', 'C1', 'queued']], array_map('array_values', $ob), 'one C1, and never a text');
    // Again: nothing more (the reconciliation runs once).
    Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [$row]]);
    eq(1, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND action = 'send_email'", ['l' => (int)$l['id']]));
    // Contacted today already: the C1 waits for the next 08:00.
    $id2 = MetaKit::nextLeadId();
    MetaKit::fakeLead($id2, ['full_name' => 'Roddy Gourlay', 'phone_number' => '+447700900235', 'email' => 'rory.recon@example.test']);
    status(200, MetaKit::post(MetaKit::leadgenBody([$id2])));
    MetaKit::minute();
    $l2 = MetaKit::leadByMeta($id2);
    Db::exec('UPDATE `lead` SET last_contact_at = :t, last_contact_channel = \'call\' WHERE id = :id', ['t' => Clock::db(), 'id' => (int)$l2['id']]);
    Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [$sheetRow($id2, ['name' => 'Roddy Gourlay', 'phone' => '07700 900235', 'email' => 'rory.recon@example.test', 'signed_up_at' => Clock::iso($l2['signed_up_at']), 'first_email_sent_at' => null])]]);
    $nb = Db::val("SELECT not_before FROM outbox WHERE lead_id = :l AND action = 'send_email'", ['l' => (int)$l2['id']]);
    eq('2026-12-04 08:00:00.000', $nb, 'deferred to the next 08:00 (one message a day)');
    // The sheet gives the real time: it replaces the assumed one.
    $id3 = MetaKit::nextLeadId();
    MetaKit::fakeLead($id3, ['full_name' => 'Kirstin Imrie', 'phone_number' => '+447700900236', 'email' => 'kirsty.recon@example.test']);
    status(200, MetaKit::post(MetaKit::leadgenBody([$id3])));
    MetaKit::minute();
    $l3 = MetaKit::leadByMeta($id3);
    Kit::advance('+5 minutes');
    $real = Clock::isoOf(Clock::fromDb($l3['signed_up_at'])->modify('+2 minutes'));
    Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [$sheetRow($id3, ['name' => 'Kirstin Imrie', 'phone' => '07700 900236', 'email' => 'kirsty.recon@example.test', 'signed_up_at' => Clock::iso($l3['signed_up_at']), 'first_email_sent_at' => $real])]]);
    eq(Clock::db(Clock::parseIso($real)), MetaKit::leadByMeta($id3)['first_email_sent_at']);
    eq(0, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND action = 'send_email'", ['l' => (int)$l3['id']]));
});

test('meta leads: "not in the sheet": a webhook person no Claude sheet row has matched 45 minutes on, with a Claude run since → one meta_down flag', static function (): void {
    Kit::advance('+1 minute');
    Db::exec('UPDATE meta_lead_intake SET sheet_matched_at = :t WHERE sheet_matched_at IS NULL', ['t' => Clock::db()]);
    Db::exec("UPDATE flag SET resolved_at = :t WHERE kind = 'meta_down' AND resolved_at IS NULL", ['t' => Clock::db()]);
    $id = MetaKit::nextLeadId();
    MetaKit::fakeLead($id, ['full_name' => 'Fenella Petrie', 'phone_number' => '+447700900237', 'email' => 'fiona.lag@example.test']);
    status(200, MetaKit::post(MetaKit::leadgenBody([$id])));
    MetaKit::minute();
    Kit::advance('+20 minutes');
    Db::insert('claude_run', ['public_id' => \KD\Core\Ulid::new(), 'started_at' => Clock::db(), 'status' => 'ok']);
    eq(0, \KD\Meta\Jobs::sheetLag(), 'not yet: under 45 minutes');
    Kit::advance('+26 minutes');
    eq(1, \KD\Meta\Jobs::sheetLag());
    eq(1, \KD\Meta\Jobs::sheetLag(), 'still one flag');
    $f = Db::one("SELECT * FROM flag WHERE kind = 'meta_down' AND dedupe_key = 'sheet_lag' AND resolved_at IS NULL");
    ok($f !== null, 'flag raised');
    ok(str_contains((string)\KD\Core\Crypto::decrypt($f['text_enc']), "1 Facebook sign-up since"), 'plain words');
    eq(0, (int)Db::val("SELECT COUNT(*) FROM outbox o JOIN `lead` l ON l.id = o.lead_id WHERE l.meta_lead_id = :m AND o.status = 'queued'", ['m' => $id]), 'a flag only: nothing is sent');
    Db::exec('UPDATE meta_lead_intake SET sheet_matched_at = :t WHERE leadgen_id = :g', ['t' => Clock::db(), 'g' => $id]);
    eq(0, \KD\Meta\Jobs::sheetLag(), 'matched: the flag resolves');
});

test('meta leads: TEST-form lead → ignored_test, no person, Settings shows the fields found; organic example.com test lead too; the dashboard sample id → sample', static function (): void {
    Kit::advance('+1 minute');
    MetaKit::setUp();
    $t = MetaKit::nextLeadId();
    MetaKit::fakeLead($t, ['full_name' => '<test lead: dummy data for full_name>', 'phone_number' => '<test lead: dummy data for phone_number>', 'email' => 'test@fb.com', 'post_code' => 'KY1 1AA'],
        ['form_id' => FakeGraph::FORM_TEST, 'ad_id' => null, 'ad_name' => null, 'is_organic' => true]);
    status(200, MetaKit::post(MetaKit::leadgenBody([$t], FakeGraph::FORM_TEST)));
    $o = MetaKit::nextLeadId();
    MetaKit::fakeLead($o, [], json_decode(MetaKit::fixture('lead_organic_test.json', ['LEAD_ID' => $o]), true));
    status(200, MetaKit::post(MetaKit::leadgenBody([$o])));
    $s = '444444444444';
    status(200, MetaKit::post(MetaKit::leadgenBody([$s])));
    MetaKit::minute();
    eq(['ignored_test', 'ignored_test', 'sample'], [MetaKit::intake($t)['status'], MetaKit::intake($o)['status'], MetaKit::intake($s)['status']]);
    eq([null, null, null], [MetaKit::leadByMeta($t), MetaKit::leadByMeta($o), MetaKit::leadByMeta($s)], 'no person');
    eq(0, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'meta_down' AND resolved_at IS NULL"), 'no flag for a sample or a test');
    $st = Kit::staff('owner')->get('/api/meta/status')->json();
    eq(['name', 'phone', 'email', 'postcode'], $st['leads']['last_test']['fields'] ?? null);
});

test('meta leads: an Ignored or unknown form waits as ignored_form with no GET; set Live, it is fetched. Instant sign-ups off → held, no GET; on → fetched', static function (): void {
    Kit::advance('+1 minute');
    MetaKit::setUp(false);
    $h = MetaKit::nextLeadId();
    MetaKit::fakeLead($h, ['full_name' => 'Callum Petrie', 'phone_number' => '+447700900240']);
    status(200, MetaKit::post(MetaKit::leadgenBody([$h])));
    $u = MetaKit::nextLeadId();
    MetaKit::fakeLead($u, ['full_name' => 'Euan Petrie', 'phone_number' => '+447700900241'], ['form_id' => FakeGraph::FORM_NEW]);
    status(200, MetaKit::post(MetaKit::leadgenBody([$u], FakeGraph::FORM_NEW)));
    MetaKit::minute();
    eq(['held', 'ignored_form'], [MetaKit::intake($h)['status'], MetaKit::intake($u)['status']]);
    eq(0, count(MetaKit::graphCalls('/' . $h)) + count(MetaKit::graphCalls('/' . $u)), 'no GET while off, none for an unknown form');
    eq(null, MetaKit::leadByMeta($h));
    MetaKit::setting('meta_leads_live', true);
    Kit::advance('+1 minute');
    MetaKit::minute();
    ok(MetaKit::leadByMeta($h) !== null, 'held → fetched once instant sign-ups are on');
    eq('ignored_form', MetaKit::intake($u)['status'], 'still waiting for the owner to choose');
    $page = \KD\Meta\Assets::page();
    \KD\Meta\Assets::upsert('lead_form', FakeGraph::FORM_NEW, ['name' => 'New form', 'mode' => 'live', 'parent_id' => (int)$page['id']]);
    eq(1, Leadgen::requeueForm(FakeGraph::FORM_NEW));
    MetaKit::minute();
    ok(MetaKit::leadByMeta($u) !== null, 'set Live → re-queued and fetched');
});

test('meta leads: the sign-up lock: a held lock keeps the webhook row queued (1-minute backoff) and gives Claude 503 busy; a 1213 retry leaves the lock free; a forced 1062 fills blanks', static function () use ($sheetRow): void {
    Kit::advance('+1 minute');
    $id = MetaKit::nextLeadId();
    MetaKit::fakeLead($id, ['full_name' => 'Morven Petrie', 'phone_number' => '+447700900242']);
    status(200, MetaKit::post(MetaKit::leadgenBody([$id])));
    $other = Harness::pdoServer();
    $other->exec('USE `' . Harness::dbName() . '`');
    eq(1, (int)$other->query("SELECT GET_LOCK(CONCAT(DATABASE(), ':kd_signup'), 0)")->fetchColumn(), 'another connection holds the sign-up lock');
    try {
        $r = Leadgen::process(MetaKit::intake($id), null, 'meta_webhook');
        eq('busy', $r);
        $in = MetaKit::intake($id);
        eq('queued', $in['status']);
        ok(Clock::fromDb($in['next_try_at']) > Clock::now(), 'retried in a minute');
        $c = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [$sheetRow($id, ['name' => 'Morven Petrie', 'phone' => '07700 900242'])]]);
        status(503, $c, 'busy');
        eq('5', $c->header('retry-after'));
    } finally {
        $other->query("SELECT RELEASE_LOCK(CONCAT(DATABASE(), ':kd_signup'))");
    }
    // A deadlock retry inside the transaction must not take the lock twice (it is taken outside Db::tx).
    $tries = 0;
    Signups::withLock(static function () use (&$tries): void {
        Db::tx(static function () use (&$tries): void {
            if (++$tries === 1) {
                $e = new PDOException('deadlock');
                $e->errorInfo = ['40001', 1213, 'Deadlock found'];
                throw $e;
            }
        });
    });
    eq(2, $tries, 'retried once');
    eq(null, Db::val("SELECT IS_USED_LOCK(CONCAT(DATABASE(), ':kd_signup'))"), 'the lock is free afterwards');
    // The 1062 race fallback: the insert hits uq_lead_meta (here: a merged record still holds the id) → fill blanks.
    $m = MetaKit::nextLeadId();
    $x = Kit::lead(['meta_lead_id' => $m, 'name' => 'Roddy Petrie']);
    Db::exec('UPDATE `lead` SET merged_into_id = id WHERE id = :id', ['id' => (int)$x['id']]);
    $n = Signups::normalise($sheetRow($m, ['name' => 'Roddy Petrie', 'phone' => '07700 900243', 'email' => 'rory.dow@example.test']), 'lead');
    $res = Signups::withLock(static fn() => Db::tx(static fn() => Signups::upsertOne($n, false)));
    ok(in_array($res['result'], ['updated', 'unchanged'], true), 'filled, not an error: ' . $res['result']);
    eq(1, (int)Db::val('SELECT COUNT(*) FROM `lead` WHERE meta_lead_id = :m', ['m' => $m]));
    try {
        Signups::withLock(static fn() => Signups::withLock(static fn() => null));
        ok(true);
    } catch (SignupBusy) {
        ok(true, 'nested use is refused by MySQL lock semantics, never a deadlock');
    }
    eq(null, Db::val("SELECT IS_USED_LOCK(CONCAT(DATABASE(), ':kd_signup'))"));
});

test('meta leads: two upserts at once (the minute cron and Claude) for the same lead make one person', static function () use ($sheetRow): void {
    Kit::advance('+1 minute');
    $id = MetaKit::nextLeadId();
    MetaKit::fakeLead($id, ['full_name' => 'Euan Tulloch', 'phone_number' => '+447700900244', 'email' => 'ewan.race@example.test']);
    status(200, MetaKit::post(MetaKit::leadgenBody([$id])));
    $cmd = 'KD_CONFIG_DIR=' . escapeshellarg(Harness::$configDir) . ' KD_STORAGE_DIR=' . escapeshellarg(Harness::$storageDir)
        . ' KD_TEST_NOW=' . escapeshellarg(Harness::nowIso()) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(Harness::$apiDir . '/app/cron.php') . ' meta';
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $c = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [$sheetRow($id, ['name' => 'Euan Tulloch', 'phone' => '07700 900244', 'email' => 'ewan.race@example.test'])]]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($proc);
    ok(in_array($c->status, [200, 503], true), (string)$c);
    MetaKit::minute();
    if ($c->status === 503) {
        Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [$sheetRow($id, ['name' => 'Euan Tulloch', 'phone' => '07700 900244', 'email' => 'ewan.race@example.test'])]]);
    }
    eq(1, (int)Db::val('SELECT COUNT(*) FROM `lead` WHERE meta_lead_id = :m', ['m' => $id]), 'one person');
    eq(1, (int)Db::val("SELECT COUNT(*) FROM `lead` WHERE phone_hmac = :h", ['h' => \KD\Core\Crypto::blindIndex('phone', '+447700900244')]), 'and only one with that mobile');
});

test('meta leads: erased stays erased: the webhook, the poll and Claude\'s upsert answer erased and nobody is recreated', static function () use ($sheetRow): void {
    Kit::advance('+1 minute');
    $id = MetaKit::nextLeadId();
    MetaKit::fakeLead($id, ['full_name' => 'Kirstin Tulloch', 'phone_number' => '+447700900245', 'email' => 'kirsty.erase@example.test']);
    status(200, MetaKit::post(MetaKit::leadgenBody([$id])));
    MetaKit::minute();
    $l = MetaKit::leadByMeta($id);
    // The week-3 erase flow: the lead is erased (its Meta lead id kept for suppression) and Erasure::forLead runs.
    Db::exec('UPDATE `lead` SET erased_at = :t, name_enc = NULL, first_name_enc = NULL, name_hmac = NULL, phone_enc = NULL, phone_hmac = NULL, email_enc = NULL, email_hmac = NULL WHERE id = :id', ['t' => Clock::db(), 'id' => (int)$l['id']]);
    $done = Erasure::forLead(MetaKit::leadByMeta($id));
    eq(1, $done['intake']);
    eq('erased', MetaKit::intake($id)['status']);
    status(200, MetaKit::post(MetaKit::leadgenBody([$id]))); // a webhook retry for her
    eq('erased', MetaKit::intake($id)['status'], 'left alone');
    \KD\Meta\JobState::set('poll', ['next_at' => null]);
    MetaKit::minute();
    eq('erased', MetaKit::intake($id)['status'], 'the poll leaves her alone');
    $r = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [$sheetRow($id, ['name' => 'Kirstin Tulloch', 'phone' => '07700 900245', 'email' => 'kirsty.erase@example.test'])]]);
    eq('erased', $r->json()['results'][0]['result']);
    eq(0, (int)Db::val('SELECT COUNT(*) FROM `lead` WHERE erased_at IS NULL AND (meta_lead_id = :m OR phone_hmac = :h)', ['m' => $id, 'h' => \KD\Core\Crypto::blindIndex('phone', '+447700900245')]), 'nobody recreated');
});

test('meta leads: the 5-minute poll catches what the webhook missed: overlap of 900 s, cursor paging (never paging.next), and 80005 backs off', static function (): void {
    Kit::advance('+1 minute');
    MetaKit::setUp();
    $ids = [MetaKit::nextLeadId(), MetaKit::nextLeadId(), MetaKit::nextLeadId()];
    $p1 = json_decode(MetaKit::fixture('form_leads_page1.json', ['L1' => $ids[0], 'L2' => $ids[1]]), true)['data'];
    $p2 = json_decode(MetaKit::fixture('form_leads_page2.json', ['L3' => $ids[2]]), true)['data'];
    foreach (array_merge($p1, $p2) as $lead) {
        MetaKit::fakeLead($lead['id'], [], $lead);
    }
    FakeGraph::update(static function (array $s): array {
        $s['page_size'] = 2;
        return $s;
    });
    \KD\Meta\JobState::set('poll', ['next_at' => null]);
    $rep = MetaKit::minute();
    eq(3, $rep['poll_new'] ?? null, json_encode($rep));
    foreach ($ids as $i) {
        ok(MetaKit::leadByMeta($i) !== null, 'a person per poll-found lead');
        eq('poll', MetaKit::intake($i)['via']);
    }
    eq('instagram', MetaKit::leadByMeta($ids[2])['source'], 'platform ig → Instagram');
    $calls = MetaKit::graphCalls('/leads');
    eq(2, count($calls), 'two pages');
    ok(in_array('after', $calls[1]['query_keys'], true) && in_array('filtering', $calls[0]['query_keys'], true), 'page 2 rebuilt from the cursor');
    eq(0, count(MetaKit::graphCalls('NEVER_FOLLOW')), 'paging.next is never requested');
    eq(0, count(MetaKit::graphCalls('/' . $ids[0])), 'no second GET for a lead the poll already has');
    // Again within the overlap: nothing new.
    Kit::advance('+6 minutes');
    $rep = MetaKit::minute();
    eq(0, $rep['poll_new'] ?? null);
    eq(1, (int)Db::val('SELECT COUNT(*) FROM `lead` WHERE meta_lead_id = :m', ['m' => $ids[0]]));
    $st = Kit::staff('owner')->get('/api/meta/status')->json();
    eq(3, $st['leads']['caught_by_poll_24h']);
    $leads = array_values(array_filter($st['areas'], static fn($a) => $a['key'] === 'leads'))[0];
    eq('warn', $leads['light'], 'the 5-minute check caught sign-ups the instant link missed');
    // Rate limit: 80005 → skip, try again later.
    FakeGraph::update(static function (array $s): array {
        $s['fail']['GET /{id}/leads'] = ['code' => 80005];
        return $s;
    });
    Kit::advance('+6 minutes');
    $rep = MetaKit::minute();
    eq('throttled', $rep['poll_skipped'] ?? null);
    ok(\KD\Meta\JobState::get('poll')['next_at'] > Clock::now()->modify('+10 minutes'), 'backed off');
    FakeGraph::update(static function (array $s): array {
        $s['fail'] = [];
        $s['usage_pct'] = 80;
        return $s;
    });
    \KD\Meta\JobState::set('poll', ['next_at' => null]);
    $rep = MetaKit::minute();
    eq('throttled', $rep['poll_skipped'] ?? null, 'X-Business-Use-Case-Usage at 80%: skip until access is regained');
});

test('meta leads: Graph 190 → meta_down and the sign-up waits for a retry; no name → map:no_name and a flag; custom keys and a missing ad name map; H18 keeps the sheet alert: held back 20 minutes; the Practice Patient is never matched', static function (): void {
    Kit::advance('+1 minute');
    MetaKit::setUp();
    $id = MetaKit::nextLeadId();
    MetaKit::fakeLead($id, ['full_name' => 'Morven Carnegie', 'phone_number' => '+447700900250']);
    status(200, MetaKit::post(MetaKit::leadgenBody([$id])));
    FakeGraph::update(static function (array $s): array {
        foreach ($s['tokens'] as $t => $info) {
            if ($info['type'] === 'PAGE') {
                $s['tokens'][$t]['valid'] = false;
            }
        }
        return $s;
    });
    \KD\Meta\JobState::set('health', ['next_at' => Clock::now()->modify('+1 hour')]);
    MetaKit::minute();
    $in = MetaKit::intake($id);
    eq(['failed', 'graph:190/463'], [$in['status'], $in['last_error']]);
    ok(Db::val("SELECT id FROM flag WHERE kind = 'meta_down' AND dedupe_key = 'token' AND resolved_at IS NULL") !== null, 'meta_down (token)');
    \KD\Meta\Health::derivePageToken(FakeGraph::PAGE_ID);
    Kit::advance('+2 minutes');
    MetaKit::minute();
    eq('upserted', MetaKit::intake($id)['status'], 'kept and retried once the token works');
    // No usable name.
    $nn = MetaKit::nextLeadId();
    MetaKit::fakeLead($nn, ['phone_number' => '+447700900251']);
    status(200, MetaKit::post(MetaKit::leadgenBody([$nn])));
    MetaKit::minute();
    eq(['failed', 'map:no_name'], [MetaKit::intake($nn)['status'], MetaKit::intake($nn)['last_error']]);
    ok(Db::val("SELECT id FROM flag WHERE kind = 'meta_down' AND dedupe_key = 'map'") !== null);
    // Custom question keys and no ad name.
    $ck = MetaKit::nextLeadId();
    MetaKit::fakeLead($ck, [], json_decode(MetaKit::fixture('lead_custom_keys.json', ['LEAD_ID' => $ck]), true));
    $na = MetaKit::nextLeadId();
    MetaKit::fakeLead($na, [], json_decode(MetaKit::fixture('lead_no_ad_name.json', ['LEAD_ID' => $na]), true));
    status(200, MetaKit::post(MetaKit::leadgenBody([$ck, $na])));
    MetaKit::minute();
    $l = MetaKit::leadByMeta($ck);
    eq(['Euan Mathieson', '+447700900213', 'KY1 3AA', 'not_sure'], [$l['name'], \KD\Domain\Leads::phone($l), $l['postcode'], $l['form_registered_elsewhere']]);
    $l = MetaKit::leadByMeta($na);
    eq(['120200000000004', null], [$l['ad_id'], $l['ad_name']], 'only the ad id when the name is missing');
    // H18(b): the sheet still texts staff "call now" → Lead Desk holds her back 20 minutes.
    MetaKit::setting('meta_sheet_alerts', true);
    $al = MetaKit::nextLeadId();
    MetaKit::fakeLead($al, ['full_name' => 'Islay Imrie', 'phone_number' => '+447700900252']);
    status(200, MetaKit::post(MetaKit::leadgenBody([$al])));
    MetaKit::minute();
    $l = MetaKit::leadByMeta($al);
    eq([Clock::db(Clock::fromDb(MetaKit::intake($al)['upserted_at'])->modify('+20 minutes')), 'The sheet has alerted a team member'], [$l['next_step_at'], KD\Domain\FreeText::get($l, 'next_step_note')]);
    MetaKit::setting('meta_sheet_alerts', false);
    // The Practice Patient's number never matches a sign-up.
    $pp = Db::one('SELECT * FROM `lead` WHERE is_practice = 1');
    $ppPhone = \KD\Domain\Leads::phone($pp);
    $pl = MetaKit::nextLeadId();
    MetaKit::fakeLead($pl, ['full_name' => 'Callum Carnegie', 'phone_number' => (string)$ppPhone]);
    status(200, MetaKit::post(MetaKit::leadgenBody([$pl])));
    MetaKit::minute();
    $l = MetaKit::leadByMeta($pl);
    ok($l !== null && (int)$l['is_practice'] === 0 && (int)$l['id'] !== (int)$pp['id'], 'a new person, not the Practice Patient');
});

test('meta leads: one odd sign-up can\'t block the rest: it fails and backs off while the next one comes in; a 90-letter first name is cut to fit; a failing Meta step leaves the other steps running and raises one flag', static function (): void {
    Kit::advance('+1 minute');
    MetaKit::setUp();
    // A sign-up the database refuses (a CHECK constraint stands in for any unexpected error in one row).
    // (Names are encrypted, M40: the check is on the name's keyed hash.)
    Db::exec("ALTER TABLE `lead` ADD CONSTRAINT kd_test_boom CHECK (name_hmac IS NULL OR name_hmac <> X'" . bin2hex((string)\KD\Core\Crypto::nameIndex('Boom Testcase')) . "')");
    try {
        $boom = MetaKit::nextLeadId();
        MetaKit::fakeLead($boom, ['full_name' => 'Boom Testcase', 'phone_number' => '+447700900281']);
        status(200, MetaKit::post(MetaKit::leadgenBody([$boom])));
        Kit::advance('+1 minute');
        $good = MetaKit::nextLeadId();
        MetaKit::fakeLead($good, ['full_name' => 'Morven Afterboom', 'phone_number' => '+447700900282']);
        $long = MetaKit::nextLeadId();
        MetaKit::fakeLead($long, ['full_name' => str_repeat('Annabella', 10) . ' Gourlay', 'phone_number' => '+447700900283']);
        status(200, MetaKit::post(MetaKit::leadgenBody([$good, $long])));
        $rep = MetaKit::minute();
        ok(MetaKit::leadByMeta($good) !== null, 'the next sign-up still came in: ' . json_encode($rep));
        $i = MetaKit::intake($boom);
        eq(['failed', 'error:PDOException'], [$i['status'], $i['last_error']]);
        eq(Clock::db(Leadgen::backoff((int)$i['attempts'])), $i['next_try_at'], 'backs off like any failure');
        $l = MetaKit::leadByMeta($long);
        ok($l !== null, 'the long name came in');
        eq(80, mb_strlen((string)\KD\Domain\Names::person(Db::one("SELECT * FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$l['id']]))['first_name']), 'first name cut to 80');
        eq(null, Db::val("SELECT id FROM flag WHERE kind = 'meta_down' AND dedupe_key = 'job_error' AND resolved_at IS NULL"), 'a row failure is not a job failure');
    } finally {
        Db::exec('ALTER TABLE `lead` DROP CONSTRAINT kd_test_boom');
    }
    Kit::advance('+6 minutes');
    MetaKit::minute();
    eq('upserted', MetaKit::intake($boom)['status'], 'it came in on the retry');
    // A whole step failing (here the lead-quality table is missing): the others still run, one flag, cleared after.
    $next = MetaKit::nextLeadId();
    MetaKit::fakeLead($next, ['full_name' => 'Islay Stepfail', 'phone_number' => '+447700900284']);
    status(200, MetaKit::post(MetaKit::leadgenBody([$next])));
    MetaKit::setting('meta_capi_enabled', true);
    \KD\Meta\Secrets::put('capi_token', FakeGraph::token('CAPI'), 'pasted', ['status' => 'ok'], false);
    Db::exec('RENAME TABLE meta_capi_event TO meta_capi_event_gone');
    try {
        $rep = MetaKit::minute();
    } finally {
        Db::exec('RENAME TABLE meta_capi_event_gone TO meta_capi_event');
    }
    ok(MetaKit::leadByMeta($next) !== null && isset($rep['error_capi_scan']), 'sign-ups ran, lead quality failed: ' . json_encode($rep));
    ok(Db::val("SELECT id FROM flag WHERE kind = 'meta_down' AND dedupe_key = 'job_error' AND resolved_at IS NULL") !== null, 'one job_error flag');
    Kit::advance('+1 minute');
    MetaKit::minute();
    eq(null, Db::val("SELECT id FROM flag WHERE kind = 'meta_down' AND dedupe_key = 'job_error' AND resolved_at IS NULL"), 'cleared after a clean minute');
    MetaKit::setting('meta_capi_enabled', false);
});

test('meta leads: erased by any path, with a second Facebook lead id only in lead_key: the minute sweep marks both erased and Claude\'s row with either answers erased', static function (): void {
    Kit::advance('+1 minute');
    MetaKit::setUp();
    $a = MetaKit::nextLeadId();
    $b = MetaKit::nextLeadId();
    $l = Kit::lead(['meta_lead_id' => $a, 'name' => 'Ailsa Erasetest', 'ad_id' => '120200000000001']);
    Db::insert('lead_key', ['kind' => 'meta_lead_id', 'key_value' => $b, 'lead_id' => (int)$l['id'], 'created_at' => Clock::db()]);
    Db::exec('UPDATE `lead` SET erased_at = :t, name_enc = NULL, first_name_enc = NULL, name_hmac = NULL WHERE id = :id', ['t' => Clock::db(), 'id' => (int)$l['id']]);
    ok(Signups::erasedMetaLead($b), 'her second id counts as erased straight away');
    Kit::advance('+1 minute');
    $rep = MetaKit::minute();
    ok(($rep['erased'] ?? 0) >= 1, 'the sweep handled her (and any older tombstone whose ids had no erased row)');
    eq(['erased', 'erased'], [MetaKit::intake($a)['status'] ?? null, MetaKit::intake($b)['status'] ?? null]);
    Kit::advance('+1 minute');
    eq(0, MetaKit::minute()['erased'] ?? null, 'and only once');
    foreach ([$a, $b] as $i => $mid) {
        $r = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => "sheet:erase-$i", 'meta_lead_id' => $mid, 'signed_up_at' => Harness::nowIso(), 'source' => 'facebook', 'ad_id' => '120200000000001',
            'name' => 'Ailsa Erasetest', 'phone' => '07700 90018' . $i, 'consent' => ['source' => 'meta_form', 'at' => Harness::nowIso()]]]]);
        eq('erased', $r->json()['results'][0]['result'] ?? null, 'erased stays erased');
    }
});
