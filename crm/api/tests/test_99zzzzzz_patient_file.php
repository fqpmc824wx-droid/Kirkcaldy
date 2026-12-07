<?php
declare(strict_types=1);

/**
 * V1.2 section E (7 Dec, the patient file): old tracker notes with other-practice / group / NHS wording hidden from
 * reception (E1), open questions with Answered (E2), form answers with the real number of people (E3), family slot
 * hints (E5) and the Dentally link (E7). Migration 0027. Synthetic data only (07700 900xxx, *.test, Zq names). Runs
 * after the Calls file; the clock only moves forward.
 */

require_once __DIR__ . '/lib/DomainKit.php';

use KD\Core\Actor;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Domain\Activity;
use KD\Domain\Erase;
use KD\Domain\Leads;
use KD\Domain\PatientFile;
use KDTest\Harness;
use KDTest\Kit;

$GLOBALS['__pf_phone'] = 870;
$pfPhone = static fn(): string => '+447700900' . $GLOBALS['__pf_phone']++;
$pfDetail = static fn(string $who, array $l): array => Kit::staff($who)->get('/api/leads/' . $l['public_id'])->json();
$pfImported = static function (array $l, string $kind, ?string $text, array $meta = []): string {
    return Activity::add((int)$l['id'], $kind, ['actor' => new Actor('system'), 'text' => $text, 'at' => \KD\Core\Clock::fromDb(Kit::fresh($l)['signed_up_at']),
        'meta' => ['imported' => true] + $meta])['public_id'];
};
$pfBase = static fn(string $name, string $phone): array => ['signed_up_at' => '2026-12-02T10:00:00Z', 'source' => 'facebook', 'name' => $name, 'phone' => $phone,
    'consent' => ['source' => 'meta_form', 'at' => '2026-12-02T10:00:00Z']];

test('0027 ran: activity.answered_at/answered_by, lead.form_answers_enc and family_hints_enc exist; both lead columns are bound, on the erase PLAN', static function (): void {
    foreach ([['activity', 'answered_at'], ['activity', 'answered_by'], ['lead', 'form_answers_enc'], ['lead', 'family_hints_enc']] as [$t, $c]) {
        ok(\KD\Core\Schema::hasColumn($t, $c), "$t.$c");
    }
    ok(in_array('form_answers_enc', Crypto::BOUND['lead'], true) && in_array('family_hints_enc', Crypto::BOUND['lead'], true), 'bound');
    ok(array_key_exists('form_answers_enc', Erase::PLAN['lead'][1]) && array_key_exists('family_hints_enc', Erase::PLAN['lead'][1]), 'on the erase PLAN');
    eq([], require dirname(__DIR__) . '/app/migrations/0027_patient_file.php', 'a re-run is a no-op');
});

test('E1: imported notes with other-practice / group / NHS wording never reach reception; the owner gets them marked old_tracker; nothing is deleted', static function () use ($pfPhone, $pfDetail, $pfImported): void {
    Kit::ensureStaff();
    Kit::advance('+1 minute');
    $l = Kit::lead(['phone' => $pfPhone(), 'name' => 'Test Old Notes']);
    status(200, Kit::staff('amy')->req('PATCH', '/api/leads/' . $l['public_id'], ['version' => (int)Kit::fresh($l)['version'], 'other_practice' => 'Quarryvale Smiles']));
    Db::insert('blocked_term', ['term' => 'Zqgroup Dental', 'kind' => 'name', 'added_at' => '2026-12-01 10:00:00.000']);
    try {
        $hidden = [
            $pfImported($l, 'note', 'We are one of 21 practices in the area'),
            $pfImported($l, 'note', 'Told her about Zqgroup dental'),
            $pfImported($l, 'reply', 'Is this a Zqgroup Dental place?'),
            $pfImported($l, 'note', 'Already with quarryvale smiles'),
        ];
        $kept = $pfImported($l, 'note', 'Rang twice, no answer');
        $staffNote = Activity::add((int)$l['id'], 'note', ['actor' => new Actor('user', Kit::amyId()), 'text' => 'Plain note from today'])['public_id'];
        Db::tx(static fn() => Leads::update(Kit::fresh($l), ['background_notes_enc' => Crypto::field("Keen to join\nPart of the Zqgroup Dental family\nWants evenings")], 'import_update', ['bump' => false]));
        PatientFile::reset();

        $amy = $pfDetail('amy', $l);
        $ids = array_column($amy['history'], 'id');
        foreach ($hidden as $h) {
            ok(!in_array($h, $ids, true), 'hidden from reception');
        }
        ok(in_array($kept, $ids, true) && in_array($staffNote, $ids, true), 'other notes stay');
        $j = json_encode($amy) ?: '';
        ok(!str_contains($j, '21 practices') && !str_contains($j, 'Zqgroup Dental place') && !str_contains($j, 'Zqgroup'), 'the words never reach reception');
        eq("Keen to join\nWants evenings", $amy['lead']['background_notes'], 'the earlier notes lose the off-limits line');
        eq(null, $amy['lead']['background_notes_old']);
        ok(!array_key_exists('old_tracker', $amy['history'][0]), 'no marker for reception');

        $own = $pfDetail('owner', $l);
        $marked = array_column(array_filter($own['history'], static fn($a) => ($a['old_tracker'] ?? false) === true), 'id');
        sort($marked);
        $want = $hidden;
        sort($want);
        eq($want, $marked, 'the owner sees each one marked old_tracker');
        eq('Part of the Zqgroup Dental family', $own['lead']['background_notes_old']);

        foreach ([...$hidden, $kept, $staffNote] as $id) {
            ok(Db::val('SELECT text_enc FROM activity WHERE public_id = :p', ['p' => $id]) !== null, 'nothing deleted or changed');
        }
        // A staff note with the same words is not an old tracker note (reception wrote it): it stays.
        $own2 = Activity::add((int)$l['id'], 'note', ['actor' => new Actor('user', Kit::amyId()), 'text' => 'She asked if we are NHS'])['public_id'];
        ok(in_array($own2, array_column($pfDetail('amy', $l)['history'], 'id'), true), 'only imported rows are hidden');
    } finally {
        Db::exec("DELETE FROM blocked_term WHERE term = 'Zqgroup Dental'");
        PatientFile::reset();
    }
});

test('E2: open questions (They asked, a reply read as a question, an imported question) with Answered; reception never reads off-limits words', static function () use ($pfPhone, $pfDetail, $pfImported): void {
    Kit::advance('+1 minute');
    $l = Kit::lead(['phone' => $pfPhone(), 'name' => 'Test Open Questions']);
    $asked = Activity::add((int)$l['id'], 'question', ['actor' => new Actor('user', Kit::amyId()), 'meta' => ['question_key' => 'Q_PRIVATE', 'chip' => 'Are you private?']])['public_id'];
    Kit::advance('+1 minute');
    $reply = Activity::add((int)$l['id'], 'reply', ['actor' => new Actor('claude'), 'text' => 'Are you part of a group?', 'meta' => ['channel' => 'sms', 'reading' => 'question']])['public_id'];
    $imp = $pfImported($l, 'note', 'Wants to know when we open', ['question' => true]);
    $nhs = $pfImported($l, 'question', 'Is it NHS?');
    $plainReply = Activity::add((int)$l['id'], 'reply', ['actor' => new Actor('claude'), 'text' => 'Thanks', 'meta' => ['channel' => 'sms', 'reading' => 'other']])['public_id'];

    $q = $pfDetail('amy', $l)['lead']['open_questions'];
    eq([$reply, $asked], array_slice(array_column($q, 'id'), 0, 2), 'newest first');
    $by = array_column($q, null, 'id');
    eq(['Are you part of a group?', 'Reply by text', false], [$by[$reply]['text'], $by[$reply]['from'], $by[$reply]['ask_hamza']]);
    eq(['Are you private?', 'On a call'], [$by[$asked]['text'], $by[$asked]['from']]);
    eq(['Wants to know when we open', 'Old tracker'], [$by[$imp]['text'], $by[$imp]['from']]);
    eq(['Is it NHS?', false], [$by[$nhs]['text'], $by[$nhs]['ask_hamza']], 'NHS questions may be shown (Hamza 7 Dec); the screen carries the never-say-NHS notice');
    ok(!isset($by[$plainReply]), 'a reply that is not a question is not listed');
    eq('Is it NHS?', array_column($pfDetail('owner', $l)['lead']['open_questions'], 'text', 'id')[$nhs], 'the owner reads the words');

    $amy = Kit::staff('amy');
    $r = $amy->req('POST', "/api/leads/{$l['public_id']}/questions/$reply/answered", []);
    status(200, $r);
    ok(!in_array($reply, array_column($r->json()['lead']['open_questions'], 'id'), true), 'gone once answered');
    $row = Db::one('SELECT answered_at, answered_by, text_enc FROM activity WHERE public_id = :p', ['p' => $reply]);
    ok($row['answered_at'] !== null && $row['answered_by'] === (string)Kit::amyId() && $row['text_enc'] !== null, 'stamped, never deleted');
    status(404, $amy->req('POST', "/api/leads/{$l['public_id']}/questions/$reply/answered", []), 'not_found');
    status(404, $amy->req('POST', "/api/leads/{$l['public_id']}/questions/$plainReply/answered", []), 'not_found');
    $other = Kit::lead(['phone' => $pfPhone(), 'name' => 'Test Other Questions']);
    status(404, $amy->req('POST', "/api/leads/{$other['public_id']}/questions/$asked/answered", []), 'not_found');
    ok((int)Db::val("SELECT COUNT(*) FROM audit WHERE action = 'question_answered' AND entity_id = :p", ['p' => $l['public_id']]) === 1, 'audited once');
    ok(in_array('Question answered', array_column($pfDetail('amy', $l)['history'], 'label'), true), 'a line in the history');
});

test('E3: form answers from Claude\'s upsert and the Meta form: fixed labels, the real number of people, off-limits answers left out, filled once, encrypted', static function () use ($pfPhone, $pfDetail, $pfBase): void {
    Kit::advance('+1 minute');
    $base = $pfBase('Test Form Answers', '07700 900880') + ['form_people' => 4, 'form_who_for' => 'family'];
    $r = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'pf-1', 'form_answers' => [
        'who_is_this_for' => 'Me and my family', 'how_many_people_need_a_dentist' => '5', 'names_of_your_family' => 'Zqa, Zqb and Zqc', 'anything_else' => 'Has an abscess',
    ]] + $base]]);
    status(200, $r);
    $res = $r->json()['results'][0];
    eq('created', $res['result'], $r->body);
    ok(in_array('form_answer_refused:3', $res['warnings'] ?? [], true), 'the health answer is left out: ' . $r->body);
    $lead = Leads::find((string)$res['id']);
    $fa = $pfDetail('amy', $lead)['lead']['form_answers'];
    eq([['Who it is for', 'Me and my family'], ['How many people', '5'], ['Names', 'Zqa, Zqb and Zqc']], array_map(static fn($f) => [$f['label'], $f['value']], $fa['fields']));
    eq(5, $fa['people'], 'the real number, not 4+');
    ok(!str_contains((string)Kit::fresh($lead)['form_answers_enc'], 'Zqa'), 'stored only encrypted');

    // Filled once: a later row with other answers doesn't replace what they typed.
    $r = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'pf-1b', 'form_answers' => ['how_many' => '2']] + $base]]);
    eq('unchanged', $r->json()['results'][0]['result'], $r->body);
    eq(5, $pfDetail('amy', $lead)['lead']['form_answers']['people']);
    status(400, Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'pf-1c', 'form_answers' => 'plain'] + $base]]), 'validation_failed');

    // The Meta form: the answers to its own questions, never name / phone / email / postcode; NHS wording in a
    // question's own label never shows (our label instead).
    $m = \KD\Meta\FormMap::map(['id' => '123456789012345', 'created_time' => '2026-12-02T10:00:00+0000', 'field_data' => [
        ['name' => 'full_name', 'values' => ['Zqmeta Person']], ['name' => 'phone_number', 'values' => ['07700900881']],
        ['name' => 'how_many_people', 'values' => ['6 of us']], ['name' => 'are_you_registered_with_an_nhs_dentist?', 'values' => ['no']],
        ['name' => 'kids_names', 'values' => ['Zqd and Zqe']],
    ]], null);
    $answers = $m['upsert']['form_answers'];
    ok(!str_contains(json_encode($answers) ?: '', '07700') && !str_contains(json_encode($answers) ?: '', 'Zqmeta'), 'no name or phone');
    [$kept] = PatientFile::parseAnswers($answers, null);
    eq([['How many people', '6 of us'], ['Registered with a dentist', 'no'], ['Names', 'Zqd and Zqe']], array_map(static fn($a) => [$a['label'], $a['value']], $kept));
    eq(4, $m['upsert']['form_people'], 'the queue still counts 4+');
    eq(6, PatientFile::peopleNumber('6 of us'));
    eq(3, PatientFile::peopleNumber('three'));
    eq(null, PatientFile::peopleNumber('not sure'));
});

test('E5: a hint per empty family slot ("Son, 9"), else null (name needed); hints from Claude, refused with health details', static function () use ($pfDetail, $pfBase): void {
    Kit::advance('+1 minute');
    $base = $pfBase('Test Family Hints', '07700 900882') + ['form_people' => 4, 'form_who_for' => 'family'];
    $r = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'pf-2', 'family_hints' => ['son, 9', 'Daughter, 6', 'Has asthma']] + $base]]);
    status(200, $r);
    $res = $r->json()['results'][0];
    ok(in_array('family_hint_refused:2', $res['warnings'] ?? [], true), $r->body);
    $lead = Leads::find((string)$res['id']);
    $d = $pfDetail('amy', $lead)['lead'];
    eq(3, $d['placeholders']);
    eq(['Son, 9', 'Daughter, 6', null], $d['family_slots']);
    ok(!str_contains((string)Kit::fresh($lead)['family_hints_enc'], 'Son'), 'stored only encrypted');
    // Replaced by a later row; null clears them.
    Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'pf-2b', 'family_hints' => ['Partner']] + $base]]);
    eq(['Partner', null, null], $pfDetail('amy', $lead)['lead']['family_slots']);
    Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'pf-2c', 'family_hints' => null] + $base]]);
    eq([null, null, null], $pfDetail('amy', $lead)['lead']['family_slots']);
    status(400, Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'pf-2d', 'family_hints' => ['a' => 'Son']] + $base]]), 'validation_failed');
    // A family member saved without a name gives its own hint first (relationship and age).
    $now = new \DateTimeImmutable('2026-12-07 12:00:00');
    $slots = PatientFile::slots(['family_hints_enc' => null], [['role' => 'main', 'first_name' => 'Zq'], ['role' => 'member', 'first_name' => '', 'relationship' => 'child', 'dob' => '2017-05-01']], 2, $now);
    eq(['Child, 9', null], $slots);
});

test('E7: the Dentally ID comes with a link to the patient in Dentally (digits only)', static function () use ($pfPhone, $pfDetail): void {
    Kit::advance('+1 minute');
    $l = Kit::lead(['phone' => $pfPhone(), 'name' => 'Test Dentally Link']);
    Db::exec("UPDATE person SET dentally_patient_id = '4471234', dentally_status = 'in_dentally' WHERE lead_id = :l AND role = 'main'", ['l' => (int)$l['id']]);
    $p = $pfDetail('amy', $l)['persons'][0];
    eq('https://app.dentally.co/patients/4471234', $p['dentally']['url']);
    eq(null, PatientFile::dentallyUrl('12/../x'));
    eq(null, PatientFile::dentallyUrl(null));
});

test('import (E2, E3, E5): a history row tagged question, form answers and family hints come in; export and erasure', static function () use ($pfDetail): void {
    Kit::advance('+1 minute');
    $sc = json_decode((string)Db::val("SELECT scopes FROM api_token WHERE name = 'Claude'"), true);
    $prev = $sc;
    $sc['import:write'] = Harness::$now->modify('+2 hours')->format('Y-m-d\TH:i:s\Z');
    Db::exec("UPDATE api_token SET scopes = :s WHERE name = 'Claude'", ['s' => json_encode($sc)]);
    try {
        $il = ['ref' => 'pf-imp-1', 'name' => 'Lorna Zqfile', 'phone' => '07700 900883', 'source' => 'facebook', 'stage' => 'tocall', 'form_people' => 3, 'form_who_for' => 'family',
            'signed_up_at' => '2026-11-01T10:00:00Z', 'consent' => ['source' => 'meta_form', 'at' => '2026-11-01T10:00:00Z'],
            'persons' => [['role' => 'main', 'first_name' => 'Lorna', 'last_name' => 'Zqfile']],
            'activity' => [['at' => '2026-11-02T10:00:00Z', 'kind' => 'reply', 'actor' => 'claude', 'text' => 'Can my mum join too?', 'question' => true]],
            'form_answers' => [['label' => 'How many', 'value' => '3'], ['label' => 'Message', 'value' => 'Two kids']],
            'family_hints' => ['Son, 4']];
        $r = Kit::claude('POST', '/api/v1/import', ['leads' => [$il]]);
        status(200, $r);
        eq('created', $r->json()['results'][0]['result'] ?? null, $r->body);
        $lead = Leads::find((string)$r->json()['results'][0]['id']);
        $d = $pfDetail('amy', $lead)['lead'];
        eq(['Can my mum join too?'], array_column($d['open_questions'], 'text'));
        eq('Old tracker', $d['open_questions'][0]['from']);
        eq(3, $d['form_answers']['people']);
        eq(['Son, 4', null], $d['family_slots']);

        $x = json_encode(Erase::export(Leads::byId((int)$lead['id']))) ?: '';
        ok(str_contains($x, 'Two kids') && str_contains($x, 'Son, 4'), 'both in the export');
        $was = Actor::current();
        Actor::set(new Actor('user', Kit::ownerId()));
        try {
            Db::tx(static fn() => Erase::lead(Leads::byId((int)$lead['id']), 'asked'));
        } finally {
            Actor::set($was);
        }
        eq(['form_answers_enc' => null, 'family_hints_enc' => null], Db::one('SELECT form_answers_enc, family_hints_enc FROM `lead` WHERE id = :id', ['id' => (int)$lead['id']]));
    } finally {
        Db::exec("UPDATE api_token SET scopes = :s WHERE name = 'Claude'", ['s' => json_encode($prev)]);
    }
});
