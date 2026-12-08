<?php
declare(strict_types=1);

/**
 * V1.2 sections C and D (7 Dec): the shell, Board, Call-backs, Numbers, Settings and audit fixes on the server side.
 * C1 the calls pill says "any time" while call_hours = '0'; C5 a complete person with no real next step is not "To
 * call" on the Board; C6/D3 the Call-backs badge counts exactly the rows the page lists (missed from earlier days +
 * today's); C7/D2 Numbers labels and money; C8 no shift maths without shifts; C9 the audit log can hide call locks;
 * D1 On the list is refused by the server for every role while details are missing; D5 a missed call-back alert
 * resolves itself; D6 one Text rule (in Dentally + texting hours). Synthetic data only (07700 900xxx).
 * The clock only moves forward.
 */

require_once __DIR__ . '/lib/DomainKit.php';

use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Cron\Jobs;
use KD\Domain\Callbacks;
use KD\Domain\Flags;
use KDTest\Kit;

$GLOBALS['__sv_phone'] = 940;
$svPhone = static fn(): string => '+447700900' . $GLOBALS['__sv_phone']++;
/** Fill the main person's DOB and first line (test set-up, not audited). */
$svComplete = static function (array $lead): void {
    $pid = (int)Db::val("SELECT id FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$lead['id']]);
    Db::update('person', ['dob_enc' => Crypto::field('1980-03-04'), 'address_line1_enc' => Crypto::field('1 Example Road')], 'id = :id', ['id' => $pid]);
};
/** The next London instant at HH:MM after the virtual clock (winter: London = UTC). */
$svNextAt = static function (string $hm): string {
    $now = Clock::now();
    $t = new DateTimeImmutable($now->format('Y-m-d') . ' ' . $hm, Clock::londonTz());
    if ($t <= $now) {
        $t = $t->modify('+1 day');
    }
    return $t->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
};

test('C1: the calls pill carries any_time while call_hours is 0', static function (): void {
    Kit::ensureStaff();
    Kit::advance('+1 minute');
    $amy = Kit::staff('amy');
    \KD\Domain\Settings::put('call_hours', '0');
    try {
        $c = $amy->get('/api/shell')->json()['calling'];
        eq(true, $c['any_time'], 'calls have no time limit');
        eq(true, $c['open']);
        \KD\Domain\Settings::put('call_hours', '1');
        eq(false, $amy->get('/api/shell')->json()['calling']['any_time'], 'with the calling window on, the real window shows');
    } finally {
        \KD\Domain\Settings::put('call_hours', '1'); // the suite runs with the window on (test_10)
    }
});

test('D1: On the list is refused by the server for owner and reception while details are missing; allowed once complete', static function () use ($svPhone, $svComplete): void {
    Kit::advance('+1 minute');
    foreach (['amy', 'owner'] as $who) {
        $c = Kit::staff($who);
        $l = Kit::lead(['phone' => $svPhone(), 'name' => 'Test Board Move ' . $who]);
        $r = $c->post('/api/leads/' . $l['public_id'] . '/stage', ['stage' => 'complete', 'version' => (int)$l['version']]);
        status(422, $r, 'not_allowed_now');
        ok(str_starts_with((string)$r->json()['detail'], 'Still missing'), "$who: the reason names what is missing");
        eq('tocall', Kit::fresh($l)['stage'], "$who: not moved");
        $svComplete($l);
        $l = Kit::fresh($l);
        status(200, $c->post('/api/leads/' . $l['public_id'] . '/stage', ['stage' => 'complete', 'version' => (int)$l['version']]));
        eq('complete', Kit::fresh($l)['stage'], "$who: moved once complete");
    }
});

test('C5: the Board shows a complete person with only a "ring" next step under On the list, not To call', static function () use ($svPhone, $svComplete): void {
    Kit::advance('+1 minute');
    $amy = Kit::staff('amy');
    // source 'other' and ?source=other: a lane shows at most 50 cards, and the full suite fills To call well past that.
    $plain = Kit::lead(['phone' => $svPhone(), 'name' => 'Test Board Complete', 'source' => 'other']);
    $svComplete($plain);
    $real = Kit::lead(['phone' => $svPhone(), 'name' => 'Test Board Callback', 'source' => 'other']);
    $svComplete($real);
    Kit::set($real, ['next_step_type' => 'callback', 'next_step_at' => Clock::db(Clock::now()->modify('+2 hours'))]);
    $open = Kit::lead(['phone' => $svPhone(), 'name' => 'Test Board Missing', 'source' => 'other']);
    $lanes = array_column($amy->get('/api/board?source=other')->json()['lanes'], null, 'stage');
    $ids = static fn(string $s) => array_column($lanes[$s]['cards'], 'id');
    ok(in_array($plain['public_id'], $ids('complete'), true) && !in_array($plain['public_id'], $ids('tocall'), true), 'complete + ring: On the list');
    ok(in_array($real['public_id'], $ids('tocall'), true), 'complete + a real call-back: still To call');
    ok(in_array($open['public_id'], $ids('tocall'), true), 'missing details: To call');
});

test('C6/D3: the Call-backs badge counts the rows the page lists: missed from earlier days (with their date) plus today', static function () use ($svPhone): void {
    Kit::advance('+1 minute');
    $amy = Kit::staff('amy');
    $before = $amy->get('/api/today')->json();
    $n0 = count($before['missed_callbacks']) + count($before['callbacks_today']);
    eq($n0, (int)$amy->get('/api/shell')->json()['counts']['callbacks_due'], 'they agree to begin with');
    $old = Kit::lead(['phone' => $svPhone(), 'name' => 'Test Missed Yesterday', 'stage' => 'callback', 'next_step_type' => 'callback',
        'next_step_at' => Clock::db(Clock::now()->modify('-1 day')->setTime(14, 0))]);
    $noCall = Kit::lead(['phone' => $svPhone(), 'name' => 'Test No Calls', 'stage' => 'callback', 'next_step_type' => 'callback', 'stop_call' => 1,
        'next_step_at' => Clock::db(Clock::now()->modify('-1 day')->setTime(15, 0))]);
    $t = $amy->get('/api/today')->json();
    $missed = array_column($t['missed_callbacks'], null, 'at');
    ok(in_array($old['public_id'], array_map(static fn($m) => $m['lead']['id'], $t['missed_callbacks']), true), 'yesterday\'s call-back is on the page');
    ok(!in_array($noCall['public_id'], array_map(static fn($m) => $m['lead']['id'], $t['missed_callbacks']), true), 'not someone who asked not to be rung');
    foreach ($missed as $m) {
        eq('missed', $m['status']);
        ok(preg_match('/^\d{4}-\d{2}-\d{2}T/', $m['at']) === 1, 'each has its date and time');
    }
    eq(count($t['missed_callbacks']) + count($t['callbacks_today']), (int)$amy->get('/api/shell')->json()['counts']['callbacks_due'], 'badge = page');
    eq($n0 + 1, (int)$amy->get('/api/shell')->json()['counts']['callbacks_due']);
});

test('D5: a Missed call-back alert resolves itself when the call-back is moved, done or cleared (and stays while it is not)', static function () use ($svPhone): void {
    Kit::advance('+1 minute');
    $owner = Kit::staff('owner');
    $mk = static function (string $name) use ($svPhone): array {
        $at = Clock::now()->modify('-40 minutes');
        $l = Kit::lead(['phone' => $svPhone(), 'name' => $name, 'stage' => 'callback', 'next_step_type' => 'callback', 'next_step_at' => Clock::db($at)]);
        return [$l, $at];
    };
    [$stay] = $mk('Test Missed Stays');
    [$moved] = $mk('Test Missed Moved');
    [$done] = $mk('Test Missed Done');
    [$cleared] = $mk('Test Missed Cleared');
    Jobs::missedCallbacks();
    $open = static fn(array $l): int => (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'missed_callback' AND resolved_at IS NULL AND lead_id = :l", ['l' => (int)$l['id']]);
    foreach ([$stay, $moved, $done, $cleared] as $l) {
        eq(1, $open($l), 'raised');
    }
    Kit::set($moved, ['next_step_at' => Clock::db(Clock::now()->modify('+1 day')->setTime(10, 0))]);
    Db::insert('activity', ['public_id' => \KD\Core\Ulid::new(), 'lead_id' => (int)$done['id'], 'kind' => 'call_out', 'at' => Clock::db(), 'actor_type' => 'user',
        'actor_user_id' => Kit::amyId(), 'outcome' => 'no_answer']);
    Kit::set($cleared, ['next_step_type' => 'ring']);
    $needs = $owner->get('/api/flags')->json()['flags'];
    $leadIds = array_map(static fn($f) => $f['lead']['id'] ?? null, array_filter($needs, static fn($f) => $f['kind'] === 'missed_callback'));
    ok(in_array($stay['public_id'], $leadIds, true), 'still missed: still on Needs you');
    foreach ([$moved, $done, $cleared] as $l) {
        ok(!in_array($l['public_id'], $leadIds, true), 'gone from Needs you');
        eq(0, $open($l), 'resolved');
    }
    eq('system', Db::val("SELECT resolved_by FROM flag WHERE kind = 'missed_callback' AND lead_id = :l", ['l' => (int)$moved['id']]), 'resolved by the system');
    eq(0, Callbacks::settleMissed(), 'nothing more to settle');
    eq(1, $open($stay));
    Flags::resolveByKey('missed_callback', (string)Db::val("SELECT dedupe_key FROM flag WHERE kind = 'missed_callback' AND lead_id = :l", ['l' => (int)$stay['id']]), 'tidy');
});

test('D5 (verifier): the polled shell settles missed call-backs at most once a minute; the cron and Needs you always do', static function () use ($svPhone): void {
    Kit::advance('+2 minutes');
    $owner = Kit::staff('owner');
    $open = static fn(array $l): int => (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'missed_callback' AND resolved_at IS NULL AND lead_id = :l", ['l' => (int)$l['id']]);
    $mk = static fn(string $n): array => Kit::lead(['phone' => $svPhone(), 'name' => $n, 'stage' => 'callback', 'next_step_type' => 'callback', 'next_step_at' => Clock::db(Clock::now()->modify('-40 minutes'))]);
    $a = $mk('Test Settle Shell A');
    $b = $mk('Test Settle Shell B');
    Jobs::missedCallbacks();
    eq(1, $open($a));
    status(200, $owner->get('/api/shell')); // the first poll this minute settles (nothing to settle yet)
    Kit::set($a, ['next_step_type' => 'ring']);
    status(200, $owner->get('/api/shell'));
    eq(1, $open($a), 'a second poll in the same minute writes nothing');
    Kit::advance('+1 minute');
    status(200, $owner->get('/api/shell'));
    eq(0, $open($a), 'the next minute it is settled');
    Kit::set($b, ['next_step_type' => 'ring']);
    $flags = $owner->get('/api/flags')->json()['flags'];
    ok(!in_array($b['public_id'], array_map(static fn($f) => $f['lead']['id'] ?? null, $flags), true), 'opening Needs you always settles first');
    eq(0, $open($b));
});

test('C7/D2: Numbers: sign-up forms today agree with the owner\'s tile; ads and £ only for money.view, £ only with spend data; reception sees her own calls line', static function (): void {
    Kit::advance('+1 minute');
    $amy = Kit::staff('amy');
    $owner = Kit::staff('owner');
    $a = $amy->get('/api/numbers')->json();
    eq(false, $a['money']);
    eq([], $a['ads'], 'no ad sign-ups or spend for reception');
    eq(false, $a['spend_known']);
    $o = $owner->get('/api/numbers')->json();
    eq(true, $o['money']);
    eq((int)Db::val('SELECT COUNT(*) FROM ad_metric') > 0, $o['spend_known'], '£ columns only once spend data exists');
    $tile = array_column($owner->get('/api/overview')->json()['tiles'], null, 'key')['signups_today'];
    eq('sign-up forms today', $tile['label'], 'labelled with what it counts');
    eq($tile['value'], $o['signups_today'], 'Numbers and Overview agree');
    eq($tile['value'], $a['signups_today']);
    foreach ($a['calls_range']['by_caller'] as $c) {
        eq((string)\KD\Domain\Views::user(Kit::amyId())['name'], $c['name'], 'only her own line');
    }
});

test('C8: with no shifts set for today the Overview queue has no "shift time left / over" maths', static function (): void {
    Kit::advance('+1 minute');
    $owner = Kit::staff('owner');
    $today = (int)Clock::london(Clock::now())->format('N');
    $saved = Db::all('SELECT * FROM shift_pattern WHERE weekday = :w', ['w' => $today]);
    Db::exec('DELETE FROM shift_pattern WHERE weekday = :w', ['w' => $today]);
    try {
        $q = $owner->get('/api/overview')->json()['queue'];
        eq(false, $q['shifts_set']);
        eq(null, $q['shift_left_minutes']);
        ok(!str_contains($q['text'], 'shift time left') && !str_contains($q['text'], 'over') && str_contains($q['text'], 'Set your shifts'), $q['text']);
        Kit::shift(Kit::amyId(), $today, '00:00', '23:59');
        $q = $owner->get('/api/overview')->json()['queue'];
        eq(true, $q['shifts_set']);
        ok(str_contains($q['text'], 'shift time left'), $q['text']);
    } finally {
        Db::exec('DELETE FROM shift_pattern WHERE weekday = :w', ['w' => $today]);
        foreach ($saved as $row) {
            Db::insert('shift_pattern', $row);
        }
    }
});

test('C9: the audit log can leave out the call locks (hide_locks=1)', static function () use ($svPhone): void {
    Kit::advance('+1 minute');
    $amy = Kit::staff('amy');
    $owner = Kit::staff('owner');
    $l = Kit::lead(['phone' => $svPhone(), 'name' => 'Test Lock Row']);
    status(200, $amy->post('/api/queue/claim', ['lead_id' => $l['public_id']]));
    $all = array_column($owner->get('/api/audit?limit=200')->json()['items'], 'action');
    ok(in_array('lock_claim', $all, true), 'shown by default (the API is unchanged)');
    $hidden = array_column($owner->get('/api/audit?limit=200&hide_locks=1')->json()['items'], 'action');
    ok($hidden !== [] && !in_array('lock_claim', $hidden, true) && !in_array('lock_release', $hidden, true), 'left out with hide_locks=1');
});

test('D6: one Text rule: blocked with the reason outside texting hours and until in Dentally; open inside the hours', static function () use ($svPhone, $svNextAt): void {
    Kit::at($svNextAt('21:30'));
    $amy = Kit::staff('amy');
    $l = Kit::lead(['phone' => $svPhone(), 'name' => 'Test Text Rule', 'stage' => 'complete', 'next_step_type' => 'none']);
    $t = $amy->get('/api/leads/' . $l['public_id'])->json()['lead']['texts'];
    eq([false, 'not_in_dentally'], [$t['allowed'], $t['blocked']['code']], 'not in Dentally yet');
    eq('Text opens once their details are in Dentally (✓ Complete).', $t['blocked']['text']);
    Db::exec("UPDATE person SET dentally_patient_id = '61940', dentally_status = 'in_dentally' WHERE lead_id = :l AND role = 'main'", ['l' => (int)$l['id']]);
    $t = $amy->get('/api/leads/' . $l['public_id'])->json()['lead']['texts'];
    eq([false, 'outside_hours'], [$t['allowed'], $t['blocked']['code']], '21:30: blocked, with the reason');
    ok(str_contains($t['blocked']['text'], '08:00–21:00') && preg_match('/Text opens at (08|11):00/', $t['blocked']['text']) === 1, $t['blocked']['text']);
    eq([], $t['templates'], 'nothing to pick while blocked');
    Kit::at($svNextAt('12:00')); // after 11:00, so open on a Sunday too
    $t = Kit::staff('amy')->get('/api/leads/' . $l['public_id'])->json()['lead']['texts'];
    eq([true, null], [$t['allowed'], $t['blocked']], '12:00: open');
});
