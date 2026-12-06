<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/DomainKit.php';

use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Ulid;
use KD\Domain\Callbacks;
use KD\Domain\Find;
use KD\Domain\Household;
use KD\Domain\Script;
use KD\Domain\Text;
use KDTest\Harness;
use KDTest\Kit;

/**
 * QA fixes (6 Dec, Calls redesign): the staff-only other practice is never in a text; a delete request holds every
 * message; the family scripts (Never asked gets a family question, Anyone else keeps What we need while details are
 * owed, no Family step after That's everyone); A–Z by the real surname for 3-word names; Add person with That's
 * everyone is answered; the Call back quick pick wording; the Call-backs badge counts call-backs.
 * Runs after test_99z: the clock is moved to the next working morning. Synthetic people only.
 */

$GLOBALS['__t99zz_morning'] = static function (): void {
    $tz = new DateTimeZone('Europe/London');
    $d = (Harness::$now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone($tz)->modify('+1 day')->setTime(10, 0);
    while ((int)$d->format('N') === 7) {
        $d = $d->modify('+1 day');
    }
    Kit::at($d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'));
};
$inDentally = static function (array $lead, string $id = '71001'): void {
    Db::exec("UPDATE person SET dentally_patient_id = :d, dentally_status = 'in_dentally' WHERE lead_id = :l AND role = 'main'", ['d' => $id, 'l' => (int)$lead['id']]);
};
$member = static function (array $l, string $first, ?string $dob = null): void {
    Db::insert('person', [
        'public_id' => Ulid::new(), 'lead_id' => (int)$l['id'], 'role' => 'member', 'sort_order' => 1 + (int)Db::val('SELECT COUNT(*) FROM person WHERE lead_id = :l', ['l' => (int)$l['id']]),
        'first_name' => $first, 'last_name' => 'Qafam', 'name_norm' => Text::nameNorm("$first Qafam"), 'created_at' => Clock::db(), 'updated_at' => Clock::db(), 'updated_by' => 'system',
        'dob_enc' => $dob === null ? null : Crypto::encrypt($dob),
    ]);
};
$complete = static function (array $l): void {
    Db::update('person', ['dob_enc' => Crypto::encrypt('1984-03-02'), 'address_line1_enc' => Crypto::encrypt('1 Test Street')], "lead_id = :l AND role = 'main'", ['l' => (int)$l['id']]);
};
$keys = static fn(array $script): array => array_column($script['sections'], 'key');
$park = static function (array ...$leads): void {
    foreach ($leads as $l) {
        Kit::set($l, ['next_step_at' => '2030-01-07 10:00:00.000']);
    }
};

test('the staff-only other practice is never in a text: refused when queued, cancelled at claim time, the name never echoed', static function () use ($inDentally, $park): void {
    Kit::ensureStaff();
    ($GLOBALS['__t99zz_morning'])();
    $amy = Kit::staff('amy');
    $l = Kit::lead(['name' => 'Olive Otherplace']);
    $inDentally($l);
    status(200, $amy->req('PATCH', '/api/leads/' . $l['public_id'], ['version' => (int)Kit::fresh($l)['version'], 'other_practice' => 'Quarrybank Smiles']));
    foreach (['Hi Olive, no need to leave Quarrybank Smiles. Thanks!', 'Hi Olive, about QUARRYBANK-smiles: call us. Thanks!'] as $body) {
        $r = $amy->post('/api/leads/' . $l['public_id'] . '/texts', ['template_key' => 'X6', 'body' => $body]);
        status(400, $r, 'validation_failed');
        eq('blocked_name', $r->json()['problems'][0]['code']);
        ok(!str_contains(strtolower($r->body), 'quarrybank'), 'the name is not echoed back');
    }
    // Other wording still goes.
    status(200, $amy->post('/api/leads/' . $l['public_id'] . '/texts', ['template_key' => 'X6', 'body' => 'Hi Olive, thanks for joining our waiting list. Thanks!']));
    // Set after it was queued: Claude's claim re-checks the words and cancels it.
    $l2 = Kit::lead(['name' => 'Oscar Otherlater']);
    $inDentally($l2, '71002');
    status(200, $amy->post('/api/leads/' . $l2['public_id'] . '/texts', ['template_key' => 'X6', 'body' => 'Hi Oscar, sorry you are leaving Glenview Dental. Thanks!']));
    status(200, $amy->req('PATCH', '/api/leads/' . $l2['public_id'], ['version' => (int)Kit::fresh($l2)['version'], 'other_practice' => 'Glenview Dental']));
    // Set-up: texts other test files left waiting (or with a lease that ran out) go first in the claim order; park them.
    Db::exec("UPDATE outbox SET status = 'queued', lease_until = NULL, not_before = '2030-01-07 10:00:00.000' WHERE action = 'staff_text' AND status IN ('queued','claimed') AND lead_id <> :l", ['l' => (int)$l2['id']]);
    $c = Kit::claude('POST', '/api/v1/outbox/claim', ['limit' => 20, 'actions' => ['staff_text']]);
    status(200, $c);
    ok(!in_array($l2['public_id'], array_map(static fn($i) => $i['lead_id'] ?? null, $c->json()['items']), true), 'not handed out');
    $row = Db::one("SELECT status, cancel_reason, not_before FROM outbox WHERE lead_id = :l AND action = 'staff_text' ORDER BY id DESC LIMIT 1", ['l' => (int)$l2['id']]);
    eq('wording', $row['cancel_reason'], json_encode($row) . ' ' . $c->body);
    Db::exec("UPDATE outbox SET status = 'cancelled', cancel_reason = 'not_needed' WHERE lead_id = :l AND status IN ('queued','claimed')", ['l' => (int)$l['id']]);
    $park($l, $l2);
});

test('a delete request holds every message until Hamza deals with it: texts, WhatsApp and email refused, waiting sends cancelled; calls are still allowed', static function () use ($inDentally, $park): void {
    Kit::ensureStaff();
    $amy = Kit::staff('amy');
    $l = Kit::lead(['name' => 'Delia Deletehold', 'email' => 'delia.deletehold@example.test']);
    $inDentally($l, '71003');
    status(200, $amy->post('/api/leads/' . $l['public_id'] . '/texts', ['template_key' => 'X6', 'body' => 'Hi Delia, thanks for joining our waiting list. Thanks!']));
    eq(1, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND status = 'queued'", ['l' => (int)$l['id']]));
    status(200, $amy->post('/api/leads/' . $l['public_id'] . '/ask-hamza', ['note' => 'They asked us to delete their details.', 'erasure' => true]));
    eq(0, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND status IN ('queued','claimed')", ['l' => (int)$l['id']]), 'waiting sends cancelled');
    eq('delete_asked', Db::val("SELECT cancel_reason FROM outbox WHERE lead_id = :l ORDER BY id DESC LIMIT 1", ['l' => (int)$l['id']]));
    status(422, $amy->post('/api/leads/' . $l['public_id'] . '/texts', ['template_key' => 'X6', 'body' => 'Hi Delia, one more thing. Thanks!']), 'text_blocked');
    status(422, $amy->post('/api/leads/' . $l['public_id'] . '/whatsapp', ['template_key' => 'W1', 'number' => 'main']), 'delete_asked');
    status(422, $amy->post('/api/leads/' . $l['public_id'] . '/email', ['template_key' => 'E1']), 'delete_asked');
    $page = $amy->get('/api/leads/' . $l['public_id'])->json()['lead'];
    eq(false, $page['allowed']['whatsapp']);
    eq(false, $page['allowed']['email']);
    eq(false, $page['texts']['allowed']);
    eq('delete_asked', $page['texts']['blocked']['code']);
    // Once Hamza closes it (without erasing), messages are allowed again.
    $flag = Db::one("SELECT id, public_id FROM flag WHERE kind = 'ask_hamza' AND lead_id = :l AND dedupe_key LIKE 'erase:%' AND resolved_at IS NULL", ['l' => (int)$l['id']]);
    \KD\Domain\Flags::resolve((int)$flag['id'], (string)$flag['public_id'], 'Kept: they changed their mind');
    eq(true, $amy->get('/api/leads/' . $l['public_id'])->json()['lead']['texts']['allowed']);
    $park($l);
});

test('family scripts: Never asked gets a family question; Anyone else keeps What we need while details are owed; no Family step after That\'s everyone', static function () use ($member, $complete, $keys, $park): void {
    Kit::ensureStaff();
    $amy = Kit::staff('amy');
    $ps = static fn(array $l) => Household::personsOf((int)$l['id']);
    // Never asked about family (form: Just me): S3N after What we need, on that tab and on All.
    $solo = Kit::lead(['name' => 'Callum Qasolo', 'form_people' => 1, 'form_who_for' => 'adult']);
    eq(['S1', 'S2', 'S3N', 'S4', 'S5'], $keys(Script::build(Kit::fresh($solo), $ps($solo), 'Amy', 'never_asked')));
    eq(['S1', 'S2', 'S3N', 'S4', 'S5'], $keys(Script::build(Kit::fresh($solo), $ps($solo), 'Amy')));
    $s3n = array_values(array_filter(Script::build(Kit::fresh($solo), $ps($solo), 'Amy')['sections'], static fn($s) => $s['key'] === 'S3N'))[0];
    ok(str_contains($s3n['text'], 'anyone else at home'), $s3n['text']);
    // That's everyone answers it: the question goes.
    status(200, $amy->req('PATCH', '/api/leads/' . $solo['public_id'], ['version' => (int)Kit::fresh($solo)['version'], 'family_closed' => true]));
    eq(['S1', 'S2', 'S4', 'S5'], $keys(Script::build(Kit::fresh($solo), $ps($solo), 'Amy', 'never_asked')));

    // Anyone else, a member still owes a date of birth: family Hello, then What we need and Read back.
    $bea = Kit::lead(['name' => 'Bea Qaowed', 'form_people' => 2, 'form_who_for' => 'family']);
    $member($bea, 'Kit');
    $complete($bea);
    $s = Script::build(Kit::fresh($bea), $ps($bea), 'Amy', 'anyone_else');
    eq(['S1F', 'S2', 'S4', 'S5'], $keys($s));
    eq(null, $s['variant']);
    // Nothing owed: the two-step call.
    $fi = Kit::lead(['name' => 'Fiona Qadone', 'form_people' => 2, 'form_who_for' => 'family']);
    $member($fi, 'Tom', '2015-06-01');
    $complete($fi);
    $s = Script::build(Kit::fresh($fi), $ps($fi), 'Amy', 'anyone_else');
    eq(['S1F', 'S5'], $keys($s));
    eq('anyone_else', $s['variant']);

    // Said family, That's everyone pressed: no Family step.
    $fam = Kit::lead(['name' => 'Gina Qaclosed', 'form_people' => 3, 'form_who_for' => 'family']);
    ok(in_array('S3', $keys(Script::build(Kit::fresh($fam), $ps($fam), 'Amy')), true), 'Family step while names are owed');
    status(200, $amy->req('PATCH', '/api/leads/' . $fam['public_id'], ['version' => (int)Kit::fresh($fam)['version'], 'family_closed' => true]));
    $s = Script::build(Kit::fresh($fam), $ps($fam), 'Amy');
    ok(!in_array('S3', $keys($s), true) && $s['show_family'] === false, 'no Family step after That\'s everyone');
    $park($solo, $bea, $fi, $fam);
});

test('A–Z by surname: a 3-word sign-up name sorts by its last word ("Mary Jane Smith" under S), particles stay ("van der Berg" under V)', static function () use ($park): void {
    Kit::ensureStaff();
    $amy = Kit::staff('amy');
    eq('Smith', Find::surname('Jane Smith'));
    eq('van der Berg', Find::surname('van der Berg'));
    eq('de la Cruz', Find::surname('Maria de la Cruz'));
    eq('Adams-Wright', Find::surname('Adams-Wright'));
    $at = static fn(string $t) => "2025-04-07 $t.000";
    $made = [];
    foreach (['Anna Brown', 'Mary Jane Smith', 'Zara Jones', 'John Smith', 'Anna van der Berg', 'Pip Young', 'Lucy Anne Adams'] as $i => $n) {
        $made[$n] = Kit::lead(['name' => $n, 'signed_up_at' => $at(sprintf('12:%02d:00', $i))]);
    }
    $f = 'signed_up=custom&signed_from=2025-04-07&signed_to=2025-04-07';
    $nm = static fn($r) => $r['lead']['name'] ?? $r['name'];
    $names = array_map($nm, $amy->get("/api/people?sort=az&per_page=100&$f")->json()['rows']);
    eq(['Lucy Anne Adams', 'Anna Brown', 'Zara Jones', 'John Smith', 'Mary Jane Smith', 'Anna van der Berg', 'Pip Young'], $names);
    $q = array_map($nm, $amy->get("/api/queue?sort=az&$f")->json()['rows']);
    eq($names, $q, 'the same on Calls');
    $park(...array_values($made));
});

test('Add person with That\'s everyone ticked is answered: never in Never asked about family', static function () use ($park): void {
    Kit::ensureStaff();
    $amy = Kit::staff('amy');
    $r = $amy->post('/api/leads', ['name' => 'Tess Thatseveryone', 'phone' => Kit::nextPhone(), 'postcode' => 'KY1 1AA', 'source' => 'walk_in', 'who_for' => 'adult', 'form_people' => 1,
        'family_closed' => true, 'consent_waiting_list' => true, 'consent_how' => 'staff_phone']);
    status(201, $r);
    $id = $r->json()['lead']['id'];
    $row = Db::one('SELECT * FROM `lead` WHERE public_id = :p', ['p' => $id]);
    eq(1, (int)$row['family_closed']);
    ok($row['family_more_asked_at'] !== null, 'asked');
    eq('no_one', $row['family_more_answer']);
    ok(!in_array($id, array_column($amy->get('/api/people?list=never-asked-family&per_page=100')->json()['rows'], 'id'), true), 'not in Never asked');
    $park(\KD\Domain\Leads::byId((int)$row['id']));
});

test('Call back quick picks read as plain phrases ("Tomorrow after work", never "after 17:15"); the Call-backs badge counts call-backs only', static function () use ($park): void {
    Kit::ensureStaff();
    $amy = Kit::staff('amy');
    $labels = array_column(Callbacks::quickPicks(null, Clock::now()), 'label');
    foreach ($labels as $lab) {
        ok(!preg_match('/after \d/', $lab), $lab);
    }
    ok((bool)preg_grep('/ after work$/', $labels), implode(' | ', $labels));
    $before = (int)$amy->get('/api/shell')->json()['counts']['callbacks_due'];
    $l = Kit::lead(['name' => 'Cara Callbackcount']);
    eq($before, (int)$amy->get('/api/shell')->json()['counts']['callbacks_due'], 'a plain "ring" is not a call-back');
    Kit::set($l, ['next_step_type' => 'callback', 'next_step_at' => Clock::db(Clock::now()->modify('+1 hour')), 'stage' => 'callback']);
    eq($before + 1, (int)$amy->get('/api/shell')->json()['counts']['callbacks_due'], 'a call-back due today is');
    $park($l);
});
