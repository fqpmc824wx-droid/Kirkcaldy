<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/DomainKit.php';

use KD\Core\Db;
use KDTest\Kit;

// REVIEW-ONLY (not to commit): refresh overwrites newer CRM work / resurrects or duplicates persons.
$lead = static fn(string $pub) => Db::one('SELECT * FROM `lead` WHERE public_id = :p', ['p' => $pub]);

$base = static fn(string $ref, string $ph) => ['ref' => $ref, 'name' => 'Test Ailsa Review', 'phone' => $ph, 'source' => 'facebook',
    'signed_up_at' => '2026-11-10T09:00:00Z', 'stage' => 'To call', 'text_sent_at' => '2026-11-10T09:00:30Z',
    'persons' => [['role' => 'main', 'first_name' => 'Ailsa', 'last_name' => 'Review'], ['role' => 'member', 'first_name' => 'Calum', 'last_name' => 'Review', 'dob' => '2015-04-04']]];

test('review A: an erased family member is re-added by refresh', static function () use ($lead, $base): void {
    Kit::ensureStaff();
    Kit::at('2026-11-16T11:30:00Z');
    $b = $base('rv-a', '07700 900681');
    $id = Kit::claude('POST', '/api/v1/import', ['leads' => [$b]])->json()['results'][0]['id'];
    $l = $lead($id);
    Db::exec("UPDATE person SET erased_at = NOW(), first_name = NULL, last_name = NULL, dob_enc = NULL, dob_hmac = NULL WHERE lead_id = :l AND role = 'member'", ['l' => (int)$l['id']]);
    Kit::claude('POST', '/api/v1/import', ['leads' => [$b], 'refresh' => true]);
    eq(0, (int)Db::val("SELECT COUNT(*) FROM person WHERE lead_id = :l AND erased_at IS NULL AND first_name = 'Calum'", ['l' => (int)$l['id']]), 'erased Calum resurrected');
});

test('review B: a member renamed in the CRM is duplicated', static function () use ($lead, $base): void {
    Kit::at('2026-11-16T11:31:00Z');
    $b = $base('rv-b', '07700 900682');
    $id = Kit::claude('POST', '/api/v1/import', ['leads' => [$b]])->json()['results'][0]['id'];
    $l = $lead($id);
    Db::exec("UPDATE person SET first_name = 'Callum', name_norm = 'callum review' WHERE lead_id = :l AND role = 'member'", ['l' => (int)$l['id']]);
    Kit::claude('POST', '/api/v1/import', ['leads' => [$b], 'refresh' => true]);
    eq(2, (int)Db::val('SELECT COUNT(*) FROM person WHERE lead_id = :l AND erased_at IS NULL', ['l' => (int)$l['id']]), 'duplicate member');
});

test('review C: newer CRM work (booked stage, wrong-number fix, scheduled call-back) is overwritten', static function () use ($lead, $base): void {
    Kit::at('2026-11-16T11:32:00Z');
    $b = $base('rv-c', '07700 900683');
    $id = Kit::claude('POST', '/api/v1/import', ['leads' => [$b]])->json()['results'][0]['id'];
    $l = $lead($id);
    Db::exec("UPDATE `lead` SET stage = 'callback', next_step_type = 'callback', next_step_at = '2026-11-18 15:00:00.000' WHERE id = :i", ['i' => (int)$l['id']]);
    Kit::claude('POST', '/api/v1/import', ['leads' => [$b], 'refresh' => true]);
    $x = $lead($id);
    eq(['callback', 'callback', '2026-11-18 15:00:00.000'], [$x['stage'], $x['next_step_type'], $x['next_step_at']], 'staff call-back replaced');
});

test('review D: booked lead regressed to To call', static function () use ($lead, $base): void {
    Kit::at('2026-11-16T11:33:00Z');
    $b = $base('rv-d', '07700 900684');
    $id = Kit::claude('POST', '/api/v1/import', ['leads' => [$b]])->json()['results'][0]['id'];
    $l = $lead($id);
    Db::exec("UPDATE `lead` SET stage = 'booked', next_step_type = 'none', next_step_at = NULL WHERE id = :i", ['i' => (int)$l['id']]);
    Kit::claude('POST', '/api/v1/import', ['leads' => [$b], 'refresh' => true]);
    eq('booked', $lead($id)['stage'], 'booked regressed');
});
