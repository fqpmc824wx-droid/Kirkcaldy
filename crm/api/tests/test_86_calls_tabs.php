<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/DomainKit.php';

use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KDTest\Kit;

/**
 * The Calls screen (redesign, Dec 2026), add-only API: the category tabs on /api/queue and /api/queue/claim
 * (All · Missing date of birth · Address to fix · Family), their counts on the queue and the shell, the
 * address-to-fix list, best_time on lead rows, and the staff-only other_practice line (migration 0022).
 */

$iso = static fn(string $s) => Clock::db(new DateTimeImmutable($s));
/** Numbers of our own (07700 900430+), so the shared Kit counter, and the numbers later files get, stay as they were. */
$GLOBALS['__t86_phone'] = 430;
$ph = static fn(): string => '+447700900' . $GLOBALS['__t86_phone']++;
/** Give the main person a date of birth and/or a first line of address (test set-up only). */
$details = static function (array $l, bool $dob, bool $addr): void {
    $set = [];
    if ($dob) {
        $set['dob_enc'] = Crypto::field('1984-03-02');
    }
    if ($addr) {
        $set['address_line1_enc'] = Crypto::field('1 Test Street');
    }
    if ($set !== []) {
        Db::update('person', $set, "lead_id = :l AND role = 'main'", ['l' => (int)$l['id']]);
    }
};

test('Calls tabs: /api/queue?category= filters by need, counts every tab, and the shell carries the same counts', static function () use ($iso, $details, $ph): void {
    Kit::ensureStaff();
    // Between test_85 (ends Tue 24 Nov 09:40) and test_87 (starts 10:00); a filtered run starts here.
    Kit::at('2026-11-24T09:45:00Z');
    $amy = Kit::staff('amy');
    $before = $amy->get('/api/queue')->json()['categories'];
    $due = $iso('2026-11-24T09:00:00Z');
    $dobOnly = Kit::lead(['phone' => $ph(), 'name' => 'Test Dob Only', 'next_step_at' => $due]);
    $details($dobOnly, false, true);
    $addrOnly = Kit::lead(['phone' => $ph(), 'name' => 'Test Addr Only', 'next_step_at' => $due]);
    $details($addrOnly, true, false);
    $family = Kit::lead(['phone' => $ph(), 'name' => 'Test Family Three', 'next_step_at' => $due, 'form_people' => 3, 'form_who_for' => 'family']);
    $details($family, true, true);
    $done = Kit::lead(['phone' => $ph(), 'name' => 'Test All Done', 'next_step_at' => $due]);
    $details($done, true, true);
    $notDue = Kit::lead(['phone' => $ph(), 'name' => 'Test Not Due', 'next_step_at' => $iso('2026-11-25T09:00:00Z')]); // never counted
    $mine = [$dobOnly['public_id'] => 'dob', $addrOnly['public_id'] => 'address', $family['public_id'] => 'family', $done['public_id'] => 'none'];

    $all = $amy->get('/api/queue');
    status(200, $all);
    $j = $all->json();
    eq('all', $j['category']);
    $delta = array_map(static fn($k) => $j['categories'][$k] - $before[$k], ['all' => 'all', 'dob' => 'dob', 'address' => 'address', 'family' => 'family']);
    eq(['all' => 4, 'dob' => 1, 'address' => 1, 'family' => 1], $delta, 'each new person counts in All and in the one tab for what they need');
    eq($j['categories']['all'], $j['total']);
    ok(!in_array($notDue['public_id'], array_map(static fn($r) => $r['lead']['id'], $j['rows']), true), 'not due: not in any tab');

    foreach (['dob', 'address', 'family'] as $cat) {
        $r = $amy->get('/api/queue?category=' . $cat);
        status(200, $r);
        $c = $r->json();
        eq($cat, $c['category']);
        $ids = array_map(static fn($x) => $x['lead']['id'], $c['rows']);
        foreach ($mine as $id => $need) {
            eq($need === $cat, in_array($id, $ids, true), "$need person in the $cat tab");
        }
        eq($j['categories'][$cat], $c['total'], "total in the $cat tab is its count");
        eq($j['categories'], $c['categories'], 'the tab counts do not change with the tab');
    }
    status(400, $amy->get('/api/queue?category=today'), 'validation_failed');

    $shell = $amy->get('/api/shell');
    status(200, $shell);
    eq($j['categories'], $shell->json()['counts']['categories'], 'the shell carries the tab counts');

    // The address-to-fix list holds the same person as the Address tab.
    $lists = array_column($amy->get('/api/lists')->json()['lists'], 'count', 'key');
    ok(isset($lists['address-to-fix']) && $lists['address-to-fix'] >= 1, 'address-to-fix list exists');
    $people = $amy->get('/api/people?list=address-to-fix&per_page=100');
    status(200, $people);
    $ids = array_map(static fn($r) => $r['id'], $people->json()['rows']);
    ok(in_array($addrOnly['public_id'], $ids, true) && !in_array($dobOnly['public_id'], $ids, true), 'address-to-fix holds the address-only person');

    // Claim next inside a tab takes someone from that tab, never from another.
    $cl = $amy->post('/api/queue/claim', ['category' => 'address']);
    status(200, $cl);
    $card = $cl->json()['card'];
    ok($card !== null, 'someone to claim in the Address tab');
    $p = array_values(array_filter($card['persons'], static fn($x) => $x['role'] === 'main'))[0];
    ok(in_array('address', $p['needs'], true), 'the claimed person needs their address');
    eq($j['categories']['address'], $card['total'], 'card total is the tab count');
    status(204, $amy->post('/api/locks/' . $card['lead']['id'] . '/release', ['lock_token' => $card['lock']['token']]));
    status(400, $amy->post('/api/queue/claim', ['category' => 'nope']), 'validation_failed');
    // Park them so later files see the queue they expect.
    foreach ([$dobOnly, $addrOnly, $family, $done, $notDue] as $l) {
        Kit::set($l, ['next_step_at' => '2027-01-04 10:00:00.000']);
    }
});

test('best_time: a booked call-back shows its time, else the band of the next try, else nothing', static function () use ($iso, $ph): void {
    Kit::ensureStaff();
    Kit::at('2026-11-24T09:50:00Z');
    $far = '2027-01-04 10:00:00.000';
    $cb = Kit::lead(['phone' => $ph(), 'stage' => 'callback', 'next_step_type' => 'callback', 'next_step_at' => $iso('2026-11-24T17:30:00Z')]);
    $cbTomorrow = Kit::lead(['phone' => $ph(), 'stage' => 'callback', 'next_step_type' => 'callback', 'next_step_at' => $iso('2026-11-25T10:00:00Z')]);
    $band = Kit::lead(['phone' => $ph(), 'next_step_band' => 'C', 'next_step_at' => $far]);
    $none = Kit::lead(['phone' => $ph(), 'next_step_at' => $far]);
    $amy = Kit::staff('amy');
    eq('Call-back 17:30', $amy->get('/api/leads/' . $cb['public_id'])->json()['lead']['best_time']);
    eq('Call-back tomorrow 10:00', $amy->get('/api/leads/' . $cbTomorrow['public_id'])->json()['lead']['best_time']);
    eq('Evening', $amy->get('/api/leads/' . $band['public_id'])->json()['lead']['best_time']);
    eq(null, $amy->get('/api/leads/' . $none['public_id'])->json()['lead']['best_time']);
    foreach ([$cb, $cbTomorrow] as $l) {
        Kit::set($l, ['stage' => 'tocall', 'next_step_type' => 'ring', 'next_step_at' => $far]);
    }
});

test('other_practice (0022): optional staff-only line, stored encrypted, audited without its value, blank by default, never fed to Claude', static function () use ($ph): void {
    Kit::ensureStaff();
    Kit::at('2026-11-24T09:55:00Z');
    $l = Kit::lead(['phone' => $ph(), 'name' => 'Test Other Practice', 'email' => 'op@example.test', 'next_step_at' => '2027-01-04 10:00:00.000']);
    $amy = Kit::staff('amy');
    $d = $amy->get('/api/leads/' . $l['public_id'])->json()['lead'];
    ok(array_key_exists('other_practice', $d) && $d['other_practice'] === null, 'present and null by default');

    $feedBefore = (int)Db::val('SELECT COALESCE(MAX(seq), 0) FROM change_log');
    $r = $amy->req('PATCH', '/api/leads/' . $l['public_id'], ['version' => (int)Kit::fresh($l)['version'], 'other_practice' => '  Also a patient at   Glenrothes Dental House ']);
    status(200, $r);
    eq('Also a patient at Glenrothes Dental House', $r->json()['lead']['other_practice'], 'trimmed, spaces squashed');
    $row = Kit::fresh($l);
    ok($row['other_practice_enc'] !== null && !str_contains((string)$row['other_practice_enc'], 'Glenrothes'), 'stored only encrypted');
    eq('Also a patient at Glenrothes Dental House', $amy->get('/api/leads/' . $l['public_id'])->json()['lead']['other_practice']);

    $audit = Db::one("SELECT * FROM audit WHERE action = 'lead_update' AND entity_id = :p ORDER BY seq DESC LIMIT 1", ['p' => $l['public_id']]);
    ok($audit !== null, 'the change is audited');
    ok(!str_contains(json_encode($audit) ?: '', 'Glenrothes'), 'the audit row never holds the words');
    $fed = Db::all('SELECT * FROM change_log WHERE seq > :s', ['s' => $feedBefore]);
    ok(!str_contains(json_encode($fed) ?: '', 'other_practice'), 'not in the change feed, not even by name');

    // Staff only: never in a message. WhatsApp and email compose, and the templates filled for this person, leave it out.
    $wa = $amy->post('/api/leads/' . $l['public_id'] . '/whatsapp', ['template_key' => 'W1', 'number' => 'main']);
    status(200, $wa);
    ok(!str_contains($wa->body, 'Glenrothes'), 'WhatsApp compose never carries the staff-only line');
    $em = $amy->post('/api/leads/' . $l['public_id'] . '/email', ['template_key' => 'E3']);
    status(200, $em);
    ok(!str_contains($em->body, 'Glenrothes'), 'email compose never carries the staff-only line');
    $tp = $amy->get('/api/templates?channel=whatsapp&lead_id=' . $l['public_id']);
    status(200, $tp);
    ok(!str_contains($tp->body, 'Glenrothes'), 'templates filled for this person never carry it');
    // A practice's name only: health details are refused (hard rule), practice words are fine.
    foreach (['Glenrothes Dental House, she has an abscess', 'Patient there, in pain', 'Pregnant, Kirkcaldy Smile'] as $bad) {
        status(400, $amy->req('PATCH', '/api/leads/' . $l['public_id'], ['version' => (int)Kit::fresh($l)['version'], 'other_practice' => $bad]), 'validation_failed');
    }
    eq('Also a patient at Glenrothes Dental House', Kit::fresh($l)['other_practice_enc'] === null ? null : $amy->get('/api/leads/' . $l['public_id'])->json()['lead']['other_practice'], 'a refused change leaves the line as it was');
    status(200, $amy->req('PATCH', '/api/leads/' . $l['public_id'], ['version' => (int)Kit::fresh($l)['version'], 'other_practice' => 'Fife Dental Surgery & Health Centre']));

    // Too long, wrong type, and clearing it.
    status(400, $amy->req('PATCH', '/api/leads/' . $l['public_id'], ['version' => (int)Kit::fresh($l)['version'], 'other_practice' => str_repeat('x', 121)]), 'validation_failed');
    status(400, $amy->req('PATCH', '/api/leads/' . $l['public_id'], ['version' => (int)Kit::fresh($l)['version'], 'other_practice' => 5]), 'validation_failed');
    $c = $amy->req('PATCH', '/api/leads/' . $l['public_id'], ['version' => (int)Kit::fresh($l)['version'], 'other_practice' => '']);
    status(200, $c);
    eq(null, $c->json()['lead']['other_practice']);
    eq(null, Kit::fresh($l)['other_practice_enc']);
});
