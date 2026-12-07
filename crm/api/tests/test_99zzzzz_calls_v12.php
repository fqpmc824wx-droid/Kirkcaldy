<?php
declare(strict_types=1);

/**
 * V1.2 section A (7 Dec): the Calls card's server side. A10: an outcome from "another phone" (CallSwitch / tel: link)
 * may send call_seconds, timed from pressing Call, so History shows the real length instead of a fixed "1 min".
 * A4: a name fixed at read-back in Take details (main person) becomes the sign-up's name too. A3: "Skip for now" is
 * the existing skip outcome (not an attempt, back later). Synthetic data only (07700 900xxx). The clock only moves
 * forward.
 */

require_once __DIR__ . '/lib/DomainKit.php';

use KD\Core\Db;
use KD\Domain\Leads;
use KDTest\Client;
use KDTest\Kit;

$GLOBALS['__cv_phone'] = 870;
$cvPhone = static fn(): string => '+447700900' . $GLOBALS['__cv_phone']++;
$cvClaim = static function (Client $c, array $l): array {
    $r = $c->post('/api/queue/claim', ['lead_id' => $l['public_id']]);
    status(200, $r);
    return $r->json()['card'];
};
$cvOut = static function (Client $c, array $l, string $o, string $token, array $extra = [], array $more = []) {
    $l = Kit::fresh($l);
    return $c->post('/api/leads/' . $l['public_id'] . '/outcome', $more + ['outcome' => $o, 'version' => (int)$l['version'], 'lock_token' => $token,
        'dial_source' => 'other_phone', 'extra' => $extra]);
};

test('A10: call_seconds from the Calls card gives the real call length; without it the old 1 min; bad values ignored', static function () use ($cvPhone, $cvClaim, $cvOut): void {
    Kit::ensureStaff();
    Kit::advance('+1 minute');
    $amy = Kit::staff('amy');

    $a = Kit::lead(['phone' => $cvPhone(), 'name' => 'Test Timed Call']);
    $card = $cvClaim($amy, $a);
    status(200, $cvOut($amy, $a, 'no_answer', $card['lock']['token'], [], ['call_seconds' => 185]));
    $act = Db::one("SELECT * FROM activity WHERE lead_id = :l AND kind = 'call_out' ORDER BY id DESC LIMIT 1", ['l' => (int)$a['id']]);
    $meta = json_decode((string)$act['meta_json'], true);
    eq(185, $meta['seconds'], 'the seconds are kept');
    eq(4, $meta['minutes'], 'minutes from the timed start (rounded up as before)');
    $dial = Db::one('SELECT * FROM dial WHERE id = :d', ['d' => (int)$act['dial_id']]);
    eq(185, strtotime((string)$dial['returned_at']) - strtotime((string)$dial['started_at']), 'the dial starts when Call was pressed');
    $hist = $amy->get('/api/leads/' . $a['public_id'])->json()['history'];
    ok(str_contains($hist[0]['label'], '· 3 min'), 'History: whole minutes, rounded: ' . $hist[0]['label']);

    $b = Kit::lead(['phone' => $cvPhone(), 'name' => 'Test Short Call']);
    $card = $cvClaim($amy, $b);
    status(200, $cvOut($amy, $b, 'no_answer', $card['lock']['token'], [], ['call_seconds' => 42]));
    $hist = $amy->get('/api/leads/' . $b['public_id'])->json()['history'];
    ok(str_contains($hist[0]['label'], '· 42 s'), 'under a minute reads in seconds: ' . $hist[0]['label']);

    // Older clients (no call_seconds) and nonsense values: the old behaviour, 1 min, no seconds.
    foreach ([null, -5, 99999, '60'] as $i => $bad) {
        $c = Kit::lead(['phone' => $cvPhone(), 'name' => 'Test Old Client ' . $i]);
        $card = $cvClaim($amy, $c);
        status(200, $cvOut($amy, $c, 'no_answer', $card['lock']['token'], [], $bad === null ? [] : ['call_seconds' => $bad]));
        $meta = json_decode((string)Db::val("SELECT meta_json FROM activity WHERE lead_id = :l AND kind = 'call_out' ORDER BY id DESC LIMIT 1", ['l' => (int)$c['id']]), true);
        eq(1, $meta['minutes'], 'fixed 1 min for ' . json_encode($bad));
        ok(!isset($meta['seconds']), 'no seconds for ' . json_encode($bad));
    }
});

test('A4: a name fixed at read-back (Take details, main person) renames the sign-up; members keep their own names', static function () use ($cvPhone, $cvClaim, $cvOut): void {
    Kit::advance('+1 minute');
    $amy = Kit::staff('amy');
    $l = Kit::lead(['phone' => $cvPhone(), 'name' => 'Test Beverly Sandrs', 'form_people' => 1]);
    $main = (string)Db::val("SELECT public_id FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$l['id']]);
    $card = $cvClaim($amy, $l);
    $r = $cvOut($amy, $l, 'got_details', $card['lock']['token'], ['details' => [
        'persons' => [
            ['id' => $main, 'first_name' => 'Beverley', 'last_name' => 'Sanders', 'dob' => '1980-04-02', 'address_line1' => '3 Example Lane'],
            ['role' => 'member', 'first_name' => 'Ava', 'last_name' => 'Sanders', 'dob' => '2016-06-01'],
        ],
        'confirmed_read_back' => true,
    ]], ['call_seconds' => 300]);
    status(200, $r);
    $row = Leads::byId((int)$l['id']);
    eq('Beverley Sanders', $row['name'], 'the sign-up name follows the fixed spelling');
    eq('Beverley', $row['first_name']);
    $enc = Db::val('SELECT name_enc FROM `lead` WHERE id = :i', ['i' => (int)$l['id']]);
    ok($enc !== null && !str_contains((string)$enc, 'Beverley'), 'stored encrypted');
    $d = $amy->get('/api/leads/' . $l['public_id'])->json();
    eq('Beverley Sanders', $d['lead']['name']);
    $names = array_map(static fn($p) => trim($p['first_name'] . ' ' . $p['last_name']), $d['persons']);
    sort($names);
    eq(['Ava Sanders', 'Beverley Sanders'], $names, 'the family member added in the same panel');
    ok((int)Db::val("SELECT COUNT(*) FROM audit WHERE action = 'lead_update' AND entity_id = :p", ['p' => $l['public_id']]) >= 1, 'audited');

    // Same name sent again: no rename, no extra audit row.
    $before = (int)Db::val("SELECT COUNT(*) FROM audit WHERE action = 'lead_update' AND entity_id = :p", ['p' => $l['public_id']]);
    $m = Kit::lead(['phone' => $cvPhone(), 'name' => 'Test Kept Name']);
    $mainM = (string)Db::val("SELECT public_id FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$m['id']]);
    $card = $cvClaim($amy, $m);
    status(200, $cvOut($amy, $m, 'got_details', $card['lock']['token'], ['details' => [
        'persons' => [['id' => $mainM, 'dob' => '1979-01-02']], 'confirmed_read_back' => true]]));
    eq('Test Kept Name', Leads::byId((int)$m['id'])['name']);
    eq($before, (int)Db::val("SELECT COUNT(*) FROM audit WHERE action = 'lead_update' AND entity_id = :p", ['p' => $l['public_id']]));
});

test('A3: Skip for now is the skip outcome (not an attempt, no call logged), and it can be undone', static function () use ($cvPhone, $cvClaim): void {
    Kit::advance('+1 minute');
    $amy = Kit::staff('amy');
    $l = Kit::lead(['phone' => $cvPhone(), 'name' => 'Test Skip For Now']);
    $card = $cvClaim($amy, $l);
    $r = $amy->post('/api/leads/' . $l['public_id'] . '/outcome', ['outcome' => 'skip', 'version' => (int)Kit::fresh($l)['version'], 'lock_token' => $card['lock']['token'],
        'dial_source' => 'other_phone', 'extra' => ['reason' => 'not_now']]);
    status(200, $r);
    ok(str_starts_with($r->json()['toast'], 'Skipped · back at'), $r->json()['toast']);
    eq(0, (int)Kit::fresh($l)['attempts_today'], 'not an attempt');
    eq(0, (int)Db::val('SELECT COUNT(*) FROM dial WHERE lead_id = :l', ['l' => (int)$l['id']]), 'no call logged');
    ok($r->json()['undo_until'] !== null, 'Undo offered');
    status(200, $amy->post('/api/activity/' . $r->json()['activity_id'] . '/undo'));
    eq(null, Kit::fresh($l)['skip_until'], 'undone');
});
