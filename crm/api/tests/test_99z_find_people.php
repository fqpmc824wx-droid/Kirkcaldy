<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/DomainKit.php';

use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Ulid;
use KD\Domain\Names;
use KD\Domain\Text;
use KDTest\Harness;
use KDTest\Kit;

/**
 * Finding people (Dec 2026, migrations 0020–0021): the two family call categories (Anyone else in the family? and
 * Never asked about family) with their list keys, counts and ?category filter; "anyone else at home?" answered;
 * sort and filters on the queue and People, checked by the server; the family Hello step and the Delete my details
 * answer; relationship and the family member's own phone.
 *
 * Runs last (after test_99): the clock is moved to the next working morning, whatever earlier files left it at.
 * Every person here signed up on a day in March 2025 that nobody else uses, so the custom date filter isolates them.
 */

/** The next Monday–Saturday 10:00 London after the shared clock. */
$GLOBALS['__t99z_morning'] = static function (): void {
    $tz = new DateTimeZone('Europe/London');
    $d = (Harness::$now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone($tz)->modify('+1 day')->setTime(10, 0);
    while ((int)$d->format('N') === 7) {
        $d = $d->modify('+1 day');
    }
    Kit::at($d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'));
};
$day = static fn(string $d, string $t = '12:00:00') => "2025-03-$d $t.000";
/** A family member on a lead, straight into the table (test set-up: no "asked" is recorded). */
$member = static function (array $l, string $first, ?string $last = 'Testfam'): void {
    Db::insert('person', Names::personRow([
        'public_id' => Ulid::new(), 'lead_id' => (int)$l['id'], 'role' => 'member', 'sort_order' => 1 + (int)Db::val('SELECT COUNT(*) FROM person WHERE lead_id = :l', ['l' => (int)$l['id']]),
        'first_name' => $first, 'last_name' => $last, 'created_at' => Clock::db(), 'updated_at' => Clock::db(), 'updated_by' => 'system',
    ]));
};
$complete = static function (array $l): void {
    foreach (Db::all('SELECT id FROM person WHERE lead_id = :l', ['l' => (int)$l['id']]) as $pp) { // bound values: one row at a time (R3)
        Db::update('person', ['dob_enc' => Crypto::field('1984-03-02'), 'address_line1_enc' => Crypto::field('1 Test Street')], 'id = :id', ['id' => (int)$pp['id']]);
    }
};
$ids = static fn(array $rows): array => array_map(static fn($r) => $r['lead']['id'] ?? $r['id'], $rows);
$range = static fn(string $from, string $to) => "signed_up=custom&signed_from=2025-03-$from&signed_to=2025-03-$to";

test('family categories: Anyone else in the family? and Never asked about family, as tabs, lists and counts; answering takes them out', static function () use ($day, $member, $complete, $ids, $range): void {
    Kit::ensureStaff();
    ($GLOBALS['__t99z_morning'])();
    $amy = Kit::staff('amy');
    $base = $amy->get('/api/queue')->json()['categories'];
    ok(array_key_exists('anyone_else', $base) && array_key_exists('never_asked', $base), 'the two new tabs are counted');

    // Gave family members, nothing else owed: Anyone else in the family?
    $gave = Kit::lead(['name' => 'Fiona Gavefam', 'signed_up_at' => $day('03'), 'form_people' => 2, 'form_who_for' => 'family']);
    $member($gave, 'Tom');
    $complete($gave);
    // Just them on the form, no members, never asked: Never asked about family.
    $solo = Kit::lead(['name' => 'Sandy Soloform', 'signed_up_at' => $day('03'), 'form_people' => 1, 'form_who_for' => 'adult']);
    $complete($solo); // one tab per person (7 Dec): with DOB and address held, the family question is what is left
    // Said family, gave no names: Family names (not the new ones).
    $owed = Kit::lead(['name' => 'Olive Owedfam', 'signed_up_at' => $day('03'), 'form_people' => 3, 'form_who_for' => 'family']);
    $complete($owed);
    // Said family, gave every name but the household was closed: asked already (0020 backfill / That's everyone).
    $closed = Kit::lead(['name' => 'Carla Closedfam', 'signed_up_at' => $day('03'), 'form_people' => 1, 'family_closed' => 1, 'family_more_asked_at' => Clock::db(), 'family_more_answer' => 'no_one']);
    $f = $range('03', '03');

    $q = $amy->get("/api/queue?$f")->json();
    eq(['all' => 4, 'dob' => 1, 'address' => 0, 'family' => 1, 'anyone_else' => 1, 'never_asked' => 1], $q['categories'], 'counts follow the filter, one tab per person');
    $ae = $amy->get("/api/queue?category=anyone_else&$f")->json();
    eq('anyone_else', $ae['category']);
    eq([$gave['public_id']], $ids($ae['rows']));
    eq([$solo['public_id']], $ids($amy->get("/api/queue?category=never_asked&$f")->json()['rows']));
    eq([$owed['public_id']], $ids($amy->get("/api/queue?category=family&$f")->json()['rows']), 'Family names keeps its meaning');
    status(400, $amy->get('/api/queue?category=anyone'), 'validation_failed');

    // Without a filter, the counts moved by the same amounts, and the shell agrees.
    $all = $amy->get('/api/queue')->json()['categories'];
    eq(1, $all['anyone_else'] - $base['anyone_else']);
    eq(1, $all['never_asked'] - $base['never_asked']);
    eq($all, $amy->get('/api/shell')->json()['counts']['categories']);

    // The lists, with labels in plain words, and People filtered by them.
    $lists = array_column($amy->get('/api/lists')->json()['lists'], null, 'key');
    eq('Anyone else in the family?', $lists['anyone-else']['label']);
    eq('Never asked about family', $lists['never-asked-family']['label']);
    $p = $amy->get("/api/people?list=anyone-else&$f")->json();
    eq([$gave['public_id']], $ids($p['rows']));
    eq([$solo['public_id']], $ids($amy->get("/api/people?list=never-asked-family&$f")->json()['rows']));

    // Claim inside the tab: the Hello step is the family one, with the member's name, and the card's total is the tab.
    $cl = $amy->post('/api/queue/claim', ['category' => 'anyone_else', 'signed_up' => 'custom', 'signed_from' => '2025-03-03', 'signed_to' => '2025-03-03']);
    status(200, $cl);
    $card = $cl->json()['card'];
    eq($gave['public_id'], $card['lead']['id']);
    eq('anyone_else', $card['script']['variant']);
    eq('S1F', $card['script']['sections'][0]['key']);
    ok(str_contains($card['script']['sections'][0]['text'], 'You joined our waiting list with Tom - thanks!'), $card['script']['sections'][0]['text']);
    ok(str_contains($card['script']['sections'][0]['text'], "It's Amy from Kirkcaldy Dental & Implant Clinic"), 'merged {me}');
    eq(1, $card['total']);

    // "No one else": recorded, audited, out of the tab; a second answer is a no-op; a bad answer is refused.
    status(400, $amy->post('/api/leads/' . $gave['public_id'] . '/family-asked', ['version' => (int)Kit::fresh($gave)['version'], 'answer' => 'maybe']), 'validation_failed');
    status(409, $amy->post('/api/leads/' . $gave['public_id'] . '/family-asked', ['version' => 1, 'answer' => 'no_one']));
    $r = $amy->post('/api/leads/' . $gave['public_id'] . '/family-asked', ['version' => (int)Kit::fresh($gave)['version'], 'answer' => 'no_one']);
    status(200, $r);
    $row = Kit::fresh($gave);
    ok($row['family_more_asked_at'] !== null && $row['family_more_answer'] === 'no_one', 'stored');
    ok(Db::val("SELECT COUNT(*) FROM audit WHERE action = 'family_asked' AND entity_id = :p", ['p' => $gave['public_id']]) > 0, 'audited');
    status(204, $amy->post('/api/locks/' . $gave['public_id'] . '/release', ['lock_token' => $card['lock']['token']]));
    eq([], $ids($amy->get("/api/queue?category=anyone_else&$f")->json()['rows']), 'out of Anyone else');

    // Adding a family member from the drawer answers it too ("added someone").
    $add = $amy->post('/api/leads/' . $solo['public_id'] . '/persons', ['version' => (int)Kit::fresh($solo)['version'], 'person' => ['first_name' => 'Rory', 'last_name' => 'Soloform']]);
    status(200, $add);
    eq('added', Kit::fresh($solo)['family_more_answer']);
    eq([], $ids($amy->get("/api/queue?category=never_asked&$f")->json()['rows']), 'out of Never asked');

    // "That's everyone" (PATCH family_closed) is an answer as well.
    $c3 = Kit::lead(['name' => 'Nina Nevercheck', 'signed_up_at' => $day('03')]);
    $complete($c3);
    eq(true, in_array($c3['public_id'], $ids($amy->get("/api/queue?category=never_asked&$f")->json()['rows']), true));
    status(200, $amy->req('PATCH', '/api/leads/' . $c3['public_id'], ['version' => (int)Kit::fresh($c3)['version'], 'family_closed' => true]));
    eq('no_one', Kit::fresh($c3)['family_more_answer']);

    foreach ([$gave, $solo, $owed, $closed, $c3] as $l) {
        Kit::set($l, ['next_step_at' => '2030-01-07 10:00:00.000']);
    }
});

test('sort: best, oldest, newest, A–Z by surname then first name, most people, best time now; the same on People; bad values refused', static function () use ($day, $ids, $range, $member): void {
    Kit::ensureStaff();
    $amy = Kit::staff('amy');
    $a = Kit::lead(['name' => 'Zoe Adams', 'signed_up_at' => $day('10', '09:00:00'), 'form_people' => 1, 'source' => 'facebook']);
    $b = Kit::lead(['name' => 'Amy Brown', 'signed_up_at' => $day('11', '09:00:00'), 'form_people' => 3, 'form_who_for' => 'family', 'source' => 'instagram']);
    $c = Kit::lead(['name' => 'Ben Adams', 'signed_up_at' => $day('12', '09:00:00'), 'form_people' => 2, 'form_who_for' => 'family', 'source' => 'leaflet', 'next_step_band' => 'A']);
    $d = Kit::lead(['name' => 'Cher', 'signed_up_at' => $day('13', '09:00:00'), 'form_people' => 1, 'source' => 'banner']);
    $member($b, 'Kit', 'Brown');
    $f = $range('10', '13');
    $order = static fn(string $sort, string $path = '/api/queue') => $ids($amy->get("$path?$f&sort=$sort")->json()['rows']);
    [$A, $B, $C, $D] = [$a['public_id'], $b['public_id'], $c['public_id'], $d['public_id']];

    eq([$A, $B, $C, $D], $order('oldest'));
    eq([$D, $C, $B, $A], $order('newest'));
    eq([$C, $A, $B, $D], $order('az'), 'Adams Ben, Adams Zoe, Brown Amy, then no surname');
    eq([$B, $C, $A, $D], $order('people'), '3, 2, then 1 (oldest first among ties)');
    eq($C, $order('best_time')[0], 'a morning person first in the morning');
    $best = $amy->get("/api/queue?$f")->json();
    eq('best', $best['sort']);
    eq(4, count($best['rows']));
    // People: the same words and the same order.
    eq([$C, $A, $B, $D], $order('az', '/api/people'));
    eq([$D, $C, $B, $A], $order('newest', '/api/people'));
    eq([$B, $C, $A, $D], $order('people', '/api/people'));
    eq([$C, $A, $B, $D], $order('name', '/api/people'), 'the older People word still works');
    // Claim follows the sort: newest first.
    $cl = $amy->post('/api/queue/claim', ['sort' => 'newest', 'signed_up' => 'custom', 'signed_from' => '2025-03-10', 'signed_to' => '2025-03-13']);
    status(200, $cl);
    eq($D, $cl->json()['card']['lead']['id']);
    status(204, $amy->post('/api/locks/' . $D . '/release', ['lock_token' => $cl->json()['card']['lock']['token']]));

    status(400, $amy->get("/api/queue?sort=random"), 'validation_failed');
    status(400, $amy->get("/api/people?sort=random"), 'validation_failed');
    status(400, $amy->post('/api/queue/claim', ['sort' => ['az']]), 'validation_failed');
    foreach ([$a, $b, $c, $d] as $l) {
        Kit::set($l, ['next_step_at' => '2030-01-07 10:00:00.000']);
    }
});

test('filters: source, signed up (7 days, this month, older, custom), not rung yet, has stop (owner only); all checked by the server', static function () use ($day, $ids, $range): void {
    Kit::ensureStaff();
    $amy = Kit::staff('amy');
    $fb = Kit::lead(['name' => 'Faye Facebook', 'signed_up_at' => $day('20'), 'source' => 'fbgroups']);
    $ig = Kit::lead(['name' => 'Ivy Insta', 'signed_up_at' => $day('20'), 'source' => 'instagram', 'attempts_total' => 2]);
    $web = Kit::lead(['name' => 'Wes Website', 'signed_up_at' => $day('21'), 'source' => 'website', 'reached_at' => Clock::db()]);
    $other = Kit::lead(['name' => 'Otto Walkin', 'signed_up_at' => $day('22'), 'source' => 'walk_in']);
    $stopped = Kit::lead(['name' => 'Stella Stopped', 'signed_up_at' => $day('22'), 'source' => 'leaflet', 'stop_email' => 1]);
    $f = $range('20', '22');
    $get = static fn(string $qs, string $path = '/api/queue') => $ids($amy->get("$path?$f&sort=oldest&$qs")->json()['rows']);
    [$FB, $IG, $WEB, $OT, $ST] = [$fb['public_id'], $ig['public_id'], $web['public_id'], $other['public_id'], $stopped['public_id']];

    eq([$FB], $get('source=facebook'), 'facebook takes Facebook groups');
    eq([$IG], $get('source=instagram'));
    eq([$OT], $get('source=other'), 'other is everything outside the four');
    eq([$ST], $get('source=leaflet'));
    eq([$FB, $OT, $ST], $get('not_rung=1'), 'not rung: no tries, never reached');
    eq([$FB, $IG], $ids($amy->get('/api/queue?sort=oldest&signed_up=custom&signed_from=2025-03-20&signed_to=2025-03-20')->json()['rows']));
    eq([$WEB, $OT], $ids($amy->get('/api/people?sort=oldest&signed_up=custom&signed_from=2025-03-21&signed_to=2025-03-22')->json()['rows']), 'People still leaves out stopped people');
    // Relative ranges: March 2025 is older than this month, never this month or in the last 7 days. Sorted oldest
    // first, these March 2025 sign-ups come first on People whenever the filter lets them in.
    $first = static fn(string $s) => $ids($amy->get("/api/people?sort=oldest&per_page=100&signed_up=$s")->json()['rows']);
    ok(in_array($FB, $first('older'), true), 'older');
    ok(!in_array($FB, $first('7d'), true), 'not the last 7 days');
    ok(!in_array($FB, $first('month'), true), 'not this month');
    $fresh = Kit::lead(['name' => 'Rhona Recent', 'signed_up_at' => Clock::db(Clock::now()->modify('-1 day'))]);
    ok(in_array($fresh['public_id'], $ids($amy->get('/api/people?signed_up=7d&per_page=100&sort=newest')->json()['rows']), true), 'yesterday is in the last 7 days');
    ok(!in_array($fresh['public_id'], $ids($amy->get('/api/people?signed_up=older&per_page=100')->json()['rows']), true), 'and never older');

    // Validation.
    foreach (['source=tiktok', 'signed_up=year', 'signed_up=custom', 'signed_up=custom&signed_from=2025-02-30', 'signed_up=custom&signed_from=2025-03-10&signed_to=2025-03-01', 'not_rung=yes'] as $bad) {
        status(400, $amy->get("/api/queue?$bad"), 'validation_failed');
        status(400, $amy->get("/api/people?$bad"), 'validation_failed');
    }
    // Has stop: People shows stopped people with it (they are hidden from People otherwise).
    // The Stopped list is open to the front desk (DESIGN: "every list except Stopped"), so has_stop is too: the two agree.
    status(200, $amy->get('/api/people?has_stop=1'));
    status(200, $amy->get('/api/queue?has_stop=1'));
    eq([$ST], $ids($amy->get("/api/people?$f&has_stop=1")->json()['rows']), 'has_stop and the Stopped list agree for staff');
    ok(!in_array($ST, $ids($amy->get("/api/people?$f")->json()['rows']), true), 'stopped people stay out of People');
    if (isset(Harness::$facts['owner'])) {
        $o = Kit::staff('owner');
        eq([$ST], $ids($o->get("/api/people?$f&has_stop=1")->json()['rows']));
        status(200, $o->get('/api/queue?has_stop=1'));
    }
    foreach ([$fb, $ig, $web, $other, $stopped, $fresh] as $l) {
        Kit::set($l, ['next_step_at' => '2030-01-07 10:00:00.000']);
    }
});

test('Delete my details: an approved answer chip; Ask Hamza tagged as a delete request for the owner; staff still cannot erase', static function () use ($day): void {
    Kit::ensureStaff();
    $amy = Kit::staff('amy');
    $l = Kit::lead(['name' => 'Della Deleteme', 'signed_up_at' => $day('25')]);
    $script = $amy->get('/api/script?lead_id=' . $l['public_id'])->json();
    $chip = array_values(array_filter($script['answers'], static fn($a) => $a['key'] === 'Q_DELETE'))[0] ?? null;
    ok($chip !== null, 'the chip is offered');
    eq('Delete my details', $chip['chip']);
    eq("No problem at all. I'll pass that to our practice manager, who'll sort it for you.", $chip['text']);
    $q = $amy->post('/api/leads/' . $l['public_id'] . '/questions', ['question_key' => 'Q_DELETE']);
    status(200, $q);
    eq('ask_hamza_erasure', $q->json()['opens']);

    // The Calls path: the ask_hamza outcome with erasure = true.
    $cl = $amy->post('/api/queue/claim', ['lead_id' => $l['public_id']]);
    status(200, $cl);
    $card = $cl->json()['card'];
    $o = $amy->post('/api/leads/' . $l['public_id'] . '/outcome', ['outcome' => 'ask_hamza', 'version' => $card['lead']['version'], 'lock_token' => $card['lock']['token'],
        'dial_source' => 'other_phone', 'extra' => ['note' => 'They asked us to delete their details.', 'erasure' => true]]);
    status(200, $o);
    eq('Sent to Hamza: delete request', $o->json()['toast']);
    $flag = Db::one("SELECT * FROM flag WHERE kind = 'ask_hamza' AND lead_id = :l AND resolved_at IS NULL", ['l' => (int)$l['id']]);
    ok($flag !== null && str_starts_with((string)$flag['dedupe_key'], 'erase:'), 'its own flag');
    eq(['kind' => 'erasure_request'], json_decode((string)$flag['suggested_action_json'], true));
    ok(str_starts_with((string)Crypto::decrypt($flag['text_enc']), 'Delete request · Amy'), 'the owner reads it as a delete request');
    // A second question for Hamza is a separate flag (never merged into the delete request).
    status(200, $amy->post('/api/leads/' . $l['public_id'] . '/ask-hamza', ['note' => 'Also asked about parking']));
    eq(2, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'ask_hamza' AND lead_id = :l AND resolved_at IS NULL", ['l' => (int)$l['id']]));
    // Staff can't erase; the owner sees "Open to erase".
    status(403, $amy->post('/api/leads/' . $l['public_id'] . '/erase', ['confirm' => 'Della Deleteme', 'why' => 'asked']), 'forbidden');
    if (isset(Harness::$facts['owner'])) {
        $flags = Kit::staff('owner')->get('/api/flags?open=1&kind=ask_hamza&lead_id=' . $l['public_id'])->json()['flags'];
        $del = array_values(array_filter($flags, static fn($f) => ($f['suggested']['kind'] ?? null) === 'erasure_request'))[0];
        eq(['open', 'done'], array_column($del['actions'], 'key'));
    }
    // The ask-hamza endpoint takes the same tag.
    $l2 = Kit::lead(['name' => 'Dora Deletetoo', 'signed_up_at' => $day('25')]);
    status(200, $amy->post('/api/leads/' . $l2['public_id'] . '/ask-hamza', ['note' => 'Delete my details please', 'erasure' => true]));
    ok(Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'ask_hamza' AND lead_id = :l AND dedupe_key LIKE 'erase:%'", ['l' => (int)$l2['id']]) > 0);
    foreach ([$l, $l2] as $x) {
        Kit::set($x, ['next_step_at' => '2030-01-07 10:00:00.000']);
    }
});

test('family members: relationship and same phone / own phone (encrypted), through Add family and PATCH; shown on the person; erased with them', static function () use ($day): void {
    Kit::ensureStaff();
    $amy = Kit::staff('amy');
    $l = Kit::lead(['name' => 'Sarah Murrayfam', 'signed_up_at' => $day('27'), 'form_people' => 3, 'form_who_for' => 'family']);
    $v = static fn() => (int)Kit::fresh($l)['version'];

    $r = $amy->post('/api/leads/' . $l['public_id'] . '/persons', ['version' => $v(), 'person' => ['first_name' => 'Ella', 'last_name' => 'Murrayfam', 'relationship' => 'child', 'phone_same' => true]]);
    status(200, $r);
    $ella = $r->json()['person'];
    eq(['child', true, null], [$ella['relationship'], $ella['phone_same'], $ella['phone']]);

    $own = Kit::nextPhone();
    $r = $amy->post('/api/leads/' . $l['public_id'] . '/persons', ['version' => $v(), 'person' => ['first_name' => 'Jim', 'last_name' => 'Murrayfam', 'relationship' => 'partner', 'phone_same' => false, 'phone' => $own]]);
    status(200, $r);
    $jim = $r->json()['person'];
    eq(['partner', false, Kit::display($own)], [$jim['relationship'], $jim['phone_same'], $jim['phone']]);
    $row = Db::one('SELECT * FROM person WHERE public_id = :p', ['p' => $jim['id']]);
    ok($row['phone_enc'] !== null && !str_contains((string)$row['phone_enc'], substr($own, -6)) , 'stored only encrypted');
    ok(!array_key_exists('phone_hmac', $row), 'no keyed index of a family member\'s number (0024): nothing links them to a sign-up with the same number');
    $audit = Db::one("SELECT * FROM audit WHERE action = 'person_update' AND entity_id = :p ORDER BY seq DESC LIMIT 1", ['p' => $jim['id']]);
    ok($audit !== null && !str_contains(json_encode($audit) ?: '', substr($own, -6)), 'audited without the number');

    // The person page and the queue card list them with it.
    $persons = array_column($amy->get('/api/leads/' . $l['public_id'])->json()['persons'], null, 'id');
    eq('child', $persons[$ella['id']]['relationship']);
    eq(Kit::display($own), $persons[$jim['id']]['phone']);

    // PATCH: switch Same phone on (clears the number), set sibling; then clear the relationship.
    status(200, $amy->req('PATCH', '/api/persons/' . $jim['id'], ['version' => (int)Db::val('SELECT version FROM person WHERE public_id = :p', ['p' => $jim['id']]), 'phone_same' => true, 'relationship' => 'sibling']));
    $row = Db::one('SELECT * FROM person WHERE public_id = :p', ['p' => $jim['id']]);
    eq([1, null, 'sibling'], [(int)$row['phone_same'], $row['phone_enc'], $row['relationship']]);
    status(200, $amy->req('PATCH', '/api/persons/' . $jim['id'], ['version' => (int)$row['version'], 'relationship' => null]));
    eq(null, Db::val('SELECT relationship FROM person WHERE public_id = :p', ['p' => $jim['id']]));

    // Refused: an unknown relationship, a bad number, a number with Same phone on, and either on the main person.
    $bad = [
        ['first_name' => 'Al', 'relationship' => 'cousin'],
        ['first_name' => 'Al', 'phone' => '12345'],
        ['first_name' => 'Al', 'phone_same' => true, 'phone' => Kit::nextPhone()],
        ['first_name' => 'Al', 'phone_same' => 'yes'],
    ];
    foreach ($bad as $p) {
        status(400, $amy->post('/api/leads/' . $l['public_id'] . '/persons', ['version' => $v(), 'person' => $p]), 'validation_failed');
    }
    $main = Db::one("SELECT * FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$l['id']]);
    status(400, $amy->req('PATCH', '/api/persons/' . $main['public_id'], ['version' => (int)$main['version'], 'relationship' => 'parent']), 'validation_failed');

    // Erasing a family member blanks the relationship and the number too.
    status(200, $amy->req('PATCH', '/api/persons/' . $jim['id'], ['version' => (int)Db::val('SELECT version FROM person WHERE public_id = :p', ['p' => $jim['id']]), 'phone' => $own]));
    ok(Db::val('SELECT phone_enc FROM person WHERE public_id = :p', ['p' => $jim['id']]) !== null, 'a number again (Same phone goes off by itself)');
    Db::tx(static fn() => \KD\Domain\Erase::member(Db::one('SELECT * FROM person WHERE public_id = :p', ['p' => $jim['id']]), 'test'));
    $row = Db::one('SELECT * FROM person WHERE public_id = :p', ['p' => $jim['id']]);
    eq([null, null, null], [$row['relationship'], $row['phone_same'], $row['phone_enc']]);
    // ...and the audit keeps no plain relationship for them (it is a personal field: encrypted, erased with them).
    $plain = Db::all('SELECT seq, before_json, after_json FROM audit WHERE entity_id = :p', ['p' => $jim['id']]);
    ok($plain !== [], 'Jim\'s audit rows stay (the chain)');
    foreach ($plain as $a) {
        ok(!preg_match('/"(relationship|phone_same)":\s*("|true|false)|partner|sibling/', (string)$a['before_json'] . (string)$a['after_json']),
            'audit row ' . $a['seq'] . ' holds no plain relationship: ' . $a['before_json'] . ' ' . $a['after_json']);
    }
    eq(0, (int)Db::val('SELECT COUNT(*) FROM audit_value WHERE person_id = :p', ['p' => (int)$row['id']]), 'their encrypted audit values are gone');
    Kit::set($l, ['next_step_at' => '2030-01-07 10:00:00.000']);
});
