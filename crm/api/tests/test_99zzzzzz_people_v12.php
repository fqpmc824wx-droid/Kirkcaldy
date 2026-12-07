<?php
declare(strict_types=1);

/**
 * V1.2 section B (7 Dec): People, Add someone and the person page, server side.
 *   B9  "Hold – don't call" (migration 0026): a required reason, stored only encrypted; held people never appear in
 *       Calls (queue, claim, counts), Ring today or Call-backs today; a pill flag on People rows; erased with the rest.
 *   B2  POST /api/duplicate-check: Add someone's live duplicate check on phone and email, before saving.
 *   B5  the texts counter counts texts sent before the Lead Desk (the old tracker): Texts panel `earlier`.
 *   B6  a weekday time always carries its date ("Wed 2 Dec, 16:43").
 *   B8  People answers `everyone`, for "Filtered: x of N".
 * Synthetic data only (07700 900xxx, *.test). The clock only moves forward.
 */

require_once __DIR__ . '/lib/DomainKit.php';

use KD\Core\Clock;
use KD\Core\Db;
use KD\Domain\Erase;
use KD\Domain\Leads;
use KD\Domain\Lists;
use KD\Domain\Queue;
use KDTest\Kit;

$GLOBALS['__pb_phone'] = 890;
$pbPhone = static fn(): string => '+447700900' . $GLOBALS['__pb_phone']++;
$pbPatch = static function (array $l, array $body) {
    return Kit::staff('amy')->req('PATCH', '/api/leads/' . $l['public_id'], ['version' => (int)Kit::fresh($l)['version']] + $body);
};
/** Lead ids in Amy's Calls queue: claimable rows and hidden ones (every reason). */
$pbInQueue = static function (array $l): bool {
    $amy = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => Kit::amyId()]);
    $q = Queue::build($amy, Clock::now());
    $ids = array_merge(array_map(static fn($r) => (int)$r['lead']['id'], $q['rows']), array_map(static fn($r) => (int)$r['lead']['id'], $q['hidden']));
    return in_array((int)$l['id'], $ids, true);
};

test('B9 hold: a reason is required; stored only encrypted; out of Calls, Ring today and Call-backs today; back when taken off', static function () use ($pbPhone, $pbPatch, $pbInQueue): void {
    Kit::ensureStaff();
    Kit::advance('+1 minute');
    $l = Kit::lead(['phone' => $pbPhone(), 'name' => 'Test Hold Person']);
    $amyRow = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => Kit::amyId()]);
    $sunday = \KD\Domain\Hours::noFollowUps(Clock::now());
    if (!$sunday) {
        ok($pbInQueue($l), 'due and in the queue before the hold');
    }
    $d = Kit::staff('amy')->get('/api/leads/' . $l['public_id'])->json()['lead'];
    eq(false, $d['hold']);
    eq(null, $d['hold_detail']);

    status(400, $pbPatch($l, ['hold' => '   ']), 'validation_failed');
    status(400, $pbPatch($l, ['hold' => 5]), 'validation_failed');
    status(400, $pbPatch($l, ['hold' => str_repeat('x', 121)]), 'validation_failed');
    $r = $pbPatch($l, ['hold' => 'Toothache, wait until it settles']);
    status(400, $r, 'validation_failed');
    ok(isset($r->json()['fields']['hold']), 'health details refused: ' . $r->body);

    $r = $pbPatch($l, ['hold' => "  Hamza   to decide "]);
    status(200, $r);
    $d = $r->json()['lead'];
    eq(true, $d['hold']);
    eq('Hamza to decide', $d['hold_detail']['reason']);
    eq('user', $d['hold_detail']['by']['type']);
    $row = Kit::fresh($l);
    ok($row['hold_at'] !== null && $row['hold_reason_enc'] !== null && !str_contains((string)$row['hold_reason_enc'], 'Hamza'), 'stored only encrypted');
    eq((string)Kit::amyId(), (string)$row['hold_by']);
    $audit = json_encode(Db::all("SELECT * FROM audit WHERE action = 'lead_update' AND entity_id = :p", ['p' => $l['public_id']])) ?: '';
    ok(!str_contains($audit, 'Hamza to decide'), 'the audit never holds the reason in plain');
    $hist = Kit::staff('amy')->get('/api/leads/' . $l['public_id'])->json()['history'];
    ok(str_contains($hist[0]['label'], "On hold – don't call") && !str_contains(json_encode($hist) ?: '', 'Hamza to decide'), 'History says so, without the reason');

    ok(!$pbInQueue($l), 'never in Calls (not even hidden)');
    $data = Lists::load($amyRow);
    $fresh = $data['leads'][(int)$l['id']];
    ok(!Lists::matches('ring-today', $fresh, $data, $amyRow, Clock::now()), 'not on Ring today');
    ok(Lists::matches('on-hold', $fresh, $data, $amyRow, Clock::now()), 'on the On hold list');
    foreach (Lists::CALL_LISTS as $key) {
        ok(!Lists::matches($key, $fresh, $data, $amyRow, Clock::now()), "not on the call list $key while on hold");
    }
    if (Lists::missingDob($data['persons'][(int)$l['id']] ?? [])) {
        ok(Lists::matches('missing-dob', array_merge($fresh, ['hold_at' => null]), $data, $amyRow, Clock::now()), 'only the hold kept them off Missing date of birth');
    }
    $claim = Kit::staff('amy')->post('/api/queue/claim', []);
    ok($claim->status !== 200 || ($claim->json()['card']['lead']['id'] ?? null) !== $l['public_id'], 'claim-next never hands them out');

    // A call-back today: not counted or listed while on hold.
    $cbAt = Clock::now()->modify('+5 minutes');
    if (\KD\Domain\Hours::date($cbAt) === \KD\Domain\Hours::date(Clock::now())) {
        Kit::set($l, ['next_step_type' => 'callback', 'next_step_at' => Clock::db($cbAt), 'stage' => 'callback']);
        $shellHeld = (int)Kit::staff('amy')->get('/api/shell')->json()['counts']['callbacks_due'];
        $data = Lists::load($amyRow);
        ok(!Lists::matches('callbacks-today', $data['leads'][(int)$l['id']], $data, $amyRow, Clock::now()), 'not on Call-backs today');
        status(200, $pbPatch($l, ['hold' => null]));
        $shellFree = (int)Kit::staff('amy')->get('/api/shell')->json()['counts']['callbacks_due'];
        eq($shellHeld + 1, $shellFree, 'the Call-backs badge counts them again once the hold is off');
    } else {
        status(200, $pbPatch($l, ['hold' => null]));
    }
    $d = Kit::staff('amy')->get('/api/leads/' . $l['public_id'])->json();
    eq(false, $d['lead']['hold']);
    eq(null, Kit::fresh($l)['hold_reason_enc'], 'the reason goes when the hold is taken off');
    ok(str_contains($d['history'][0]['label'], 'Hold taken off'), $d['history'][0]['label']);

    // How to contact them is fine ("hearing impaired – text/email only" is the spec's own example).
    status(200, $pbPatch($l, ['hold' => 'Hearing impaired – text/email only']));
    $rows = Kit::staff('amy')->post('/api/people', ['list' => 'on-hold'])->json()['rows'] ?? [];
    ok(in_array($l['public_id'], array_column($rows, 'id'), true), 'People › On hold lists them');
    $row = array_values(array_filter($rows, static fn($x) => $x['id'] === $l['public_id']))[0] ?? [];
    eq(true, $row['hold'] ?? null, 'People rows carry the hold flag (the pill)');
    ok(!str_contains(json_encode($rows) ?: '', 'Hearing'), 'the reason is not on People rows');
});

test('B9 hold: in the single-person export, blanked on erasure (Erase::PLAN)', static function () use ($pbPhone, $pbPatch): void {
    Kit::advance('+1 minute');
    $l = Kit::lead(['phone' => $pbPhone(), 'name' => 'Test Hold Erase']);
    status(200, $pbPatch($l, ['hold' => 'Hamza to decide about this one']));
    $x = json_encode(Erase::export(Leads::byId((int)$l['id']))) ?: '';
    ok(str_contains($x, 'Hamza to decide about this one'), 'the reason is in the export');
    $prev = \KD\Core\Actor::current();
    \KD\Core\Actor::set(new \KD\Core\Actor('user', Kit::ownerId()));
    try {
        Db::tx(static fn() => Erase::lead(Leads::byId((int)$l['id']), 'asked'));
    } finally {
        \KD\Core\Actor::set($prev);
    }
    $row = Db::one('SELECT hold_reason_enc, hold_at, hold_by FROM `lead` WHERE id = :id', ['id' => (int)$l['id']]);
    eq(['hold_reason_enc' => null, 'hold_at' => null, 'hold_by' => null], $row);
});

test('B2 duplicate check: same mobile (any format) or same email finds the existing person before saving; nothing else does', static function () use ($pbPhone): void {
    Kit::advance('+1 minute');
    $ph = $pbPhone();
    $l = Kit::lead(['phone' => $ph, 'name' => 'Test Dup Existing', 'email' => 'dup.existing@example.test']);
    $amy = Kit::staff('amy');
    $national = '0' . substr($ph, 3, 4) . ' ' . substr($ph, 7);
    $r = $amy->post('/api/duplicate-check', ['phone' => $national]);
    status(200, $r);
    $m = $r->json()['matches'];
    eq([$l['public_id']], array_column($m, 'id'));
    eq('same mobile', $m[0]['why']);
    eq('Test Dup Existing', $m[0]['name']);
    ok(!isset($m[0]['lead_id']), 'no internal ids');
    eq('tocall', $m[0]['stage']);

    $m = $amy->post('/api/duplicate-check', ['email' => 'Dup.Existing@example.test'])->json()['matches'];
    eq([$l['public_id']], array_column($m, 'id'), 'email, any case');
    eq('same email', $m[0]['why']);
    eq([], $amy->post('/api/duplicate-check', ['phone' => $pbPhone(), 'email' => 'nobody.pb12@example.test'])->json()['matches'], 'nobody');
    eq([], $amy->post('/api/duplicate-check', ['phone' => '0770', 'email' => 'half@'])->json()['matches'], 'half-typed: nobody, no error');
    eq([], $amy->post('/api/duplicate-check', [])->json()['matches']);
    eq(0, (int)Db::val("SELECT COUNT(*) FROM `lead` WHERE email_hmac = :h AND id <> :id", ['h' => Kit::fresh($l)['email_hmac'], 'id' => (int)$l['id']]), 'nothing was written');
});

test('B2 duplicate check: each person it names counts towards the different-people-per-hour limit (ReadGuard)', static function () use ($pbPhone): void {
    Kit::advance('+1 minute');
    $ph = $pbPhone();
    $l = Kit::lead(['phone' => $ph, 'name' => 'Test Dup Counted', 'email' => 'dup.counted@example.test']);
    eq([$l['public_id']], \KD\Auth\ReadGuard::peopleIn(['matches' => [['id' => $l['public_id'], 'name' => 'x', 'why' => 'same mobile']]]), 'matches are people');
    $key = static fn(): int => (int)Db::val("SELECT COUNT(*) FROM rate_limit WHERE rl_key LIKE :k", ['k' => 'seen:h:%:' . $l['public_id']]);
    eq(0, $key(), 'not seen yet');
    status(200, Kit::staff('amy')->post('/api/duplicate-check', ['phone' => $ph]));
    ok($key() >= 1, 'the match was marked as seen for the hour, like a People row');
});

test('B5 texts counter: texts sent before the Lead Desk (the old tracker) are counted, ones that never went are not', static function () use ($pbPhone): void {
    Kit::advance('+1 minute');
    $l = Kit::lead(['phone' => $pbPhone(), 'name' => 'Test Earlier Texts']);
    $panel = static fn() => Kit::staff('amy')->get('/api/leads/' . $l['public_id'])->json()['lead']['texts'];
    eq(0, $panel()['earlier']);
    Db::insert('outbox', [
        'public_id' => \KD\Core\Ulid::new(), 'lead_id' => (int)$l['id'], 'action' => 'send_text', 'template_key' => 'T1',
        'idempotency_key' => 'send_text:' . $l['public_id'] . ':import', 'created_at' => Clock::db(), 'created_by' => 'claude',
        'not_before' => Clock::db(), 'status' => 'done', 'completed_at' => Clock::db(Clock::now()->modify('-3 days')), 'result_json' => '{"imported":true}',
    ]);
    $at = Clock::now()->modify('-2 days');
    \KD\Domain\Activity::add((int)$l['id'], 'note', ['at' => $at, 'text' => 'Text in the old tracker (sent): Hi from the practice', 'meta' => ['imported' => true]]);
    \KD\Domain\Activity::add((int)$l['id'], 'note', ['at' => $at, 'text' => 'Text in the old tracker: Hello again', 'meta' => ['imported' => true]]);
    \KD\Domain\Activity::add((int)$l['id'], 'note', ['at' => $at, 'text' => 'Text in the old tracker (failed): Bounced', 'meta' => ['imported' => true]]);
    \KD\Domain\Activity::add((int)$l['id'], 'note', ['at' => $at, 'text' => 'Text waiting in the old tracker, never sent: Draft', 'meta' => ['imported' => true]]);
    \KD\Domain\Activity::add((int)$l['id'], 'note', ['text' => 'Text in the old tracker (sent): typed by staff, not imported']);
    $t = $panel();
    eq(3, $t['earlier'], 'the old opener and the two old texts that went');
    eq(0, $t['sent'], 'the 3-per-person limit still counts texts from here only');
});

test('B6/B8: a weekday time carries its date; People answers everyone (for "Filtered: x of N")', static function (): void {
    $now = Clock::now();
    $t = $now->modify('-3 days');
    $s = \KD\Domain\Hours::dayTime($t, $now);
    eq(Clock::london($t)->format('D j M') . ', ' . \KD\Domain\Hours::hm($t), $s, 'never a bare weekday');
    eq('Today ' . \KD\Domain\Hours::hm($now), \KD\Domain\Hours::dayTime($now, $now), 'Today stays as it was');
    // The server-built labels too (verifier, 7 Dec): call-back chip, toasts, "No reply since", "already left".
    $wd = Clock::london($t)->format('D j M');
    eq('Call-back ' . $wd . ', ' . \KD\Domain\Hours::hm($t), \KD\Domain\Views::bestTime(['next_step_type' => 'callback', 'next_step_at' => Clock::db($t)], $now));
    $tom = $now->modify('+1 day');
    eq('Call-back tomorrow ' . \KD\Domain\Hours::hm($tom), \KD\Domain\Views::bestTime(['next_step_type' => 'callback', 'next_step_at' => Clock::db($tom)], $now));
    eq('Call-back ' . \KD\Domain\Hours::hm($now), \KD\Domain\Views::bestTime(['next_step_type' => 'callback', 'next_step_at' => Clock::db($now)], $now));
    eq($wd . ' evening', \KD\Domain\Hours::whenWords($t, 'C', $now));
    eq('tomorrow evening', \KD\Domain\Hours::whenWords($tom, 'C', $now));
    $src = (string)file_get_contents(dirname(__DIR__) . '/app/src/Domain/Queue.php') . file_get_contents(dirname(__DIR__) . '/app/src/Domain/Script.php') . file_get_contents(dirname(__DIR__) . '/app/src/Domain/Outcomes.php') . file_get_contents(dirname(__DIR__) . '/app/src/Domain/Views.php');
    ok(!str_contains($src, "->format('D')"), 'no bare weekday format left in Queue, Script, Outcomes or Views');
    $all = Kit::staff('amy')->get('/api/people?per_page=1')->json();
    ok(is_int($all['everyone'] ?? null) && $all['everyone'] >= $all['total'], 'everyone: ' . json_encode(['e' => $all['everyone'] ?? null, 't' => $all['total']]));
    $some = Kit::staff('amy')->post('/api/people', ['q' => 'Test Earlier Texts', 'per_page' => 5])->json();
    eq($all['everyone'], $some['everyone'], 'the same N whatever the filter');
});

test('B9 hold: never on the Practice Patient; B6: the one-text label carries the date', static function () use ($pbPhone, $pbPatch): void {
    Kit::advance('+1 minute');
    $pp = Db::one('SELECT * FROM `lead` WHERE is_practice = 1 LIMIT 1');
    if ($pp !== null) {
        $r = $pbPatch($pp, ['hold' => 'Hamza to decide']);
        status(400, $r, 'validation_failed');
        ok(isset($r->json()['fields']['hold']), $r->body);
    }
    $l = Kit::lead(['phone' => $pbPhone(), 'name' => 'Test Text Label']);
    $sent = Clock::now()->modify('-3 days');
    Kit::set($l, ['text_sent_at' => Clock::db($sent)]);
    $label = Kit::staff('amy')->get('/api/leads/' . $l['public_id'])->json()['lead']['claude']['text_label'];
    eq('Text: used ' . Clock::london($sent)->format('D j M') . ', ' . \KD\Domain\Hours::hm($sent), $label);
});

test('B9 + C6 (merged): a held person with a call-back from an earlier day is not in missed_callbacks; back once the hold is off', static function () use ($pbPhone, $pbPatch): void {
    Kit::ensureStaff();
    Kit::advance('+1 minute');
    $l = Kit::lead(['phone' => $pbPhone(), 'name' => 'Test Hold Missed']);
    $earlier = \KD\Domain\Hours::startOfDay(Clock::now())->modify('-1 day +11 hours');
    Kit::set($l, ['next_step_type' => 'callback', 'next_step_at' => Clock::db($earlier), 'stage' => 'callback']);
    $ids = static fn(): array => array_map(static fn($r) => $r['lead']['id'], Kit::staff('amy')->get('/api/today')->json()['missed_callbacks'] ?? []);
    ok(in_array($l['public_id'], $ids(), true), 'listed as a missed call-back before the hold');
    status(200, $pbPatch($l, ['hold' => 'Hamza to decide']));
    ok(!in_array($l['public_id'], $ids(), true), 'not listed while on hold');
    status(200, $pbPatch($l, ['hold' => null]));
    ok(in_array($l['public_id'], $ids(), true), 'listed again once the hold is off');
    Kit::set($l, ['next_step_type' => 'none', 'next_step_at' => null]);
});
