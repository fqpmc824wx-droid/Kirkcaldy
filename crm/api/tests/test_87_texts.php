<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/DomainKit.php';

use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Domain\HouseRules;
use KD\Domain\Templates;
use KD\Domain\Texts;
use KDTest\Harness;
use KDTest\Kit;

/**
 * Staff texts through the Dentally outbox (owner, 14 Nov ~10:05; CONTRACT §9.22, §12.2.7–9),
 * Tuesday 24 Nov onwards: the 160-character and wording checks, the person-level blocks, one
 * waiting at a time, the 3-per-person cap with the owner's re-auth override, Claude's claim
 * (re-checks, 08:00–21:00, Pause), complete with Dentally's SMS id, fail with a reason, cancel,
 * the audit hiding the words, the change feed, and the Practice Patient. Synthetic people only.
 */

$inDentally = static function (array $lead, string $id = '61001'): void {
    Db::exec("UPDATE person SET dentally_patient_id = :d, dentally_status = 'in_dentally' WHERE lead_id = :l AND role = 'main'", ['d' => $id, 'l' => (int)$lead['id']]);
};
$send = static function (string $who, array $lead, array $body) {
    return Kit::staff($who)->post('/api/leads/' . $lead['public_id'] . '/texts', $body);
};
$claimTexts = static function (): array {
    $r = Kit::claude('POST', '/api/v1/outbox/claim', ['limit' => 20, 'actions' => ['staff_text']]);
    status(200, $r);
    return $r->json();
};
$panel = static function (string $who, array $lead): array {
    $r = Kit::staff($who)->get('/api/leads/' . $lead['public_id']);
    status(200, $r);
    return $r->json()['lead']['texts'];
};

test('texts: the six templates pass the house rules and fit one text; emoji, 161 characters and banned wording are refused', static function (): void {
    Kit::at('2026-11-24T10:00:00Z');
    $lead = Kit::lead(['name' => 'Alexanderina Testperson']); // a 12-letter first name
    $keys = [];
    foreach (Templates::approved('sms') as $t) {
        $keys[] = $t['template_key'];
        eq([], HouseRules::check((string)$t['body'], 'staff_text'), $t['template_key'] . ' literal');
        $body = Templates::render($t, $lead)['body'];
        eq([], HouseRules::smsProblems(Texts::normalise($body)), $t['template_key'] . ' rendered for a 12-letter name');
        ok(HouseRules::gsm7Length($body) <= 160, $t['template_key'] . ' fits one text');
    }
    eq(Texts::TEMPLATES, $keys, 'X1–X6 in order');
    $codes = static fn(string $t) => array_column(HouseRules::smsProblems(Texts::normalise($t)), 'code');
    eq(['empty'], $codes('   '));
    ok(in_array('sms_chars', $codes('Hi Test, thanks 😊'), true), 'emoji');
    ok(in_array('sms_chars', $codes('Hi `Test`'), true), 'a backtick is not GSM-7');
    ok(in_array('too_long', $codes(str_repeat('a', 161)), true), '161 characters');
    eq([], $codes(str_repeat('a', 160)), '160 is fine');
    ok(in_array('too_long', $codes(str_repeat('a', 155) . '[]{}'), true), 'brackets count twice (GSM-7 extension)');
    ok(!in_array('sms_chars', $codes('Hi Test, the £ sign is one plain character'), true), 'the pound sign is plain (prices are a separate rule)');
    ok(in_array('banned', $codes("We're taking on NHS patients"), true), 'taking on');
    ok(in_array('banned', $codes('We can register you now'), true), 'register');
    ok(in_array('banned', $codes('Only limited places left'), true), 'limited');
    ok(in_array('dates', $codes('We open in January'), true), 'opening date');
    ok(in_array('private', $codes('We do private treatment too'), true), 'private');
    ok(in_array('texting', $codes('Just text us back'), true), 'text us');
    ok(in_array('nhs_wording', $codes('We are an NHS clinic'), true), 'NHS wording');
    eq("Hi Test, it's us - thanks...", Texts::normalise("Hi Test, it\u{2019}s us \u{2013} thanks\u{2026}"), 'curly quotes, dashes and ellipses become plain');
});

test('texts: blocked in plain English for Stop, wrong number, landline, no mobile, Not going ahead, Phone not working and not in Dentally', static function () use ($inDentally, $send): void {
    Kit::at('2026-11-24T10:10:00Z');
    Kit::ensureStaff();
    $body = ['template_key' => 'X6', 'body' => "Hi Test, it's Kirkcaldy Dental & Implant Clinic. Thanks!"];
    $cases = [
        'not_in_dentally' => [Kit::lead([]), false],
        'stop_on' => [Kit::lead(['stop_all' => 1, 'stop_at' => Clock::db(), 'stop_how' => 'phone', 'stop_by' => 'system']), true],
        'wrong_number' => [Kit::lead(['phone_status' => 'wrong']), true],
        'landline' => [Kit::lead(['phone' => '+441632960123']), true],
        'no_mobile' => [Kit::lead(['phone' => null, 'email' => 'no.mobile@example.test']), true],
        'not_going_ahead' => [Kit::lead(['stage' => 'lost', 'lost_reason' => 'has_dentist']), true],
    ];
    $pnw = Kit::lead([]);
    Db::exec("INSERT INTO lead_tag (lead_id, tag_key, created_at, created_by) VALUES (:l, 'phone_not_working', :t, 'system')", ['l' => (int)$pnw['id'], 't' => Clock::db()]);
    $cases['phone_not_working'] = [$pnw, true];
    foreach ($cases as $code => [$lead, $dentally]) {
        if ($dentally) {
            $inDentally($lead);
        }
        $r = $send('amy', $lead, $body);
        status(422, $r, 'text_blocked');
        eq($code, $r->json()['reason'], "reason for $code");
        eq(Texts::REASON[$code], $r->json()['detail'], "plain words for $code");
        $gr = Kit::staff('amy')->get('/api/leads/' . $lead['public_id']);
        status(200, $gr);
        $p = $gr->json()['lead']['texts'];
        eq(false, $p['allowed'], "panel off for $code");
        eq($code, $p['blocked']['code']);
        eq([], $p['templates'], 'no templates while blocked');
    }
    // Another sign-up with the same mobile said stop: no texts on this one either (L1, per person).
    $phone = Kit::nextPhone();
    Kit::lead(['phone' => $phone, 'stop_all' => 1, 'stop_at' => Clock::db(), 'stop_how' => 'phone', 'stop_by' => 'system']);
    $twin = Kit::lead(['phone' => $phone]);
    $inDentally($twin);
    $r = $send('amy', $twin, $body);
    status(422, $r, 'text_blocked');
    eq('stop_on', $r->json()['reason']);
    eq(0, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE action = 'staff_text'"), 'nothing queued');
});

test('texts: Amy queues one (audited, words hidden, no personal values in the feed); one waits at a time; she can cancel it', static function () use ($inDentally, $send, $panel): void {
    Kit::at('2026-11-24T10:20:00Z');
    $lead = Kit::lead(['name' => 'Morven Testtext']);
    $inDentally($lead, '61010');
    $p = $panel('amy', $lead);
    eq(true, $p['allowed']);
    eq(3, $p['cap']);
    eq(['X1', 'X2', 'X3', 'X4', 'X5', 'X6'], array_column($p['templates'], 'key'));
    ok(str_starts_with($p['templates'][0]['body'], 'Hi Morven, thanks for joining'), 'templates filled with the first name');
    // Words are checked: 400 with the plain-English problem.
    $r = $send('amy', $lead, ['template_key' => 'X6', 'body' => 'Hi Morven 😊 we are taking on NHS patients']);
    status(400, $r, 'validation_failed');
    ok(count($r->json()['problems']) >= 2, 'every problem listed');
    ok(str_contains($r->json()['fields']['body'], 'Plain letters only'), $r->json()['fields']['body']);
    // A good one (curly apostrophe from a phone keyboard is made plain).
    $words = "Hi Morven, it\u{2019}s Kirkcaldy Dental & Implant Clinic. Please reply with the first line of your address.";
    $r = $send('amy', $lead, ['template_key' => 'X3', 'body' => $words]);
    status(200, $r);
    $t = $r->json()['text'];
    eq('waiting', $t['status']);
    eq('Waiting to send', $t['label']);
    eq("Hi Morven, it's Kirkcaldy Dental & Implant Clinic. Please reply with the first line of your address.", $t['body']);
    eq('Amy', $t['by']['name']);
    eq(true, $t['can_cancel']);
    eq(1, $r->json()['texts']['waiting']);
    eq('already_waiting', $r->json()['texts']['blocked']['code']);
    $row = Db::one('SELECT * FROM outbox WHERE public_id = :p', ['p' => $t['id']]);
    eq('staff_text', $row['action']);
    eq($t['body'], Crypto::decrypt($row['body_enc']), 'the words are stored encrypted');
    ok(!str_contains((string)$row['payload_json'], 'Morven'), 'payload_json holds no personal values');
    // Audit: the words are hidden (encrypted in audit_value), the rest is plain.
    $a = Db::one("SELECT * FROM audit WHERE action = 'text_queue' AND entity_id = :p", ['p' => $t['id']]);
    ok($a !== null && !str_contains((string)$a['after_json'], 'Morven') && str_contains((string)$a['after_json'], '"$v"'), 'audit hides the words');
    eq('user', $a['actor_type']);
    // The change feed says a staff text is queued, with no words.
    $feed = Db::one("SELECT * FROM change_log WHERE entity = 'outbox' AND entity_id = :p", ['p' => $t['id']]);
    ok($feed !== null && str_contains((string)$feed['fields_json'], 'staff_text') && !str_contains((string)$feed['fields_json'], 'Morven'), 'feed');
    // Only one waiting at a time.
    $r = $send('amy', $lead, ['template_key' => 'X2', 'body' => 'Hi Morven, reminder from Kirkcaldy Dental & Implant Clinic.']);
    status(422, $r, 'text_blocked');
    eq('already_waiting', $r->json()['reason']);
    // The timeline has it, with the words.
    $h = Kit::staff('amy')->get('/api/leads/' . $lead['public_id'])->json()['history'];
    ok(str_starts_with($h[0]['label'], 'Text queued for Claude'), $h[0]['label']);
    // She cancels it while it waits.
    $c = Kit::staff('amy')->post('/api/texts/' . $t['id'] . '/cancel', []);
    status(200, $c);
    eq('not_sent', $c->json()['text']['status']);
    eq(Texts::REASON['cancelled_by_staff'], $c->json()['text']['reason']);
    eq(0, $c->json()['texts']['waiting']);
    status(422, Kit::staff('amy')->post('/api/texts/' . $t['id'] . '/cancel', []), 'not_allowed_now');
});

test('texts: Claude claims it (re-checks, the payload with the Dentally id) and completes it with Dentally\'s SMS id', static function () use ($inDentally, $send, $panel, $claimTexts): void {
    Kit::at('2026-11-24T10:30:00Z');
    $lead = Kit::lead(['name' => 'Kenna Testsent']);
    $inDentally($lead, '61020');
    $r = $send('amy', $lead, ['template_key' => 'X1', 'body' => 'Hi Kenna, thanks for joining the Kirkcaldy Dental & Implant Clinic waiting list! Please reply with your date of birth and the first line of your address.']);
    status(200, $r);
    $id = $r->json()['text']['id'];
    // Complete before claim is refused: Claude sends nothing it hasn't claimed.
    status(422, Kit::claude('POST', "/api/v1/outbox/$id/complete", ['result' => 'sent', 'provider_ref' => 'sms-1']), 'not_allowed_now');
    $c = $claimTexts();
    $item = null;
    foreach ($c['items'] as $i) {
        if ($i['id'] === $id) {
            $item = $i;
        }
    }
    ok($item !== null, 'claimed');
    eq('staff_text', $item['action']);
    eq('61020', $item['payload']['dentally_patient_id']);
    ok(str_starts_with((string)$item['payload']['to'], '+447700900'), 'E.164 mobile');
    eq(153, $item['payload']['chars']);
    eq('Amy', $item['payload']['queued_by']);
    eq(['start' => '08:00', 'end' => '21:00', 'sunday_start' => '11:00', 'timezone' => 'Europe/London'], $item['payload']['send_between']);
    eq('sending', $panel('amy', $lead)['items'][0]['status']);
    status(422, Kit::staff('amy')->post("/api/texts/$id/cancel", []), 'not_allowed_now'); // too late: Claude has it
    // Complete needs Dentally's SMS id.
    status(400, Kit::claude('POST', "/api/v1/outbox/$id/complete", ['result' => 'sent', 'sent_at' => Harness::nowIso()]), 'validation_failed');
    $done = Kit::claude('POST', "/api/v1/outbox/$id/complete", ['result' => 'sent', 'sent_at' => Harness::nowIso(), 'provider_ref' => 'dentally-sms-77001']);
    status(200, $done);
    eq('done', $done->json()['status']);
    $p = $panel('amy', $lead);
    eq('sent', $p['items'][0]['status']);
    ok(str_starts_with($p['items'][0]['label'], 'Sent '), $p['items'][0]['label']);
    eq(1, $p['sent']);
    eq(0, $p['waiting']);
    eq(true, $p['allowed'], 'a second text is allowed (1 of 3)');
    $l = Kit::fresh($lead);
    eq('text', $l['last_contact_channel'], 'a sent text starts the cool-off');
    eq((string)Kit::amyId(), $l['last_contact_by'], 'credited to Amy, who wrote it');
    eq(null, $l['text_sent_at'], 'the one opener is untouched');
    $res = json_decode((string)Db::val('SELECT result_json FROM outbox WHERE public_id = :p', ['p' => $id]), true);
    eq('dentally-sms-77001', $res['provider_ref']);
    $h = Kit::staff('amy')->get('/api/leads/' . $lead['public_id'])->json()['history'];
    eq('Text sent through Dentally', $h[0]['label']);
    eq(true, $h[0]['claude'], '◆ Claude');
});

test('texts: 3 per person; reception is stopped; the owner may send a 4th only after re-auth', static function () use ($inDentally, $send, $panel, $claimTexts): void {
    Kit::at('2026-11-24T11:00:00Z');
    $lead = Kit::lead(['name' => 'Ailsa Testcap']);
    $inDentally($lead, '61030');
    $words = "Hi Ailsa, it's Kirkcaldy Dental & Implant Clinic. Thanks for your details! Please reply with your house number and street name.";
    for ($i = 1; $i <= 3; $i++) {
        $r = $send('amy', $lead, ['template_key' => 'X4', 'body' => $words]);
        status(200, $r);
        $claimTexts();
        status(200, Kit::claude('POST', '/api/v1/outbox/' . $r->json()['text']['id'] . '/complete', ['result' => 'sent', 'sent_at' => Harness::nowIso(), 'provider_ref' => "sms-cap-$i"]));
        Kit::advance('+1 minute');
    }
    $p = $panel('amy', $lead);
    eq(3, $p['sent']);
    eq(false, $p['allowed']);
    eq('cap_reached', $p['blocked']['code']);
    eq('3 texts already sent. Texts cost money: only Hamza can send another.', $p['blocked']['text']);
    eq(false, $p['can_override']);
    $r = $send('amy', $lead, ['template_key' => 'X4', 'body' => $words]);
    status(422, $r, 'text_cap');
    eq(false, $r->json()['can_override']);
    status(403, $send('amy', $lead, ['template_key' => 'X4', 'body' => $words, 'override' => true]), 'forbidden');
    // The owner sees the override; it needs a fresh password or code.
    $o = Kit::staff('owner');
    Kit::advance('+6 minutes');
    $op = $panel('owner', $lead);
    eq(true, $op['can_override']);
    eq(true, $op['allowed']);
    status(422, $send('owner', $lead, ['template_key' => 'X4', 'body' => $words]), 'text_cap');
    status(403, $send('owner', $lead, ['template_key' => 'X4', 'body' => $words, 'override' => true]), 'reauth_required');
    status(200, $o->reauth(Harness::$facts['owner']['password']));
    $r = $send('owner', $lead, ['template_key' => 'X4', 'body' => $words, 'override' => true]);
    status(200, $r);
    eq(true, $r->json()['text']['override']);
    eq((string)Kit::ownerId(), Db::val('SELECT override_by FROM outbox WHERE public_id = :p', ['p' => $r->json()['text']['id']]));
    $a = Db::one("SELECT seq FROM audit WHERE action = 'text_queue' AND entity_id = :p", ['p' => $r->json()['text']['id']]);
    ok(str_contains((string)\KD\Core\Audit::reasonOf((int)$a['seq']), 'over the 3-text limit'), 'the override is in the audit');
    // The cap counts the same mobile on another sign-up too.
    $twin = Kit::lead(['phone' => \KD\Domain\Leads::phone(Kit::fresh($lead)), 'name' => 'Ailsa Testcap']);
    $inDentally($twin, '61031');
    eq('already_waiting', $panel('amy', $twin)['blocked']['code'], "the owner's 4th is waiting: per person, not per sign-up");
    $claimTexts();
    status(200, Kit::claude('POST', '/api/v1/outbox/' . $r->json()['text']['id'] . '/complete', ['result' => 'sent', 'sent_at' => Harness::nowIso(), 'provider_ref' => 'sms-cap-4']));
    eq('cap_reached', $panel('amy', $twin)['blocked']['code'], 'the cap counts the same mobile on another sign-up');
    $cp = $panel('owner', $twin);
    eq('4 texts already sent. Texts cost money: send another only if it is really needed.', $cp['blocked']['text'], 'Hamza is not told to ask Hamza');
});

test('texts: at claim time Claude re-checks (Stop, wrong number), waits for 08:00–21:00 and for Pause, and fails with a reason', static function () use ($inDentally, $send, $panel, $claimTexts): void {
    Kit::at('2026-11-24T12:00:00Z');
    $words = "Hi Test, it's Kirkcaldy Dental & Implant Clinic. Please reply with the first line of your address.";
    // Stop while it waits: cancelled at once, shown as Not sent.
    $a = Kit::lead([]);
    $inDentally($a);
    status(200, $send('amy', $a, ['template_key' => 'X3', 'body' => $words]));
    $sa = Kit::fresh($a);
    status(200, Kit::staff('amy')->post('/api/leads/' . $a['public_id'] . '/stop', ['version' => (int)$sa['version'], 'channels' => ['all'], 'how' => 'phone']));
    $it = Db::one("SELECT status, cancel_reason FROM outbox WHERE lead_id = :l AND action = 'staff_text'", ['l' => (int)$a['id']]);
    eq(['cancelled', 'stop_on'], [$it['status'], $it['cancel_reason']]);
    // Wrong number while it waits: Claude's claim cancels it, and the timeline says why.
    $b = Kit::lead([]);
    $inDentally($b);
    status(200, $send('amy', $b, ['template_key' => 'X3', 'body' => $words]));
    Kit::set($b, ['phone_status' => 'wrong']);
    $c = $claimTexts();
    eq('wrong_number', array_column($c['cancelled'], 'cancel_reason', 'action')['staff_text'] ?? null);
    $pb = $panel('amy', $b);
    eq('not_sent', $pb['items'][0]['status']);
    eq(Texts::REASON['wrong_number'], $pb['items'][0]['reason']);
    $h = Kit::staff('amy')->get('/api/leads/' . $b['public_id'])->json()['history'];
    eq('Text not sent: Wrong number, so no texts. Add the right number first', $h[0]['label']);
    // Out of hours: queued at 21:30, Claude's claim defers it to 08:00, then sends it.
    Kit::at('2026-11-24T21:30:00Z');
    $d = Kit::lead([]);
    $inDentally($d);
    // V1.2 D6 (verifier, 7 Dec): the Text button is blocked out of hours, while the API still queues (CONTRACT §9.22:
    // "Queuing works at any hour"), so a tab opened at 20:59 doesn't lose her words; nothing is sent until 08:00.
    eq('outside_hours', $panel('amy', $d)['blocked']['code'] ?? null, 'the button says when texts open');
    $q = $send('amy', $d, ['template_key' => 'X3', 'body' => $words]);
    status(200, $q);
    $c = $claimTexts();
    eq([], array_values(array_filter($c['items'], static fn($i) => $i['id'] === $q->json()['text']['id'])), 'not claimed at 21:30');
    ok($c['deferred'] >= 1, 'deferred');
    eq('2026-11-25 08:00:00.000', Db::val('SELECT not_before FROM outbox WHERE public_id = :p', ['p' => $q->json()['text']['id']]));
    ok(str_contains($panel('amy', $d)['items'][0]['label'], 'goes after'), 'the panel says when it goes');
    // Paused: it waits.
    Kit::at('2026-11-25T08:05:00Z');
    Db::exec("UPDATE setting SET value_json = 'true' WHERE setting_key = 'claude_paused'");
    $c = $claimTexts();
    eq(0, count($c['items']), 'nothing goes while Claude messages are paused');
    Db::exec("UPDATE setting SET value_json = 'false' WHERE setting_key = 'claude_paused'");
    Kit::at('2026-11-25T08:25:00Z');
    $c = $claimTexts();
    $mine = array_values(array_filter($c['items'], static fn($i) => $i['id'] === $q->json()['text']['id']));
    eq(1, count($mine), 'claimed after 08:00 once Pause is off');
    // Dentally refuses it: Claude fails it with a reason; staff see it in plain English.
    status(400, Kit::claude('POST', '/api/v1/outbox/' . $mine[0]['id'] . '/fail', ['error' => 'x', 'retryable' => false, 'reason' => 'made_up']), 'validation_failed');
    $f = Kit::claude('POST', '/api/v1/outbox/' . $mine[0]['id'] . '/fail', ['error' => 'Dentally said 422', 'retryable' => false, 'reason' => 'opted_out']);
    status(200, $f);
    eq('failed', $f->json()['status']);
    $pd = $panel('amy', $d);
    eq('not_sent', $pd['items'][0]['status']);
    eq(Texts::REASON['opted_out'], $pd['items'][0]['reason']);
    eq(0, $pd['sent'], 'a failed text does not count toward the 3');
});

test('texts: the Practice Patient runs every check and queues nothing (M16)', static function () use ($send): void {
    Kit::at('2026-11-25T09:00:00Z');
    $p = \KD\Domain\Leads::byId((int)Db::val('SELECT id FROM `lead` WHERE is_practice = 1'));
    $before = (int)Db::val("SELECT COUNT(*) FROM outbox WHERE action = 'staff_text'");
    status(400, $send('amy', $p, ['template_key' => 'X6', 'body' => 'Hi 😊']), 'validation_failed');
    $r = $send('amy', $p, ['template_key' => 'X6', 'body' => "Hi Practice, it's Kirkcaldy Dental & Implant Clinic. Thanks!"]);
    status(200, $r);
    eq(null, $r->json()['text']);
    ok(str_starts_with((string)$r->json()['practice_text'], 'Practice: nothing is sent'), 'practice text');
    eq($before, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE action = 'staff_text'"), 'nothing in the outbox');
    eq(true, $r->json()['texts']['practice']);
    // Out of hours its Call still works (the Practice Patient rings nobody).
    Kit::at('2026-11-25T22:00:00Z');
    $d = Kit::staff('amy')->get('/api/leads/' . $p['public_id'])->json();
    eq(true, $d['lead']['allowed']['call'], 'Practice Patient: Call works out of hours');
    eq(null, $d['lead']['allowed']['reasons']['call']);
});

test('texts: the import carries the prototype\'s texts: sent ones count toward the limit, waiting ones queue for Claude, bad words stay behind', static function () use ($panel, $claimTexts): void {
    Kit::at('2026-11-25T23:00:00Z');
    // test_80 closed the import permission; the owner opens it again for this (re-auth, at most 14 days).
    $o = Kit::staff('owner');
    status(200, $o->reauth(Harness::$facts['owner']['password']));
    status(200, $o->req('PATCH', '/api/settings', ['import_scope_expires_at' => '2026-11-27T12:00:00Z']));
    $phone = Kit::nextPhone();
    $r = Kit::claude('POST', '/api/v1/import', ['leads' => [[
        'ref' => 'proto:TEXTS1', 'name' => 'Isobel Testimport', 'phone' => $phone, 'postcode' => 'KY1 2AB', 'source' => 'facebook',
        'signed_up_at' => '2026-11-12T10:00:00Z', 'stage' => 'awaiting', 'first_email_sent_at' => '2026-11-12T10:00:00Z', 'text_sent_at' => '2026-11-12T10:00:00Z',
        'consent' => ['source' => 'meta_form', 'at' => '2026-11-12T10:00:00Z'],
        'persons' => [['role' => 'main', 'first_name' => 'Isobel', 'last_name' => 'Testimport', 'dentally_patient_id' => '61500']],
        'staff_texts' => [
            ['status' => 'sent', 'body' => "Hi Isobel, it's Kirkcaldy Dental & Implant Clinic. Please reply with the first line of your address.", 'sent_at' => '2026-11-13T11:00:00Z', 'by' => 'user:amy@example.test'],
            ['status' => 'queued', 'body' => "Hi Isobel, reminder from Kirkcaldy Dental & Implant Clinic: please reply with your date of birth.", 'queued_at' => '2026-11-18T20:55:00Z', 'by' => 'user:amy@example.test'],
            ['status' => 'queued', 'body' => 'Hi Isobel, we are taking on NHS patients 😊'],
        ],
    ]]]);
    status(200, $r);
    $res = $r->json()['results'][0];
    eq('created', $res['result']);
    ok(in_array('staff_text_queued', $res['warnings'], true) && in_array('staff_text_dropped:staff_texts.2', $res['warnings'], true), implode(',', $res['warnings']));
    $lead = \KD\Domain\Leads::find($res['id']);
    $p = $panel('amy', $lead);
    eq(1, $p['sent'], 'the prototype\'s sent text counts toward the 3');
    eq(1, $p['waiting'], 'the waiting one is queued here');
    eq('already_waiting', $p['blocked']['code']);
    eq('Amy', $p['items'][0]['by']['name'], 'who wrote it carries over');
    // Out of hours now: Claude sends it from 08:00.
    $c = $claimTexts();
    eq([], array_values(array_filter($c['items'], static fn($i) => $i['lead_id'] === $res['id'])), 'not at 23:00');
    Kit::at('2026-11-26T08:05:00Z');
    $c = $claimTexts();
    $mine = array_values(array_filter($c['items'], static fn($i) => $i['lead_id'] === $res['id']));
    eq(1, count($mine));
    eq('61500', $mine[0]['payload']['dentally_patient_id']);
    status(200, Kit::claude('POST', '/api/v1/outbox/' . $mine[0]['id'] . '/complete', ['result' => 'sent', 'sent_at' => Harness::nowIso(), 'provider_ref' => 'sms-import-1']));
    eq(2, $panel('amy', $lead)['sent']);
    // V1.2 E1: the note quotes the dropped text (NHS wording), so it is an old tracker note: the owner sees it, reception never does.
    $carried = static fn(string $who) => count(array_filter(array_column(Kit::staff($who)->get('/api/leads/' . $res['id'])->json()['history'], 'text'),
        static fn($t) => is_string($t) && str_contains($t, 'not carried over (house rules)')));
    ok($carried('owner') === 1, 'the bad one stays in the history only (the owner\'s old tracker notes)');
    ok($carried('amy') === 1, 'reception sees it too since 7 Dec (NHS may be recorded; the screen carries the never-say-NHS notice)');
});

test('numbers v1: both roles; sign-ups by day, stages, sources, calls by person, outcomes, % complete, people; no patient values', static function (): void {
    Kit::at('2026-11-26T10:00:00Z');
    $live = (int)Db::val('SELECT COUNT(*) FROM `lead` WHERE is_practice = 0 AND merged_into_id IS NULL AND erased_at IS NULL');
    foreach (['amy', 'owner'] as $who) {
        $r = Kit::staff($who)->get('/api/numbers');
        status(200, $r);
        $n = $r->json();
        eq($live, $n['signups'], "$who: every live sign-up, Practice Patient out");
        eq($live, array_sum(array_column($n['stages'], 'n')), 'stages add up');
        eq($live, array_sum(array_column($n['sources'], 'n')), 'sources add up');
        eq(7, count($n['stages']), 'all seven stages');
        ok(count($n['by_day']) <= 14 && end($n['by_day'])['date'] === '2026-11-26', 'up to 14 days, ending today');
        ok(is_int($n['details_pct']) && $n['details_pct'] >= 0 && $n['details_pct'] <= 100, 'a percentage');
        ok($n['people'] >= 1, 'people incl. family');
        ok(array_sum(array_column($n['callers'], 'n')) === $n['calls_7d'], 'calls by person add up to the 7-day total');
        ok(!preg_match('/\+447700|07700|@example\.test|Testperson|Testcap/', $r->body), 'no patient values');
    }
});

test('numbers v2 (redesign): range, waiting-list cards, calls, 14 days, ads, drop-outs; targets owner-only, validated, audited; spend for money.view only', static function (): void {
    Kit::at('2026-11-26T10:05:00Z');
    $amy = Kit::staff('amy');
    $owner = Kit::staff('owner');
    status(400, $amy->get('/api/numbers?range=year'), 'validation_failed');
    foreach (['today', 'week', 'month', 'all'] as $rg) {
        $r = $amy->get('/api/numbers?range=' . $rg);
        status(200, $r);
        $n = $r->json();
        eq($rg, $n['range']);
        eq(['patients', 'complete', 'family', 'projected'], array_column($n['kpis'], 'key'));
        eq(14, count($n['daily_new']), 'always 14 days, zeros included');
        eq('2026-11-26', end($n['daily_new'])['date']);
        eq(4, count($n['dropouts']));
        ok(isset($n['signups'], $n['by_day']), 'v1 fields still there (add-only)');
        eq(false, $n['money']);
        foreach ($n['ads'] as $a) {
            eq(null, $a['spend_pence'], 'no money for reception');
        }
        ok(!preg_match('/\+447700|07700|@example\.test/', $r->body), 'no patient values');
    }
    $all = $amy->get('/api/numbers?range=all')->json()['calls_range'];
    $today = $amy->get('/api/numbers?range=today')->json()['calls_range'];
    ok($all['made'] >= $today['made'], 'all time covers today');
    $allOwner = $owner->get('/api/numbers?range=all')->json()['calls_range'];
    eq($allOwner['made'], array_sum(array_column($allOwner['by_caller'], 'n')), 'by caller adds up (owner: team.view_all)');
    ok(count($all['by_caller']) <= 1 && array_diff(array_column($all['by_caller'], 'name'), ['Amy Test', (string)(\KD\Domain\Views::user(Kit::amyId())['name'] ?? '')]) === [], 'reception sees only her own line (V1.2 D2)');
    eq(true, $owner->get('/api/numbers')->json()['money'], 'the owner sees money');

    // Targets: owner only, validated, audited; Numbers then measures against them.
    status(403, $amy->req('PATCH', '/api/settings', ['target_calls_day' => 50]), 'forbidden');
    $bad = $owner->req('PATCH', '/api/settings', ['target_complete_pct' => 140, 'goal_date' => '2027-02-30', 'target_calls_day' => 'lots']);
    status(400, $bad, 'validation_failed');
    $errs = $bad->json()['errors'] ?? $bad->json()['fields'] ?? [];
    ok(isset($errs['target_complete_pct'], $errs['goal_date'], $errs['target_calls_day']), 'each bad target named: ' . $bad->body);
    $seq = (int)Db::val('SELECT COALESCE(MAX(seq), 0) FROM audit');
    status(200, $owner->req('PATCH', '/api/settings', ['target_patients_day' => 1, 'target_complete_pct' => 95, 'target_calls_day' => 1, 'target_details_day' => 20, 'goal_total' => 1200, 'goal_date' => '2027-01-31']));
    eq(6, (int)Db::val("SELECT COUNT(*) FROM audit WHERE seq > :s AND action = 'setting_change'", ['s' => $seq]), 'each target change audited');
    $n = $amy->get('/api/numbers?range=week')->json();
    eq(['patients_day' => 1, 'complete_pct' => 95, 'calls_day' => 1, 'details_day' => 20, 'goal_total' => 1200, 'goal_date' => '2027-01-31'], $n['targets']);
    eq(7, $n['calls_range']['made_target'], 'a day target scales with the range');
    eq(140, $n['calls_range']['details_target']);
    ok(in_array($n['kpis'][1]['status'], ['on', 'close', 'behind'], true) && $n['kpis'][1]['target'] === 95);
    ok(is_int($n['kpis'][3]['value']), 'projected once there is a goal date');
    eq(null, $amy->get('/api/numbers?range=all')->json()['calls_range']['made_target'], 'no day target for all time');
    status(200, $owner->req('PATCH', '/api/settings', array_fill_keys(['target_patients_day', 'target_complete_pct', 'target_calls_day', 'target_details_day', 'goal_total', 'goal_date'], null)));
    eq('none', $amy->get('/api/numbers')->json()['kpis'][0]['status'], 'cleared: no target');

    // People: oldest sign-up first (add-only sort).
    $rows = $amy->get('/api/people?sort=oldest&per_page=50')->json()['rows'];
    $at = array_column($rows, 'signed_up_at');
    $sorted = $at;
    sort($sorted);
    eq($sorted, $at, 'oldest first');
});

// ---------------------------------------------------------------- review fixes (15 Nov)

$queueOk = static function (array $lead, string $tk = 'X3', ?string $words = null) use ($send): array {
    $words ??= "Hi Test, it's Kirkcaldy Dental & Implant Clinic. Please reply with the first line of your address.";
    $r = $send('amy', $lead, ['template_key' => $tk, 'body' => $words]);
    status(200, $r);
    return $r->json()['text'];
};

test('texts per person: a second sign-up with the same mobile cannot queue while one waits; Claude hands out one at a time per mobile and never past the cap', static function () use ($inDentally, $send, $panel, $claimTexts, $queueOk): void {
    Kit::at('2026-11-26T11:00:00Z');
    $phone = Kit::nextPhone();
    $a = Kit::lead(['phone' => $phone, 'name' => 'Rhona Testtwin']);
    $b = Kit::lead(['phone' => $phone, 'name' => 'Rhona Testtwin']);
    $inDentally($a, '61601');
    $inDentally($b, '61602');
    $t = $queueOk($a);
    $r = $send('amy', $b, ['template_key' => 'X3', 'body' => "Hi Rhona, it's Kirkcaldy Dental & Implant Clinic. Please reply with the first line of your address."]);
    status(422, $r, 'text_blocked');
    eq('already_waiting', $r->json()['reason'], 'one waiting at a time, per person');
    eq('already_waiting', $panel('amy', $b)['blocked']['code']);
    // Backstop at claim time, whatever queued them: a second text to the same mobile waits its turn.
    $extra = Texts::insert(Kit::fresh($b), "Hi Rhona, it's Kirkcaldy Dental & Implant Clinic. Thanks!", 'X6', (string)Kit::amyId(), null);
    $c = $claimTexts();
    $mine = array_values(array_filter($c['items'], static fn($i) => in_array($i['lead_id'], [$a['public_id'], $b['public_id']], true)));
    eq(1, count($mine), 'one text per mobile at a time');
    eq($t['id'], $mine[0]['id']);
    ok(!isset($mine[0]['previously_claimed_at']), 'first time out');
    eq('queued', Db::val('SELECT status FROM outbox WHERE id = :id', ['id' => $extra]), 'the other waits');
    // Past the cap without the owner: cancelled at claim, not sent.
    $cap = Kit::lead(['name' => 'Fenella Testover']);
    $inDentally($cap, '61603');
    for ($i = 0; $i < 3; $i++) {
        Texts::insert($cap, "Hi Fenella, it's Kirkcaldy Dental & Implant Clinic. Thanks!", 'X6', (string)Kit::amyId(), null, ['sent_at' => Clock::now()->modify('-1 day'), 'imported' => true]);
    }
    $over = Texts::insert(Kit::fresh($cap), "Hi Fenella, it's Kirkcaldy Dental & Implant Clinic. Thanks!", 'X6', (string)Kit::amyId(), null);
    $c = $claimTexts();
    eq([], array_values(array_filter($c['items'], static fn($i) => $i['lead_id'] === $cap['public_id'])), 'a 4th without the owner is never handed out');
    eq(['cancelled', 'over_cap'], array_values(Db::one('SELECT status, cancel_reason FROM outbox WHERE id = :id', ['id' => $over])));
    eq(Texts::REASON['over_cap'], $panel('amy', $cap)['items'][0]['reason']);
});

test('texts: a lease that ran out is not sent twice; the late report is accepted, a re-claim says it was handed out before, and staff can no longer cancel it', static function () use ($inDentally, $send, $panel, $claimTexts, $queueOk): void {
    // F: claimed at 20:40, Claude reports at 21:01, after a claim run deferred it to the morning.
    Kit::at('2026-11-26T20:40:00Z');
    $f = Kit::lead(['name' => 'Catriona Testlease']);
    $inDentally($f, '61610');
    $t = $queueOk($f);
    $c = $claimTexts();
    ok(count(array_filter($c['items'], static fn($i) => $i['id'] === $t['id'])) === 1, 'claimed at 20:40 (lease to 20:55)');
    Kit::at('2026-11-26T21:01:00Z');
    $c = $claimTexts();
    eq([], array_values(array_filter($c['items'], static fn($i) => $i['id'] === $t['id'])), 'not handed out after 21:00');
    eq('queued', Db::val('SELECT status FROM outbox WHERE public_id = :p', ['p' => $t['id']]), 'deferred to the morning');
    eq(false, $panel('amy', $f)['items'][0]['can_cancel'], 'Claude had it: no Cancel');
    status(422, Kit::staff('amy')->post('/api/texts/' . $t['id'] . '/cancel', []), 'not_allowed_now');
    $late = Kit::claude('POST', '/api/v1/outbox/' . $t['id'] . '/complete', ['result' => 'sent', 'sent_at' => '2026-11-26T20:52:00Z', 'provider_ref' => 'sms-late-1']);
    status(200, $late);
    eq('done', $late->json()['status'], 'the late report is accepted');
    Kit::at('2026-11-27T08:01:00Z');
    $c = $claimTexts();
    eq([], array_values(array_filter($c['items'], static fn($i) => $i['id'] === $t['id'])), 'not handed out again the next morning');
    eq(1, $panel('amy', $f)['sent']);
    // E: Claude claims, crashes after sending; 16 minutes later the claim says it was handed out before.
    $e = Kit::lead(['name' => 'Morag Testcrash']);
    $inDentally($e, '61611');
    $t2 = $queueOk($e);
    $claimTexts();
    Kit::advance('+16 minutes');
    $c = $claimTexts();
    $again = array_values(array_filter($c['items'], static fn($i) => $i['id'] === $t2['id']));
    eq(1, count($again), 'handed out again after the lease ran out');
    eq('2026-11-27T08:01:00.000Z', $again[0]['previously_claimed_at'], 'with when it was first handed out: Claude checks Dentally first');
    status(200, Kit::claude('POST', '/api/v1/outbox/' . $t2['id'] . '/complete', ['result' => 'sent', 'sent_at' => '2026-11-27T08:02:00Z', 'provider_ref' => 'sms-crash-1']));
});

test('texts: never handed out in the last 15 minutes before 21:00 (the lease must end inside the window)', static function () use ($inDentally, $claimTexts, $queueOk, $panel): void {
    Kit::at('2026-11-27T20:50:00Z');
    $l = Kit::lead(['name' => 'Iona Testlate']);
    $inDentally($l, '61620');
    $t = $queueOk($l);
    $c = $claimTexts();
    eq([], array_values(array_filter($c['items'], static fn($i) => $i['id'] === $t['id'])), 'not claimed at 20:50');
    eq('2026-11-28 08:00:00.000', Db::val('SELECT not_before FROM outbox WHERE public_id = :p', ['p' => $t['id']]), 'waits for 08:00, not 21:00');
    ok(str_contains($panel('amy', $l)['items'][0]['label'], 'goes after Tomorrow 08:00'), $panel('amy', $l)['items'][0]['label']);
});

test('texts wording: spacing and spelling tricks are refused; the person\'s own first name (June, Jan) is not a date; accents are made plain; the bad character is named', static function () use ($inDentally, $send): void {
    Kit::at('2026-11-28T09:00:00Z');
    $codes = static fn(string $t) => array_column(HouseRules::smsProblems(Texts::normalise($t)), 'code');
    foreach ([
        'Hi Test, places are first-come, first-served so reply soon.' => 'banned',
        'Hi Test, we are taking  on new patients now.' => 'banned',
        "Hi Test, we are taking\non new patients now." => 'banned',
        'Hi Test, we are now accepting new families.' => 'banned',
        'Hi Test, we will text you our opening date soon.' => 'dates',
        'Hi Test, we hope to open in early March.' => 'dates',
        'Hi Test, we hope to open early feb.' => 'dates',
        'Hi Test, join our N.H.S. list today.' => 'nhs_wording',
    ] as $text => $code) {
        ok(in_array($code, $codes($text), true), "$code: $text → " . implode(',', $codes($text)));
    }
    eq([], $codes("Hi Test, it's Kirkcaldy Dental & Implant Clinic, a new dental practice, opening soon."), 'the approved line is fine');
    ok(in_array('nhs_wording', $codes("Hi Test, it's Kirkcaldy Dental & Implant Clinic, a new NHS dental practice, opening soon."), true), 'the old NHS line is refused now');
    // A merge value is exempt: everyone called June, April, August or Jan can be texted.
    foreach (['June', 'April', 'August', 'Jan'] as $i => $first) {
        $l = Kit::lead(['name' => "$first Testname"]);
        $inDentally($l, (string)(61630 + $i));
        $x1 = array_values(array_filter(Texts::templates($l), static fn($t) => $t['key'] === 'X1'))[0]['body'];
        $r = $send('amy', $l, ['template_key' => 'X1', 'body' => $x1]);
        ok($r->status === 200, "$first can be texted: $r");
    }
    $j = Kit::lead(['name' => 'June Testname']);
    eq(['dates'], array_column(HouseRules::smsProblems('Hi Sam, see you in June.', Texts::wordingOf('Hi Sam, see you in June.', $j)), 'code'), 'only the greeting name is exempt');
    // Accented names: made plain on both sides, so the panel works for Łukasz, Zoë, Siobhán.
    eq('Hi Lukasz, Zoe, Siobhan, Malgorzata and Sean', Texts::normalise('Hi Łukasz, Zoë, Siobhán, Małgorzata and Seán'));
    $lk = Kit::lead(['name' => 'Łukasz Testpolski']);
    $inDentally($lk, '61640');
    $x1 = array_values(array_filter(Texts::templates($lk), static fn($t) => $t['key'] === 'X1'))[0]['body'];
    $r = $send('amy', $lk, ['template_key' => 'X1', 'body' => $x1]);
    status(200, $r);
    ok(str_starts_with($r->json()['text']['body'], 'Hi Lukasz, thanks'), $r->json()['text']['body']);
    $m = HouseRules::smsProblems(Texts::normalise('Hi Test 😊 see you'))[0]['message'];
    eq('Plain letters only: take out 😊 (special characters double the cost).', $m, 'the character is named');
});

test('texts: "Write my own" untouched is refused; Dentally\'s opt-out stops more texts; no mobile in Dentally lifts once Claude updates Dentally; Claude\'s error words are not kept', static function () use ($inDentally, $send, $panel, $claimTexts, $queueOk): void {
    Kit::at('2026-11-28T10:00:00Z');
    $l = Kit::lead(['name' => 'Mhairi Testown']);
    $inDentally($l, '61650');
    $r = $send('amy', $l, ['template_key' => 'X6', 'body' => "Hi Mhairi, it's Kirkcaldy Dental & Implant Clinic."]);
    status(400, $r, 'validation_failed');
    eq('Write your message after the greeting.', $r->json()['fields']['body']);
    // Opted out in Dentally: Claude fails it; the panel is off for good, in plain English.
    $t = $queueOk($l, 'X3', "Hi Mhairi, it's Kirkcaldy Dental & Implant Clinic. Please reply with the first line of your address.");
    $claimTexts();
    $f = Kit::claude('POST', '/api/v1/outbox/' . $t['id'] . '/fail', ['error' => 'Dentally 422: Mhairi Testown (patient 61650) has opted out of SMS', 'retryable' => false, 'reason' => 'opted_out']);
    status(200, $f);
    $p = $panel('amy', $l);
    eq(['opted_out', false, []], [$p['blocked']['code'], $p['allowed'], $p['templates']]);
    eq("They've turned texts off in Dentally, so no texts.", $p['blocked']['text']);
    $r = $send('amy', $l, ['template_key' => 'X3', 'body' => "Hi Mhairi, it's Kirkcaldy Dental & Implant Clinic. Please reply with the first line of your address."]);
    status(422, $r, 'text_blocked');
    eq('opted_out', $r->json()['reason']);
    // Claude's own words: not in the audit row (encrypted, erasable) and not kept for a staff text at all.
    $a = Db::one("SELECT after_json FROM audit WHERE action = 'outbox_fail' AND entity_id = :p", ['p' => $t['id']]);
    ok(!str_contains((string)$a['after_json'], 'Mhairi') && str_contains((string)$a['after_json'], '"$v"'), 'audit hides the error');
    ok(!str_contains((string)Db::val('SELECT result_json FROM outbox WHERE public_id = :p', ['p' => $t['id']]), 'Mhairi'), 'result_json keeps only the reason');
    // No mobile in Dentally: off until Claude has updated their Dentally record.
    $n = Kit::lead(['name' => 'Kirsty Testnomob']);
    $inDentally($n, '61651');
    $t = $queueOk($n);
    $claimTexts();
    status(200, Kit::claude('POST', '/api/v1/outbox/' . $t['id'] . '/fail', ['error' => 'no mobile', 'retryable' => false, 'reason' => 'no_mobile_in_dentally']));
    eq('no_mobile_in_dentally', $panel('amy', $n)['blocked']['code']);
    Kit::advance('+5 minutes');
    Db::insert('outbox', ['public_id' => \KD\Core\Ulid::new(), 'lead_id' => (int)$n['id'], 'action' => 'push_dentally', 'idempotency_key' => 'test-push:' . $n['public_id'],
        'created_at' => Clock::db(), 'created_by' => 'system', 'not_before' => Clock::db(), 'status' => 'done', 'completed_at' => Clock::db()]);
    eq(true, $panel('amy', $n)['allowed'], 'Dentally updated since: texts are back on');
});

test('texts on a Sunday wait for 11:00 (Hamza\'s rule): the 15-minute rule on Saturday night, a Sunday-morning claim, the window Claude is given and the time the page shows; calls are unchanged', static function () use ($inDentally, $claimTexts, $queueOk, $panel): void {
    $at = static fn(string $s) => new DateTimeImmutable($s);
    // The rule itself (London time; November is GMT).
    ok(\KD\Domain\CallingWindow::isOpen($at('2026-11-29T09:00:00Z')), 'calls still open at 08:00 on a Sunday (only call-backs are queued then)');
    ok(!\KD\Domain\CallingWindow::textOpen($at('2026-11-29T10:59:00Z')), 'no text at 10:59 on a Sunday');
    ok(\KD\Domain\CallingWindow::textOpen($at('2026-11-29T11:00:00Z')), 'texts from 11:00 on a Sunday');
    ok(!\KD\Domain\CallingWindow::textOpen($at('2026-11-29T21:00:00Z')), 'and still not after 21:00');
    ok(\KD\Domain\CallingWindow::textOpen($at('2026-11-30T08:00:00Z')), 'Monday from 08:00 again');
    ok(\KD\Domain\CallingWindow::textOpen($at('2026-11-28T08:00:00Z')), 'Saturday from 08:00');
    eq('2026-11-29T11:00:00.000Z', \KD\Domain\CallingWindow::textStatus($at('2026-11-28T21:30:00Z'))['opens_at'], 'Saturday night: the next text window opens Sunday 11:00');
    eq('2026-11-29T08:00:00.000Z', \KD\Domain\CallingWindow::status($at('2026-11-28T21:30:00Z'))['opens_at'], 'the calling window still opens at 08:00');
    eq('2026-11-29T11:00:00.000Z', \KD\Domain\CallingWindow::textStatus($at('2026-11-29T09:15:00Z'))['opens_at']);
    // Saturday 20:50: too late for a 15-minute lease, so it waits for Sunday 11:00 (not 08:00).
    Kit::at('2026-11-28T20:50:00Z');
    $l = Kit::lead(['name' => 'Greer Testsunday']);
    $inDentally($l, '61633');
    $t = $queueOk($l);
    $c = $claimTexts();
    eq([], array_values(array_filter($c['items'], static fn($i) => $i['id'] === $t['id'])), 'not claimed at 20:50 on Saturday');
    eq('2026-11-29 11:00:00.000', Db::val('SELECT not_before FROM outbox WHERE public_id = :p', ['p' => $t['id']]), 'waits for Sunday 11:00');
    // What the person page says about it: the real next text window, with the day when it is not today (integration
    // review: it used to say "after 08:00" on Saturday night and nothing at 20:50).
    $will = static function (array $l, string $who = 'owner'): string {
        $r = Kit::staff($who)->get('/api/leads/' . $l['public_id']);
        status(200, $r);
        $w = array_values(array_filter($r->json()['lead']['claude']['will'] ?? [], static fn($x) => $x['action'] === 'staff_text'));
        return (string)($w[0]['label'] ?? '');
    };
    eq('Claude will send the text through Dentally after 11:00 on Sunday', $will($l), 'Saturday 20:50 (last 15 minutes): Sunday 11:00');
    Kit::at('2026-11-28T21:30:00Z');
    eq('Claude will send the text through Dentally after 11:00 on Sunday', $will($l), 'Saturday 21:30: Sunday 11:00, not 08:00');
    eq($will($l), $will($l, 'amy'), 'the same line for the front desk (the page turns "Claude will" into "We will", plainWords)');
    // Sunday 09:30: forced back to now (as an older install might have stored it), the claim still holds it until 11:00.
    Kit::at('2026-11-29T09:30:00Z');
    Db::exec("UPDATE outbox SET not_before = '2026-11-29 09:00:00.000' WHERE public_id = :p", ['p' => $t['id']]);
    $c = $claimTexts();
    eq([], array_values(array_filter($c['items'], static fn($i) => $i['id'] === $t['id'])), 'not claimed at 09:30 on a Sunday');
    eq('2026-11-29 11:00:00.000', Db::val('SELECT not_before FROM outbox WHERE public_id = :p', ['p' => $t['id']]), 'deferred to 11:00');
    eq(false, $panel('amy', $l)['window']['open'], 'the texts panel says the window is shut');
    eq('11:00', $panel('amy', $l)['window']['start'], 'and that it opens at 11:00 today');
    // 11:05: handed out, with the window Claude must keep to (Sunday start included).
    Kit::at('2026-11-29T11:05:00Z');
    $c = $claimTexts();
    $mine = array_values(array_filter($c['items'], static fn($i) => $i['id'] === $t['id']));
    eq(1, count($mine), 'claimed after 11:00 on Sunday');
    eq(['start' => '08:00', 'end' => '21:00', 'sunday_start' => '11:00', 'timezone' => 'Europe/London'], $mine[0]['payload']['send_between'] ?? null);
    status(200, Kit::claude('POST', '/api/v1/outbox/' . $t['id'] . '/complete', ['result' => 'sent', 'sent_at' => Harness::nowIso(), 'provider_ref' => 'sms-sunday-1']));
    // Sunday 21:30: a text queued now goes on Monday at 08:00 (not "after 11:00").
    Kit::at('2026-11-29T21:30:00Z');
    $t2 = $queueOk($l);
    eq('Claude will send the text through Dentally after 08:00 on Monday', $will($l), 'Sunday 21:30: Monday 08:00');
    eq('2026-11-30T08:00:00.000Z', Clock::isoOf(\KD\Domain\CallingWindow::nextTextAt($at('2026-11-29T21:30:00Z'))));
    eq(null, \KD\Domain\CallingWindow::nextTextAt($at('2026-11-29T12:00:00Z')), 'inside the window: now');
    status(200, Kit::staff('amy')->post('/api/texts/' . $t2['id'] . '/cancel', []));
});

test('texts: at most 20 queued per staff member per hour (no bulk messaging, L6); a refused one does not count', static function () use ($inDentally, $send): void {
    Kit::at('2026-11-30T10:00:00Z'); // Mon: a fresh clock hour
    $words = "Hi Test, it's Kirkcaldy Dental & Implant Clinic. Please reply with the first line of your address.";
    $leads = [];
    for ($i = 0; $i < 21; $i++) {
        do { // a synthetic number another test already used (and stopped) would block the text
            $leads[$i] = Kit::lead(['name' => "Test Bulk$i"]);
            $inDentally($leads[$i], (string)(61700 + $i));
        } while (Texts::block(Kit::fresh($leads[$i])) !== null);
    }
    status(400, $send('amy', $leads[0], ['template_key' => 'X3', 'body' => 'Hi 😊']), 'validation_failed'); // refused: not counted
    for ($i = 0; $i < 20; $i++) {
        status(200, $send('amy', $leads[$i], ['template_key' => 'X3', 'body' => $words]));
    }
    $r = $send('amy', $leads[20], ['template_key' => 'X3', 'body' => $words]);
    status(429, $r, 'rate_limited');
    ok(str_contains($r->json()['detail'], 'Texts cost money: ask Hamza.'), $r->json()['detail']);
    eq(0, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE action = 'staff_text' AND lead_id = :l", ['l' => (int)$leads[20]['id']]), 'nothing queued');
    Kit::at('2026-11-30T11:00:00Z');
    status(200, $send('amy', $leads[20], ['template_key' => 'X3', 'body' => $words])); // the next hour
});

test('texts: the import keeps one waiting at a time and the 3-per-person cap (sent ones counted first)', static function () use ($panel, $claimTexts): void {
    Kit::at('2026-11-30T23:00:00Z');
    $o = Kit::staff('owner');
    status(200, $o->reauth(Harness::$facts['owner']['password']));
    status(200, $o->req('PATCH', '/api/settings', ['import_scope_expires_at' => '2026-12-02T12:00:00Z']));
    $w = "Hi Test, it's Kirkcaldy Dental & Implant Clinic. Please reply with the first line of your address.";
    $lead = static fn(string $ref, string $first, array $texts) => [
        'ref' => $ref, 'name' => "$first Testimport", 'phone' => Kit::nextPhone(), 'postcode' => 'KY1 2AB', 'source' => 'facebook',
        'signed_up_at' => '2026-11-12T10:00:00Z', 'stage' => 'awaiting', 'first_email_sent_at' => '2026-11-12T10:00:00Z', 'text_sent_at' => '2026-11-12T10:00:00Z',
        'consent' => ['source' => 'meta_form', 'at' => '2026-11-12T10:00:00Z'],
        'persons' => [['role' => 'main', 'first_name' => $first, 'last_name' => 'Testimport', 'dentally_patient_id' => (string)random_int(62000, 62999)]],
        'staff_texts' => $texts,
    ];
    $q = ['status' => 'queued', 'body' => $w];
    $sent = ['status' => 'sent', 'body' => $w, 'sent_at' => '2026-11-13T11:00:00Z'];
    $r = Kit::claude('POST', '/api/v1/import', ['leads' => [$lead('proto:CAP1', 'Elspeth', [$q, $sent, $sent, $sent]), $lead('proto:CAP2', 'Una', [$q, $q, $q])]]);
    status(200, $r);
    [$p1, $p2] = $r->json()['results'];
    ok(in_array('staff_text_dropped:staff_texts.0', $p1['warnings'], true), 'P1: 3 sent, so the waiting one stays behind: ' . implode(',', $p1['warnings']));
    $a = $panel('amy', \KD\Domain\Leads::find($p1['id']));
    eq([3, 0], [$a['sent'], $a['waiting']]);
    $b = $panel('amy', \KD\Domain\Leads::find($p2['id']));
    eq([0, 1], [$b['sent'], $b['waiting']], 'P2: one waiting, not three');
    ok(in_array('staff_text_dropped:staff_texts.1', $p2['warnings'], true) && in_array('staff_text_dropped:staff_texts.2', $p2['warnings'], true), implode(',', $p2['warnings']));
    Kit::at('2026-12-01T08:05:00Z');
    $c = Kit::claude('POST', '/api/v1/outbox/claim', ['limit' => 100, 'actions' => ['staff_text']])->json();
    eq(0, count(array_filter($c['items'], static fn($i) => $i['lead_id'] === $p1['id'])));
    eq(1, count(array_filter($c['items'], static fn($i) => $i['lead_id'] === $p2['id'])));
});

test('migration 0007 also moves the import end on Claude\'s live token (a site installed with an earlier zip)', static function (): void {
    $setting = Db::val("SELECT value_json FROM setting WHERE setting_key = 'import_scope_expires_at'");
    $tokens = Db::all("SELECT id, scopes FROM api_token WHERE kind = 'claude' AND revoked_at IS NULL");
    Db::exec("UPDATE setting SET value_json = :v WHERE setting_key = 'import_scope_expires_at'", ['v' => json_encode('2026-11-16T12:00:00Z')]);
    foreach ($tokens as $t) {
        $s = json_decode((string)$t['scopes'], true);
        $s['import:write'] = '2026-11-16T12:00:00Z';
        Db::update('api_token', ['scopes' => json_encode((object)$s)], 'id = :id', ['id' => (int)$t['id']]);
    }
    (require Harness::$apiDir . '/app/migrations/0007_staff_text_seed.php')();
    eq('"2026-12-14T12:00:00Z"', (string)Db::val("SELECT value_json FROM setting WHERE setting_key = 'import_scope_expires_at'"));
    foreach (Db::all("SELECT scopes FROM api_token WHERE kind = 'claude' AND revoked_at IS NULL") as $t) {
        eq('2026-12-14T12:00:00Z', json_decode((string)$t['scopes'], true)['import:write'], 'the token moved too');
    }
    Db::exec("UPDATE setting SET value_json = :v WHERE setting_key = 'import_scope_expires_at'", ['v' => $setting]);
    foreach ($tokens as $t) {
        Db::update('api_token', ['scopes' => $t['scopes']], 'id = :id', ['id' => (int)$t['id']]);
    }
});

test('texts under real concurrency: 6 queues at once on 2 sign-ups with the same mobile, at 2 of 3, leave exactly 3', static function () use ($inDentally, $send, $claimTexts): void {
    Kit::at('2026-12-01T10:00:00Z');
    $words = "Hi Test, it's Kirkcaldy Dental & Implant Clinic. Please reply with the first line of your address.";
    do {
        $phone = Kit::nextPhone();
        $a = Kit::lead(['phone' => $phone, 'name' => 'Iona Testrace']);
        $b = Kit::lead(['phone' => $phone, 'name' => 'Iona Testrace']);
        $inDentally($a, '61981');
        $inDentally($b, '61982');
    } while (Texts::block(Kit::fresh($a)) !== null || Texts::counts(Kit::fresh($a))['sent'] > 0);
    for ($i = 0; $i < 2; $i++) {
        $r = $send('amy', $a, ['template_key' => 'X3', 'body' => $words]);
        status(200, $r);
        status(200, Kit::claude('POST', '/api/v1/outbox/claim', ['limit' => 100, 'actions' => ['staff_text']]));
        status(200, Kit::claude('POST', '/api/v1/outbox/' . $r->json()['text']['id'] . '/complete', ['result' => 'sent', 'sent_at' => Harness::nowIso(), 'provider_ref' => "race-$i"]));
        Kit::advance('+1 minute');
    }
    // A server with 8 workers on the same config, so the six requests really run side by side.
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    $port = (int)substr($name, strrpos($name, ':') + 1);
    $env = ['KD_CONFIG_DIR' => Harness::$configDir, 'KD_STORAGE_DIR' => Harness::$storageDir, 'KD_INSTALL_ENV' => 'test', 'PHP_CLI_SERVER_WORKERS' => '8', 'PATH' => getenv('PATH') ?: '/usr/bin:/bin'];
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', "127.0.0.1:$port", Harness::$apiDir . '/dev/router.php'], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes, Harness::$apiDir, $env);
    try {
        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
            usleep(100000);
        }
        $amy = Kit::staff('amy');
        $mh = curl_multi_init();
        $hs = [];
        foreach ([$a, $b, $a, $b, $a, $b] as $l) {
            $ch = curl_init("http://127.0.0.1:$port/api/leads/" . $l['public_id'] . '/texts');
            curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => json_encode(['template_key' => 'X3', 'body' => $words]),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'Origin: ' . Harness::$base, 'X-CSRF-Token: ' . $amy->csrf, 'X-KD-Test-Now: ' . Harness::nowIso(),
                    'Cookie: ' . implode('; ', array_map(static fn($k, $v) => "$k=$v", array_keys($amy->cookies), $amy->cookies))]]);
            curl_multi_add_handle($mh, $ch);
            $hs[] = $ch;
        }
        do {
            curl_multi_exec($mh, $running);
            curl_multi_select($mh);
        } while ($running > 0);
        $codes = array_map(static fn($ch) => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $hs);
    } finally {
        proc_terminate($proc);
    }
    sort($codes);
    eq([200, 422, 422, 422, 422, 422], $codes, 'exactly one accepted');
    $total = (int)Db::val("SELECT COUNT(*) FROM outbox o JOIN `lead` l ON l.id = o.lead_id WHERE o.action = 'staff_text' AND o.status IN ('queued','claimed','done') AND l.phone_hmac = :h", ['h' => Kit::fresh($a)['phone_hmac']]);
    eq(3, $total, 'sent or waiting for this mobile: the cap, not past it');
});
