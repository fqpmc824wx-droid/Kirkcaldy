<?php
declare(strict_types=1);

/**
 * V1.2 F1–F3 (7 Dec): "What they've told us" (lead.told_us_enc, one line per channel the person used, migration 0025)
 * and the old tracker's checks (lead.tracker_checks_enc). Synthetic data only (07700 900xxx, *.test). Runs after the
 * integration review file; the clock only moves forward.
 */

require_once __DIR__ . '/lib/DomainKit.php';

use KD\Core\Db;
use KD\Domain\Erase;
use KD\Domain\Leads;
use KDTest\Harness;
use KDTest\Kit;

$GLOBALS['__tu_phone'] = 840;
$tuPhone = static fn(): string => '+447700900' . $GLOBALS['__tu_phone']++;
$tuPatch = static function (array $l, array $body) {
    return Kit::staff('amy')->req('PATCH', '/api/leads/' . $l['public_id'], ['version' => (int)Kit::fresh($l)['version']] + $body);
};
$tuImportOpen = static function (): array {
    $sc = json_decode((string)Db::val("SELECT scopes FROM api_token WHERE name = 'Claude'"), true);
    $prev = $sc;
    $sc['import:write'] = Harness::$now->modify('+2 hours')->format('Y-m-d\TH:i:s\Z');
    Db::exec("UPDATE api_token SET scopes = :s WHERE name = 'Claude'", ['s' => json_encode($sc)]);
    return $prev;
};
$tuImportClose = static function (array $prev): void {
    Db::exec("UPDATE api_token SET scopes = :s WHERE name = 'Claude'", ['s' => json_encode($prev)]);
};

test('told_us (0025): staff set one line per channel, each overwritten; stored only encrypted; audited without the words; fed by name only', static function () use ($tuPhone, $tuPatch): void {
    Kit::ensureStaff();
    Kit::advance('+1 minute');
    $l = Kit::lead(['phone' => $tuPhone(), 'name' => 'Test Told Us', 'next_step_at' => '2027-01-04 10:00:00.000']);
    $amy = Kit::staff('amy');
    $d = $amy->get('/api/leads/' . $l['public_id'])->json()['lead'];
    eq(['lines' => [], 'updated_at' => null, 'updated_by' => null, 'stale' => true], $d['told_us'], 'empty and stale by default (F2: check the inboxes)');
    eq([], $d['tracker_checks']);

    $feedBefore = (int)Db::val('SELECT COALESCE(MAX(seq), 0) FROM change_log');
    $r = $tuPatch($l, ['told_us' => ['whatsapp' => "  Sent DOB +   address,\n will send the kids' names later. ", 'email' => 'No reply.']]);
    status(200, $r);
    $tu = $r->json()['lead']['told_us'];
    eq(['whatsapp', 'email'], array_column($tu['lines'], 'channel'), 'in the fixed channel order');
    eq(["Sent DOB + address, will send the kids' names later.", 'No reply.'], array_column($tu['lines'], 'text'), 'one line each, spaces squashed');
    eq('WhatsApp', $tu['lines'][0]['label']);
    eq('user', $tu['updated_by']['type']);
    ok($tu['updated_at'] !== null && $tu['stale'] === false, 'fresh: dated and not stale');
    $row = Kit::fresh($l);
    ok($row['told_us_enc'] !== null && !str_contains((string)$row['told_us_enc'], 'kids'), 'stored only encrypted');
    eq((string)Kit::amyId(), (string)$row['told_us_by']);

    // Overwritten per channel: a new WhatsApp line replaces the old one, Email is kept, "" removes a line.
    $r = $tuPatch($l, ['told_us' => ['whatsapp' => 'Sent all three names.', 'text' => 'Asked if we are part of a group - NOT ANSWERED.']]);
    status(200, $r);
    eq(['whatsapp' => 'Sent all three names.', 'text' => 'Asked if we are part of a group - NOT ANSWERED.', 'email' => 'No reply.'],
        array_column($r->json()['lead']['told_us']['lines'], 'text', 'channel'));
    $r = $tuPatch($l, ['told_us' => ['email' => '']]);
    eq(['whatsapp', 'text'], array_column($r->json()['lead']['told_us']['lines'], 'channel'), 'a blank line removes that channel');

    $audit = Db::all("SELECT * FROM audit WHERE action = 'lead_update' AND entity_id = :p", ['p' => $l['public_id']]);
    ok(count($audit) >= 3, 'each change is audited');
    ok(!str_contains(json_encode($audit) ?: '', 'names'), 'the audit rows never hold the words');
    $fed = json_encode(Db::all('SELECT * FROM change_log WHERE seq > :s', ['s' => $feedBefore])) ?: '';
    ok(str_contains($fed, 'told_us') && !str_contains($fed, 'names'), 'the feed says it changed, never what it says');
});

test('told_us: refused with NHS wording, a blocked name, their other practice, health details, too long, an unknown channel or the wrong shape', static function () use ($tuPhone, $tuPatch): void {
    Kit::advance('+1 minute');
    $l = Kit::lead(['phone' => $tuPhone(), 'name' => 'Test Told Refused']);
    status(200, $tuPatch($l, ['other_practice' => 'Quarrytown Smiles']));
    Db::insert('blocked_term', ['term' => 'Zqgroup Dental', 'kind' => 'name', 'added_at' => '2026-12-01 10:00:00.000']);
    try {
        foreach (['Is this Zqgroup dental?', 'Still with quarrytown smiles', 'Has an abscess', str_repeat('x', 601)] as $bad) {
            $r = $tuPatch($l, ['told_us' => ['whatsapp' => $bad]]);
            status(400, $r, 'validation_failed');
            ok(isset($r->json()['fields']['told_us.whatsapp']), 'the field names the channel: ' . $r->body);
        }
        status(400, $tuPatch($l, ['told_us' => ['fax' => 'Hello']]), 'validation_failed');
        status(400, $tuPatch($l, ['told_us' => ['whatsapp' => 5]]), 'validation_failed');
        status(400, $tuPatch($l, ['told_us' => ['Just a list']]), 'validation_failed');
        status(400, $tuPatch($l, ['told_us' => 'plain text']), 'validation_failed');
        eq(null, Kit::fresh($l)['told_us_enc'], 'nothing saved');
        status(200, $tuPatch($l, ['told_us' => ['call' => 'Asked about the group, said no to private.']])); // the fact that they asked is fine
    } finally {
        Db::exec("DELETE FROM blocked_term WHERE term = 'Zqgroup Dental'");
    }
});

test('told_us via Claude\'s upsert: set on create and on a later row (overwritten), a refused line is a warning, never a failed sign-up', static function () use ($tuPhone): void {
    Kit::advance('+1 minute');
    $base = ['signed_up_at' => '2026-12-01T10:00:00Z', 'source' => 'facebook', 'name' => 'Test Told Upsert', 'phone' => '07700 900860',
        'email' => 'told.upsert@example.test', 'consent' => ['source' => 'meta_form', 'at' => '2026-12-01T10:00:00Z']];
    $r = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'tu-1', 'told_us' => ['messenger' => 'Replied: will ring back after 5.']] + $base]]);
    status(200, $r);
    $res = $r->json()['results'][0];
    eq('created', $res['result'], $r->body);
    $lead = Leads::find((string)$res['id']);
    $d = Kit::staff('amy')->get('/api/leads/' . $lead['public_id'])->json()['lead']['told_us'];
    eq([['messenger', 'Replied: will ring back after 5.', 'claude']], array_map(static fn($x) => [$x['channel'], $x['text'], $x['updated_by']['type']], $d['lines']));
    eq('claude', $d['updated_by']['type']);

    // The same person again (her phone): the line is overwritten, a bad line is dropped with a warning, the rest is kept.
    $r = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'tu-2', 'told_us' => ['messenger' => 'Sent her DOB.', 'email' => 'Has an abscess']] + $base]]);
    status(200, $r);
    $res = $r->json()['results'][0];
    eq('updated', $res['result'], $r->body);
    ok(in_array('told_us_refused:email', $res['warnings'] ?? [], true), 'refused line reported: ' . $r->body);
    eq(['messenger' => 'Sent her DOB.'], array_column(Kit::staff('amy')->get('/api/leads/' . $lead['public_id'])->json()['lead']['told_us']['lines'], 'text', 'channel'));
    // Nothing new: unchanged.
    $r = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'tu-2', 'told_us' => ['messenger' => 'Sent her DOB.']] + $base]]);
    eq('unchanged', $r->json()['results'][0]['result'], $r->body);
    // The wrong shape is a 400 for the whole batch, like any other bad field.
    status(400, Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [['ref' => 'tu-3', 'told_us' => 'plain'] + $base]]), 'validation_failed');
});

test('import (F3): the old tracker\'s needs are kept as checks (DOB/address left to the Lead Desk), told_us is set, a refresh keeps staff work', static function () use ($tuImportOpen, $tuImportClose, $tuPatch): void {
    Kit::advance('+1 minute');
    $prev = $tuImportOpen();
    try {
        $il = ['ref' => 'tu-imp-1', 'name' => 'Kenna Zqtold', 'phone' => '07700 900861', 'source' => 'facebook', 'stage' => 'tocall',
            'signed_up_at' => '2026-11-01T10:00:00Z', 'consent' => ['source' => 'meta_form', 'at' => '2026-11-01T10:00:00Z'],
            'persons' => [['role' => 'main', 'first_name' => 'Kenna', 'last_name' => 'Zqtold']],
            'needs' => ['Date of birth', 'Address', 'CONFIRM NAME (could be Kenna Zqsample)', '  CONFIRM NAME (could be Kenna Zqsample) ', 'Asked about NHS (7 Dec: allowed)'],
            'told_us' => ['whatsapp' => 'Sent address, DOB to follow.']];
        $r = Kit::claude('POST', '/api/v1/import', ['leads' => [$il]]);
        status(200, $r);
        eq('created', $r->json()['results'][0]['result'] ?? null, $r->body);
        $lead = Leads::find((string)$r->json()['results'][0]['id']);
        $d = Kit::staff('amy')->get('/api/leads/' . $lead['public_id'])->json()['lead'];
        eq(['CONFIRM NAME (could be Kenna Zqsample)', 'Asked about NHS (7 Dec: allowed)'], $d['tracker_checks'], 'the warning is kept once; DOB and address are not; NHS wording may be recorded (Hamza 7 Dec)');
        eq(['whatsapp' => 'Sent address, DOB to follow.'], array_column($d['told_us']['lines'], 'text', 'channel'));
        ok(!str_contains((string)Kit::fresh($lead)['tracker_checks_enc'], 'CONFIRM'), 'stored only encrypted');

        // A refresh before anyone worked on her: the tracker's newer needs replace the old ones.
        $il['needs'] = ['CONFIRM NAME (could be Kenna Zqsample)', 'Two tracker records - check'];
        $r = Kit::claude('POST', '/api/v1/import', ['leads' => [$il], 'refresh' => true]);
        eq('updated', $r->json()['results'][0]['result'] ?? null, $r->body);
        eq(['CONFIRM NAME (could be Kenna Zqsample)', 'Two tracker records - check'], Kit::staff('amy')->get('/api/leads/' . $lead['public_id'])->json()['lead']['tracker_checks']);

        // Staff clear one check and change the WhatsApp line: a later refresh keeps both and says so.
        $lead = Kit::fresh($lead);
        $p = $tuPatch($lead, ['tracker_checks' => ['Two tracker records - check', 'Something new'], 'told_us' => ['whatsapp' => 'Sent DOB too.']]);
        status(200, $p);
        eq(['Two tracker records - check'], $p->json()['lead']['tracker_checks'], 'staff keep or clear checks, never add new text');
        $il['told_us'] = ['whatsapp' => 'Sent address, DOB to follow.', 'email' => 'No reply.'];
        $r = Kit::claude('POST', '/api/v1/import', ['leads' => [$il], 'refresh' => true]);
        $res = $r->json()['results'][0];
        ok(in_array('crm_newer:tracker_checks', $res['warnings'], true) && in_array('crm_newer:told_us.whatsapp', $res['warnings'], true), $r->body);
        $d = Kit::staff('amy')->get('/api/leads/' . $lead['public_id'])->json()['lead'];
        eq(['Two tracker records - check'], $d['tracker_checks']);
        eq(['whatsapp' => 'Sent DOB too.', 'email' => 'No reply.'], array_column($d['told_us']['lines'], 'text', 'channel'), 'an empty channel is still filled');
        status(200, $tuPatch(Kit::fresh($lead), ['tracker_checks' => null]));
        eq([], Kit::staff('amy')->get('/api/leads/' . $lead['public_id'])->json()['lead']['tracker_checks'], 'null clears them');
    } finally {
        $tuImportClose($prev);
    }
});

test('told_us and tracker checks: in the single-person export, blanked on erasure (Erase::PLAN)', static function () use ($tuPhone, $tuPatch): void {
    Kit::advance('+1 minute');
    $l = Kit::lead(['phone' => $tuPhone(), 'name' => 'Test Told Erase']);
    status(200, $tuPatch($l, ['told_us' => ['call' => 'Wants a call after 6.']]));
    Db::tx(static fn() => Leads::update(Kit::fresh($l), \KD\Domain\ToldUs::checkColumns(['CONFIRM NAME (could be Zq Other)']), 'import_update', ['bump' => false]));
    $x = json_encode(Erase::export(Leads::byId((int)$l['id']))) ?: '';
    ok(str_contains($x, 'Wants a call after 6.') && str_contains($x, 'CONFIRM NAME'), 'both in the export');
    $prev = \KD\Core\Actor::current();
    \KD\Core\Actor::set(new \KD\Core\Actor('user', Kit::ownerId()));
    try {
        Db::tx(static fn() => Erase::lead(Leads::byId((int)$l['id']), 'asked'));
    } finally {
        \KD\Core\Actor::set($prev);
    }
    $row = Db::one('SELECT told_us_enc, told_us_at, told_us_by, tracker_checks_enc FROM `lead` WHERE id = :id', ['id' => (int)$l['id']]);
    eq(['told_us_enc' => null, 'told_us_at' => null, 'told_us_by' => null, 'tracker_checks_enc' => null], $row);
});
