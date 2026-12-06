<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/DomainKit.php';

use KD\Core\Clock;
use KD\Core\Db;
use KD\Domain\Callbacks;
use KD\Domain\Household;
use KD\Domain\HouseRules;
use KD\Domain\Ladder;
use KD\Domain\Leads;
use KD\Domain\Outbox;
use KD\Domain\Settings;
use KD\Domain\Templates;
use KDTest\Kit;

/**
 * Domain rules, in-process (Clock::set only; the server's clock is not touched here):
 * the retry ladder, call-back windows, household completeness, the cool-off, the
 * house-rules checker on every approved §12 template, and the never-send-a-text rule.
 * 16 Nov 2026 is GMT, so London time = UTC in these cases.
 */

$t = static fn(string $iso) => new DateTimeImmutable($iso, new DateTimeZone('UTC'));
$hm = static fn(?array $n) => $n === null ? null : Clock::london($n['at'])->format('D H:i') . ' ' . $n['band'];

test('domain set-up: clean synthetic data, default settings, a synthetic rota', static function (): void {
    Kit::ensureStaff();
    // Leads left by the crypto test have no history: start the domain tests from a clean list.
    foreach (Db::all('SELECT id FROM `lead` WHERE is_practice = 0') as $r) {
        Db::exec('DELETE FROM person WHERE lead_id = :l', ['l' => (int)$r['id']]);
        Db::exec('DELETE FROM `lead` WHERE id = :l', ['l' => (int)$r['id']]);
    }
    foreach (['calling_window_start' => '08:00', 'calling_window_end' => '21:00', 'last_callback_time' => '20:45', 'cooloff_hours' => 3,
                 'claude_paused' => false, 'hold_text_minutes' => 60] as $k => $v) {
        Settings::put($k, $v);
    }
    Settings::reset();
    Db::exec('DELETE FROM shift_pattern');
    // Amy: Mon–Sat 09:00–17:00. Hamza: Mon–Sat 18:00–20:30, and Sunday 10:00–14:00.
    for ($wd = 1; $wd <= 6; $wd++) {
        Kit::shift(Kit::amyId(), $wd, '09:00', '17:00');
        Kit::shift(Kit::ownerId(), $wd, '18:00', '20:30');
    }
    Kit::shift(Kit::ownerId(), 7, '10:00', '14:00');
    eq(13, (int)Db::val('SELECT COUNT(*) FROM shift_pattern'));
});

test('retry ladder: try 1 later today in an untried band ≥ 3 h away, else the next working day in another band', static function () use ($t, $hm): void {
    Ladder::$bestBand = null;
    Ladder::$eveningStaffed = static fn(string $d) => false;
    // 09:10 no answer (morning): the afternoon is untried and 3 h away → 12:10 today.
    eq('Mon 12:10 B', $hm(Ladder::next($t('2026-11-16T09:10:00Z'), 1, ['A'], 'A')));
    // 15:00 no answer (afternoon), no evening staff: nothing untried today → Tue morning.
    eq('Tue 08:00 A', $hm(Ladder::next($t('2026-11-16T15:00:00Z'), 1, ['B'], 'B')));
    // With someone rostered in the evening, 18:00 today (3 h after 15:00).
    Ladder::$eveningStaffed = static fn(string $d) => true;
    eq('Mon 18:00 C', $hm(Ladder::next($t('2026-11-16T15:00:00Z'), 1, ['B'], 'B')));
    // 18:30 no answer in the evening: 21:30 is past 20:45 → the next working day, a different band.
    eq('Tue 08:00 A', $hm(Ladder::next($t('2026-11-16T18:30:00Z'), 1, ['C'], 'C')));
    // The cool-off: never less than 3 hours from now.
    $n = Ladder::next($t('2026-11-16T11:30:00Z'), 1, ['A'], 'A');
    ok($n['at'] >= $t('2026-11-16T14:30:00Z'), 'at least 3 h later');
});

test('retry ladder: try 2 next working day untried band (evening if staffed); 3 → +2 wd; 4 → +3 wd; 5 → stop', static function () use ($t, $hm): void {
    Ladder::$eveningStaffed = static fn(string $d) => true;
    eq('Tue 17:00 C', $hm(Ladder::next($t('2026-11-16T13:00:00Z'), 2, ['A', 'B'], 'B')), 'evening if staffed');
    Ladder::$eveningStaffed = static fn(string $d) => false;
    Ladder::$bestBand = 'A';
    eq('Tue 08:00 A', $hm(Ladder::next($t('2026-11-16T13:00:00Z'), 2, ['A', 'B'], 'B')), 'all tried → the best-reach band');
    Ladder::$bestBand = null;
    // Saturday's 2nd no answer skips Sunday: Monday.
    eq('Mon 12:00 B', $hm(Ladder::next($t('2026-11-21T10:00:00Z'), 2, ['A'], 'A')));
    eq('Wed 12:00 B', $hm(Ladder::next($t('2026-11-16T10:00:00Z'), 3, ['A'], 'A')), '3rd: +2 working days');
    eq('Thu 12:00 B', $hm(Ladder::next($t('2026-11-16T10:00:00Z'), 4, ['A'], 'A')), '4th: +3 working days');
    eq('Tue 12:00 B', $hm(Ladder::next($t('2026-11-21T10:00:00Z'), 3, ['A'], 'A')), 'Sat +2 working days = Tue');
    eq(null, Ladder::next($t('2026-11-16T10:00:00Z'), 5, ['A', 'B'], 'B'), '5th: no more automatic tries');
    Ladder::$eveningStaffed = null;
});

test('call-back windows: 08:00–20:45, Sunday only if rostered, soon −10 / late +15 / missed +30, rota assignment', static function () use ($t): void {
    Settings::reset();
    $now = $t('2026-11-16T08:00:00Z');
    $amy = KD\Domain\Views::user(Kit::amyId());
    eq('outside_window', Callbacks::check($t('2026-11-17T07:59:00Z'), $amy, $now)['code'], '07:59 refused');
    eq('outside_window', Callbacks::check($t('2026-11-17T20:46:00Z'), $amy, $now)['code'], '20:46 refused');
    ok(Callbacks::check($t('2026-11-17T20:45:00Z'), $amy, $now)['ok'], '20:45 allowed');
    eq('not_allowed_now', Callbacks::check($t('2026-11-16T07:00:00Z'), $amy, $now)['code'], 'the past is refused');
    // Sunday 22 Nov: Hamza is rostered 10:00–14:00 only.
    KD\Domain\Settings::put('sunday_calls', '0'); // old D23 rule behind the setting
    eq('sunday', Callbacks::check($t('2026-11-22T15:00:00Z'), $amy, $now)['code'], 'Sunday with nobody on');
    KD\Domain\Settings::put('sunday_calls', '1');
    ok(Callbacks::check($t('2026-11-22T15:00:00Z'), $amy, $now)['ok'], 'Sunday with nobody on, Sunday calls on (default since 6 Dec)');
    ok(Callbacks::check($t('2026-11-22T11:00:00Z'), $amy, $now)['ok'], 'Sunday while rostered');
    // Assignment: whoever is on then (Amy 09–17), else Hamza, with a message for the booker.
    $c = Callbacks::check($t('2026-11-17T10:00:00Z'), $amy, $now);
    eq(Kit::amyId(), (int)$c['assignee']['id']);
    eq(null, $c['message']);
    $c = Callbacks::check($t('2026-11-17T17:30:00Z'), $amy, $now);
    eq(Kit::ownerId(), (int)$c['assignee']['id'], '17:30 nobody on → Hamza');
    eq('17:30 is after your shift, so it goes to Hamza.', $c['message']);
    // Status windows around a 09:30 call-back.
    $cb = $t('2026-11-16T09:30:00Z');
    eq('later', Callbacks::status($cb, $t('2026-11-16T09:19:00Z')));
    eq('soon', Callbacks::status($cb, $t('2026-11-16T09:20:00Z')), 'reminder at −10');
    eq('due', Callbacks::status($cb, $t('2026-11-16T09:44:00Z')));
    eq('late', Callbacks::status($cb, $t('2026-11-16T09:45:00Z')), 'late at +15');
    eq('missed', Callbacks::status($cb, $t('2026-11-16T10:00:00Z')), 'missed at +30');
    ok(Callbacks::inQueueWindow($cb, $t('2026-11-16T09:20:00Z')) && !Callbacks::inQueueWindow($cb, $t('2026-11-16T09:19:00Z')), 'in the queue from −10');
    // Quick picks are rota-aware: at 16:00 on Monday "Later today 17:30" goes to Hamza.
    $picks = Callbacks::quickPicks($amy, $t('2026-11-16T16:00:00Z'));
    eq('Later today 17:30', $picks[0]['label']);
    eq('Hamza', $picks[0]['assignee']['name']);
});

test('household completeness, needs and placeholders (§6.11)', static function (): void {
    $lead = ['form_people' => 3, 'family_closed' => 0, 'postcode' => 'KY1 2XX'];
    $main = ['public_id' => 'P1', 'role' => 'main', 'first_name' => 'Morag', 'dob' => null, 'has_address' => false, 'postcode' => null];
    eq(2, Household::placeholders($lead, [$main]), 'form said 3, 1 named');
    eq(3, Household::size($lead, [$main]));
    eq(['dob', 'address', 'family'], array_column(Household::needs($lead, [$main]), 'need'));
    eq(2, Household::needs($lead, [$main])[2]['count']);
    ok(!Household::complete($lead, [$main]), 'incomplete');
    $main = ['dob' => '1984-08-12', 'has_address' => true] + $main;
    $rory = ['public_id' => 'P2', 'role' => 'member', 'first_name' => 'Rory', 'dob' => '2015-05-03', 'has_address' => false, 'postcode' => null];
    eq(1, Household::placeholders($lead, [$main, $rory]));
    ok(!Household::complete($lead, [$main, $rory]), 'still one to name');
    ok(Household::complete(['family_closed' => 1] + $lead, [$main, $rory]), "That's everyone closes the family question");
    $noDob = ['dob' => null] + $rory;
    eq(['dob'], Household::personNeeds($lead, $noDob), 'a member needs a name and DOB');
    eq(['name_and_dob'], Household::personNeeds($lead, ['first_name' => ''] + $noDob));
    ok(!Household::complete(['family_closed' => 1] + $lead, [$main, $noDob]), 'member without DOB is not complete');
    eq(0, Household::placeholders(['form_people' => 9, 'family_closed' => 0] + $lead, array_fill(0, 4, $rory)), '4+ counts as 4');
    eq('M.B.', Household::initials('Morag Baird'));
    eq('your date of birth and the first line of your address', Household::missingWords(['form_people' => 1] + $lead, [['dob' => null, 'has_address' => false] + $main]));
});

test('cool-off: 3 hours across channels, never below 3, raised by the owner (D9)', static function () use ($t): void {
    $now = $t('2026-11-16T12:00:00Z');
    $l = ['last_contact_at' => '2026-11-16 10:00:00.000'];
    eq('2026-11-16T13:00:00.000Z', Clock::isoOf(Leads::cooloffUntil($l, $now)), '2 h ago → until 13:00');
    eq(null, Leads::cooloffUntil(['last_contact_at' => '2026-11-16 08:59:00.000'], $now), '3 h+ ago → none');
    eq(null, Leads::cooloffUntil(['last_contact_at' => null], $now));
    Settings::put('cooloff_hours', 2); // corrupt value below the floor: still 3
    Settings::reset();
    eq('2026-11-16T13:00:00.000Z', Clock::isoOf(Leads::cooloffUntil($l, $now)), 'never below 3 h');
    Settings::put('cooloff_hours', 4);
    Settings::reset();
    eq('2026-11-16T14:00:00.000Z', Clock::isoOf(Leads::cooloffUntil($l, $now)), 'the owner can raise it');
    Settings::put('cooloff_hours', 3);
    Settings::reset();
});

test('house-rules checker: every approved §12 template passes, literally and rendered', static function (): void {
    $all = Templates::approved();
    ok(count($all) >= 29, 'all seeded templates (' . count($all) . ')');
    $lead = Kit::lead(['name' => 'Morag Baird', 'form_people' => 3, 'form_who_for' => 'family', 'email' => 'morag@example.test',
        'next_step_type' => 'callback', 'next_step_at' => Clock::db(new DateTimeImmutable('2026-11-17T17:30:00Z'))]);
    $problems = [];
    foreach ($all as $tpl) {
        foreach (HouseRules::check((string)$tpl['body'], $tpl['use_key'], $tpl['channel']) as $p) {
            $problems[] = $tpl['template_key'] . ' literal: ' . $p['code'];
        }
        if ($tpl['subject'] !== null) {
            foreach (HouseRules::check((string)$tpl['subject'], $tpl['use_key'], $tpl['channel']) as $p) {
                $problems[] = $tpl['template_key'] . ' subject: ' . $p['code'];
            }
        }
        if ($tpl['template_key'] === 'T1') {
            continue; // Claude's own wording until the link ships (§12.7); its literal copy is checked above
        }
        $r = Templates::render($tpl, $lead, null, ['me' => 'Amy', 'answer_key' => 'Q_NHS', 'link' => 'https://kirkcaldydental.co.uk/d/ABCDEFGHJK']);
        // S4 keeps {dob_words} and {line1}: the Got details sheet fills them from what is typed.
        $left = $tpl['template_key'] === 'S4' ? preg_replace('/\{(dob_words|line1)\}/', '', $r['body']) : $r['body'];
        ok(!preg_match('/\{[a-z_]+\}/', (string)$left), $tpl['template_key'] . ' has no merge field left: ' . $r['body']);
        // Rendered text passes too, except the date check, which merge-field values are exempt from (§12.6).
        foreach (HouseRules::check($r['body'], $tpl['use_key'], $tpl['channel']) as $p) {
            if ($p['code'] !== 'dates' || !str_contains((string)$tpl['body'], '{callback_when}')) {
                $problems[] = $tpl['template_key'] . ' rendered: ' . $p['code'];
            }
        }
    }
    eq([], $problems, 'house-rules problems');
    // Until the link ships the link sentence is dropped and the email says "Just reply to this email."
    $c1 = Templates::render(Templates::get('C1'), $lead);
    ok(str_contains($c1['body'], 'Just reply to this email.') && !str_contains($c1['body'], 'secure link'), 'C1 without the link: ' . $c1['body']);
    eq("You're on our waiting list: Kirkcaldy Dental & Implant Clinic", $c1['subject']);
    $w1 = Templates::render(Templates::get('W1'), $lead, null, ['me' => 'Amy']);
    ok(str_starts_with($w1['body'], "Hi Morag, it's Amy from Kirkcaldy Dental & Implant Clinic."), $w1['body']);
    ok(str_contains($w1['body'], 'plus the name and date of birth of each family member'), 'family line when family is owed');
    // "on Tuesday" is relative to today: render it on a fixed Sunday so the wall clock (e.g. Mon 16 Nov) can't say "tomorrow".
    $was = Clock::isFrozen() ? Clock::now() : null;
    Clock::set(new DateTimeImmutable('2026-11-15T12:00:00Z'));
    $w3 = Templates::render(Templates::get('W3'), $lead, null, ['me' => 'Amy', 'callback_at' => new DateTimeImmutable('2026-11-17T17:30:00Z')])['body'];
    Clock::set($was);
    eq("Hi Morag, it's Amy from Kirkcaldy Dental & Implant Clinic. As we said, I'll ring you on Tuesday at 17:30. Speak then!", $w3);
});

test('the patient-facing /d/{code} page passes the owner\'s 14 Nov wording rule', static function (): void {
    $src = (string)file_get_contents(dirname(__DIR__) . '/public_html/d/index.php');
    preg_match_all('#<(h1|p)>(.*?)</\1>#', $src, $m);
    $text = html_entity_decode(stripslashes(implode(' ', $m[2])), ENT_QUOTES);
    ok(str_contains($text, 'A new dental practice, opening soon') && stripos($text, 'NHS') === false, $text);
    eq([], array_column(HouseRules::check($text, 'self_serve', 'web'), 'code'), $text);
});

test('house-rules checker refuses banned wording, dates, texting, prices, private and blocked names (never echoed)', static function (): void {
    $codes = static fn(string $s, ?string $use = 'after_no_answer', ?string $ch = 'whatsapp') => array_column(HouseRules::check($s, $use, $ch), 'code');
    ok(in_array('banned', $codes("We're taking on NHS patients now."), true), 'taking on');
    ok(in_array('banned', $codes('We are accepting new NHS patients.'), true), 'accepting … patients');
    ok(in_array('banned', $codes('Limited places, first come, first served!'), true), 'limited places / first come');
    ok(in_array('banned', $codes("Let's get you registered."), true), 'get you registered');
    ok(in_array('banned', $codes('Join the NHS waiting list.'), true), 'NHS waiting list');
    ok(in_array('banned', $codes('NHS patients welcome'), true), 'NHS patients welcome');
    ok(in_array('nhs_wording', $codes('We offer NHS dentistry.'), true), 'never NHS');
    ok(in_array('dates', $codes('We open in January.'), true), 'month');
    ok(in_array('dates', $codes('Opening on 12/01.'), true), 'numeric date');
    ok(in_array('dates', $codes('From the 3rd we can see you.'), true), 'ordinal');
    ok(in_array('dates', $codes('See you in 2027'), true), 'year');
    ok(in_array('dates', $codes('Book from May 4'), true), 'May next to a number');
    ok(!in_array('dates', $codes('We may also give you a ring.'), true), '"may" alone is fine');
    ok(!in_array('dates', $codes('Please reply with the 1st line of your address.'), true), '"1st line" of an address is not a date');
    ok(!in_array('dates', $codes('Is it Flat 2/1 or Flat 3/2?'), true), 'Scottish flat numbers are not dates');
    ok(in_array('dates', $codes('See you on 12/3.'), true), 'a bare 12/3 still reads as a date');
    ok(in_array('texting', $codes('Just text us back.'), true), 'text us');
    ok(in_array('texting', $codes('Please reply to our text.'), true), 'reply to our text');
    ok(in_array('price', $codes('A check-up is £20.'), true), 'price');
    ok(in_array('private', $codes('We also do private treatment.'), true), 'private in a first-contact template');
    ok(!in_array('private', $codes('Yes, we offer private treatment.', 'answer_if_asked', 'answer'), true), 'private allowed when they asked');
    ok(in_array('too_long', $codes(str_repeat('Hello there. ', 60)), true), 'WhatsApp over 600 characters');
    ok(in_array('too_long', $codes(str_repeat('a', 161), 'details_request', 'text_record'), true), 'text over 160');
    ok(in_array('sms_chars', $codes('Thanks 😀', 'details_request', 'text_record'), true), 'emoji in the text');
    Db::insert('blocked_term', ['term' => 'Example Smiles Group', 'kind' => 'name', 'added_at' => Clock::db()]);
    $p = HouseRules::check('Part of Example Smiles Group.', 'after_no_answer', 'whatsapp', true);
    $blocked = array_values(array_filter($p, static fn($x) => $x['code'] === 'blocked_name'));
    ok($blocked !== [] || HouseRules::mentionsBlocked('Part of Example Smiles Group.'), 'blocked name found');
    ok(!str_contains(json_encode($p), 'Example Smiles'), 'the matched name is never echoed');
    Db::exec("DELETE FROM blocked_term WHERE term = 'Example Smiles Group'");
});

test('texts: the server never sends one; the opener stays one per lead (database key); staff texts only queue for Claude', static function (): void {
    // 1. The only text routes are the staff text queue and its cancel (owner, 14 Nov: Claude sends them through
    //    Dentally). Nothing queues an opener: the sign-up form sends it ("she already got the opener"), and R1
    //    only takes the one-text slot. The lint test checks that no PHP makes an outbound call.
    $textRoutes = [];
    foreach (\KD\Core\Http\Kernel::router()->all() as $r) {
        if (preg_match('/sms|text/i', $r['pattern'])) {
            $textRoutes[] = $r['pattern'];
        }
    }
    sort($textRoutes);
    eq(['/api/leads/{id}/texts', '/api/texts/{id}/cancel'], $textRoutes, 'text routes');
    $producers = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/app/src')) as $f) {
        if ($f->getExtension() !== 'php') {
            continue;
        }
        foreach (file($f->getPathname()) as $n => $line) {
            if (preg_match("/enqueue\\([^)]*'send_text'/", $line)) {
                $producers[] = basename($f->getPathname());
            }
        }
    }
    eq([], $producers, 'nothing queues a text');
    // 2. Outbox::enqueue refuses every text; R1's slot row, then the database refuses a second send_text.
    $l = Kit::lead(['stage' => 'new', 'next_step_type' => 'none']);
    eq(null, Outbox::enqueue($l, 'send_text', ['template_key' => 'T1', 'key' => 'a']), 'enqueue never queues a text');
    eq(null, Outbox::enqueue($l, 'staff_text', []), 'nor a staff text (only Texts::queue, with its checks and the words)');
    \KD\Domain\Rules::takeTextSlot($l, null, 'opener_sent_by_sheet');
    eq(['cancelled', 'opener_sent_by_sheet'], array_values(Db::one("SELECT status, cancel_reason FROM outbox WHERE lead_id = :l AND action = 'send_text'", ['l' => (int)$l['id']])));
    \KD\Domain\Rules::takeTextSlot($l, Clock::now(), 'x');
    eq(1, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND action = 'send_text'", ['l' => (int)$l['id']]), 'the slot is taken once');
    $threw = false;
    try {
        Db::insert('outbox', ['public_id' => \KD\Core\Ulid::new(), 'lead_id' => (int)$l['id'], 'action' => 'send_text', 'idempotency_key' => 'raw-second-text',
            'created_at' => Clock::db(), 'not_before' => Clock::db(), 'status' => 'cancelled']);
    } catch (PDOException $e) {
        $threw = (int)($e->errorInfo[1] ?? 0) === 1062;
    }
    ok($threw, 'unique key uq_outbox_one_text');
    // 3. Stopped or already-texted leads can't even queue one.
    $s = Kit::lead(['stop_all' => 1]);
    eq(null, Outbox::enqueue($s, 'send_text', ['template_key' => 'T1']), 'Stop');
    $u = Kit::lead(['text_sent_at' => Clock::db()]);
    eq(null, Outbox::enqueue($u, 'send_text', ['template_key' => 'T1']), 'already texted');
    // 4. The Practice Patient never reaches the outbox.
    $p = Leads::byId((int)Db::val('SELECT id FROM `lead` WHERE is_practice = 1'));
    eq(null, Outbox::enqueue($p, 'send_email', ['template_key' => 'C1']), 'practice lead');
    Db::exec('DELETE FROM outbox WHERE lead_id IN (:a, :b, :c)', ['a' => (int)$l['id'], 'b' => (int)$s['id'], 'c' => (int)$u['id']]);
    foreach ([$l, $s, $u] as $x) {
        Db::exec('DELETE FROM person WHERE lead_id = :l', ['l' => (int)$x['id']]);
        Db::exec('DELETE FROM `lead` WHERE id = :l', ['l' => (int)$x['id']]);
    }
});

test('details validation: real dates, house number or name, UK postcode', static function (): void {
    Clock::set(new DateTimeImmutable('2026-11-16T10:00:00Z'));
    eq("That date doesn't exist.", KD\Domain\Details::dobError('1990-02-31'));
    eq('That date is in the future.', KD\Domain\Details::dobError('2027-01-01'));
    eq('Over 110: check the year.', KD\Domain\Details::dobError('1910-01-01'));
    eq('Date of birth as day, month, year.', KD\Domain\Details::dobError('12/08/1984'));
    eq(null, KD\Domain\Details::dobError('1984-08-12'));
    eq('Sunday 12 August 1984', KD\Domain\Details::dobWords('1984-08-12'));
    eq(null, KD\Domain\Details::addressError('14 Example Road'));
    eq(null, KD\Domain\Details::addressError('Rose Cottage'));
    eq('Add a house number or house name.', KD\Domain\Details::addressError('Cottage'));
    eq('Add a house number or house name.', KD\Domain\Details::addressError('KY1 1RW'));
    Clock::set(null);
});

test('the two sign-up sheet scripts\' welcome emails, after the §9.2 wording fix (H22), pass the house rules', static function (): void {
    // META_INTEGRATION §9.2 step 8: fb-sheet-sync.gs and meta-leads.gs are pasted by the owner; these are their bodies.
    foreach (['opener_fbs_welcome.txt', 'opener_meta_leads.txt'] as $f) {
        $text = (string)file_get_contents(__DIR__ . '/fixtures/meta/' . $f);
        eq([], array_column(\KD\Domain\HouseRules::check($text, 'first_contact', 'email'), 'code'), $f);
    }
    // …and the wording they replace does not.
    ok(\KD\Domain\HouseRules::check("Joining the waiting list doesn't register you with the practice yet – we'll be in touch before we open.", 'first_contact', 'email') !== [], 'the old fb-sheet-sync line is refused');
    // (meta-leads.gs's old "keep you updated with opening dates" slips past today's checker, which is why the
    // owner approves the replacement by hand under H22 rather than relying on the lint.)
});
