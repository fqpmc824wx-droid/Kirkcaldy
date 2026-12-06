<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/DomainKit.php';

use KD\Core\Actor;
use KD\Core\Audit;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Domain\Leads;
use KDTest\Kit;

// The import refresh (12.2.15) against a Lead Desk that has been worked on since the import: erased people stay
// erased, renamed people aren't duplicated, staff work (stage, call-back, phone, details) is kept and reported as
// crm_newer:<field>, same-name people never swap details, and a push Claude has claimed is cancelled and reported.
$lead = static fn(string $pub) => Db::one('SELECT * FROM `lead` WHERE public_id = :p', ['p' => $pub]);
$base = static fn(string $ref, string $ph, array $over = []) => $over + ['ref' => $ref, 'name' => 'Test Ailsa Safety', 'phone' => $ph, 'source' => 'facebook',
    'signed_up_at' => '2026-11-10T09:00:00Z', 'stage' => 'To call', 'text_sent_at' => '2026-11-10T09:00:30Z',
    'persons' => [['role' => 'main', 'first_name' => 'Ailsa', 'last_name' => 'Safety', 'dob' => '1984-03-03'], ['role' => 'member', 'first_name' => 'Calum', 'last_name' => 'Safety', 'dob' => '2015-04-04']]];
$import = static function (array $il) use ($lead): array {
    $r = Kit::claude('POST', '/api/v1/import', ['leads' => [$il]]);
    status(200, $r);
    eq('created', $r->json()['results'][0]['result']);
    return $lead($r->json()['results'][0]['id']);
};
$refresh = static function (array $il): array {
    $r = Kit::claude('POST', '/api/v1/import', ['leads' => [$il], 'refresh' => true]);
    status(200, $r);
    return $r->json()['results'][0];
};
// A change made by Amy in the Lead Desk (audited as her, as the screens do).
$asAmy = static function (callable $fn): void {
    $prev = Actor::current();
    Actor::set(new Actor('user', Kit::amyId()));
    try {
        Db::tx($fn);
    } finally {
        Actor::set($prev);
    }
};
$persons = static fn(array $l) => Db::all('SELECT * FROM person WHERE lead_id = :l ORDER BY id', ['l' => (int)$l['id']]);

test('import refresh: an erased family member is never re-added, nor history while someone is erased', static function () use ($base, $import, $refresh, $persons): void {
    Kit::ensureStaff();
    Kit::at('2026-11-16T12:20:00Z');
    // test_80 ends with the import permission closed at 12:10; open it again until 12:59 for these (closed again
    // before test_85's 13:00), as the owner's Settings would.
    $sc = json_decode((string)Db::val("SELECT scopes FROM api_token WHERE name = 'Claude'"), true);
    $sc['import:write'] = '2026-11-16T12:59:00Z';
    Db::exec("UPDATE api_token SET scopes = :s WHERE name = 'Claude'", ['s' => json_encode($sc)]);
    $b = $base('safe-a', '07700 900681');
    $l = $import($b);
    $calum = Db::one("SELECT * FROM person WHERE lead_id = :l AND role = 'member'", ['l' => (int)$l['id']]);
    $prev = Actor::current();
    Actor::set(new Actor('user', Kit::ownerId()));
    try {
        Db::tx(static fn() => \KD\Domain\Erase::member($calum, 'asked'));
    } finally {
        Actor::set($prev);
    }
    $b['activity'] = [['at' => '2026-11-12T10:00:00Z', 'actor' => 'system', 'kind' => 'note', 'text' => 'Calum asked about braces (synthetic).']];
    $r = $refresh($b);
    eq(2, count($persons($l)), 'nobody added');
    eq(0, count(array_filter(\KD\Domain\Names::persons(Db::all('SELECT * FROM person WHERE lead_id = :l AND erased_at IS NULL', ['l' => (int)$l['id']])), static fn($p) => $p['first_name'] === 'Calum')), 'Calum stays erased');
    ok(in_array('person_not_added_erased:persons.1', $r['warnings'], true), 'reported');
    ok(in_array('history_not_added_erased', $r['warnings'], true), 'history reported');
    eq(0, (int)Db::val("SELECT COUNT(*) FROM activity WHERE lead_id = :l AND external_ref LIKE 'import:%'", ['l' => (int)$l['id']]), 'no history appended');
});

test('import refresh: a member renamed in the Lead Desk is matched by DOB (no duplicate); unmatched with no DOB is reported, not added', static function () use ($base, $import, $refresh, $persons, $asAmy): void {
    Kit::at('2026-11-16T12:21:00Z');
    $b = $base('safe-b', '07700 900682');
    $l = $import($b);
    $calum = Db::one("SELECT * FROM person WHERE lead_id = :l AND role = 'member'", ['l' => (int)$l['id']]);
    $asAmy(static function () use ($calum): void {
        Db::update('person', \KD\Domain\Names::personColumns('Callum', 'Safety', (string)$calum['public_id']), 'id = :id', ['id' => (int)$calum['id']]);
        Audit::record('person_details', 'person', (string)$calum['public_id'], ['first_name' => 'Calum'], ['first_name' => 'Callum'], ['person_id' => (int)$calum['id']]);
    });
    $r = $refresh($b);
    eq(2, count($persons($l)), 'no duplicate');
    ok(in_array('person_name_differs:persons.1', $r['warnings'], true), 'the spelling difference is reported');
    eq('Callum', \KD\Domain\Names::person(Db::one('SELECT * FROM person WHERE id = :id', ['id' => (int)$calum['id']]))['first_name'], "the Lead Desk's spelling kept");

    // Same, with no DOB anywhere: the worked lead's leftover person blocks the add.
    Kit::at('2026-11-16T12:22:00Z');
    $b2 = $base('safe-b2', '07700 900685');
    unset($b2['persons'][1]['dob']);
    $l2 = $import($b2);
    $m2 = Db::one("SELECT * FROM person WHERE lead_id = :l AND role = 'member'", ['l' => (int)$l2['id']]);
    $asAmy(static function () use ($m2): void {
        Db::update('person', \KD\Domain\Names::personColumns('Callum', 'Safety', (string)$m2['public_id']), 'id = :id', ['id' => (int)$m2['id']]);
        Audit::record('person_details', 'person', (string)$m2['public_id'], ['first_name' => 'Calum'], ['first_name' => 'Callum'], ['person_id' => (int)$m2['id']]);
    });
    $r2 = $refresh($b2);
    eq(2, count($persons($l2)), 'no duplicate without a DOB either');
    ok(in_array('person_unmatched:persons.1', $r2['warnings'], true), 'reported for a person to decide');
});

test('import refresh: staff work since the import is kept (call-back, booked, phone, DOB) and reported as crm_newer', static function () use ($base, $import, $refresh, $lead, $asAmy): void {
    Kit::at('2026-11-16T12:23:00Z');
    // A call-back Amy booked through the screens.
    $b = $base('safe-c', '07700 900683');
    $l = $import($b);
    $amy = Kit::staff('amy');
    $r = $amy->req('PUT', '/api/leads/' . $l['public_id'] . '/next-step', ['version' => (int)$lead($l['public_id'])['version'], 'type' => 'callback', 'at' => '2026-11-18T15:00:00Z', 'said' => 'Wednesday afternoon']);
    status(200, $r);
    $held = $lead($l['public_id']);
    eq('callback', $held['next_step_type']);
    $res = $refresh($b);
    $x = $lead($l['public_id']);
    eq([$held['stage'], 'callback', $held['next_step_at']], [$x['stage'], $x['next_step_type'], $x['next_step_at']], 'the call-back stays');
    ok(in_array('crm_newer:next_step', $res['warnings'], true), 'reported');

    // Booked in the Lead Desk, with a corrected phone and a corrected DOB: the older prototype doesn't undo any of it.
    Kit::at('2026-11-16T12:24:00Z');
    $d = $base('safe-d', '07700 900684');
    $ld = $import($d);
    $asAmy(static function () use ($ld): void {
        $cur = Leads::byId((int)$ld['id'], true);
        Leads::update($cur, ['stage' => 'booked'] + Leads::clearedNextStep() + \KD\Domain\ContactIndex::phoneColumns('+447700900694'), 'stage_change');
        $main = Db::one("SELECT * FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$ld['id']]);
        Db::update('person', ['dob_enc' => Crypto::field('1984-03-13'), 'dob_hmac' => Crypto::blindIndex('dob', '1984-03-13'), 'details_source' => 'call'], 'id = :id', ['id' => (int)$main['id']]);
        Audit::record('person_details', 'person', (string)$main['public_id'], null, ['dob' => '1984-03-13'], ['person_id' => (int)$main['id']]);
    });
    $d['follow_up'] = ['at' => '2026-11-17T10:00:00Z', 'has_time' => true];
    $rd = $refresh($d);
    $xd = $lead($ld['public_id']);
    eq(['booked', 'none'], [$xd['stage'], $xd['next_step_type']], 'booked stays booked, no call queued');
    eq('+447700900694', Leads::phone($xd), 'the corrected phone stays');
    eq('1984-03-13', Crypto::openRow('person', 'dob_enc', Db::one("SELECT public_id, dob_enc FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$ld['id']])), 'the corrected DOB stays');
    foreach (['crm_newer:stage', 'crm_newer:next_step', 'crm_newer:phone', 'crm_newer:persons.0'] as $w) {
        ok(in_array($w, $rd['warnings'], true), "warns $w");
    }
    // Again: still kept (counted from the import, not from the last refresh).
    $rd2 = $refresh($d);
    eq('booked', $lead($ld['public_id'])['stage']);
    ok(in_array('crm_newer:stage', $rd2['warnings'], true));

    // Only looked at (a read) is not work: the prototype's newer stage goes through.
    Kit::at('2026-11-16T12:25:00Z');
    $v = $base('safe-v', '07700 900686');
    $lv = $import($v);
    $asAmy(static fn() => Audit::record('view_lead', 'lead', (string)$lv['public_id'], null, null, ['lead_id' => (int)$lv['id']]));
    $v['stage'] = 'Lost';
    $rv = $refresh($v);
    eq('updated', $rv['result']);
    eq('lost', $lead($lv['public_id'])['stage']);
});

test('import refresh: two people with the same name never swap details', static function () use ($import, $refresh, $persons): void {
    Kit::at('2026-11-16T12:26:00Z');
    $b = ['ref' => 'safe-f', 'name' => 'Test John Smithy', 'phone' => '07700 900687', 'source' => 'facebook', 'signed_up_at' => '2026-11-10T09:00:00Z',
        'stage' => 'To call', 'text_sent_at' => '2026-11-10T09:00:30Z',
        'persons' => [['role' => 'main', 'first_name' => 'John', 'last_name' => 'Smithy'], ['role' => 'member', 'first_name' => 'John', 'last_name' => 'Smithy']]];
    $l = $import($b);
    $b['persons'] = [['role' => 'member', 'first_name' => 'John', 'last_name' => 'Smithy', 'dob' => '2010-01-01'], ['role' => 'main', 'first_name' => 'John', 'last_name' => 'Smithy', 'dob' => '1975-01-01']];
    $refresh($b);
    $ps = $persons($l);
    $dob = [];
    foreach ($ps as $p) {
        $dob[$p['role']] = Crypto::openRow('person', 'dob_enc', $p);
    }
    eq(['main' => '1975-01-01', 'member' => '2010-01-01'], $dob, 'father and son keep their own DOBs');
    eq(2, count($ps));
});

test('import refresh: a Dentally push Claude has claimed is cancelled and reported; the history key is keyed', static function () use ($base, $import, $refresh): void {
    Kit::at('2026-11-16T12:27:00Z');
    $b = $base('safe-g', '07700 900688');
    $b['persons'][1]['pending'] = true;
    $l = $import($b);
    $o = Db::one("SELECT * FROM outbox WHERE lead_id = :l AND action = 'push_dentally'", ['l' => (int)$l['id']]);
    ok($o !== null && $o['status'] === 'queued', 'the import queued the push');
    Db::update('outbox', ['status' => 'claimed', 'claimed_at' => \KD\Core\Clock::db(), 'lease_until' => \KD\Core\Clock::db(\KD\Core\Clock::now()->modify('+10 minutes'))], 'id = :id', ['id' => (int)$o['id']]);
    $b['persons'][1]['dentally_patient_id'] = '77001';
    $b['activity'] = [['at' => '2026-11-12T10:00:00Z', 'actor' => 'system', 'kind' => 'note', 'text' => 'Rang back (synthetic).']];
    $r = $refresh($b);
    eq('cancelled', Db::val('SELECT status FROM outbox WHERE id = :id', ['id' => (int)$o['id']]), 'claimed push cancelled');
    ok(in_array('dentally_push_in_flight:persons.1', $r['warnings'], true), 'reported so a person checks Dentally');
    $ref = (string)Db::val("SELECT external_ref FROM activity WHERE lead_id = :l AND external_ref LIKE 'import:%'", ['l' => (int)$l['id']]);
    $plain = 'import:' . substr(hash('sha256', "note\n2026-11-12 10:00:00\n\nRang back (synthetic)."), 0, 40);
    ok($ref !== '' && $ref !== $plain, 'not a plain hash of the words');
});
