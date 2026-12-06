<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/DomainKit.php';

use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Domain\Outbox;
use KD\Domain\Settings;
use KDTest\Harness;
use KDTest\Kit;

/**
 * Claude's side (CONTRACT §12) over HTTP with the Bearer token, on Monday 16 Nov
 * before 12:00 (the import scope expires then): the Sunday import, upsert (R1, R2,
 * R18), outbox claim with its re-checks, complete (R4) and fail, the one-text rule,
 * Dentally results, replies, Stop, the change feed and ad metrics.
 */

$lead = static fn(string $pub) => Db::one('SELECT * FROM `lead` WHERE public_id = :p', ['p' => $pub]);
$items = static fn(KDTest\Resp $r, string $leadPub) => array_values(array_filter($r->json()['items'] ?? [], static fn($i) => $i['lead_id'] === $leadPub));

test('sync: the Sunday import (dry run, real, re-run). She already got the opener: no first contact is queued again', static function () use ($lead): void {
    Kit::ensureStaff();
    Kit::at('2026-11-16T08:30:00Z');
    $owner = Harness::$facts['owner']['email'];
    $rows = [
        ['ref' => 'proto-1', 'name' => 'Test Isla Wishart', 'phone' => '07700 900601', 'email' => 'isla@example.test', 'postcode' => 'ky1 3aa',
            'source' => 'facebook', 'ad_name' => 'Ad A', 'signed_up_at' => '2026-11-13T08:12:00Z', 'form_who_for' => 'family', 'form_people' => 3,
            'stage' => 'Waiting for reply', 'follow_up' => ['at' => '2026-11-16T09:30:00Z', 'has_time' => true], 'owner_email' => $owner,
            'sheet_rows' => [40, 41], 'meta_lead_ids' => ['930000000000401'],
            'attempts' => 1, 'tags' => ['Asked about private'], 'background' => 'Earlier note from the prototype (synthetic).',
            'first_email_sent_at' => '2026-11-13T08:13:00Z', 'text_sent_at' => '2026-11-13T09:13:00Z',
            'consent' => ['source' => 'meta_form', 'at' => '2026-11-13T08:12:00Z'],
            'persons' => [
                ['role' => 'main', 'first_name' => 'Isla', 'last_name' => 'Wishart', 'dob' => '1985-03-02', 'address_line1' => '7 Example Wynd', 'postcode' => 'KY1 3AA', 'dentally_patient_id' => '51234'],
                ['role' => 'member', 'first_name' => 'Rory', 'last_name' => 'Wishart', 'dob' => '2016-06-01', 'pending' => true],
            ],
            'activity' => [
                ['at' => '2026-11-13T08:13:00Z', 'actor' => 'claude', 'kind' => 'email'],
                ['at' => '2026-11-14T15:10:00Z', 'actor' => "user:$owner", 'kind' => 'call_out', 'outcome' => 'no_answer'],
            ]],
        ['ref' => 'proto-2', 'name' => 'Test Ewan Keddie', 'phone' => '01632 960602', 'source' => 'website', 'signed_up_at' => '2026-11-14T10:00:00Z',
            'stage' => 'To call', 'first_email_sent_at' => '2026-11-14T10:01:00Z', 'consent' => ['source' => 'website_form', 'at' => '2026-11-14T10:00:00Z'],
            'persons' => [['role' => 'main', 'first_name' => 'Ewan', 'last_name' => 'Keddie']]],
        ['ref' => 'proto-3', 'name' => 'Test Fiona Lumsden', 'phone' => '07700 900603', 'source' => 'leaflet', 'signed_up_at' => '2026-11-12T12:00:00Z',
            'stage' => 'On the list', 'first_email_sent_at' => '2026-11-12T12:01:00Z', 'text_sent_at' => '2026-11-12T12:00:00Z',
            'consent' => ['source' => 'import', 'at' => '2026-11-12T12:00:00Z'], 'tags' => ['Phone not working: use email'],
            'persons' => [['role' => 'main', 'first_name' => 'Fiona', 'last_name' => 'Lumsden', 'dob' => '1990-02-31', 'address_line1' => '3 Example Row', 'postcode' => 'KY1 4BB', 'dentally_patient_id' => '51300']]],
    ];
    $dry = Kit::claude('POST', '/api/v1/import', ['leads' => $rows, 'dry_run' => true]);
    status(200, $dry);
    eq(['created', 'created', 'created'], array_column($dry->json()['results'], 'result'), 'dry run reports');
    eq(0, (int)Db::val("SELECT COUNT(*) FROM `lead` WHERE import_ref LIKE 'proto-%'"), 'dry run wrote nothing');

    $r = Kit::claude('POST', '/api/v1/import', ['leads' => $rows]);
    status(200, $r);
    $res = $r->json()['results'];
    eq(['created', 'created', 'created'], array_column($res, 'result'));
    ok(in_array('dob_invalid:persons.0', $res[2]['warnings'], true), 'an impossible DOB is dropped with a warning, never guessed');
    Harness::$facts['isla'] = $res[0]['id'];
    Harness::$facts['ewan'] = $res[1]['id'];
    Harness::$facts['rory'] = $res[0]['persons'][1];

    $again = Kit::claude('POST', '/api/v1/import', ['leads' => $rows]);
    eq(['skipped', 'skipped', 'skipped'], array_column($again->json()['results'], 'result'), 're-run is a no-op');

    // No first contact queued again; the one-text slot is taken for every imported person.
    $ids = array_map('intval', array_column(Db::all("SELECT id FROM `lead` WHERE import_ref LIKE 'proto-%'"), 'id'));
    $in = implode(',', $ids);
    eq(0, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE action = 'send_email' AND lead_id IN ($in)"), 'no C1');
    eq(['done', 'cancelled', 'done'], array_column(Db::all("SELECT o.status FROM outbox o JOIN `lead` l ON l.id = o.lead_id WHERE o.action = 'send_text' AND o.lead_id IN ($in) ORDER BY l.import_ref"), 'status'));
    $isla = $lead($res[0]['id']);
    eq(null, Outbox::enqueue($isla, 'send_text', ['template_key' => 'T1']), 'the database refuses any later text');
    eq('2026-11-13 09:13:00.000', $isla['text_sent_at']);
    // follow_up with a time → a call-back for anyone on shift (the rota isn't in yet on Sunday).
    eq('callback', $isla['stage']);
    eq('callback', $isla['next_step_type']);
    eq(null, $isla['next_step_user_id'], 'an imported call-back is for anyone on shift, not given to Hamza');
    // Every sheet row and Facebook lead id folded into her is kept, so Monday's upsert matches on them.
    eq([40, '930000000000401'], [(int)$isla['sheet_row'], $isla['meta_lead_id']]);
    eq(3, (int)Db::val('SELECT COUNT(*) FROM lead_key WHERE lead_id = :l', ['l' => (int)$isla['id']]));
    eq(Kit::ownerId(), (int)$isla['owner_user_id']);
    // Persons: in Dentally, and pending with a push queued.
    $ps = Db::all('SELECT public_id, dentally_status, dentally_patient_id FROM person WHERE lead_id = :l ORDER BY id', ['l' => (int)$isla['id']]);
    eq(['in_dentally', 'pending'], array_column($ps, 'dentally_status'));
    eq(1, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE action = 'push_dentally' AND lead_id = :l AND status = 'queued'", ['l' => (int)$isla['id']]));
    $fiona = $lead($res[2]['id']);
    eq('wrong', $fiona['phone_status'], '"Phone not working: use email" → wrong number');
    eq('complete', $fiona['stage']);
    // Every row is audited as Claude (import), with personal values kept out of the JSON.
    $a = Db::all("SELECT seq, actor_type, reason, after_json FROM audit WHERE action = 'import_lead' ORDER BY seq");
    eq(3, count($a));
    eq('claude', $a[0]['actor_type']);
    eq('Claude (import)', \KD\Core\Audit::reasonOf((int)$a[0]['seq']));
    eq(null, $a[0]['reason'], 'the reason is never a plain column (B1)');
    ok(!str_contains((string)$a[0]['after_json'], 'Wishart') && !str_contains((string)$a[0]['after_json'], '900601'), 'no personal values in audit JSON');

    // The person page: one-text meter "used", Claude badge on imported history, tags, background.
    $amy = Kit::staff('amy');
    $d = $amy->get('/api/leads/' . $res[0]['id']);
    status(200, $d);
    $j = $d->json();
    eq('used', $j['lead']['claude']['text_state']);
    eq([], $j['lead']['claude']['will'] === [] ? [] : array_column(array_filter($j['lead']['claude']['will'], static fn($w) => in_array($w['action'], ['send_email', 'send_text'], true)), 'action'), 'Claude will send nothing');
    eq(['asked_private'], array_column($j['lead']['tags'], 'key'));
    eq('Earlier note from the prototype (synthetic).', $j['lead']['background_notes']);
    ok(count(array_filter($j['history'], static fn($h) => $h['claude'])) >= 1, 'imported Claude rows carry the badge');
    eq('••/••/1985', $j['persons'][0]['dob_masked'], 'DOB masked on the page');
    ok(!str_contains($d->body, '1985-03-02'), 'no DOB in the person page payload');
});

test('sync: she already got the opener: a second sign-up for the same person gets no second opener or text', static function () use ($lead, $items): void {
    Kit::at('2026-11-16T08:40:00Z');
    $imp = Kit::claude('POST', '/api/v1/import', ['leads' => [[
        'ref' => 'proto-opener', 'name' => 'Test Opener Already', 'phone' => '07700 900456', 'email' => 'opener@example.test', 'postcode' => 'KY1 2AB',
        'source' => 'facebook', 'signed_up_at' => '2026-11-12T10:00:00Z', 'stage' => 'Waiting for reply', 'sheet_rows' => [60],
        'first_email_sent_at' => '2026-11-12T10:00:30Z', 'text_sent_at' => '2026-11-12T10:00:20Z',
        'consent' => ['source' => 'meta_form', 'at' => '2026-11-12T10:00:00Z'], 'persons' => [['role' => 'main', 'first_name' => 'Opener', 'last_name' => 'Already']],
    ]]]);
    status(200, $imp);
    $orig = $imp->json()['results'][0]['id'];
    $base = ['signed_up_at' => '2026-11-12T10:00:00Z', 'source' => 'facebook', 'name' => 'Test Opener Already', 'phone' => '07700 900456',
        'email' => 'opener@example.test', 'consent' => ['source' => 'meta_form', 'at' => '2026-11-12T10:00:00Z']];
    // Her own sheet row: matched on the stable key, blanks filled, nothing new.
    $r1 = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'row-60', 'sheet_row' => 60] + $base]])->json()['results'][0];
    eq([$orig, 'unchanged'], [$r1['id'], $r1['result']]);
    // A second sign-up on sheet row 97 with the same mobile: a separate lead for Hamza to check …
    $r2 = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'row-97', 'sheet_row' => 97, 'signed_up_at' => '2026-11-16T08:39:00Z',
        'consent' => ['source' => 'meta_form', 'at' => '2026-11-16T08:39:00Z']] + $base]])->json()['results'][0];
    eq('duplicate_suspected', $r2['result']);
    $dup = $lead($r2['id']);
    // … with no C1 and no text: one opener and one text per person, not per lead.
    eq([['send_text', 'cancelled']], array_map(static fn($o) => [$o['action'], $o['status']], Db::all('SELECT action, status FROM outbox WHERE lead_id = :l', ['l' => (int)$dup['id']])));
    // Claude says the form's email did not go this time: still no C1, because she had the opener before.
    $r3 = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'row-98', 'sheet_row' => 98, 'first_email_sent_at' => null, 'text_sent_at' => null,
        'email' => 'opener.second@example.test'] + $base]])->json()['results'][0];
    eq(0, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND action = 'send_email'", ['l' => (int)$lead($r3['id'])['id']]), 'same mobile had the opener');
    // A text row left over from before this rule (synthetic) is cancelled at claim: the number already had its text.
    Db::exec("UPDATE outbox SET status = 'queued', cancel_reason = NULL WHERE lead_id = :l AND action = 'send_text'", ['l' => (int)$dup['id']]);
    $c = Kit::claude('POST', '/api/v1/outbox/claim', ['limit' => 100, 'actions' => ['send_email', 'send_text']]);
    status(200, $c);
    eq([], array_merge($items($c, $orig), $items($c, $r2['id']), $items($c, $r3['id'])), 'nothing for her to send: no C1, no send_text');
    $why = array_column($c->json()['cancelled'], 'cancel_reason', 'action');
    eq('text_already_used', $why['send_text'] ?? null, 'the claim-time re-check is per mobile');
    // A Stop on the first sign-up carries over to a new sign-up with the same mobile, so nobody rings her.
    Kit::set($lead($orig), ['stop_all' => 1, 'stop_how' => 'phone', 'stop_at' => Clock::db()]);
    $r4 = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'row-99', 'sheet_row' => 99, 'email' => null] + $base]])->json()['results'][0];
    eq('duplicate_suspected', $r4['result']);
    $s = $lead($r4['id']);
    eq([1, 'none'], [(int)$s['stop_all'], $s['next_step_type']], 'Stop carried over (L1)');
    eq([], array_values(array_filter(Kit::staff('amy')->get('/api/queue')->json()['rows'], static fn($x) => in_array($x['lead']['id'], [$orig, $r4['id']], true))), 'not in Ring next');
    // A second sheet row folded into Isla on Sunday matches her, rather than making a second lead.
    $isla = Harness::$facts['isla'];
    $r5 = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'row-41', 'sheet_row' => 41, 'signed_up_at' => '2026-11-13T08:12:00Z', 'source' => 'facebook',
        'name' => 'Test Isla Wishart', 'phone' => '07700 900601', 'consent' => ['source' => 'meta_form', 'at' => '2026-11-13T08:12:00Z']]]])->json()['results'][0];
    eq($isla, $r5['id']);
    ok(in_array($r5['result'], ['unchanged', 'updated'], true), $r5['result']);
});

test('sync: a form sign-up in staffed hours already got the opener from the form: no C1, no text, rung first (R1, R2, T2)', static function () use ($lead): void {
    Kit::at('2026-11-16T10:00:00Z');
    $u = ['ref' => 's-1', 'meta_lead_id' => '930000000001001', 'signed_up_at' => '2026-11-16T09:58:00Z', 'source' => 'facebook', 'ad_name' => 'Ad B',
        'name' => 'Test Calum Rennie', 'phone' => '07700 900611', 'email' => 'calum@example.test', 'postcode' => 'KY2 5AA',
        'form_people' => 1, 'form_who_for' => 'adult', 'consent' => ['source' => 'meta_form', 'at' => '2026-11-16T09:58:00Z']];
    $r = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [$u]]);
    status(200, $r);
    eq('created', $r->json()['results'][0]['result']);
    $id = $r->json()['results'][0]['id'];
    Harness::$facts['calum'] = $id;
    $l = $lead($id);
    eq('new', $l['stage']);
    eq('2026-11-16 11:00:00.000', $l['fresh_until'], 'R2: fresh for 60 minutes');
    eq(null, $l['text_hold_until'], 'no text to hold');
    eq(['ring', '2026-11-16 10:00:00.000'], [$l['next_step_type'], $l['next_step_at']]);
    eq('2026-11-16 09:58:00.000', $l['first_email_sent_at'], "the form's confirmation email");
    $ob = Db::all('SELECT action, status, cancel_reason FROM outbox WHERE lead_id = :l ORDER BY id', ['l' => (int)$l['id']]);
    eq([['send_text', 'cancelled', 'opener_sent_by_sheet']], array_map('array_values', $ob), 'the one-text slot is taken; nothing to send');
    // Ring next: a fresh sign-up sits in T2.
    $q = Kit::staff('amy')->get('/api/queue')->json();
    $mine = array_values(array_filter($q['rows'], static fn($x) => $x['lead']['id'] === $id));
    eq('T2', $mine[0]['why_now']['tier'] ?? null, 'T2');
    eq('Signed up 2 min ago', $mine[0]['why_now']['text']);
    $page = Kit::staff('amy')->get('/api/leads/' . $id)->json();
    eq(['used', 'Text: sent by the sign-up form', []], [$page['lead']['claude']['text_state'], $page['lead']['claude']['text_label'], $page['lead']['claude']['will']]);
    // The same row again: unchanged. A changed postcode: kept, and a details_differ flag.
    eq('unchanged', Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [$u]])->json()['results'][0]['result']);
    $r2 = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['postcode' => 'KY2 6BB'] + $u]])->json()['results'][0];
    eq('unchanged', $r2['result']);
    eq(['details_differ'], $r2['flags']);
    eq('KY2 5AA', $lead($id)['postcode'], 'never overwritten silently');
    // Same mobile, another Meta lead id: a separate sign-up, flagged as a possible duplicate (R18), nothing queued.
    $r3 = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 's-1b', 'meta_lead_id' => '930000000001002', 'email' => null] + $u]])->json()['results'][0];
    eq('duplicate_suspected', $r3['result']);
    eq(['duplicate'], $r3['flags']);
    eq(1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'duplicate' AND resolved_at IS NULL AND lead_id = :l", ['l' => (int)$lead($r3['id'])['id']]));
    eq(0, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND status = 'queued'", ['l' => (int)$lead($r3['id'])['id']]));
    // The sheet says the form's email did not go, and when its text went: C1 is queued, the text slot is "done".
    $m = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 's-3', 'meta_lead_id' => '930000000001003', 'signed_up_at' => '2026-11-16T09:59:00Z', 'source' => 'website',
        'name' => 'Test Morag Baird', 'phone' => '07700 900412', 'email' => 'morag.sync@example.test', 'first_email_sent_at' => null, 'text_sent_at' => '2026-11-16T09:59:20Z',
        'consent' => ['source' => 'website_form', 'at' => '2026-11-16T09:59:00Z']]]])->json()['results'][0];
    Harness::$facts['morag'] = $m['id'];
    $ml = $lead($m['id']);
    eq('2026-11-16 09:59:20.000', $ml['text_sent_at']);
    eq([['send_text', 'done', null], ['send_email', 'queued', 'C1']], array_map(static fn($o) => [$o['action'], $o['status'], $o['action'] === 'send_email' ? $o['template_key'] : null],
        Db::all('SELECT action, status, template_key FROM outbox WHERE lead_id = :l ORDER BY id', ['l' => (int)$ml['id']])));
    // Bad input is a 400 with fields; nothing is half-written.
    status(400, Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'x']]]), 'validation_failed');
    status(400, Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['first_email_sent_at' => 'yesterday'] + $u]]), 'validation_failed');
});

test('sync: claim, complete (R4); nothing can queue a text and the one-text slot can never be completed', static function () use ($lead, $items): void {
    $id = Harness::$facts['morag'];
    Kit::at('2026-11-16T10:05:00Z');
    $c = Kit::claude('POST', '/api/v1/outbox/claim', ['limit' => 50, 'actions' => ['send_email', 'send_text']]);
    status(200, $c);
    $mine = $items($c, $id);
    eq(['send_email'], array_column($mine, 'action'));
    eq([], $items($c, Harness::$facts['calum']), 'nothing for a sign-up the form already welcomed');
    $p = $mine[0]['payload'];
    eq('morag.sync@example.test', $p['to']);
    eq('info@kirkcaldydental.co.uk', $p['from']);
    eq($mine[0]['idempotency_key'], $p['headers']['X-KD-Outbox']);
    ok(str_contains($p['body'], 'Hi Test,') && str_contains($p['body'], 'Just reply to this email.'), 'rendered C1, link sentence dropped until week 1');
    // The slot is never claimable, and a slot that was never claimed can't be "completed" into a text.
    $slot = Db::one("SELECT public_id FROM outbox WHERE lead_id = :l AND action = 'send_text'", ['l' => (int)$lead(Harness::$facts['calum'])['id']]);
    status(422, Kit::claude('POST', '/api/v1/outbox/' . $slot['public_id'] . '/complete', ['result' => 'sent', 'sent_at' => '2026-11-16T10:05:00Z']), 'not_allowed_now');
    eq(null, $lead(Harness::$facts['calum'])['text_sent_at']);
    eq(null, Outbox::enqueue($lead($id), 'send_text', ['template_key' => 'T1']), 'nothing can queue a text');
    status(200, Kit::claude('POST', '/api/v1/outbox/' . $mine[0]['id'] . '/complete', ['result' => 'sent', 'sent_at' => '2026-11-16T10:05:30Z']));
    $l = $lead($id);
    eq('2026-11-16 10:05:30.000', $l['first_email_sent_at']);
    eq(null, $l['last_contact_at'], 'C1 does not start a cool-off (D9)');
    eq(['new', 'ring'], [$l['stage'], $l['next_step_type']], 'R2: rung first; R4 waits out the fresh window');

    // R4 outside staffed hours (R2 switched off here): C1 now, ring at +48 h, then Waiting for reply.
    Db::exec("UPDATE rule SET enabled = 0 WHERE rule_key = 'R2'");
    Kit::at('2026-11-16T10:10:00Z');
    $a = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 's-4', 'meta_lead_id' => '930000000001004', 'signed_up_at' => '2026-11-16T10:09:00Z', 'source' => 'website',
        'name' => 'Test Ailsa Moffat', 'phone' => '01632 960613', 'email' => 'ailsa@example.test', 'first_email_sent_at' => null,
        'consent' => ['source' => 'website_form', 'at' => '2026-11-16T10:09:00Z']]]])->json()['results'][0]['id'];
    Db::exec("UPDATE rule SET enabled = 1 WHERE rule_key = 'R2'");
    $al = $lead($a);
    eq(['ring', '2026-11-18 10:10:00.000'], [$al['next_step_type'], $al['next_step_at']], 'M10: ring after the wait');
    eq('landline', Db::val("SELECT cancel_reason FROM outbox WHERE lead_id = :l AND action = 'send_text'", ['l' => (int)$al['id']]));
    $c = Kit::claude('POST', '/api/v1/outbox/claim', ['limit' => 50, 'actions' => ['send_email', 'send_text']]);
    $mine = $items($c, $a);
    eq(['send_email'], array_column($mine, 'action'));
    status(200, Kit::claude('POST', '/api/v1/outbox/' . $mine[0]['id'] . '/complete', ['result' => 'sent', 'sent_at' => '2026-11-16T10:10:10Z']));
    $al = $lead($a);
    eq('awaiting', $al['stage'], 'R4: Waiting for reply');
    eq('2026-11-18 10:10:00.000', $al['next_step_at'], 'ring at +48 h');
    $page = Kit::staff('amy')->get('/api/leads/' . $a)->json();
    eq('Waiting for reply', KD\Domain\Views::STAGE_LABEL[$page['lead']['stage']]);
    eq('not_applicable', $page['lead']['claude']['text_state'], 'a landline never has a text');
});

test('sync: claim re-checks cancel Stop, landline, text_skip, R3 and per-person repeats; Pause and the window defer', static function () use ($lead, $items): void {
    Kit::at('2026-11-16T11:05:00Z');
    // A: C1 queued (the form's email didn't go), then Stop → cancelled at once.
    $r = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 's-2', 'meta_lead_id' => '930000000002001', 'signed_up_at' => '2026-11-16T11:04:00Z',
        'source' => 'instagram', 'name' => 'Test Shona Reid', 'phone' => '07700 900421', 'email' => 'shona@example.test', 'first_email_sent_at' => null,
        'consent' => ['source' => 'meta_form', 'at' => '2026-11-16T11:04:00Z']]]]);
    $aId = $r->json()['results'][0]['id'];
    $amy = Kit::staff('amy');
    $a = $lead($aId);
    $s = $amy->post("/api/leads/$aId/stop", ['version' => (int)$a['version'], 'channels' => ['all'], 'how' => 'phone', 'note' => 'asked us not to ring']);
    status(200, $s);
    eq(1, $s->json()['cancelled_outbox']);
    eq(['cancelled', 'cancelled'], array_column(Db::all('SELECT status FROM outbox WHERE lead_id = :l ORDER BY id', ['l' => (int)$a['id']]), 'status'));
    // Text rows queued before the 14 Nov rule (synthetic, inserted directly: nothing in the code can queue one).
    $legacy = static function (array $l): string {
        $pub = \KD\Core\Ulid::new();
        Db::insert('outbox', ['public_id' => $pub, 'lead_id' => (int)$l['id'], 'action' => 'send_text', 'template_key' => 'T1', 'idempotency_key' => 'legacy:' . $pub,
            'created_at' => Clock::db(), 'created_by' => 'system', 'not_before' => Clock::db(), 'status' => 'queued']);
        return $pub;
    };
    // B: the number turns out to be a landline. C: text_skip set. D: the household is complete (R3).
    // E: details taken on a call, family still owed. F: the same mobile already had its text on another sign-up.
    $b = Kit::lead(['stage' => 'new']);
    $tb = $legacy($b);
    Kit::set($b, ['phone_type' => 'landline']);
    $c = Kit::lead(['stage' => 'new']);
    $tc = $legacy($c);
    Kit::set($c, ['text_skip' => 1]);
    $d = Kit::lead(['stage' => 'new']);
    $td = $legacy($d);
    Db::update('person', ['dob_enc' => Crypto::field('1980-01-01'), 'address_line1_enc' => Crypto::field('1 Example Street'), 'postcode' => 'KY1 2XX'],
        "lead_id = :l AND role = 'main'", ['l' => (int)$d['id']]);
    $e = Kit::lead(['stage' => 'new', 'form_people' => 3, 'form_who_for' => 'family']);
    $te = $legacy($e);
    Db::exec("UPDATE person SET details_source = 'call' WHERE lead_id = :l AND role = 'main'", ['l' => (int)$e['id']]);
    $f1 = Kit::lead(['stage' => 'awaiting', 'text_sent_at' => Clock::db()]);
    $f = Kit::lead(['stage' => 'new']);
    Db::exec('UPDATE `lead` SET phone_hmac = :h WHERE id = :id', ['h' => $f1['phone_hmac'], 'id' => (int)$f['id']]);
    $tf = $legacy($f);
    $cl = Kit::claude('POST', '/api/v1/outbox/claim', ['limit' => 50, 'actions' => ['send_text']]);
    status(200, $cl);
    $why = array_column($cl->json()['cancelled'], 'cancel_reason', 'id');
    eq('landline', $why[$tb] ?? null, 'landline');
    eq('text_skip', $why[$tc] ?? null, 'text_skip');
    eq('text_skip', $why[$td] ?? null, 'R3: details complete before the text');
    eq(1, (int)$lead($d['public_id'])['text_skip'], 'R3 sets text_skip');
    eq('text_skip', $why[$te] ?? null, 'details already taken by the team');
    eq('text_already_used', $why[$tf] ?? null, 'one text per mobile, not per lead');
    eq([], array_values(array_filter($cl->json()['items'], static fn($i) => $i['action'] === 'send_text')), 'no text is handed to Claude');
    // Pause (P1): send_* stay queued with not_before moved on; Dentally work still flows.
    $e = Kit::lead(['email' => 'e-person@example.test']);
    Outbox::enqueue($e, 'send_email', ['template_key' => 'E1']);
    Settings::put('claude_paused', true);
    $cl = Kit::claude('POST', '/api/v1/outbox/claim', ['limit' => 50, 'actions' => ['send_email', 'push_dentally']]);
    Settings::put('claude_paused', false);
    Settings::reset();
    eq([], $items($cl, $e['public_id']), 'paused: no email');
    ok($cl->json()['deferred'] >= 1, 'deferred');
    eq('queued', Db::val("SELECT status FROM outbox WHERE lead_id = :l", ['l' => (int)$e['id']]));
    $push = array_values(array_filter($cl->json()['items'], static fn($i) => $i['action'] === 'push_dentally' && $i['person_id'] === Harness::$facts['rory']));
    eq(1, count($push), 'push_dentally still flows while paused');
    Harness::$facts['rory_push'] = $push[0];
    // The window: at 21:30 texts and emails other than C1 are deferred to 08:00; C1 is not.
    $item = Db::one("SELECT * FROM outbox WHERE lead_id = :l", ['l' => (int)$e['id']]);
    $late = new DateTimeImmutable('2026-11-16T21:30:00Z');
    $v = Outbox::recheck($item, Kit::fresh($e), $late, false, false);
    eq('2026-11-17T08:00:00.000Z', Clock::isoOf($v['defer']), 'E1 waits for 08:00');
    $v = Outbox::recheck(['template_key' => 'C1'] + $item, Kit::fresh($e), $late, false, false);
    eq(null, $v['defer'], 'the confirmation email is exempt (L2)');
    $v = Outbox::recheck(['action' => 'send_text', 'template_key' => 'T1'] + $item, Kit::fresh($e), $late, false, false);
    ok($v['defer'] !== null || $v['cancel'] !== null, 'a text never goes outside the window');
});

test('sync: Dentally round trip: pending → claimed push → in_dentally; an error raises a Dentally errors flag (R8, R9)', static function () use ($lead): void {
    Kit::at('2026-11-16T11:10:00Z');
    $push = Harness::$facts['rory_push'];
    $p = $push['payload'];
    eq('create', $p['mode']);
    eq('Rory', $p['person']['first_name']);
    eq('2016-06-01', $p['person']['dob']);
    eq('7 Example Wynd', $p['person']['address_line1'], 'a member lives with the main person');
    ok(!isset($p['person']['phone']), 'phone and email go with the main person only');
    eq(['51234'], $p['household']['dentally_patient_ids']);
    // Staff see "Going into Dentally" until Claude acks.
    $amy = Kit::staff('amy');
    $page = $amy->get('/api/leads/' . Harness::$facts['isla'])->json();
    eq(['in_dentally', 'pending'], array_map(static fn($x) => $x['dentally']['status'], $page['persons']));
    $r = Kit::claude('POST', '/api/v1/persons/' . Harness::$facts['rory'] . '/dentally', ['status' => 'in_dentally', 'patient_id' => '51235']);
    status(200, $r);
    eq('in_dentally', $r->json()['person']['dentally_status']);
    status(200, Kit::claude('POST', '/api/v1/outbox/' . $push['id'] . '/complete', ['result' => 'done', 'sent_at' => '2026-11-16T11:10:00Z']));
    $page = $amy->get('/api/leads/' . Harness::$facts['isla'])->json();
    eq(['in_dentally', 'in_dentally'], array_map(static fn($x) => $x['dentally']['status'], $page['persons']));
    eq('51235', $page['persons'][1]['dentally']['patient_id']);
    // Error → flag + list; a later success closes the flag.
    $pid = $page['persons'][0]['id'];
    $e = Kit::claude('POST', "/api/v1/persons/$pid/dentally", ['status' => 'error', 'error' => 'possible duplicate in Dentally']);
    status(200, $e);
    eq(1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'dentally_error' AND resolved_at IS NULL"));
    $lists = array_column($amy->get('/api/lists')->json()['lists'], 'count', 'key');
    eq(1, $lists['dentally-errors']);
    status(200, Kit::claude('POST', "/api/v1/persons/$pid/dentally", ['status' => 'in_dentally', 'patient_id' => '51234']));
    eq(0, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'dentally_error' AND resolved_at IS NULL"));
    // Only Claude sets these, and the Practice Patient is invisible to it.
    $practicePerson = Db::val('SELECT p.public_id FROM person p JOIN `lead` l ON l.id = p.lead_id WHERE l.is_practice = 1');
    status(404, Kit::claude('POST', "/api/v1/persons/$practicePerson/dentally", ['status' => 'in_dentally', 'patient_id' => '1']), 'not_found');
});

test('sync: replies: STOP → Stop by Claude; a question → Replies to check; the same reply twice counts once (R12)', static function () use ($lead): void {
    Kit::at('2026-11-16T11:15:00Z');
    $ewan = Harness::$facts['ewan'];
    $q = ['channel' => 'email', 'received_at' => '2026-11-16T11:00:00Z', 'text' => 'Is it NHS for kids as well?', 'reading' => 'question',
        'suggested_action' => ['kind' => 'answer', 'answer_key' => 'Q_NHS'], 'external_ref' => 'gmail-synthetic-001'];
    $r = Kit::claude('POST', "/api/v1/leads/$ewan/replies", $q);
    status(200, $r);
    eq('flagged', $r->json()['result']);
    $again = Kit::claude('POST', "/api/v1/leads/$ewan/replies", $q);
    eq($r->json()['activity_id'], $again->json()['activity_id'], 'de-duplicated by external_ref');
    eq(1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'reply_to_check' AND resolved_at IS NULL"));
    $flags = Kit::staff('amy')->get('/api/flags?kind=reply_to_check')->json()['flags'];
    eq('Is it NHS for kids as well?', $flags[0]['text']);
    eq(['open', 'WhatsApp the answer', true], [$flags[0]['actions'][0]['key'], $flags[0]['actions'][0]['label'], $flags[0]['actions'][0]['primary']]);
    // A reply asking for a call-back: one tap books Claude's suggested time, shift-aware.
    $cbr = Kit::claude('POST', "/api/v1/leads/$ewan/replies", ['channel' => 'email', 'received_at' => '2026-11-16T11:05:00Z', 'text' => 'Can you ring me after 5?',
        'reading' => 'callback', 'suggested_action' => ['kind' => 'callback', 'at' => '2026-11-16T17:15:00Z'], 'external_ref' => 'gmail-synthetic-003']);
    $f2 = array_values(array_filter(Kit::staff('amy')->get('/api/flags?kind=reply_to_check')->json()['flags'], static fn($x) => $x['id'] === $cbr->json()['flag_id']))[0];
    eq(['book_callback', 'Book call-back 17:15'], [$f2['actions'][0]['key'], $f2['actions'][0]['label']]);
    $bk = Kit::staff('amy')->post('/api/flags/' . $f2['id'] . '/resolve', ['action' => 'book_callback', 'version' => $f2['version']]);
    status(200, $bk);
    eq(['callback', 'Hamza'], [$bk->json()['lead']['next_step']['type'], $bk->json()['lead']['next_step']['assigned_to']['name']]);
    // A STOP reply sets Stop as Claude, cancels the outbox and adds a Dentally note if they're in Dentally.
    $isla = Harness::$facts['isla'];
    $s = Kit::claude('POST', "/api/v1/leads/$isla/replies", ['channel' => 'sms', 'received_at' => '2026-11-16T11:10:00Z', 'text' => 'STOP',
        'reading' => 'stop', 'external_ref' => 'sms-synthetic-002']);
    eq('handled', $s->json()['result']);
    $l = $lead($isla);
    eq(1, (int)$l['stop_all']);
    eq('sms', $l['stop_how']);
    eq('claude', $l['stop_by']);
    eq(1, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND action = 'dentally_note' AND status = 'queued'", ['l' => (int)$l['id']]));
    $page = Kit::staff('amy')->get("/api/leads/$isla")->json();
    eq(['call' => false, 'whatsapp' => false, 'email' => false], array_intersect_key($page['lead']['allowed'], ['call' => 1, 'whatsapp' => 1, 'email' => 1]));
    eq('07700 9•••••', $page['lead']['phone'], 'masked on Stop');
    ok(!isset($page['lead']['phone_e164']), 'no dialable number on Stop');
    eq('stop', $page['banners'][0]['kind']);
    eq(1, count($page['banners']), 'Stop replaces every other banner');
    // Claude's own Stop endpoint works the same way.
    $c = Kit::claude('POST', '/api/v1/leads/' . Harness::$facts['calum'] . '/stop', ['channels' => ['email'], 'how' => 'email', 'note' => 'unsubscribe']);
    status(200, $c);
    eq(true, $c->json()['lead']['stop']['email']);
    eq(false, $c->json()['lead']['stop']['call']);
});

test('sync: the change feed carries names and non-personal values only, never the Practice Patient', static function (): void {
    $since = 0;
    $all = [];
    for ($i = 0; $i < 50; $i++) {
        $r = Kit::claude('GET', "/api/v1/changes?since=$since&limit=100");
        status(200, $r);
        $j = $r->json();
        $all = array_merge($all, $j['changes']);
        if ($j['changes'] === [] || $j['next'] >= $j['head']) {
            break;
        }
        $since = $j['next'];
    }
    ok(count($all) > 10, 'feed has rows (' . count($all) . ')');
    $practice = (string)Db::val('SELECT public_id FROM `lead` WHERE is_practice = 1');
    eq([], array_values(array_filter($all, static fn($c) => $c['id'] === $practice)), 'no Practice Patient');
    $blob = json_encode($all);
    foreach (['900611', '900601', 'calum@', 'isla@', '1985-03-02', '2016-06-01', 'Wishart', 'Rennie', 'Example Wynd'] as $needle) {
        ok(!str_contains($blob, $needle), "no personal value ($needle) in the feed");
    }
    $stops = array_values(array_filter($all, static fn($c) => $c['entity'] === 'stop' && $c['op'] === 'set'));
    ok(count($stops) >= 2, 'stop/set rows');
});

test('sync: GET a lead for Dentally is decrypted and audited; the Practice Patient is 404', static function (): void {
    // Only while a Dentally job for the person is waiting (B8, V37) that was handed to Claude: Isla's waiting push was
    // queued by Claude's own import, so it does not open the read (red-team R1: the claim payload carries what that
    // job needs); one queued by staff or the system does.
    ok(Db::val("SELECT COUNT(*) FROM outbox o JOIN `lead` l ON l.id = o.lead_id WHERE l.public_id = :p AND o.action IN ('push_dentally','dentally_note') AND o.status IN ('queued','claimed')", ['p' => Harness::$facts['isla']]) > 0, 'Isla has a waiting Dentally job');
    status(403, Kit::claude('GET', '/api/v1/leads/' . Harness::$facts['isla']), 'forbidden');
    $islaJob = Kit::dentallyJob(Kit::fresh(['id' => (int)Db::val('SELECT id FROM `lead` WHERE public_id = :p', ['p' => Harness::$facts['isla']])]));
    $r = Kit::claude('GET', '/api/v1/leads/' . Harness::$facts['isla']);
    status(200, $r);
    eq('+447700900601', $r->json()['phone']);
    eq('1985-03-02', $r->json()['persons'][0]['dob']);
    eq('claude', Db::val("SELECT actor_type FROM audit WHERE action = 'view_sensitive' AND entity = 'lead' AND entity_id = :e ORDER BY seq DESC LIMIT 1", ['e' => Harness::$facts['isla']]));
    Db::exec("UPDATE outbox SET status = 'done' WHERE id = :id", ['id' => $islaJob]);
    status(404, Kit::claude('GET', '/api/v1/leads/' . Db::val('SELECT public_id FROM `lead` WHERE is_practice = 1')), 'not_found');
    $other = Kit::lead(['name' => 'Test Nojob Person']);
    $no = Kit::claude('GET', '/api/v1/leads/' . $other['public_id']);
    status(403, $no, 'forbidden');
    eq('Claude may read a person\'s details only while a Dentally update or note for them is waiting.', $no->json()['detail']);
    $job = Kit::dentallyJob($other, 'dentally_note');
    status(200, Kit::claude('GET', '/api/v1/leads/' . $other['public_id']));
    Db::exec("UPDATE outbox SET status = 'done' WHERE id = :id", ['id' => $job]);
    status(403, Kit::claude('GET', '/api/v1/leads/' . $other['public_id']), 'forbidden');
});

test('sync: three failures raise outbox_failed; ad metrics upsert per date + ad', static function (): void {
    Kit::at('2026-11-16T11:20:00Z');
    $l = Kit::lead(['email' => 'fail-test@example.test']);
    Outbox::enqueue($l, 'send_email', ['template_key' => 'E1']);
    for ($i = 1; $i <= 3; $i++) {
        Db::exec("UPDATE outbox SET not_before = :t WHERE lead_id = :l", ['t' => Clock::db(), 'l' => (int)$l['id']]);
        $c = Kit::claude('POST', '/api/v1/outbox/claim', ['limit' => 50, 'actions' => ['send_email']]);
        $mine = array_values(array_filter($c->json()['items'], static fn($x) => $x['lead_id'] === $l['public_id']));
        eq(1, count($mine), "claim $i");
        $f = Kit::claude('POST', '/api/v1/outbox/' . $mine[0]['id'] . '/fail', ['error' => 'SMTP 451 temporary', 'retryable' => true]);
        eq($i < 3 ? 'queued' : 'failed', $f->json()['status']);
        eq($i, $f->json()['attempts']);
    }
    eq(1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'outbox_failed' AND lead_id = :l", ['l' => (int)$l['id']]));
    $m = Kit::claude('POST', '/api/v1/ad-metrics', ['metrics' => [
        ['date' => '2026-11-15', 'ad_id' => 'ad-a', 'ad_name' => 'Ad A', 'spend_pence' => 4200, 'impressions' => 1000, 'clicks' => 40, 'meta_leads' => 9],
        ['date' => '2026-11-15', 'ad_id' => 'ad-b', 'ad_name' => 'Ad B', 'spend_pence' => 1300],
    ]]);
    eq(2, $m->json()['upserted']);
    Kit::claude('POST', '/api/v1/ad-metrics', ['metrics' => [['date' => '2026-11-15', 'ad_id' => 'ad-a', 'spend_pence' => 4500]]]);
    eq(5800, (int)Db::val('SELECT SUM(spend_pence) FROM ad_metric'));
});

test('sync: import refresh (refresh: true) brings already-imported leads up to date: details, family, Stop, history; queues nothing', static function () use ($lead): void {
    Kit::at('2026-11-16T11:25:00Z');
    $base = [
        ['ref' => 'proto-refresh-1', 'name' => 'Test Morven Refresh', 'phone' => '07700 900671', 'email' => 'morven@example.test', 'postcode' => 'KY1 5AA',
            'source' => 'facebook', 'signed_up_at' => '2026-11-10T09:00:00Z', 'stage' => 'Waiting for reply',
            'first_email_sent_at' => '2026-11-10T09:01:00Z', 'text_sent_at' => '2026-11-10T09:00:30Z', 'background' => 'Old note (synthetic).',
            'persons' => [
                ['role' => 'main', 'first_name' => 'Morven', 'last_name' => 'Refresh', 'postcode' => 'KY1 5AA'],
                ['role' => 'member', 'first_name' => 'Calum', 'last_name' => 'Refresh', 'dob' => '2015-04-04', 'dentally_patient_id' => '61001'],
            ],
            'activity' => [
                ['at' => '2026-11-10T09:01:00Z', 'actor' => 'claude', 'kind' => 'email'],
                ['at' => '2026-11-11T14:00:00Z', 'actor' => 'system', 'kind' => 'note', 'text' => 'Rang, no answer (synthetic).'],
            ]],
        ['ref' => 'proto-refresh-2', 'name' => 'Test Lachie Refresh', 'phone' => '07700 900672', 'source' => 'website', 'signed_up_at' => '2026-11-11T10:00:00Z',
            'stage' => 'To call', 'text_sent_at' => '2026-11-11T10:00:30Z',
            'persons' => [['role' => 'main', 'first_name' => 'Lachie', 'last_name' => 'Refresh', 'dob' => '1979-01-05', 'dentally_patient_id' => '61002']]],
    ];
    $r = Kit::claude('POST', '/api/v1/import', ['leads' => $base]);
    status(200, $r);
    eq(['created', 'created'], array_column($r->json()['results'], 'result'));
    [$m, $l] = [$lead($r->json()['results'][0]['id']), $lead($r->json()['results'][1]['id'])];
    $in = (int)$m['id'] . ',' . (int)$l['id'];

    // Without refresh, a re-run still skips.
    eq(['skipped', 'skipped'], array_column(Kit::claude('POST', '/api/v1/import', ['leads' => $base])->json()['results'], 'result'), 'non-refresh skips');
    eq([['already_imported'], ['already_imported']], array_column(Kit::claude('POST', '/api/v1/import', ['leads' => $base])->json()['results'], 'warnings'));
    status(400, Kit::claude('POST', '/api/v1/import', ['leads' => $base, 'refresh' => 'yes']), 'validation_failed');

    // The prototype since: a DOB and address for her, a new child, a call-back, a new history row, a tag; Stop on him.
    $newer = $base;
    $newer[0]['persons'][0] += ['dob' => '1988-07-09', 'address_line1' => '12 Example Brae'];
    $newer[0]['persons'][0]['postcode'] = 'KY1 5AB';
    $newer[0]['persons'][] = ['role' => 'member', 'first_name' => 'Eilidh', 'last_name' => 'Refresh', 'dob' => '2018-02-02', 'pending' => true];
    $newer[0]['follow_up'] = ['at' => '2026-11-17T10:30:00Z', 'has_time' => true];
    $newer[0]['tags'] = ['Asked about private'];
    $newer[0]['background'] = 'Newer note (synthetic).';
    $newer[0]['activity'][] = ['at' => '2026-11-14T12:00:00Z', 'actor' => 'system', 'kind' => 'note', 'text' => 'Sent the family form (synthetic).'];
    $newer[1]['tags'] = ['Stop'];

    $outboxBefore = Db::all('SELECT id, status FROM outbox ORDER BY id');
    $headBefore = \KD\Core\Audit::head();
    $actsBefore = (int)Db::val('SELECT COUNT(*) FROM activity WHERE lead_id = :l', ['l' => (int)$m['id']]);

    // Dry run: reported, nothing saved.
    $dry = Kit::claude('POST', '/api/v1/import', ['leads' => $newer, 'refresh' => true, 'dry_run' => true]);
    status(200, $dry);
    eq([true, true], [$dry->json()['dry_run'], $dry->json()['refresh']]);
    eq(['updated', 'updated'], array_column($dry->json()['results'], 'result'), 'dry run reports');
    eq(2, (int)Db::val('SELECT COUNT(*) FROM person WHERE lead_id = :l', ['l' => (int)$m['id']]), 'dry run added nobody');
    eq(null, Db::val("SELECT dob_enc FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$m['id']]), 'dry run changed no DOB');
    eq(0, (int)$lead($l['public_id'])['stop_all'], 'dry run set no Stop');
    eq([], Db::all('SELECT seq, action, entity FROM audit WHERE seq > :s AND entity <> \'api_token\'', ['s' => $headBefore['seq']]), 'dry run audited nothing');
    eq($actsBefore, (int)Db::val('SELECT COUNT(*) FROM activity WHERE lead_id = :l', ['l' => (int)$m['id']]));

    // The real refresh.
    $res = Kit::claude('POST', '/api/v1/import', ['leads' => $newer, 'refresh' => true]);
    status(200, $res);
    $out = $res->json()['results'];
    eq(['updated', 'updated'], array_column($out, 'result'));
    eq($m['public_id'], $out[0]['id']);
    eq(3, count($out[0]['persons']), 'persons: main, Calum (by Dentally id), Eilidh (new)');
    ok(in_array('push_dentally_not_queued:persons.2', $out[0]['warnings'], true), 'the new child is not pushed to Dentally by a refresh');
    ok(in_array('stop_dentally_note_not_queued', $out[1]['warnings'], true), 'the Dentally note a Stop would queue is reported, not queued');

    // DOB and address, encrypted and indexed as on a new import.
    $main = Db::one("SELECT * FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$m['id']]);
    eq('1988-07-09', Crypto::openRow('person', 'dob_enc', $main));
    eq(Crypto::blindIndex('dob', '1988-07-09'), $main['dob_hmac']);
    eq(1988, (int)$main['birth_year']);
    eq('12 Example Brae', Crypto::openRow('person', 'address_line1_enc', $main));
    eq(['KY1 5AB', 'import', 'not_yet'], [$main['postcode'], $main['details_source'], $main['dentally_status']]);
    $ps = Db::all('SELECT public_id, first_name, dentally_status, dentally_patient_id FROM person WHERE lead_id = :l ORDER BY id', ['l' => (int)$m['id']]);
    eq(['Morven', 'Calum', 'Eilidh'], array_column($ps, 'first_name'));
    eq(['not_yet', 'in_dentally', 'not_yet'], array_column($ps, 'dentally_status'), 'Dentally status untouched; the new child is not_yet (no push)');
    eq($out[0]['persons'], array_column($ps, 'public_id'));
    // Stage and next step mapped as on create; tag added; background replaced.
    $mm = $lead($m['public_id']);
    eq(['callback', 'callback', '2026-11-17 10:30:00.000', null], [$mm['stage'], $mm['next_step_type'], $mm['next_step_at'], $mm['next_step_user_id']]);
    eq(['asked_private'], \KD\Domain\Leads::tags((int)$m['id']));
    eq('Newer note (synthetic).', Crypto::openRow('lead', 'background_notes_enc', $mm));
    ok((int)$mm['version'] > (int)$m['version'], 'version bumped');
    // Stop from the tag, exactly as the Stop route sets it.
    $ll = $lead($l['public_id']);
    eq([1, 'sms', 'claude', 'none'], [(int)$ll['stop_all'], $ll['stop_how'], $ll['stop_by'], $ll['next_step_type']]);
    eq(1, (int)Db::val("SELECT COUNT(*) FROM activity WHERE lead_id = :l AND kind = 'stop'", ['l' => (int)$l['id']]));
    // History: the new row once, plus the refresh note.
    eq($actsBefore + 2, (int)Db::val('SELECT COUNT(*) FROM activity WHERE lead_id = :l', ['l' => (int)$m['id']]));
    // Nothing queued in the outbox (no texts, emails, Dentally pushes or notes); nothing that was there changed.
    eq($outboxBefore, Db::all('SELECT id, status FROM outbox ORDER BY id'), 'the outbox is exactly as it was');
    eq(0, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE lead_id IN ($in) AND status = 'queued'"));
    // Audited as Claude (import); the chain still verifies; no personal values in the audit JSON.
    $a = Db::all("SELECT seq, actor_type, after_json FROM audit WHERE action IN ('import_refresh', 'import_update', 'import_person_update') AND seq > :s ORDER BY seq", ['s' => $headBefore['seq']]);
    ok(count($a) >= 4, 'refresh rows audited');
    foreach ($a as $row) {
        eq('claude', $row['actor_type']);
        eq('Claude (import)', \KD\Core\Audit::reasonOf((int)$row['seq']));
        ok(!str_contains((string)$row['after_json'], '1988-07-09') && !str_contains((string)$row['after_json'], 'Example Brae'), 'no personal values in audit JSON');
    }
    ok(\KD\Core\Audit::verify(true)['ok'], 'audit chain verifies');

    // Again with the same payload: unchanged, nothing duplicated.
    $acts = (int)Db::val("SELECT COUNT(*) FROM activity WHERE lead_id IN ($in)");
    $again = Kit::claude('POST', '/api/v1/import', ['leads' => $newer, 'refresh' => true])->json()['results'];
    eq(['unchanged', 'unchanged'], array_column($again, 'result'), 'a second refresh changes nothing');
    eq($out[0]['persons'], $again[0]['persons']);
    eq($acts, (int)Db::val("SELECT COUNT(*) FROM activity WHERE lead_id IN ($in)"), 'history is never duplicated');
    eq(3, (int)Db::val('SELECT COUNT(*) FROM person WHERE lead_id = :l', ['l' => (int)$m['id']]));

    // The prototype no longer shows the Stop tag: the Stop stays (a refresh never lifts one).
    $noStop = $newer;
    unset($noStop[1]['tags']);
    $r3 = Kit::claude('POST', '/api/v1/import', ['leads' => [$noStop[1]], 'refresh' => true])->json()['results'][0];
    eq('unchanged', $r3['result']);
    eq(1, (int)$lead($l['public_id'])['stop_all'], 'Stop never removed');
    eq($outboxBefore, Db::all('SELECT id, status FROM outbox ORDER BY id'), 'still nothing queued');

    // A ref not imported yet is created as usual by a refresh run.
    $new = Kit::claude('POST', '/api/v1/import', ['leads' => [['ref' => 'proto-refresh-3', 'name' => 'Test Ishbel Refresh', 'phone' => '07700 900673',
        'source' => 'leaflet', 'signed_up_at' => '2026-11-12T10:00:00Z', 'stage' => 'New']], 'refresh' => true])->json()['results'][0];
    eq('created', $new['result']);
});

test('sync: the owner moves the import permission (re-auth, at most 14 days); Claude\'s token follows; then it stops working', static function (): void {
    Kit::at('2026-11-16T12:00:01Z');
    $o = Kit::staff('owner');
    Kit::advance('+6 minutes'); // past the sign-in's own 5-minute re-auth window
    $soon = '2026-11-16T12:10:00Z';
    status(403, $o->req('PATCH', '/api/settings', ['import_scope_expires_at' => $soon]), 'reauth_required');
    status(200, $o->reauth(Harness::$facts['owner']['password']));
    status(400, $o->req('PATCH', '/api/settings', ['import_scope_expires_at' => '2026-12-31T12:00:00Z']), 'validation_failed');
    status(400, $o->req('PATCH', '/api/settings', ['import_scope_expires_at' => '2026-11-16T11:00:00Z']), 'validation_failed');
    $r = $o->req('PATCH', '/api/settings', ['import_scope_expires_at' => $soon]);
    status(200, $r);
    eq($soon, $r->json()['settings']['import_scope_expires_at']);
    $scopes = json_decode((string)Db::val("SELECT scopes FROM api_token WHERE name = 'Claude'"), true);
    eq($soon, $scopes['import:write'], 'the live token moved with the setting');
    ok(in_array('setting_change', array_column(Db::all("SELECT action FROM audit WHERE entity_id = 'import_scope_expires_at'"), 'action'), true), 'audited');
    Kit::at('2026-11-16T12:10:01Z');
    $r = Kit::claude('POST', '/api/v1/import', ['leads' => [['ref' => 'late', 'name' => 'Test Late', 'signed_up_at' => '2026-11-16T11:00:00Z', 'stage' => 'new']]]);
    status(403, $r, 'scope_missing');
});
