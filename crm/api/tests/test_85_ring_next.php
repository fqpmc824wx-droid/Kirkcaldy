<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/DomainKit.php';

use KD\Core\Clock;
use KD\Core\Db;
use KD\Cron\Jobs;
use KD\Domain\Outbox;
use KDTest\Client;
use KDTest\Harness;
use KDTest\Kit;
use KDTest\Resp;

/**
 * Ring next and the person page over HTTP (CONTRACT §8–§11), Monday 16 Nov afternoon
 * onwards: queue eligibility and order, the atomic claim and lock, dials, every outcome,
 * the ladder, the 10-second undo, Stop, the calling window, Finish these, call-backs,
 * Sundays, the Practice Patient and the home screens.
 */

$fresh = static fn(array $l) => Kit::fresh($l);
$claim = static function (Client $c, array $l): array {
    $r = $c->post('/api/queue/claim', ['lead_id' => $l['public_id']]);
    status(200, $r);
    return $r->json()['card'];
};
$dial = static function (Client $c, array $card): array {
    $r = $c->post('/api/dials', ['lead_id' => $card['lead']['id'], 'lock_token' => $card['lock']['token'], 'number' => 'main', 'source' => 'tool_phone']);
    status(201, $r);
    return $r->json();
};
$outcome = static function (Client $c, array $l, string $outcome, array $extra = [], ?array $dial = null, ?string $token = null, array $more = []): Resp {
    $l = Kit::fresh($l);
    return $c->post('/api/leads/' . $l['public_id'] . '/outcome', $more + ['outcome' => $outcome, 'version' => (int)$l['version'], 'lock_token' => $token,
        'dial_id' => $dial['dial_id'] ?? null, 'extra' => $extra]);
};
$ring = static function (Client $c, array $l, string $o, array $extra = []) use ($claim, $dial, $outcome): Resp {
    $card = $claim($c, $l);
    $d = $dial($c, $card);
    return $outcome($c, $l, $o, $extra, $d, $card['lock']['token']);
};
$iso = static fn(string $s) => Clock::db(new DateTimeImmutable($s));

test('queue: eligibility, tiers and order, and "Hidden right now" with reasons (§5.1.3)', static function () use ($iso): void {
    Kit::at('2026-11-16T13:00:00Z');
    // Park everything earlier tests left, so this queue is exactly what is built here.
    Db::exec("UPDATE `lead` SET next_step_at = '2027-01-04 10:00:00.000' WHERE is_practice = 0");
    $now = Clock::now();
    $f = [];
    $f['cbLate'] = Kit::lead(['name' => 'Test Late Callback', 'stage' => 'callback', 'next_step_type' => 'callback', 'next_step_at' => $iso('2026-11-16T12:40:00Z')]);
    $f['cbSoon'] = Kit::lead(['name' => 'Test Morag Baird', 'stage' => 'callback', 'next_step_type' => 'callback', 'next_step_at' => $iso('2026-11-16T13:05:00Z'), 'callback_said' => 'after the school run']);
    $f['cbHamza'] = Kit::lead(['stage' => 'callback', 'next_step_type' => 'callback', 'next_step_at' => $iso('2026-11-16T13:00:00Z'), 'next_step_user_id' => Kit::ownerId()]);
    $f['fresh'] = Kit::lead(['stage' => 'new', 'signed_up_at' => $iso('2026-11-16T12:55:00Z'), 'text_hold_until' => $iso('2026-11-16T13:30:00Z'), 'next_step_at' => $iso('2026-11-16T12:55:00Z'), 'first_email_sent_at' => null]);
    $f['t4never'] = Kit::lead(['form_people' => 3, 'form_who_for' => 'family', 'signed_up_at' => $iso('2026-11-11T09:00:00Z')]);
    $f['t4reached'] = Kit::lead(['reached_at' => $iso('2026-11-14T10:00:00Z'), 'first_human_contact_at' => $iso('2026-11-13T10:00:00Z'), 'bands_tried' => 'A', 'attempts_since_reached' => 1]);
    $f['t4tried'] = Kit::lead(['reached_at' => $iso('2026-11-14T10:00:00Z'), 'first_human_contact_at' => $iso('2026-11-13T10:00:00Z'), 'bands_tried' => 'B', 'attempts_since_reached' => 1, 'signed_up_at' => $iso('2026-11-06T09:00:00Z')]);
    $f['stop'] = Kit::lead(['stop_call' => 1]);
    $f['cool'] = Kit::lead(['last_contact_at' => $iso('2026-11-16T12:00:00Z'), 'last_contact_channel' => 'call', 'last_contact_by' => (string)Kit::amyId()]);
    $f['tries'] = Kit::lead(['attempts_today' => 2, 'attempts_today_date' => '2026-11-16']);
    $f['skip'] = Kit::lead(['skip_until' => $iso('2026-11-16T14:00:00Z')]);
    $f['ask'] = Kit::lead([]);
    KD\Domain\Flags::raise('ask_hamza', ['lead_id' => (int)$f['ask']['id'], 'text' => 'synthetic question', 'dedupe_key' => 'lead:' . $f['ask']['public_id']]);
    $f['nr'] = Kit::lead(['attempts_since_reached' => 5]);
    $f['wrong'] = Kit::lead(['phone_status' => 'wrong']);
    $f['locked'] = Kit::lead(['lock_user_id' => Kit::ownerId(), 'lock_token' => str_repeat('a', 32), 'lock_expires_at' => $iso('2026-11-16T13:02:00Z'), 'lock_since' => $iso('2026-11-16T12:59:00Z')]);
    $f['notdue'] = Kit::lead(['next_step_at' => $iso('2026-11-17T09:00:00Z')]);
    $f['lost'] = Kit::lead(['stage' => 'lost']);
    Harness::$facts['q'] = $f;

    $amy = Kit::staff('amy');
    $q = $amy->get('/api/queue');
    status(200, $q);
    $j = $q->json();
    $ids = array_flip(array_map(static fn($x) => $x['public_id'], $f));
    // People on someone else's call stay in the pane with the lock pill (§4.4.1) but are never claimable.
    $claimable = array_values(array_filter($j['rows'], static fn($r) => $r['lead']['lock'] === null || $r['lead']['lock']['mine']));
    $order = array_map(static fn($r) => $ids[$r['lead']['id']] ?? '?', $claimable);
    eq(['cbLate', 'cbSoon', 'fresh', 't4never', 't4reached', 't4tried'], $order, 'tier order for Amy');
    eq(6, $j['total'], 'total counts only the people Amy can claim');
    $pill = array_values(array_filter($j['rows'], static fn($r) => $r['lead']['id'] === $f['locked']['public_id']));
    ok(count($pill) === 1 && $pill[0]['lead']['lock']['user']['name'] === 'Hamza' && $pill[0]['lead']['lock']['mine'] === false, "Hamza's call stays in Amy's pane with the lock pill");
    eq(7, count($j['rows']), 'the pane shows the 6 claimable people plus the one on a call');
    eq(null, $j['closed_reason']);
    $why = array_combine($order, array_column($claimable, 'why_now'));
    eq(['tier' => 'T1', 'text' => 'Call-back 20 min late', 'late' => true], $why['cbLate']);
    eq('Call-back Test asked for, 13:05 · "after the school run"', $why['cbSoon']['text']);
    eq('T2', $why['fresh']['tier']);
    eq('Signed up 5 min ago', $why['fresh']['text']);
    eq('No reply since Fri 13 Nov', $why['t4never']['text']); // V1.2 B6: never a bare weekday
    eq('Afternoon not tried yet', $why['t4reached']['text']);
    eq(8, $j['hidden_count'], 'hidden count');

    $h = $amy->get('/api/queue/hidden')->json()['rows'];
    $reasons = [];
    foreach ($h as $r) {
        $reasons[$ids[$r['lead']['id']] ?? '?'] = $r;
    }
    foreach (['stop' => 'stop', 'cool' => 'cooloff', 'tries' => 'tries_today', 'skip' => 'skip', 'ask' => 'ask_hamza', 'nr' => 'not_reached', 'wrong' => 'wrong_number', 'locked' => 'locked'] as $k => $reason) {
        eq($reason, $reasons[$k]['reason'] ?? null, "hidden: $k");
    }
    eq('Contacted by Amy 1h ago · back at 15:00', $reasons['cool']['text']);
    eq('2026-11-16T15:00:00.000Z', $reasons['cool']['back_at']);
    eq("On Hamza's call", $reasons['locked']['text']);
    ok(!isset($reasons['notdue']) && !isset($reasons['lost']), 'not due and lost are neither queued nor hidden');
    $practice = (string)Db::val('SELECT public_id FROM `lead` WHERE is_practice = 1');
    ok(!in_array($practice, array_column(array_column($j['rows'], 'lead'), 'id'), true), 'the Practice Patient is never in the queue');

    // The owner: his own call-back, and Ask Hamza people stay visible to him.
    $o = Kit::staff('owner')->get('/api/queue')->json();
    $oOrder = array_map(static fn($r) => $ids[$r['lead']['id']] ?? '?', $o['rows']);
    eq(['cbLate', 'cbHamza', 'cbSoon'], array_slice($oOrder, 0, 3), "Hamza's call-back is his");
    ok(in_array('ask', $oOrder, true), 'Ask Hamza is visible to the owner');
});

test('claim: atomic; two people pressing at once never get the same person; lock pill; renew; owner break', static function () use ($claim): void {
    $f = Harness::$facts['q'];
    $amy = Kit::staff('amy');
    $owner = Kit::staff('owner');
    Kit::sync();
    $r = $amy->post('/api/queue/claim', []);
    status(200, $r);
    $card = $r->json()['card'];
    eq($f['cbLate']['public_id'], $card['lead']['id'], 'Amy gets the first in order');
    eq(1, $card['position']);
    ok(strlen($card['lock']['token']) === 32, 'lock token');
    eq('T1', $card['why_now']['tier']);
    eq('W1', $card['offer_after']['no_answer']);
    // One person on the form: no Family names step, but never asked about family, so the one family question (S3N).
    eq(['S1', 'S2', 'S3N', 'S4', 'S5'], array_column($card['script']['sections'], 'key'), 'no family names step for one person; the never-asked question instead');
    ok(str_contains($card['script']['sections'][0]['text'], "It's Amy from Kirkcaldy Dental & Implant Clinic, a new dental practice, opening soon"), 'merged Hello');
    $locked = Db::one('SELECT lock_user_id, lock_expires_at FROM `lead` WHERE id = :id', ['id' => (int)$f['cbLate']['id']]);
    eq(Kit::amyId(), (int)$locked['lock_user_id']);
    eq(Clock::db(Clock::now()->modify('+3 minutes')), $locked['lock_expires_at'], '3-minute lock');
    // Hamza sees "Amy is on this call".
    $page = $owner->get('/api/leads/' . $f['cbLate']['public_id'])->json();
    eq('Amy', $page['lead']['lock']['user']['name']);
    eq(false, $page['lead']['lock']['mine']);
    eq('lock', $page['banners'][0]['kind']);
    ok(str_starts_with($page['banners'][0]['text'], 'Amy is on a call with Test'), $page['banners'][0]['text']);
    // Hamza's next claim gives him someone else; claiming Amy's person by id is 409 lock_held.
    $oc = $owner->post('/api/queue/claim', [])->json()['card'];
    ok($oc['lead']['id'] !== $card['lead']['id'], 'different people');
    $held = $owner->post('/api/queue/claim', ['lead_id' => $card['lead']['id']]);
    status(409, $held, 'lock_held');
    eq('Amy', $held->json()['held_by']['name']);
    // Renew keeps it; a wrong token or a broken lock is 409.
    $rn = $amy->post('/api/locks/' . $card['lead']['id'] . '/renew', ['lock_token' => $card['lock']['token']], ['X-KD-Background' => '1']);
    status(200, $rn);
    status(409, $amy->post('/api/locks/' . $card['lead']['id'] . '/renew', ['lock_token' => str_repeat('b', 32)]), 'lock_held');
    status(403, $amy->post('/api/locks/' . $card['lead']['id'] . '/break', []), 'forbidden');
    status(200, $owner->post('/api/locks/' . $card['lead']['id'] . '/break', ['reason' => 'test']));
    eq(1, (int)Db::val("SELECT COUNT(*) FROM audit WHERE action = 'lock_break' AND entity_id = :e", ['e' => $card['lead']['id']]));
    status(409, $amy->post('/api/locks/' . $card['lead']['id'] . '/renew', ['lock_token' => $card['lock']['token']]), 'lock_held');
    // Both press at the same moment on the same person: exactly one wins.
    $target = Kit::lead(['name' => 'Test Race Person']);
    $codes = parallel_post([$amy, $owner], '/api/queue/claim', ['lead_id' => $target['public_id']]);
    sort($codes);
    eq([200, 409], $codes, 'one claim wins, the other gets lock_held');
    // Release everything held so far.
    $owner->post('/api/locks/' . $oc['lead']['id'] . '/release', ['lock_token' => $oc['lock']['token']]);
    Db::exec('UPDATE `lead` SET lock_user_id = NULL, lock_token = NULL, lock_expires_at = NULL, lock_since = NULL WHERE id = :id', ['id' => (int)$target['id']]);
});

test('dial and No answer: the ladder, attempts, cool-off; Undo within 10 s; one voicemail; 2 tries a day', static function () use ($claim, $dial, $outcome, $fresh): void {
    $f = Harness::$facts['q'];
    Kit::at('2026-11-16T13:10:00Z');
    $amy = Kit::staff('amy');
    $l = $f['t4never'];
    $card = $claim($amy, $l);
    $d = $dial($amy, $card);
    eq('tel:' . KD\Domain\Leads::phone($fresh($l)), $d['tel_url']);
    eq('2026-11-16T13:20:00.000Z', $d['lock_expires_at'], 'tapping Call extends the lock to 10 minutes');
    $ret = $amy->post('/api/dials/' . $d['dial_id'] . '/returned', ['returned_at' => '2026-11-16T13:13:00Z']);
    eq('Rang 13:10 · away 3 min', $ret->json()['label']);
    $before = $fresh($l);
    $r = $outcome($amy, $l, 'no_answer', [], $d, $card['lock']['token']);
    status(200, $r);
    $o = $r->json();
    eq('No answer logged · next try this evening', $o['toast'], 'the evening is staffed (Hamza 18:00–20:30)');
    eq('2026-11-16T17:00:00.000Z', $o['next_try']['at']);
    eq('C', $o['next_try']['band']);
    eq(['kind' => 'whatsapp', 'template_key' => 'W1'], $o['offer']);
    $after = $fresh($l);
    eq(1, (int)$after['attempts_today']);
    eq(1, (int)$after['attempts_since_reached']);
    eq('B', $after['bands_tried']);
    eq(null, $after['lock_user_id'], 'lock released with the outcome');
    eq('logged', Db::val('SELECT status FROM dial WHERE public_id = :p', ['p' => $d['dial_id']]));
    // Cool-off: 3 hours from the call, shown on the person page; not offered again before the next try.
    eq(Clock::isoOf(Clock::now()->modify('+3 hours')), $amy->get('/api/leads/' . $l['public_id'])->json()['lead']['contact']['cooloff_until']);
    ok(!in_array($l['public_id'], array_map(static fn($y) => $y['lead']['id'], $amy->get('/api/queue')->json()['rows']), true), 'not in the queue');
    // Undo within 10 seconds reverses everything as one transaction and keeps both entries.
    Kit::advance('+5 seconds');
    $u = $amy->post('/api/activity/' . $o['activity_id'] . '/undo', []);
    status(200, $u);
    eq('Undone', $u->json()['toast']);
    $back = $fresh($l);
    eq(0, (int)$back['attempts_since_reached']);
    eq($before['next_step_at'], $back['next_step_at']);
    eq($before['stage'], $back['stage']);
    eq(Kit::amyId(), (int)$back['lock_user_id'], 'she has the person again');
    eq('open', Db::val('SELECT status FROM dial WHERE public_id = :p', ['p' => $d['dial_id']]));
    eq(2, (int)Db::val("SELECT COUNT(*) FROM activity WHERE lead_id = :l AND (undone_at IS NOT NULL OR undo_of_activity_id IS NOT NULL)", ['l' => (int)$l['id']]), 'both entries kept');
    status(422, $amy->post('/api/activity/' . $o['activity_id'] . '/undo', []), 'undo_expired');
    // Log it again; after 13 seconds undo is refused.
    $r = $outcome($amy, $l, 'no_answer', [], $d, $card['lock']['token']);
    status(200, $r);
    Kit::advance('+13 seconds');
    status(422, $amy->post('/api/activity/' . $r->json()['activity_id'] . '/undo', []), 'undo_expired');
    status(422, Kit::staff('owner')->post('/api/activity/' . $r->json()['activity_id'] . '/undo', []), 'not_allowed_now');

    // 17:05: the evening try. Voicemail once; then 2 tries today → no more dialling today.
    Kit::at('2026-11-16T17:05:00Z');
    $amy = Kit::staff('amy');
    $card = $claim($amy, $l);
    $d2 = $dial($amy, $card);
    $v = $outcome($amy, $l, 'voicemail', [], $d2, $card['lock']['token']);
    status(200, $v);
    ok(str_starts_with($v->json()['toast'], 'Voicemail logged · next try tomorrow'), $v->json()['toast']);
    $x = $fresh($l);
    eq(2, (int)$x['attempts_today']);
    ok($x['voicemail_left_at'] !== null, 'voicemail recorded');
    $card = $claim($amy, $l);
    status(422, $amy->post('/api/dials', ['lead_id' => $l['public_id'], 'lock_token' => $card['lock']['token'], 'number' => 'main', 'source' => 'tool_phone']), 'tries_exhausted');
    ok(!in_array($l['public_id'], array_map(static fn($y) => $y['lead']['id'], $amy->get('/api/queue')->json()['rows']), true), 'not offered again today');
    $amy->post('/api/locks/' . $l['public_id'] . '/release', ['lock_token' => $card['lock']['token']]);
    // One voicemail per person (D6).
    $vm = Kit::lead(['voicemail_left_at' => Clock::db(new DateTimeImmutable('2026-11-14T10:00:00Z'))]);
    $c2 = $claim($amy, $vm);
    $d3 = $dial($amy, $c2);
    $r = $outcome($amy, $vm, 'voicemail', [], $d3, $c2['lock']['token']);
    status(422, $r, 'not_allowed_now');
    ok(str_contains($r->json()['detail'], "Don't leave another"), $r->json()['detail']);
    status(200, $outcome($amy, $vm, 'no_answer', [], $d3, $c2['lock']['token']));
});

test('outcomes: call-back (rota-aware), Got details (validation, read-back, R3, R8), the name+DOB duplicate check', static function () use ($ring, $claim, $dial, $outcome, $fresh): void {
    Kit::at('2026-11-16T17:06:00Z');
    $amy = Kit::staff('amy');
    $cb = Kit::lead(['name' => 'Test Callum Rennie']);
    $card = $claim($amy, $cb);
    $d = $dial($amy, $card);
    status(422, $outcome($amy, $cb, 'callback', ['at' => '2026-11-16T20:50:00Z'], $d, $card['lock']['token']), 'outside_window');
    KD\Domain\Settings::put('sunday_calls', '0'); // the old D23 rule, kept behind the setting (Hamza turned it off on 6 Dec)
    status(422, $outcome($amy, $cb, 'callback', ['at' => '2026-11-22T16:00:00Z'], $d, $card['lock']['token']), 'sunday');
    KD\Domain\Settings::put('sunday_calls', '1');
    $r = $outcome($amy, $cb, 'callback', ['at' => '2026-11-16T17:30:00Z', 'said' => 'after work'], $d, $card['lock']['token']);
    status(200, $r);
    eq('Call-back booked Today 17:30 · 17:30 is after your shift, so it goes to Hamza.', $r->json()['toast']);
    eq(['kind' => 'whatsapp', 'template_key' => 'W3'], $r->json()['offer']);
    $x = $fresh($cb);
    eq('callback', $x['stage']);
    eq(Kit::ownerId(), (int)$x['next_step_user_id']);
    eq(0, (int)$x['attempts_since_reached'], 'a reach resets the ladder');
    eq('Call-back Today 17:30', $r->json()['lead']['next_step']['label']);

    // Got details: a family of 2 with a text row from before the 14 Nov rule still queued (synthetic: nothing can queue one now).
    $g = Kit::lead(['name' => 'Test Morag Baird', 'form_people' => 2, 'form_who_for' => 'family', 'stage' => 'new', 'email' => 'mb@example.test', 'first_email_sent_at' => null]);
    Db::insert('outbox', ['public_id' => \KD\Core\Ulid::new(), 'lead_id' => (int)$g['id'], 'action' => 'send_text', 'template_key' => 'T1', 'idempotency_key' => 'legacy-text:' . $g['public_id'],
        'created_at' => Clock::db(), 'created_by' => 'system', 'not_before' => Clock::db(Clock::now()->modify('+30 minutes')), 'status' => 'queued']);
    $main = (string)Db::val("SELECT public_id FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$g['id']]);
    $card = $claim($amy, $g);
    $d = $dial($amy, $card);
    $bad = $outcome($amy, $g, 'got_details', ['details' => ['persons' => [['id' => $main, 'dob' => '1990-02-31', 'address_line1' => 'KY1 1RW', 'postcode' => 'nowhere']], 'confirmed_read_back' => true]], $d, $card['lock']['token']);
    status(400, $bad, 'validation_failed');
    eq(["That date doesn't exist.", 'Add a house number or house name.', 'Use a UK postcode.'],
        [$bad->json()['fields']['persons.0.dob'], $bad->json()['fields']['persons.0.address_line1'], $bad->json()['fields']['persons.0.postcode']]);
    $persons = [['id' => $main, 'dob' => '1984-08-12', 'address_line1' => '14 Example Road', 'postcode' => 'KY1 2XX'],
        ['role' => 'member', 'first_name' => 'Rory', 'last_name' => 'Baird', 'dob' => '2015-05-03']];
    status(400, $outcome($amy, $g, 'got_details', ['details' => ['persons' => $persons, 'confirmed_read_back' => false]], $d, $card['lock']['token']), 'validation_failed');
    $ok = $outcome($amy, $g, 'got_details', ['details' => ['persons' => $persons, 'confirmed_read_back' => true]], $d, $card['lock']['token']);
    status(200, $ok);
    $res = $ok->json()['details'];
    eq(true, $res['household_complete']);
    eq('complete', $res['stage'], 'On the list');
    eq(true, $res['text_skipped'], 'R3: the text is not sent');
    eq('cancelled', Db::val("SELECT status FROM outbox WHERE lead_id = :l AND action = 'send_text'", ['l' => (int)$g['id']]));
    eq(2, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND action = 'push_dentally' AND status = 'queued'", ['l' => (int)$g['id']]), 'R8: one push per person');
    eq(['pending', 'pending'], array_map(static fn($p) => $p['dentally']['status'], $res['persons']));
    eq('Sunday 12 August 1984', KD\Domain\Details::dobWords('1984-08-12'));
    eq(42, $res['persons'][0]['age']);
    eq(true, $res['persons'][1]['is_child']);
    eq(true, $res['persons'][0]['confirmed_read_back']);
    eq('Saved: details sent', $ok->json()['toast']);
    eq('••/••/1984', $res['persons'][0]['dob_masked']);
    // Rory Baird, 03/05/2015 already on Morag's sign-up: a second sign-up naming him is a 409 duplicate unless acknowledged.
    $h = Kit::lead(['name' => 'Test Fiona Baird', 'form_people' => 3, 'form_who_for' => 'family']);
    $card = $claim($amy, $h);
    $d = $dial($amy, $card);
    $dup = $outcome($amy, $h, 'got_details', ['details' => ['persons' => [['role' => 'member', 'first_name' => 'Rory', 'last_name' => 'Baird', 'dob' => '2015-05-03']], 'confirmed_read_back' => true]], $d, $card['lock']['token']);
    status(409, $dup, 'duplicate');
    $m = $dup->json()['matches'][0];
    eq(['Rory Baird', '03/05/2015', 'Test Morag Baird'], [$m['name'], $m['dob_display'], $m['lead_name']]);
    $ack = $outcome($amy, $h, 'got_details', ['details' => ['persons' => [['role' => 'member', 'first_name' => 'Rory', 'last_name' => 'Baird', 'dob' => '2015-05-03', 'duplicate_ack' => $m['person_id']]], 'confirmed_read_back' => true]], $d, $card['lock']['token']);
    status(200, $ack);
    eq(['kind' => 'whatsapp', 'template_key' => 'W2'], $ack->json()['offer'], 'family still owed → W2 offer');
    eq('whatsapp', $fresh($h)['next_step_type'], 'R20: WhatsApp for family names');
    eq(Clock::db(KD\Domain\Hours::plusWorkingDays(Clock::now(), 2)), $fresh($h)['next_step_at'], '+2 working days');
});

test('outcomes: wrong number (R10, Can\'t reach), not interested (+Stop, no undo), prefers messages, skip, Ask Hamza, other phone', static function () use ($ring, $claim, $dial, $outcome, $fresh): void {
    Kit::at('2026-11-16T17:08:00Z');
    $amy = Kit::staff('amy');
    $w = Kit::lead(['email' => 'wrong-number@example.test']);
    $r = $ring($amy, $w, 'wrong_number', ['who_answered' => 'a man called Bob']);
    status(200, $r);
    $x = $fresh($w);
    eq(['wrong', 'awaiting', 'check_reply'], [$x['phone_status'], $x['stage'], $x['next_step_type']]);
    eq(Clock::db(KD\Domain\Hours::plusWorkingDays(Clock::now(), 3)), $x['next_step_at'], '+3 working days');
    eq(['wrong_number'], KD\Domain\Leads::tags((int)$w['id']));
    eq(1, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND template_key = 'E2'", ['l' => (int)$w['id']]), 'R10: Claude emails for the right number');
    Harness::$facts['wrong'] = $w;
    $nw = Kit::lead([]);
    $ring($amy, $nw, 'wrong_number');
    eq(1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'cant_reach' AND lead_id = :l", ['l' => (int)$nw['id']]), "no email, no other contact → Can't reach");

    $ni = Kit::lead(['email' => 'not-interested@example.test']);
    Outbox::enqueue($ni, 'send_email', ['template_key' => 'E1']);
    $card = $claim($amy, $ni);
    $d = $dial($amy, $card);
    status(400, $outcome($amy, $ni, 'not_interested', ['no_more_contact' => false], $d, $card['lock']['token']), 'validation_failed');
    $r = $outcome($amy, $ni, 'not_interested', ['reason' => 'has_dentist', 'no_more_contact' => true], $d, $card['lock']['token']);
    status(200, $r);
    $x = $fresh($ni);
    eq(['lost', 'has_dentist', 1], [$x['stage'], $x['lost_reason'], (int)$x['stop_all']]);
    eq('2027-05-16', substr((string)$x['retention_review_at'], 0, 10), 'retention review at +6 months');
    eq('cancelled', Db::val("SELECT status FROM outbox WHERE lead_id = :l AND template_key = 'E1'", ['l' => (int)$ni['id']]));
    eq(null, $r->json()['undo_until'], 'no undo offered for a Stop');
    $u = $amy->post('/api/activity/' . $r->json()['activity_id'] . '/undo', []);
    status(422, $u, 'not_allowed_now');
    ok(str_contains($u->json()['detail'], 'Only Hamza can undo a Stop'), $u->json()['detail']);

    $pm = Kit::lead([]);
    $r = $ring($amy, $pm, 'prefers_messages', ['channel' => 'whatsapp']);
    status(200, $r);
    eq(['kind' => 'whatsapp', 'template_key' => 'W5'], $r->json()['offer']);
    eq(['awaiting', 'whatsapp', 'check_reply'], [$fresh($pm)['stage'], $fresh($pm)['preferred_channel'], $fresh($pm)['next_step_type']]);

    $sk = Kit::lead([]);
    $card = $claim($amy, $sk);
    status(400, $outcome($amy, $sk, 'skip', [], null, $card['lock']['token']), 'validation_failed');
    $r = $outcome($amy, $sk, 'skip', ['reason' => 'needs_hamza', 'note' => 'speaks Polish'], null, $card['lock']['token']);
    status(200, $r);
    eq('Skipped · back at ' . KD\Domain\Hours::hm(Clock::now()->modify('+2 hours')) . ' · sent to Hamza', $r->json()['toast']);
    eq(0, (int)$fresh($sk)['attempts_today'], 'a skip is not an attempt');
    eq(1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'ask_hamza' AND lead_id = :l AND resolved_at IS NULL", ['l' => (int)$sk['id']]));

    $ah = Kit::lead([]);
    $card = $claim($amy, $ah);
    status(200, $outcome($amy, $ah, 'ask_hamza', ['note' => 'Can her mum in a care home join?'], null, $card['lock']['token']));
    $q = $amy->get('/api/queue')->json();
    ok(!in_array($ah['public_id'], array_map(static fn($r) => $r['lead']['id'], $q['rows']), true), 'hidden from reception until resolved');

    // No dial and no "other phone" answer: the UI must ask first.
    $op = Kit::lead([]);
    $card = $claim($amy, $op);
    $r = $outcome($amy, $op, 'no_answer', [], null, $card['lock']['token']);
    status(400, $r, 'validation_failed');
    eq('Rang from another phone?', $r->json()['detail']);
    status(200, $outcome($amy, $op, 'no_answer', [], null, $card['lock']['token'], ['dial_source' => 'other_phone']));
    eq(1, Kit::staff('amy')->get('/api/my-day')->json()['outcome_no_dial']);
    // Stale version → 409 with the current record.
    $stale = $amy->post('/api/leads/' . $op['public_id'] . '/outcome', ['outcome' => 'skip', 'version' => 1, 'extra' => ['reason' => 'not_now']]);
    status(409, $stale, 'version_conflict');
    eq($op['public_id'], $stale->json()['current']['id']);
});

test('Stop: contact buttons removed, outbox cancelled, in the feed; only the owner can undo, with re-auth', static function () use ($fresh, $claim): void {
    Kit::at('2026-11-16T17:12:00Z');
    $owner = Kit::staff('owner');
    Kit::advance('+6 minutes'); // past the 5-minute re-auth that a fresh sign-in gives
    $amy = Kit::staff('amy');
    $s = Kit::lead(['email' => 'stop-me@example.test']);
    Outbox::enqueue($s, 'send_email', ['template_key' => 'E1']);
    $feed0 = (int)Db::val('SELECT MAX(seq) FROM change_log');
    $r = $amy->post('/api/leads/' . $s['public_id'] . '/stop', ['version' => (int)$s['version'], 'channels' => ['all'], 'how' => 'phone', 'note' => 'asked us not to ring']);
    status(200, $r);
    eq(1, $r->json()['cancelled_outbox']);
    $l = $r->json()['lead'];
    eq([false, false, false], [$l['allowed']['call'], $l['allowed']['whatsapp'], $l['allowed']['email']]);
    ok(str_contains($l['phone'], '•') && !isset($l['phone_e164']), 'masked');
    eq(1, (int)Db::val("SELECT COUNT(*) FROM change_log WHERE seq > :s AND entity = 'stop' AND op = 'set' AND entity_id = :e", ['s' => $feed0, 'e' => $s['public_id']]));
    status(422, $amy->post('/api/leads/' . $s['public_id'] . '/whatsapp', ['template_key' => 'W1', 'number' => 'main']), 'stop_on');
    status(422, $amy->post('/api/leads/' . $s['public_id'] . '/email', ['template_key' => 'E1']), 'stop_on');
    status(422, $amy->post('/api/queue/claim', ['lead_id' => $s['public_id']]), 'stop_on');
    status(422, $amy->post('/api/dials', ['lead_id' => $s['public_id'], 'lock_token' => 'x', 'number' => 'main', 'source' => 'tool_phone']), 'stop_on');
    $page = $amy->get('/api/leads/' . $s['public_id'])->json();
    eq('stop', $page['banners'][0]['kind']);
    ok(str_contains($page['banners'][0]['text'], 'Only Hamza can undo this.'), 'banner copy');
    $people = $amy->get('/api/people')->json();
    ok(!in_array($s['public_id'], array_column($people['rows'], 'id'), true), 'out of every list…');
    $stopped = $amy->get('/api/people?list=stopped')->json();
    ok(in_array($s['public_id'], array_column($stopped['rows'], 'id'), true), '…except Stopped');
    // Undo: owner only, with re-auth, and a reason.
    $v = (int)$fresh($s)['version'];
    status(403, $amy->post('/api/leads/' . $s['public_id'] . '/unstop', ['version' => $v, 'channels' => ['all'], 'reason' => 'mistake']), 'forbidden');
    status(403, $owner->post('/api/leads/' . $s['public_id'] . '/unstop', ['version' => $v, 'channels' => ['all'], 'reason' => 'mistake']), 'reauth_required');
    status(200, $owner->reauth(Harness::$facts['owner']['password']));
    status(400, $owner->post('/api/leads/' . $s['public_id'] . '/unstop', ['version' => $v, 'channels' => ['all']]), 'validation_failed');
    $u = $owner->post('/api/leads/' . $s['public_id'] . '/unstop', ['version' => $v, 'channels' => ['all'], 'reason' => 'Tapped by mistake, patient confirmed']);
    status(200, $u);
    eq(true, $u->json()['lead']['allowed']['email']);
    eq(1, (int)Db::val("SELECT COUNT(*) FROM audit WHERE action = 'stop_undo' AND entity_id = :e", ['e' => $s['public_id']]));
    // A per-channel Stop removes only that channel.
    $v = (int)$fresh($s)['version'];
    $r = $amy->post('/api/leads/' . $s['public_id'] . '/stop', ['version' => $v, 'channels' => ['whatsapp'], 'how' => 'whatsapp']);
    eq([true, false], [$r->json()['lead']['allowed']['call'], $r->json()['lead']['allowed']['whatsapp']]);
    status(422, $amy->post('/api/leads/' . $s['public_id'] . '/whatsapp', ['template_key' => 'W1', 'number' => 'main']), 'stop_on');
    $card = $claim($amy, $s);
    status(201, $amy->post('/api/dials', ['lead_id' => $s['public_id'], 'lock_token' => $card['lock']['token'], 'number' => 'main', 'source' => 'tool_phone']));
});

test('WhatsApp and email compose approved templates only, with the double-contact and device warnings; "Sent?" logs it', static function () use ($fresh): void {
    Kit::at('2026-11-16T17:25:00Z');
    $amy = Kit::staff('amy');
    $l = Kit::lead(['name' => 'Test Kirsty Dow', 'email' => 'kd@example.test', 'next_step_type' => 'none', 'next_step_at' => null]);
    Outbox::enqueue($l, 'send_email', ['template_key' => 'E1', 'not_before' => Clock::now()->modify('+20 minutes')]);
    status(400, $amy->post('/api/leads/' . $l['public_id'] . '/whatsapp', ['template_key' => 'free text']), 'validation_failed');
    status(422, $amy->post('/api/leads/' . $l['public_id'] . '/whatsapp', ['template_key' => 'W3', 'number' => 'main']), 'not_allowed_now'); // no call-back booked
    status(400, $amy->post('/api/leads/' . $l['public_id'] . '/whatsapp', ['template_key' => 'W6', 'number' => 'main']), 'validation_failed'); // W6 needs an approved answer
    $r = $amy->post('/api/leads/' . $l['public_id'] . '/whatsapp', ['template_key' => 'W1', 'number' => 'main']);
    status(200, $r);
    $j = $r->json();
    ok(str_starts_with($j['text'], "Hi Test, it's Amy from Kirkcaldy Dental & Implant Clinic."), $j['text']);
    ok(str_starts_with($j['wa_url'], 'https://wa.me/447700900'), $j['wa_url']);
    eq(['claude_email_soon', 'not_clinic_device'], array_column($j['warnings'], 'code'));
    $c = $amy->post('/api/messages/' . $j['message_id'] . '/confirm', ['result' => 'sent', 'cancel_claude_email' => true]);
    status(200, $c);
    $x = $fresh($l);
    eq('whatsapp', $x['last_contact_channel']);
    eq('check_reply', $x['next_step_type'], '+1 working day check for a reply');
    eq('cancelled', Db::val("SELECT status FROM outbox WHERE lead_id = :l AND template_key = 'E1'", ['l' => (int)$l['id']]));
    // "Not on WhatsApp" hides the button; landlines never get WhatsApp.
    $r = $amy->post('/api/leads/' . $l['public_id'] . '/whatsapp', ['template_key' => 'W4', 'number' => 'main']);
    $amy->post('/api/messages/' . $r->json()['message_id'] . '/confirm', ['result' => 'not_on_whatsapp']);
    status(422, $amy->post('/api/leads/' . $l['public_id'] . '/whatsapp', ['template_key' => 'W1', 'number' => 'main']), 'not_allowed_now');
    $land = Kit::lead(['phone' => '+441632960777']);
    status(422, $amy->post('/api/leads/' . $land['public_id'] . '/whatsapp', ['template_key' => 'W1', 'number' => 'main']), 'landline');
    $e = $amy->post('/api/leads/' . $l['public_id'] . '/email', ['template_key' => 'E3']);
    status(200, $e);
    ok(str_starts_with($e->json()['mailto_url'], 'mailto:kd%40example.test?subject=Adding%20your%20family'), $e->json()['mailto_url']);
    status(400, $amy->post('/api/leads/' . $l['public_id'] . '/email', ['template_key' => 'C1']), 'validation_failed');
    $t = $amy->get('/api/templates?channel=whatsapp&lead_id=' . $l['public_id']);
    status(200, $t);
    eq(['W1', 'W2', 'W3', 'W3B', 'W4', 'W5', 'W6'], array_column($t->json()['templates'], 'key'));
    ok(!str_contains($t->body, 'blocked'), 'no blocked terms reach a browser');
});

test('the calling window is enforced on the server (claim, dial, WhatsApp) and can be narrowed', static function (): void {
    Kit::at('2026-11-16T21:00:00Z');
    $amy = Kit::staff('amy');
    $r = $amy->post('/api/queue/claim', []);
    status(422, $r, 'outside_window');
    eq('Calls open at 08:00.', $r->json()['detail']);
    eq('outside_window', $amy->get('/api/queue')->json()['closed_reason']);
    $l = Kit::lead([]);
    status(422, $amy->post('/api/dials', ['lead_id' => $l['public_id'], 'lock_token' => 'x', 'number' => 'main', 'source' => 'tool_phone']), 'outside_window');
    status(422, $amy->post('/api/leads/' . $l['public_id'] . '/whatsapp', ['template_key' => 'W1', 'number' => 'main']), 'outside_window');
    $today = $amy->get('/api/today')->json();
    ok(str_starts_with((string)$today['ring_next']['closed_text'], 'Calls open at 08:00.'), (string)$today['ring_next']['closed_text']);
    Kit::at('2026-11-17T07:59:00Z');
    $amy = Kit::staff('amy');
    status(422, $amy->post('/api/queue/claim', []), 'outside_window');
    Kit::at('2026-11-17T08:00:00Z');
    status(200, $amy->post('/api/queue/claim', []));
    // Acceptance check 6: window narrowed to end at 08:31 → at 08:32 the Call button says why.
    $owner = Kit::staff('owner');
    status(200, $owner->req('PATCH', '/api/settings', ['calling_window_end' => '08:31', 'last_callback_time' => '08:30']));
    Kit::at('2026-11-17T08:32:00Z');
    $amy = Kit::staff('amy');
    status(422, $amy->post('/api/queue/claim', []), 'outside_window');
    eq('Calls open at 08:00', $amy->get('/api/leads/' . $l['public_id'])->json()['lead']['allowed']['reasons']['call']);
    $owner = Kit::staff('owner');
    status(200, $owner->req('PATCH', '/api/settings', ['calling_window_end' => '21:00', 'last_callback_time' => '20:45']));
    Db::exec('UPDATE `lead` SET lock_user_id = NULL, lock_token = NULL, lock_expires_at = NULL WHERE lock_user_id IS NOT NULL');
});

test('Finish these: a dial with no outcome after 10 minutes; "I didn\'t ring after all" is not a dial', static function () use ($claim, $dial, $outcome): void {
    Kit::at('2026-11-17T09:00:00Z');
    $amy = Kit::staff('amy');
    $l = Kit::lead([]);
    $card = $claim($amy, $l);
    $d = $dial($amy, $card);
    Kit::advance('+11 minutes');
    ok(Jobs::finishThese() >= 1, 'the minute cron marks it');
    eq('no_outcome', Db::val('SELECT status FROM dial WHERE public_id = :p', ['p' => $d['dial_id']]));
    eq(null, Kit::fresh($l)['lock_user_id'], 'lock released');
    $amy = Kit::staff('amy');
    $ft = $amy->get('/api/finish-these')->json()['rows'];
    ok(in_array($d['dial_id'], array_column($ft, 'dial_id'), true), 'on her Finish these');
    status(200, $outcome($amy, $l, 'no_answer', [], $d, null));
    ok(!in_array($d['dial_id'], array_column($amy->get('/api/finish-these')->json()['rows'], 'dial_id'), true), 'logged, so gone');
    $dialled = $amy->get('/api/my-day')->json()['dialled'];
    $l2 = Kit::lead([]);
    $card = $claim($amy, $l2);
    $d2 = $dial($amy, $card);
    status(204, $amy->post('/api/dials/' . $d2['dial_id'] . '/abandon', []));
    eq('abandoned', Db::val('SELECT status FROM dial WHERE public_id = :p', ['p' => $d2['dial_id']]));
    eq($dialled, $amy->get('/api/my-day')->json()['dialled'], 'an abandoned dial is not counted');
});

test('R11 missed call-back flag at +30 (once), resolved by Rebook; R5 Waiting → To call; R15 retention review', static function () use ($fresh): void {
    Kit::at('2026-11-17T09:20:00Z');
    $cb = Kit::lead(['name' => 'Test Kirsty Dow', 'stage' => 'callback', 'next_step_type' => 'callback', 'next_step_at' => Clock::db(new DateTimeImmutable('2026-11-17T09:30:00Z')), 'next_step_user_id' => Kit::amyId()]);
    Jobs::missedCallbacks(); // flush call-backs left from earlier tests
    eq(0, Jobs::missedCallbacks(), 'nothing new');
    $today = Kit::staff('amy')->get('/api/today')->json();
    ok(in_array($cb['public_id'], array_map(static fn($c) => $c['lead']['id'], $today['callbacks_today']), true), 'on Today');
    Kit::at('2026-11-17T10:01:00Z');
    ok(Jobs::missedCallbacks() >= 1, 'raised at +30');
    eq(1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'missed_callback' AND lead_id = :l", ['l' => (int)$cb['id']]));
    eq(0, Jobs::missedCallbacks(), 'raised once');
    $flags = Kit::staff('owner')->get('/api/flags?kind=missed_callback')->json()['flags'];
    $f = array_values(array_filter($flags, static fn($x) => ($x['lead']['id'] ?? null) === $cb['public_id']))[0];
    eq('Missed call-back · T.D. 09:30 · Amy', $f['text']);
    eq(['ring_now', 'rebook', 'give_to_me'], array_column($f['actions'], 'key'));
    eq(true, $f['actions'][0]['primary']);
    $amy = Kit::staff('amy');
    ok(in_array($f['id'], array_column($amy->get('/api/flags')->json()['flags'], 'id'), true), 'Amy sees the flag on her own call-back');
    $r = $amy->post('/api/flags/' . $f['id'] . '/resolve', ['action' => 'rebook', 'at' => '2026-11-17T11:00:00Z', 'version' => $f['version']]);
    status(200, $r);
    ok($r->json()['flag']['resolved_at'] !== null, 'resolved');
    eq('2026-11-17 11:00:00.000', $fresh($cb)['next_step_at']);
    // Reception can't close owner-only kinds.
    $nr = KD\Domain\Flags::raise('not_reached', ['lead_id' => (int)$cb['id'], 'text' => 'Not reached · T.D.']);
    $nrv = $amy->get('/api/flags')->json()['flags'];
    ok(!in_array($nr['public_id'], array_column($nrv, 'id'), true), 'owner-only flag not listed for reception');
    status(403, $amy->post('/api/flags/' . $nr['public_id'] . '/resolve', ['action' => 'done', 'version' => 1]), 'forbidden');
    // R5 and R15 in the cron.
    $aw = Kit::lead(['stage' => 'awaiting', 'next_step_at' => Clock::db(Clock::now()->modify('-1 minute'))]);
    ok(Jobs::dueToCall() >= 1, 'R5');
    eq('tocall', $fresh($aw)['stage']);
    $lost = Kit::lead(['stage' => 'lost', 'lost_at' => '2026-05-01 10:00:00.000', 'retention_review_at' => '2026-11-01 10:00:00.000']);
    ok(Jobs::retentionReview() >= 1, 'R15');
    eq(1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'retention_review' AND lead_id = :l", ['l' => (int)$lost['id']]));
});

test('person page: notes (@Hamza), They asked chips, fixed tags, logged Show, next step, new number after Wrong number', static function () use ($fresh): void {
    Kit::at('2026-11-17T10:30:00Z');
    $amy = Kit::staff('amy');
    $l = Kit::lead(['source' => 'website']);
    $n = $amy->post('/api/leads/' . $l['public_id'] . '/notes', ['text' => 'Wants evenings. @Hamza can we ring after 8?']);
    status(200, $n);
    eq('ask_hamza', $n->json()['flag']['kind']);
    eq('Wants evenings. @Hamza can we ring after 8?', $n->json()['activity']['text']);
    ok(Db::val('SELECT text_enc FROM activity WHERE public_id = :p', ['p' => $n->json()['activity']['id']]) !== 'Wants evenings.', 'note stored encrypted');
    $q = $amy->post('/api/leads/' . $l['public_id'] . '/questions', ['question_key' => 'Q_PRIVATE']);
    eq(['Yes, we\'ll offer private treatment as well. I\'ll make a note that you\'re interested.', 'asked_private'], [$q->json()['answer'], $q->json()['tag_added']]);
    eq('ask_hamza', $amy->post('/api/leads/' . $l['public_id'] . '/questions', ['question_key' => 'Q_OTHER'])->json()['opens']);
    ok(str_contains($amy->post('/api/leads/' . $l['public_id'] . '/questions', ['question_key' => 'Q_NUMBER'])->json()['answer'], 'form on our website'), '{signup_where}');
    $v = (int)$fresh($l)['version'];
    status(400, $amy->post('/api/leads/' . $l['public_id'] . '/tags', ['tag_key' => 'vip', 'version' => $v]), 'validation_failed');
    status(200, $amy->post('/api/leads/' . $l['public_id'] . '/tags', ['tag_key' => 'moved_away', 'version' => $v]));
    status(200, $amy->req('DELETE', '/api/leads/' . $l['public_id'] . '/tags/moved_away', ['version' => (int)$fresh($l)['version']]));
    // Show: one view_sensitive row per (view, person, field).
    Db::update('person', ['dob_enc' => KD\Core\Crypto::field('1984-08-12')], 'lead_id = :l', ['l' => (int)$l['id']]);
    $pid = (string)Db::val("SELECT public_id FROM person WHERE lead_id = :l", ['l' => (int)$l['id']]);
    $count = static fn() => (int)Db::val("SELECT COUNT(*) FROM audit WHERE action = 'view_sensitive' AND entity_id = :p", ['p' => $pid]);
    $r = $amy->post("/api/persons/$pid/reveal", ['field' => 'dob', 'view_id' => 'view-aaaa-1111']);
    eq(['1984-08-12', 'Sunday 12 August 1984'], [$r->json()['value'], $r->json()['words']]);
    $amy->post("/api/persons/$pid/reveal", ['field' => 'dob', 'view_id' => 'view-aaaa-1111']);
    eq(1, $count(), 'once per page view');
    $amy->post("/api/persons/$pid/reveal", ['field' => 'dob', 'view_id' => 'view-bbbb-2222']);
    eq(2, $count());
    $amyRow = array_values(array_filter(Kit::staff('owner')->get('/api/team')->json()['people'], static fn($x) => $x['user']['name'] === 'Amy'))[0];
    ok($amyRow['sensitive_views'] >= 2, 'counted in Team');
    // Next step: a call-back after her shift goes to Hamza; other follow-ups never land on a Sunday.
    $r = $amy->req('PUT', '/api/leads/' . $l['public_id'] . '/next-step', ['version' => (int)$fresh($l)['version'], 'type' => 'callback', 'at' => '2026-11-17T17:30:00Z', 'said' => 'after work']);
    status(200, $r);
    eq(['Hamza', '17:30 is after your shift, so it goes to Hamza.'], [$r->json()['assigned_to']['name'], $r->json()['message']]);
    $r = $amy->req('PUT', '/api/leads/' . $l['public_id'] . '/next-step', ['version' => (int)$fresh($l)['version'], 'type' => 'ring', 'at' => '2026-11-22T15:00:00Z']);
    eq('2026-11-23T15:00:00.000Z', $r->json()['lead']['next_step']['at'], 'Sunday → Monday');
    // A new number after Wrong number: back to To call, due now, and never another text (§5.6).
    $w = $fresh(Harness::$facts['wrong']);
    $texts = (int)Db::val("SELECT COUNT(*) FROM outbox WHERE action = 'send_text' AND lead_id = :l", ['l' => (int)$w['id']]);
    status(409, $amy->req('PATCH', '/api/leads/' . $w['public_id'], ['version' => (int)$w['version'] - 1, 'phone' => '07700 900999']), 'version_conflict');
    $p = $amy->req('PATCH', '/api/leads/' . $w['public_id'], ['version' => (int)$w['version'], 'phone' => '07700 900999']);
    status(200, $p);
    $w2 = $fresh($w);
    eq(['ok', 'tocall', 'ring'], [$w2['phone_status'], $w2['stage'], $w2['next_step_type']]);
    eq($texts, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE action = 'send_text' AND lead_id = :l", ['l' => (int)$w['id']]), 'no new text');
    eq(1, count(KD\Domain\ContactIndex::searchDigits('900999')), 'search index follows the new number');
});

test('Add someone: consent tick, duplicate check, details now; no text if complete; history "Added by Amy (phone)"', static function (): void {
    Kit::at('2026-11-17T10:40:00Z');
    $amy = Kit::staff('amy');
    $base = ['name' => 'Test Walk In', 'phone' => '07700 900888', 'email' => 'walkin@example.test', 'postcode' => 'ky1 1aa', 'source' => 'walk_in',
        'who_for' => 'adult', 'form_people' => 1, 'consent_how' => 'staff_in_person', 'marketing_opt_in' => false];
    status(400, $amy->post('/api/leads', $base), 'validation_failed');
    $dup = $amy->post('/api/leads', ['phone' => '07700 900611', 'consent_waiting_list' => true] + $base);
    status(409, $dup, 'duplicate');
    eq('same mobile', $dup->json()['matches'][0]['why']);
    $main = ['role' => 'main', 'dob' => '1970-01-02', 'address_line1' => '2 Example Lane', 'postcode' => 'KY1 1AA'];
    $r = $amy->post('/api/leads', ['consent_waiting_list' => true, 'persons' => [$main]] + $base);
    status(201, $r);
    $id = $r->json()['lead']['id'];
    eq('complete', $r->json()['lead']['stage'], 'On the list');
    $l = Db::one('SELECT * FROM `lead` WHERE public_id = :p', ['p' => $id]);
    eq([1, 'staff_in_person', 'KY1 1AA'], [(int)$l['manual'], $l['consent_source'], $l['postcode']]);
    eq(0, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND action = 'send_text' AND status <> 'cancelled'", ['l' => (int)$l['id']]), 'never a text: the one-text slot is taken and cancelled');
    eq(1, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND template_key = 'C1'", ['l' => (int)$l['id']]), 'the confirmation email (an email was given)');
    $hist = $amy->get("/api/leads/$id")->json()['history'];
    ok(in_array('Added by Amy (in person)', array_column($hist, 'label'), true), 'history label');
});

test('Sunday: no follow-ups; only a call-back while someone is rostered (D23)', static function (): void {
    Kit::at('2026-11-22T10:30:00Z');
    KD\Domain\Settings::put('sunday_calls', '0'); // the old rule, behind the setting since 6 Dec
    Db::exec("UPDATE `lead` SET next_step_at = '2027-01-04 10:00:00.000' WHERE is_practice = 0 AND next_step_type = 'callback'");
    $due = Kit::lead([]);
    $cb = Kit::lead(['stage' => 'callback', 'next_step_type' => 'callback', 'next_step_at' => Clock::db(new DateTimeImmutable('2026-11-22T10:35:00Z'))]);
    $owner = Kit::staff('owner');
    $q = $owner->get('/api/queue')->json();
    eq([$cb['public_id']], array_map(static fn($r) => $r['lead']['id'], $q['rows']), 'only the rostered call-back');
    eq(null, $q['closed_reason']);
    Db::exec("UPDATE `lead` SET next_step_type = 'ring' WHERE id = :id", ['id' => (int)$cb['id']]);
    $q = $owner->get('/api/queue')->json();
    eq([], $q['rows']);
    eq('sunday', $q['closed_reason']);
    $c = $owner->post('/api/queue/claim', [])->json();
    eq(null, $c['card']);
    eq('No follow-ups on Sundays.', $c['empty_text']);
    ok(str_starts_with((string)$owner->get('/api/today')->json()['sunday_text'], 'No follow-ups on Sundays.'), 'Today copy');
    KD\Domain\Settings::put('sunday_calls', '1');
});

test('Practice Patient: every button works, nothing reaches Claude or the numbers; the owner resets it', static function (): void {
    Kit::at('2026-11-23T09:00:00Z');
    $amy = Kit::staff('amy');
    $pid = (int)Db::val('SELECT id FROM `lead` WHERE is_practice = 1');
    $feed0 = (int)Db::val('SELECT COALESCE(MAX(seq), 0) FROM change_log');
    $c = $amy->post('/api/queue/claim', ['practice' => true]);
    status(200, $c);
    $card = $c->json()['card'];
    eq(true, $card['practice']);
    $d = $amy->post('/api/dials', ['lead_id' => $card['lead']['id'], 'lock_token' => $card['lock']['token'], 'number' => 'main', 'source' => 'tool_phone']);
    status(201, $d);
    eq(null, $d->json()['tel_url']);
    eq('Practice: this would ring 07700 900000', $d->json()['practice_text']);
    $l = Kit::fresh(['id' => $pid]);
    $r = $amy->post('/api/leads/' . $l['public_id'] . '/outcome', ['outcome' => 'no_answer', 'version' => (int)$l['version'], 'lock_token' => $card['lock']['token'], 'dial_id' => $d->json()['dial_id']]);
    status(200, $r);
    status(200, $amy->post('/api/activity/' . $r->json()['activity_id'] . '/undo', []));
    $w = $amy->post('/api/leads/' . $l['public_id'] . '/whatsapp', ['template_key' => 'W1', 'number' => 'main']);
    eq(null, $w->json()['wa_url']);
    $main = (string)Db::val("SELECT public_id FROM person WHERE lead_id = :l AND role = 'main'", ['l' => $pid]);
    $l = Kit::fresh(['id' => $pid]);
    $g = $amy->post('/api/leads/' . $l['public_id'] . '/details', ['version' => (int)$l['version'], 'source' => 'call', 'confirmed_read_back' => true,
        'persons' => [['id' => $main, 'dob' => '1990-01-01', 'address_line1' => '1 Practice Road', 'postcode' => 'KY1 1RW']]]);
    status(200, $g);
    eq(0, (int)Db::val('SELECT COUNT(*) FROM outbox WHERE lead_id = :l', ['l' => $pid]), 'nothing for Claude');
    eq(0, (int)Db::val('SELECT COUNT(*) FROM change_log WHERE seq > :s AND (entity_id = :e OR fields_json LIKE :like)', ['s' => $feed0, 'e' => $l['public_id'], 'like' => '%' . $l['public_id'] . '%']), 'nothing in the feed');
    eq(0, $amy->get('/api/my-day')->json()['dialled'], 'not in the numbers');
    $owner = Kit::staff('owner');
    status(403, $amy->post('/api/practice/reset', []), 'forbidden');
    $reset = $owner->post('/api/practice/reset', []);
    status(200, $reset);
    eq($l['public_id'], $reset->json()['lead_id']);
    eq(0, (int)Db::val('SELECT COUNT(*) FROM activity WHERE lead_id = :l', ['l' => $pid]));
    eq(['new', null], [Kit::fresh(['id' => $pid])['stage'], Db::val("SELECT dob_enc FROM person WHERE lead_id = :l AND role = 'main'", ['l' => $pid])]);
});

test('home screens: shell, Today, Overview (under 4 KB, initials only), My day, Team, Lists, People, search, Board', static function (): void {
    Kit::at('2026-11-23T10:00:00Z');
    $amy = Kit::staff('amy');
    $owner = Kit::staff('owner');
    $s = $amy->get('/api/shell', ['X-KD-Background' => '1']);
    status(200, $s);
    ok(isset($s->json()['counts']['ring_next'], $s->json()['counts']['my_callbacks_today']) && !isset($s->json()['counts']['needs_you']), 'reception counts');
    ok(isset($owner->get('/api/shell')->json()['counts']['needs_you']), 'owner counts');
    $etag = $s->header('etag');
    eq(304, $amy->get('/api/shell', ['If-None-Match' => (string)$etag, 'X-KD-Background' => '1'])->status, 'ETag / 304');
    $t = $amy->get('/api/today')->json();
    eq('Monday 23 November', $t['date_label']);
    eq(['callbacks-today', 'family-to-get', 'replies', 'new_since'], array_column($t['tiles'], 'key'));
    eq('new since Saturday', $t['tiles'][3]['label']);
    ok(!isset($t['needs_you']), 'Needs you is the owner\'s');
    $o = $owner->get('/api/overview');
    status(200, $o);
    ok(strlen($o->body) < 4096, 'Overview under 4 KB (' . strlen($o->body) . ' bytes)');
    $oj = $o->json();
    eq(['signups_today', 'cost_per_complete', 'people_complete', 'reply_time'], array_column($oj['tiles'], 'key'));
    ok(count($oj['needs_you']) <= 4 && $oj['needs_you_total'] >= count($oj['needs_you']), 'the four most urgent, with the total');
    ok($oj['tiles'][1]['value'] !== null || $oj['tiles'][1]['sub'] !== 'Waiting for ad data', 'ad data pushed by Claude is used');
    foreach ($oj['needs_you'] as $f) {
        if ($f['lead'] !== null) {
            ok((bool)preg_match('/^[A-Z?]\.([A-Z0-9]\.)?$/', $f['lead']['name']), 'initials only: ' . $f['lead']['name']);
        }
    }
    status(403, $amy->get('/api/overview'), 'forbidden');
    $team = $owner->get('/api/team')->json();
    ok(count($team['people']) >= 2 && isset($team['claude']['runs']), 'Team today');
    eq(array_keys(KD\Domain\Lists::LABELS), array_column($owner->get('/api/lists')->json()['lists'], 'key'), 'every §3.6 list for the owner');
    ok(!in_array('asked-private', array_column($amy->get('/api/lists')->json()['lists'], 'key'), true), 'asked-private is owner-only');
    $p = $amy->get('/api/people?list=missing-dob&per_page=5')->json();
    ok($p['total'] >= 1 && count($p['rows']) <= 5 && str_starts_with($p['header'], 'Missing date of birth'), 'a List');
    foreach ($p['rows'] as $row) {
        ok(!isset($row['dob']) && array_key_exists('age', $row), 'lists show age, never a DOB');
    }
    $sr = $amy->post('/api/search', ['q' => '0770 0900 999'])->json();
    eq('digits', $sr['kind']);
    eq(1, count($sr['rows']));
    ok(count($amy->post('/api/search', ['q' => 'rory'])->json()['rows']) >= 1, 'family members are searchable');
    ok(count($amy->post('/api/search', ['q' => 'ky11aa'])->json()['rows']) >= 1, 'postcode without the space');
    $none = $amy->post('/api/search', ['q' => '0770 0905'])->json();
    eq([], $none['rows']);
    eq(['phone' => '0770 0905'], $none['add_prefill']);
    eq("No one matches '0770 0905'. Try the last 6 digits of their number, or their postcode.", $none['empty_text']);
    $b = $amy->get('/api/board')->json();
    eq(['new', 'awaiting', 'tocall', 'callback', 'complete', 'booked', 'lost'], array_column($b['lanes'], 'stage'));
    eq([false, false, false, false, true, true, true], array_column($b['lanes'], 'folded'));
    eq('asked for a set time', $b['lanes'][3]['hint']);
    // Board guards: On the list refused while anything is missing; Booked in refused before opening.
    $l = Kit::lead(['form_people' => 2, 'form_who_for' => 'family']);
    $r = $amy->post('/api/leads/' . $l['public_id'] . '/stage', ['stage' => 'complete', 'version' => (int)$l['version']]);
    status(422, $r, 'not_allowed_now');
    eq("Still missing Test's DOB.", $r->json()['detail']);
    status(422, $amy->post('/api/leads/' . $l['public_id'] . '/stage', ['stage' => 'booked', 'version' => (int)$l['version']]), 'not_allowed_now');
    status(400, $amy->post('/api/leads/' . $l['public_id'] . '/stage', ['stage' => 'lost', 'version' => (int)$l['version']]), 'validation_failed');
    $mv = $amy->post('/api/leads/' . $l['public_id'] . '/stage', ['stage' => 'lost', 'lost_reason' => 'moved_away', 'version' => (int)$l['version']]);
    status(200, $mv);
    status(200, $amy->post('/api/activity/' . $mv->json()['activity_id'] . '/undo', [])); // a stage move can be undone
    eq('tocall', Kit::fresh($l)['stage']);
});

test('They rang us; + Add family member; details that differ from Dentally are proposed, never overwritten (§5.3)', static function () use ($fresh): void {
    Kit::at('2026-11-23T10:30:00Z');
    $amy = Kit::staff('amy');
    // They rang us: not an attempt, but a reach; the cool-off doesn't apply; no dial or lock.
    $l = Kit::lead(['name' => 'Test Inbound Caller', 'form_people' => 2, 'form_who_for' => 'family', 'attempts_since_reached' => 2,
        'last_contact_at' => Clock::db(Clock::now()->modify('-30 minutes')), 'last_contact_channel' => 'call', 'last_contact_by' => (string)Kit::amyId()]);
    $r = $amy->post('/api/leads/' . $l['public_id'] . '/inbound-call', ['version' => (int)$l['version'], 'outcome' => 'callback', 'extra' => ['at' => '2026-11-23T15:00:00Z']]);
    status(200, $r);
    $x = $fresh($l);
    eq([0, 'callback', 0], [(int)$x['attempts_today'], $x['stage'], (int)$x['attempts_since_reached']]);
    eq('call_in', Db::val('SELECT kind FROM activity WHERE public_id = :p', ['p' => $r->json()['activity_id']]));
    eq(0, (int)Db::val('SELECT COUNT(*) FROM dial WHERE lead_id = :l', ['l' => (int)$l['id']]), 'not a dial');
    // + Add family member.
    $a = $amy->post('/api/leads/' . $l['public_id'] . '/persons', ['version' => (int)$fresh($l)['version'], 'person' => ['first_name' => 'Ailsa', 'last_name' => 'Caller', 'dob' => '2012-04-04']]);
    status(200, $a);
    eq(['Ailsa', 'pending', true], [$a->json()['person']['first_name'], $a->json()['person']['dentally']['status'], $a->json()['person']['is_child']]);
    eq(0, $a->json()['lead']['placeholders']);
    // Already ✓ in Dentally with a different DOB: kept, a flag asks, "Use new" sends an update.
    $main = Db::one("SELECT * FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$l['id']]);
    Db::update('person', ['dob_enc' => KD\Core\Crypto::field('1984-08-21'), 'dob_hmac' => KD\Core\Crypto::blindIndex('dob', '1984-08-21'), 'birth_year' => 1984,
        'dentally_status' => 'in_dentally', 'dentally_patient_id' => '61000'], 'id = :id', ['id' => (int)$main['id']]);
    $p = $amy->req('PATCH', '/api/persons/' . $main['public_id'], ['version' => (int)$main['version'], 'dob' => '1984-08-12']);
    status(200, $p);
    eq('in_dentally', $p->json()['person']['dentally']['status'], 'not overwritten');
    $dob = static fn() => KD\Domain\Household::hydrate(Db::one('SELECT * FROM person WHERE id = :id', ['id' => (int)$main['id']]))['dob'];
    eq('1984-08-21', $dob());
    $flag = Db::one("SELECT * FROM flag WHERE kind = 'details_differ' AND person_id = :p AND resolved_at IS NULL", ['p' => (int)$main['id']]);
    ok($flag !== null, 'details_differ flag');
    $fv = KD\Domain\Views::flag($flag);
    eq(['use_new', 'keep_dentally'], array_column($fv['actions'], 'key'));
    ok(str_contains((string)$fv['text'], 'Amy took 12/08/1984, Dentally has 21/08/1984'), (string)$fv['text']);
    status(200, $amy->post('/api/flags/' . $flag['public_id'] . '/resolve', ['action' => 'use_new', 'version' => (int)$flag['version']]));
    eq('1984-08-12', $dob());
    eq('pending', Db::val('SELECT dentally_status FROM person WHERE id = :id', ['id' => (int)$main['id']]));
    $c = Kit::claude('POST', '/api/v1/outbox/claim', ['limit' => 50, 'actions' => ['push_dentally']]);
    $mine = array_values(array_filter($c->json()['items'], static fn($i) => $i['person_id'] === $main['public_id']));
    eq(1, count($mine));
    eq('update', $mine[0]['payload']['mode'], 'an update for someone already in Dentally');
    eq('1984-08-12', $mine[0]['payload']['person']['dob']);
});

test('every remaining screen route answers: filters, history cursor, call-back check, script, Ask Hamza, contact events', static function (): void {
    Kit::at('2026-11-23T11:00:00Z');
    $amy = Kit::staff('amy');
    $owner = Kit::staff('owner');
    foreach (['/api/people?stage=tocall&sort=name', '/api/people?missing=family&sort=signed_up', '/api/people?source=facebook&who=me',
                 '/api/people?who=unassigned&signed_up=7d&allowed=call', '/api/flags?open=1',
                 '/api/callback-options?at=' . rawurlencode('2026-11-23T17:30:00Z'), '/api/my-day', '/api/lists', '/api/board?owner=me&missing=dob&source=facebook'] as $path) {
        status(200, $amy->get($path));
    }
    status(200, $amy->post('/api/people', ['q' => 'test', 'page' => 2, 'per_page' => 10]));
    status(400, $amy->get('/api/people?list=nonsense'), 'validation_failed');
    status(403, $amy->get('/api/people?list=asked-private'), 'forbidden');
    status(200, $owner->get('/api/team?day=yesterday'));
    $chk = $amy->get('/api/callback-options?at=' . rawurlencode('2026-11-23T17:30:00Z'))->json()['check'];
    eq([true, 'Hamza'], [$chk['ok'], $chk['assignee']['name']]);
    $l = Kit::lead(['name' => 'Test Smoke Person', 'form_people' => 2, 'form_who_for' => 'family', 'email' => 'smoke@example.test']);
    $sc = $amy->get('/api/script?lead_id=' . $l['public_id'])->json();
    eq(['S1', 'S2', 'S3', 'S4', 'S5'], array_column($sc['sections'], 'key'), 'family section when the form said family');
    eq('V1', $sc['voicemail']['key']);
    eq(10, count($sc['answers'])); // the nine of §12.4 and Delete my details (0021)
    ok(str_contains($sc['never_say'], 'No opening date or month'), 'never-say strip');
    for ($i = 0; $i < 55; $i++) {
        KD\Domain\Activity::add((int)$l['id'], 'note', ['text' => "synthetic note $i"]);
    }
    $p1 = $amy->get('/api/leads/' . $l['public_id'])->json();
    eq(50, count($p1['history']));
    ok($p1['history_next'] !== null, 'a cursor');
    $p2 = $amy->get('/api/leads/' . $l['public_id'] . '?before=' . $p1['history_next'])->json();
    eq(5, count($p2['history']), 'the other 5 of 55');
    eq(null, $p2['history_next']);
    $ah = $amy->post('/api/leads/' . $l['public_id'] . '/ask-hamza', ['note' => 'Can a carer ring on her behalf?']);
    status(200, $ah);
    eq('ask_hamza', $ah->json()['flag']['kind']);
    $ce = Kit::claude('POST', '/api/v1/leads/' . $l['public_id'] . '/contact-events', ['kind' => 'email_bounced', 'at' => '2026-11-23T10:59:00Z']);
    status(200, $ce);
    eq('bounced', $ce->json()['lead']['email_status']);
    eq('Email bounced', $amy->get('/api/leads/' . $l['public_id'])->json()['lead']['allowed']['reasons']['email']);
    status(422, $amy->post('/api/leads/' . $l['public_id'] . '/email', ['template_key' => 'E1']), 'not_allowed_now');
});

test('house rules on every path: Stop, the window and 2 tries a day for "another phone"; unlogged dials count; staff email window; call-backs', static function () use ($claim, $dial, $outcome, $fresh): void {
    Kit::at('2026-11-23T11:30:00Z');
    $amy = Kit::staff('amy');
    // Stop: no call-back from another phone, from an inbound call, or from a flag action.
    $st = Kit::lead(['stop_all' => 1, 'stage' => 'tocall']);
    status(422, $outcome($amy, $st, 'callback', ['at' => '2026-11-23T16:30:00Z'], null, null, ['dial_source' => 'other_phone']), 'stop_on');
    status(422, $amy->post('/api/leads/' . $st['public_id'] . '/inbound-call', ['version' => (int)$fresh($st)['version'], 'outcome' => 'callback', 'extra' => ['at' => '2026-11-23T16:30:00Z']]), 'stop_on');
    $f = KD\Domain\Flags::raise('missed_callback', ['lead_id' => (int)$st['id'], 'assignee' => 'anyone', 'dedupe_key' => 'test:' . $st['public_id'], 'text' => 'Missed call-back (synthetic)']);
    $fv = (int)Db::val('SELECT version FROM flag WHERE id = :id', ['id' => (int)$f['id']]);
    status(422, $amy->post('/api/flags/' . $f['public_id'] . '/resolve', ['action' => 'ring_now', 'version' => $fv]), 'stop_on');
    eq([null, $st['next_step_at']], [$fresh($st)['next_step_user_id'], $fresh($st)['next_step_at']], 'nothing changed');
    status(200, $outcome($amy, $st, 'stop', ['channels' => ['all'], 'how' => 'phone'], null, null, ['dial_source' => 'other_phone'])); // what they said is still logged
    // Another phone: a 3rd try today is refused, as POST /api/dials refuses it.
    $two = Kit::lead(['attempts_today' => 2, 'attempts_today_date' => '2026-11-23']);
    status(422, $outcome($amy, $two, 'no_answer', [], null, null, ['dial_source' => 'other_phone']), 'tries_exhausted');
    // Dials with no outcome count as tries: two unlogged dials and the third is refused; the person waits in Finish these.
    $u = Kit::lead([]);
    for ($i = 0; $i < 2; $i++) {
        $card = $claim($amy, $u);
        $dial($amy, $card);
        Kit::advance('+11 minutes');
        Jobs::finishThese();
        $amy = Kit::staff('amy');
    }
    $card = $claim($amy, $u);
    status(422, $amy->post('/api/dials', ['lead_id' => $u['public_id'], 'lock_token' => $card['lock']['token'], 'number' => 'main', 'source' => 'tool_phone']), 'tries_exhausted');
    status(204, $amy->post('/api/locks/' . $u['public_id'] . '/release', ['lock_token' => $card['lock']['token']]));
    $hidden = array_column(array_map(static fn($h) => ['id' => $h['lead']['id'], 'reason' => $h['reason']], $amy->get('/api/queue/hidden')->json()['rows'] ?? []), 'reason', 'id');
    ok(in_array($hidden[$u['public_id']] ?? null, ['tries_today', 'finish_these'], true), 'not back in the queue: ' . json_encode($hidden[$u['public_id']] ?? null));
    $one = Kit::lead([]);
    $card = $claim($amy, $one);
    $dial($amy, $card);
    Kit::advance('+11 minutes');
    Jobs::finishThese();
    $amy = Kit::staff('amy');
    $hidden = array_column(array_map(static fn($h) => ['id' => $h['lead']['id'], 'reason' => $h['reason']], $amy->get('/api/queue/hidden')->json()['rows'] ?? []), 'reason', 'id');
    eq('finish_these', $hidden[$one['public_id']] ?? null, 'rang, outcome not logged: hidden until logged');
    // Got details on a call with family still owed: the text is no longer needed (§4.5), even before the household is complete.
    $fam = Kit::lead(['form_people' => 3, 'form_who_for' => 'family', 'stage' => 'tocall', 'email' => 'fam.owed@example.test']);
    Db::insert('outbox', ['public_id' => \KD\Core\Ulid::new(), 'lead_id' => (int)$fam['id'], 'action' => 'send_text', 'template_key' => 'T1', 'idempotency_key' => 'legacy-text:' . $fam['public_id'],
        'created_at' => Clock::db(), 'created_by' => 'system', 'not_before' => Clock::db(Clock::now()->modify('+30 minutes')), 'status' => 'queued']);
    $main = (string)Db::val("SELECT public_id FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$fam['id']]);
    $card = $claim($amy, $fam);
    $d = $dial($amy, $card);
    $r = $outcome($amy, $fam, 'got_details', ['details' => ['persons' => [['id' => $main, 'dob' => '1984-08-12', 'address_line1' => '14 Example Road', 'postcode' => 'KY1 1AA']], 'confirmed_read_back' => true]], $d, $card['lock']['token']);
    status(200, $r);
    eq(false, $r->json()['details']['household_complete']);
    eq([1, 'cancelled'], [(int)$fresh($fam)['text_skip'], Db::val("SELECT status FROM outbox WHERE lead_id = :l AND action = 'send_text'", ['l' => (int)$fam['id']])]);
    // Staff email: inside the window only (and the Email button says so outside it).
    $e = Kit::lead(['email' => 'window.email@example.test']);
    $ok = $amy->post('/api/leads/' . $e['public_id'] . '/email', ['template_key' => 'E3']);
    status(200, $ok);
    ok(is_array($ok->json()['warnings'] ?? null), 'warnings, as for WhatsApp');
    Kit::at('2026-11-23T21:30:00Z');
    $amy = Kit::staff('amy');
    status(422, $amy->post('/api/leads/' . $e['public_id'] . '/email', ['template_key' => 'E3']), 'outside_window');
    eq([false, 'Messages open at 08:00'], [$amy->get('/api/leads/' . $e['public_id'])->json()['lead']['allowed']['email'], $amy->get('/api/leads/' . $e['public_id'])->json()['lead']['allowed']['reasons']['email']]);
    status(422, $outcome($amy, Kit::lead([]), 'no_answer', [], null, null, ['dial_source' => 'other_phone']), 'outside_window');
    // Call-backs today: Hamza's is on Amy's list with his name, and she can take it without rebooking it.
    Kit::at('2026-11-24T09:00:00Z');
    $amy = Kit::staff('amy');
    $hz = Kit::lead(['stage' => 'callback', 'next_step_type' => 'callback', 'next_step_at' => Clock::db(new DateTimeImmutable('2026-11-24T09:30:00Z')),
        'next_step_user_id' => Kit::ownerId(), 'callback_booked_by' => Kit::ownerId(), 'callback_said' => 'after nine']);
    $cbs = array_values(array_filter($amy->get('/api/today')->json()['callbacks_today'], static fn($c) => $c['lead']['id'] === $hz['public_id']));
    eq(1, count($cbs), "Hamza's call-back is on Amy's Today");
    eq(['Hamza', 'theirs'], [$cbs[0]['assigned_to']['name'] ?? null, $cbs[0]['status']]);
    $amyPub = (string)Db::val('SELECT public_id FROM `user` WHERE id = :id', ['id' => Kit::amyId()]);
    $t = $amy->req('PUT', '/api/leads/' . $hz['public_id'] . '/next-step', ['version' => (int)$fresh($hz)['version'], 'type' => 'callback', 'at' => '2026-11-24T09:30:00Z', 'user_id' => $amyPub]);
    status(200, $t);
    $x = $fresh($hz);
    eq([Kit::amyId(), Kit::ownerId(), 'after nine'], [(int)$x['next_step_user_id'], (int)$x['callback_booked_by'], KD\Domain\FreeText::get($x, 'callback_said')], 'taken, still booked by Hamza');
});

test('no answer on a call-back missed by a day moves it to the next working day after now, not into the past', static function () use ($ring, $fresh): void {
    Kit::at('2026-11-24T09:40:00Z'); // Tue; the call-back was Mon 08:30 (staff off, or the Thursday switch)
    $amy = Kit::staff('amy');
    $cb = Kit::lead(['name' => 'Eilidh Sampleford', 'stage' => 'callback', 'next_step_type' => 'callback',
        'next_step_at' => Clock::db(new DateTimeImmutable('2026-11-23T08:30:00Z')), 'next_step_user_id' => Kit::amyId()]);
    $row = array_values(array_filter($amy->get('/api/queue')->json()['rows'], static fn($r) => $r['lead']['id'] === $cb['public_id']));
    eq(1, count($row), 'in the queue');
    eq('Call-back missed, was Yesterday 08:30', $row[0]['why_now']['text'], 'not "1510 min late"');
    $r = $ring($amy, $cb, 'no_answer');
    status(200, $r);
    eq('2026-11-25 08:30:00.000', $fresh($cb)['next_step_at'], 'Wed 08:30: the same time, the first working day after now');
    ok(str_contains((string)$r->json()['toast'], 'call-back moved to Tomorrow 08:30'), (string)$r->json()['toast']);
    $again = array_values(array_filter($amy->get('/api/queue')->json()['rows'], static fn($x) => $x['lead']['id'] === $cb['public_id'] && $x['lead']['lock'] === null));
    eq([], $again, 'not served again a minute later');
});

test('the audit log has the domain writes and the chain still verifies', static function (): void {
    foreach (['lead_create', 'import_lead', 'outcome', 'stage_change', 'stop_set', 'stop_undo', 'lock_claim', 'lock_break', 'dial_start',
                 'person_details', 'view_sensitive', 'outbox_queue', 'outbox_claim', 'outbox_complete', 'outbox_cancel', 'activity_undo',
                 'message_compose', 'message_confirm', 'note_add', 'flag_raise', 'flag_resolve', 'practice_reset', 'dentally_status'] as $a) {
        ok((int)Db::val('SELECT COUNT(*) FROM audit WHERE action = :a', ['a' => $a]) > 0, "audit has $a");
    }
    $v = KD\Core\Audit::verify(true);
    ok($v['ok'], 'chain verifies: ' . json_encode($v));
    // No personal values in the hashed JSON of the domain rows.
    $blob = implode("\n", array_map(static fn($r) => $r['before_json'] . $r['after_json'], Db::all("SELECT before_json, after_json FROM audit WHERE action IN ('lead_create','person_details','import_lead','note_add')")));
    foreach (['900611', '900888', '1984-08-12', '14 Example Road', 'walkin@example.test', '@Hamza'] as $needle) {
        ok(!str_contains($blob, $needle), "no $needle in audit JSON");
    }
});

/** Fire the same POST from several signed-in clients at the same moment. @return list<int> status codes */
function parallel_post(array $clients, string $path, array $body): array
{
    $mh = curl_multi_init();
    $hs = [];
    foreach ($clients as $c) {
        $h = ['Accept: application/json', 'Content-Type: application/json', 'Origin: ' . $c->origin, 'X-CSRF-Token: ' . $c->csrf, 'X-KD-Test-Now: ' . Harness::nowIso(),
            'Cookie: ' . implode('; ', array_map(static fn($k, $v) => "$k=$v", array_keys($c->cookies), $c->cookies))];
        $ch = curl_init($c->base . $path);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_TIMEOUT => 30]);
        curl_multi_add_handle($mh, $ch);
        $hs[] = $ch;
    }
    do {
        $st = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh);
        }
    } while ($running && $st === CURLM_OK);
    $codes = [];
    foreach ($hs as $ch) {
        $codes[] = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return $codes;
}

test('call hours off (Hamza, 6 Dec, the default): Calls open outside the window and on Sundays; texts and Claude keep the real hours', static function (): void {
    Kit::at('2026-11-24T09:41:00Z');
    $owner = Kit::staff('owner');
    // Narrow the window so 09:41 is outside it.
    KD\Domain\Settings::put('calling_window_start', '10:00');
    KD\Domain\Settings::put('call_hours', '1');
    eq(false, KD\Domain\CallingWindow::isOpen(), 'window on: closed at 09:41');
    eq('outside_window', $owner->get('/api/queue')->json()['closed_reason']);
    KD\Domain\Settings::put('call_hours', '0');
    eq(true, KD\Domain\CallingWindow::isOpen(), 'call hours off: open');
    eq(null, $owner->get('/api/queue')->json()['closed_reason']);
    eq(true, KD\Domain\CallingWindow::status()['open']);
    eq(false, KD\Domain\CallingWindow::windowStatus()['open'], "Claude's outbox still uses the real window");
    // Sundays: no "no follow-ups" rule by default.
    $sun = new DateTimeImmutable('2026-11-29T15:00:00Z');
    eq(false, KD\Domain\Hours::noFollowUps($sun), 'sunday_calls on by default');
    KD\Domain\Settings::put('sunday_calls', '0');
    eq(true, KD\Domain\Hours::noFollowUps($sun));
    KD\Domain\Settings::put('sunday_calls', '1');
    eq(false, KD\Domain\CallingWindow::textOpen(new DateTimeImmutable('2026-11-29T10:30:00Z')), 'texts still not before 11:00 on Sunday');
    KD\Domain\Settings::put('calling_window_start', '08:00');
    KD\Domain\Settings::put('call_hours', '1');
});
