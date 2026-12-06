<?php
declare(strict_types=1);

/**
 * Red-team round (6 Dec): one regression test per confirmed finding R1–R13. Synthetic data only (07700 900xxx,
 * *.test). Runs after the Meta tests and before test_94–99; the clock only moves forward here.
 *   R1  Claude can't unlock a person's details with a Dentally job it queued itself (a Stop or a reply)
 *   R2  opening people one by one (person page, Show) spends the "different people" budget like a list
 *   R3  personal ciphertext is bound to its table, column and row; 0x01 is refused in a bound column after 0016
 *   R4/R5 the blind-index residual risk is written down where the keys are (Crypto, DESIGN)
 *   R6  replies:write alone never sets a Stop, and a new number never replaces one on file
 *   R7  a per-token daily sign-up budget (tight for intake)
 *   R8  ad metrics are bounded; an outlier is saved but the owner is told
 *   R9/R10 the audit anchor is signed and kept outside the database; a missing guard is flagged
 *   R11 a held audit_head lock gives 503 busy quickly, never a 500 after 50 s
 *   R12 the Apache configs carry slow-client limits (mod_reqtimeout)
 *   R13 5 wrong passwords lock that account from that connection only; many connections lock the account
 */

require_once __DIR__ . '/lib/DomainKit.php';

use KD\Auth\ApiTokens;
use KD\Auth\LoginGuard;
use KD\Core\Actor;
use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Crypto;
use KD\Core\CryptoError;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Json;
use KD\Domain\Leads;
use KDTest\Client;
use KDTest\Harness;
use KDTest\Kit;

/** A request with any API token (Claude's endpoints). */
function rt_token(string $token, string $method, string $path, ?array $body = null): KDTest\Resp
{
    $c = new Client();
    $c->sendOrigin = false;
    $h = ['Authorization' => 'Bearer ' . $token];
    if ($method !== 'GET') {
        $h['Idempotency-Key'] = 'rt:' . bin2hex(random_bytes(8));
    }
    return $c->req($method, $path, $body, $h);
}

/** A lead whose main person is in Dentally (so a Stop queues a Dentally note). */
function rt_dentally_lead(string $name): array
{
    $lead = Kit::lead(['name' => $name]);
    Db::exec("UPDATE person SET dentally_status = 'in_dentally', dentally_patient_id = :d WHERE lead_id = :l",
        ['d' => (string)random_int(70000, 79999), 'l' => (int)$lead['id']]);
    return Kit::fresh($lead);
}

test('R1: a Dentally note Claude queued itself (a Stop, a STOP reply) never opens the details read; one handed to it does', static function (): void {
    $lead = rt_dentally_lead('Callum Readgate');
    $pub = $lead['public_id'];
    status(403, Kit::claude('GET', "/api/v1/leads/$pub"), 'forbidden');
    // The attack: a Stop through stop:write queues a dentally_note …
    status(200, Kit::claude('POST', "/api/v1/leads/$pub/stop", ['channels' => ['all'], 'how' => 'sms', 'note' => 'x']));
    eq(1, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND action = 'dentally_note' AND status = 'queued' AND created_by = 'claude'", ['l' => (int)$lead['id']]), 'Claude queued a note');
    // … which no longer unlocks the decrypted household.
    $r = Kit::claude('GET', "/api/v1/leads/$pub");
    status(403, $r, 'forbidden');
    ok(!str_contains($r->body, '+4477009'), 'no phone in the refusal');
    // Claimed by Claude, still not handed to it.
    Db::exec("UPDATE outbox SET status = 'claimed' WHERE lead_id = :l AND created_by = 'claude'", ['l' => (int)$lead['id']]);
    status(403, Kit::claude('GET', "/api/v1/leads/$pub"), 'forbidden');
    // A STOP reply (replies:write) is the same.
    $other = rt_dentally_lead('Isla Replygate');
    $s = Kit::claude('POST', '/api/v1/leads/' . $other['public_id'] . '/replies', ['channel' => 'sms', 'reading' => 'stop', 'text' => 'STOP',
        'external_ref' => 'rt-r1-' . bin2hex(random_bytes(4)), 'received_at' => Harness::nowIso()]);
    status(200, $s);
    status(403, Kit::claude('GET', '/api/v1/leads/' . $other['public_id']), 'forbidden');
    // A job queued by staff or the system still opens it (B8 unchanged).
    $job = Kit::dentallyJob($lead, 'dentally_note');
    $ok = Kit::claude('GET', "/api/v1/leads/$pub");
    status(200, $ok);
    eq(Leads::phone(Kit::fresh($lead)), $ok->json()['phone']);
    Db::exec("UPDATE outbox SET status = 'done' WHERE id = :id OR lead_id IN (:a, :b)", ['id' => $job, 'a' => (int)$lead['id'], 'b' => (int)$other['id']]);
});

test('R2: opening people one at a time (their page, Show on a DOB) counts toward the different-people limit, so it trips like a list', static function (): void {
    Kit::advance('+2 hours');
    Db::exec("INSERT INTO setting (setting_key, value_json, version, updated_at, updated_by) VALUES ('read_people_limit', '20', 1, :t, 'test') ON DUPLICATE KEY UPDATE value_json = '20'", ['t' => Clock::db()]);
    \KD\Domain\Settings::reset();
    try {
        $leads = [];
        for ($i = 0; $i < 22; $i++) {
            $leads[] = Kit::lead(['name' => "Onebyone Person$i"]);
        }
        $ts = Harness::$now->getTimestamp();
        Kit::at(gmdate('Y-m-d\TH:i:s\Z', $ts - ($ts % 3600) + 3600 + 5)); // a fresh hour
        $u = s3_user('Rory Onebyone', 'reception');
        $c = new Client();
        status(200, $c->login($u['email'], S3_PW));
        $people = static fn() => (int)(Db::val('SELECT hits FROM rate_limit WHERE rl_key = :k ORDER BY window_start DESC LIMIT 1', ['k' => 'people:u' . $u['id']]) ?? 0);
        status(200, $c->get('/api/leads/' . $leads[0]['public_id']));
        eq(1, $people(), 'one person page = one person shown');
        status(200, $c->get('/api/leads/' . $leads[0]['public_id']));
        eq(1, $people(), 'the same person again costs nothing more');
        // Show on that person's DOB: the same person, nothing more; Show on someone new: one more.
        $p0 = (string)Db::val("SELECT public_id FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$leads[0]['id']]);
        $p1 = (string)Db::val("SELECT public_id FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$leads[1]['id']]);
        status(200, $c->post("/api/persons/$p0/reveal", ['field' => 'dob', 'view_id' => 'rtview' . bin2hex(random_bytes(4))]));
        eq(1, $people());
        status(200, $c->post("/api/persons/$p1/reveal", ['field' => 'dob', 'view_id' => 'rtview' . bin2hex(random_bytes(4))]));
        eq(2, $people(), 'Show counts the person it shows');
        for ($i = 2; $i < 20; $i++) {
            status(200, $c->get('/api/leads/' . $leads[$i]['public_id']));
        }
        eq(20, $people());
        $r = $c->get('/api/leads/' . $leads[20]['public_id']);
        status(429, $r, 'rate_limited');
        eq(1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'bulk_access' AND dedupe_key LIKE :d AND resolved_at IS NULL", ['d' => 'people:u' . $u['id'] . ':%']), 'the owner is told');
        status(429, $c->post("/api/persons/$p0/reveal", ['field' => 'dob', 'view_id' => 'rtview' . bin2hex(random_bytes(4))]), 'rate_limited');
    } finally {
        Db::exec("DELETE FROM setting WHERE setting_key = 'read_people_limit'");
        \KD\Domain\Settings::reset();
    }
});

test('R3: a phone, email, DOB, address or note copied into another row or column no longer opens (no key needed to try, none gained)', static function (): void {
    ok(!Crypto::legacyFieldsAllowed(), '0016 has run: the old unbound format is refused in a bound column');
    $a = Kit::lead(['name' => 'Ewan Sourcerow', 'email' => 'ewan.source@example.test', 'next_step_note' => 'Source note R3']);
    $b = Kit::lead(['name' => 'Mhairi Targetrow']);
    $aPhone = Leads::phone($a);
    $bPhone = Leads::phone($b);
    ok($aPhone !== null && $bPhone !== null && $aPhone !== $bPhone, 'two different numbers');
    eq("\x03", $a['phone_enc'][0], 'stored in the bound format');
    // The attack: the database user copies A's sealed number (and its blind index) into B.
    Db::exec('UPDATE `lead` SET phone_enc = (SELECT x FROM (SELECT phone_enc x FROM `lead` WHERE id = :a) t), phone_hmac = (SELECT h FROM (SELECT phone_hmac h FROM `lead` WHERE id = :a2) t2) WHERE id = :b',
        ['a' => (int)$a['id'], 'a2' => (int)$a['id'], 'b' => (int)$b['id']]);
    $moved = Kit::fresh($b);
    $refused = false;
    try {
        Leads::phone($moved);
    } catch (CryptoError) {
        $refused = true;
    }
    ok($refused, 'A\'s number does not open as B\'s');
    $page = Kit::staff('amy')->get('/api/leads/' . $b['public_id']);
    status(200, $page);
    ok(!str_contains($page->body, substr($aPhone, -6)), 'the person page never shows A\'s number as B\'s');
    // Another column of the same row: the email blob put in the phone column.
    Db::exec('UPDATE `lead` SET phone_enc = email_enc WHERE id = :a', ['a' => (int)$a['id']]);
    $refused = false;
    try {
        Leads::phone(Kit::fresh($a));
    } catch (CryptoError) {
        $refused = true;
    }
    ok($refused, 'an email blob does not open as the phone');
    // A note moved to another lead, and a DOB moved to another person.
    Db::exec('UPDATE `lead` SET next_step_note_enc = (SELECT x FROM (SELECT next_step_note_enc x FROM `lead` WHERE id = :a) t) WHERE id = :b', ['a' => (int)$a['id'], 'b' => (int)$b['id']]);
    eq(\KD\Domain\Views::UNREADABLE, \KD\Domain\FreeText::get(Kit::fresh($b), 'next_step_note'), 'a moved note shows (unreadable), not the words');
    Db::update('person', ['dob_enc' => Crypto::field('1980-05-04')], "lead_id = :l AND role = 'main'", ['l' => (int)$a['id']]);
    Db::exec("UPDATE person SET dob_enc = (SELECT x FROM (SELECT dob_enc x FROM person WHERE lead_id = :a AND role = 'main') t) WHERE lead_id = :b AND role = 'main'",
        ['a' => (int)$a['id'], 'b' => (int)$b['id']]);
    $mainB = array_values(array_filter(\KD\Domain\Household::personsOf((int)$b['id']), static fn($p) => $p['role'] === 'main'))[0];
    eq([null, true], [$mainB['dob'], $mainB['dob_unreadable']], 'a DOB moved to another person does not open (and never takes the list down)');
    // An old-format value (e.g. a copy from an audit value or a backup) in a bound column is refused too.
    Db::exec('UPDATE `lead` SET phone_enc = :x WHERE id = :b', ['x' => Crypto::encrypt($aPhone), 'b' => (int)$b['id']]);
    $refused = false;
    try {
        Leads::phone(Kit::fresh($b));
    } catch (CryptoError) {
        $refused = true;
    }
    ok($refused, 'a 0x01 value in a bound column is refused after 0016');
    // Put both rows right again (the app's own writes, bound to each row).
    foreach ([[$a, $aPhone], [$b, $bPhone]] as [$l, $ph]) {
        Kit::set($l, \KD\Domain\ContactIndex::phoneColumns($ph) + ['next_step_note' => null]);
        eq($ph, Leads::phone(Kit::fresh($l)), 'rewritten by Lead Desk, it opens again');
    }
    Db::update('person', ['dob_enc' => null, 'dob_hmac' => null], 'lead_id IN (' . (int)$a['id'] . ', ' . (int)$b['id'] . ") AND role = 'main' AND id > :z", ['z' => 0]);
});

test('R3: migration 0016 re-seals values an older version stored (0x01) for their own row, and is safe to re-run', static function (): void {
    $lead = Kit::lead(['name' => 'Old Format Person']);
    $old = Crypto::encrypt('+447700900931');
    Db::exec('UPDATE `lead` SET phone_enc = :p, phone_hmac = :h WHERE id = :id', ['p' => $old, 'h' => Crypto::blindIndex('phone', '+447700900931'), 'id' => (int)$lead['id']]);
    $mig = require Harness::$apiDir . '/app/migrations/0016_bind_field_encryption.php';
    Db::tx(static fn() => $mig());
    $row = Kit::fresh($lead);
    eq("\x03", $row['phone_enc'][0], 're-sealed');
    eq('+447700900931', Leads::phone($row), 'and opens for its row');
    Db::tx(static fn() => $mig());
    eq($row['phone_enc'], Kit::fresh($lead)['phone_enc'], 'a re-run leaves a bound value alone');
    ok(is_file(Crypto::resealMarkerPath()), 'the marker outside the database');
    // Deleting the migration row (a database-only attacker) does not bring the old format back: the marker decides.
    $v = Crypto::RESEAL_MIGRATION;
    $rowM = Db::one('SELECT * FROM schema_migration WHERE version = :v', ['v' => $v]);
    Db::exec('DELETE FROM schema_migration WHERE version = :v', ['v' => $v]);
    Crypto::resetCache();
    try {
        ok(!Crypto::legacyFieldsAllowed(), 'still refused');
    } finally {
        Db::insert('schema_migration', $rowM);
        Crypto::resetCache();
    }
});

test('R4/R5: the blind-index residual risk is written down: keys.hmac protects DOB and phone as much as keys.enc; equal values share an index', static function (): void {
    $doc = (string)file_get_contents(Harness::$apiDir . '/../DESIGN.md');
    ok(str_contains($doc, 'keys.hmac') && str_contains($doc, 'as sensitive as keys.enc'), 'DESIGN says the hmac key is as sensitive as the encryption key');
    ok(str_contains($doc, 'relationship') || str_contains($doc, 'related'), 'DESIGN names the equality (who-is-related) leak');
    $src = (string)file_get_contents(Harness::$apiDir . '/app/src/Core/Crypto.php');
    ok(str_contains($src, 'keys.hmac protects as much as keys.enc'), 'and so does Crypto');
    // The documented property (main and other-contact numbers share the phone subkey on purpose: the duplicate check).
    eq(\KD\Domain\ContactIndex::phoneColumns('+447700900932')['phone_hmac'], \KD\Domain\ContactIndex::altPhoneColumns('+447700900932')['alt_contact_phone_hmac']);
    ok(Crypto::blindIndex('dob', '1980-05-04') !== Crypto::blindIndex('phone', '1980-05-04'), 'one subkey per purpose');
});

test('R6: replies:write alone never sets a Stop (a person checks it) and never replaces a number on file; a blank phone is still filled', static function (): void {
    $tok = Db::tx(static fn() => ApiTokens::create('Replies only (test)', 'claude', ['replies:write' => null], null));
    $lead = Kit::lead(['name' => 'Morag Replyonly']);
    $pub = $lead['public_id'];
    $before = Leads::phone($lead);
    $r = rt_token($tok['token'], 'POST', "/api/v1/leads/$pub/replies", ['channel' => 'sms', 'reading' => 'stop', 'text' => 'STOP',
        'external_ref' => 'rt-r6-a', 'received_at' => Harness::nowIso()]);
    status(200, $r);
    eq('flagged', $r->json()['result']);
    eq(0, (int)Kit::fresh($lead)['stop_all'], 'no Stop from replies:write alone');
    $f = Db::one('SELECT * FROM flag WHERE public_id = :p', ['p' => $r->json()['flag_id']]);
    eq('reply_to_check', $f['kind']);
    eq('stop', Json::decode($f['suggested_action_json'])['check'] ?? null, 'the flag says why');
    // Claude's own token (it holds stop:write) still sets the Stop from a STOP reply (12.2.12 unchanged).
    $full = Kit::claude('POST', "/api/v1/leads/$pub/replies", ['channel' => 'sms', 'reading' => 'stop', 'text' => 'STOP', 'external_ref' => 'rt-r6-b', 'received_at' => Harness::nowIso()]);
    eq('handled', $full->json()['result']);
    eq(1, (int)Kit::fresh($lead)['stop_all']);
    // A different number in a reply never replaces the one on file without a read-back.
    $other = Kit::lead(['name' => 'Euan Newnumber']);
    $orig = Leads::phone($other);
    foreach ([$tok['token'], Harness::$facts['claude_token']] as $i => $t) {
        $n = rt_token($t, 'POST', '/api/v1/leads/' . $other['public_id'] . '/replies', ['channel' => 'sms', 'reading' => 'details', 'text' => 'new number 07700 900999',
            'external_ref' => "rt-r6-c$i", 'received_at' => Harness::nowIso(), 'extracted' => ['new_phone' => '07700 900999']]);
        status(200, $n);
        eq('flagged', $n->json()['result']);
        eq($orig, Leads::phone(Kit::fresh($other)), 'the number on file is kept');
        $nf = Db::one('SELECT * FROM flag WHERE public_id = :p', ['p' => $n->json()['flag_id']]);
        eq('new_phone', Json::decode($nf['suggested_action_json'])['check'] ?? null);
        ok(!str_contains((string)$nf['suggested_action_json'], '900999'), 'the number is not in a plain column');
    }
    // No phone on file: the reply's number fills the blank (as before).
    $blank = Kit::lead(['name' => 'Ailsa Nophone', 'phone' => null, 'email' => 'ailsa.nophone@example.test']);
    $fill = rt_token($tok['token'], 'POST', '/api/v1/leads/' . $blank['public_id'] . '/replies', ['channel' => 'email', 'reading' => 'other', 'text' => 'ring me on 07700 900998',
        'external_ref' => 'rt-r6-d', 'received_at' => Harness::nowIso(), 'extracted' => ['new_phone' => '07700 900998']]);
    status(200, $fill);
    eq('+447700900998', Leads::phone(Kit::fresh($blank)));
    unset($before);
    Db::exec('UPDATE api_token SET revoked_at = :t WHERE id = :id', ['t' => Clock::db(), 'id' => $tok['id']]);
});

test('R7: a token has a daily sign-up budget (intake tighter); over it: 429 and one owner flag', static function (): void {
    $tok = Db::one("SELECT * FROM api_token WHERE kind = 'claude' AND revoked_at IS NULL AND token_hash = :h", ['h' => Crypto::sha256(Harness::$facts['claude_token'])]);
    $window = gmdate('Y-m-d H:i:s', Clock::now()->getTimestamp() - (Clock::now()->getTimestamp() % 86400));
    $cap = (int)Config::get('api.creates_per_day', 1500);
    eq(1500, $cap, 'default');
    eq(150, (int)Config::get('api.intake_creates_per_day', 150), 'intake default');
    Db::exec('INSERT INTO rate_limit (rl_key, window_start, hits) VALUES (:k, :w, :n) ON DUPLICATE KEY UPDATE hits = :n2', ['k' => 'creates:' . $tok['id'], 'w' => $window, 'n' => $cap - 1, 'n2' => $cap - 1]);
    $one = ['ref' => 'rt-r7-' . bin2hex(random_bytes(3)), 'name' => 'Flood Test One', 'postcode' => 'KY1 2XX', 'source' => 'website', 'signed_up_at' => Harness::nowIso(),
        'consent' => ['source' => 'website_form', 'at' => Harness::nowIso()]];
    $r = Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [$one, ['ref' => 'rt-r7-b' . bin2hex(random_bytes(3))] + $one]]);
    status(429, $r, 'rate_limited');
    ok((int)$r->header('retry-after') > 0, 'Retry-After');
    eq(0, (int)Db::val('SELECT COUNT(*) FROM `lead` WHERE name_hmac = :h', ['h' => Crypto::nameIndex('Flood Test One')]), 'nothing created'); // names are encrypted (M40)
    ok(s3_flag('bulk_access', 'creates:' . $tok['public_id']) !== null, 'the owner is told');
    Db::exec('DELETE FROM rate_limit WHERE rl_key = :k', ['k' => 'creates:' . $tok['id']]);
    status(200, Kit::claude('POST', '/api/v1/leads:upsert', ['leads' => [$one]]));
    // The intake token (the website form): its own, tighter budget.
    $intake = Db::tx(static fn() => ApiTokens::create('Intake (test)', 'intake', ['intake:create' => null], null));
    Db::exec('INSERT INTO rate_limit (rl_key, window_start, hits) VALUES (:k, :w, 150)', ['k' => 'intake_creates:' . $intake['id'], 'w' => $window]);
    status(429, rt_token($intake['token'], 'POST', '/api/v1/intake', ['lead' => ['ref' => 'rt-r7-i', 'name' => 'Flood Intake', 'postcode' => 'KY1 2XX', 'source' => 'website', 'signed_up_at' => Harness::nowIso(), 'consent' => ['source' => 'website_form', 'at' => Harness::nowIso()]]]), 'rate_limited');
    Db::exec('UPDATE api_token SET revoked_at = :t WHERE id = :id', ['t' => Clock::db(), 'id' => $intake['id']]);
});

test('R8: ad metrics refuse absurd spend, counts, dates and ad ids; a believable outlier is saved and the owner is told', static function (): void {
    $d = Clock::london(Clock::now())->format('Y-m-d');
    $bad = [
        ['date' => $d, 'ad_id' => 'RT_INJ', 'spend_pence' => 99999999, 'meta_leads' => 9999],
        ['date' => $d, 'ad_id' => 'RT X!', 'spend_pence' => 100],
        ['date' => '2099-01-01', 'ad_id' => 'rt-a', 'spend_pence' => 100],
        ['date' => '2020-02-30', 'ad_id' => 'rt-a', 'spend_pence' => 100],
        ['date' => $d, 'ad_id' => 'rt-a', 'spend_pence' => 100, 'impressions' => 10, 'clicks' => 11],
        ['date' => $d, 'ad_id' => 'rt-a', 'spend_pence' => 100, 'impressions' => 2147483647 * 2],
    ];
    foreach ($bad as $i => $row) {
        status(400, Kit::claude('POST', '/api/v1/ad-metrics', ['metrics' => [$row]]), 'validation_failed');
    }
    eq(0, (int)Db::val("SELECT COUNT(*) FROM ad_metric WHERE ad_id IN ('RT_INJ', 'rt-a')"), 'nothing saved');
    status(200, Kit::claude('POST', '/api/v1/ad-metrics', ['metrics' => [['date' => $d, 'ad_id' => 'rt-normal', 'spend_pence' => 1500, 'impressions' => 900, 'clicks' => 30, 'meta_leads' => 2]]]));
    eq(0, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'security' AND dedupe_key LIKE 'adspend:rt-normal%'"), 'an ordinary day raises nothing');
    status(200, Kit::claude('POST', '/api/v1/ad-metrics', ['metrics' => [['date' => $d, 'ad_id' => 'rt-spike', 'spend_pence' => 75000]]]));
    eq(75000, (int)Db::val("SELECT spend_pence FROM ad_metric WHERE ad_id = 'rt-spike'"), 'saved (Meta\'s numbers are the truth)');
    eq(1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'security' AND dedupe_key LIKE 'adspend:rt-spike%'"), 'the owner is told');
    Db::exec("DELETE FROM ad_metric WHERE ad_id IN ('rt-normal', 'rt-spike')");
});

test('R9/R10: the anchor is signed and kept outside the database: dropping the triggers, cutting the tail and rewriting the saved anchor is caught', static function (): void {
    for ($i = 0; $i < 4; $i++) {
        Audit::record('note_add', 'lead', '01TESTLEADRT0000000000000' . $i, null, ['n' => $i], ['lead_id' => 999093]);
    }
    $anchor = Audit::anchorHead();
    $v = Audit::verify();
    ok($v['ok'], 'intact: ' . json_encode($v));
    eq('ok', $v['guard'], 'the append-only triggers are there');
    $file = Audit::fileAnchor();
    ok(is_array($file) && $file['seq'] === $anchor['seq'] && $file['guard'] === true, 'the outside anchor holds the head');
    $setting = Db::val("SELECT value_json FROM setting WHERE setting_key = 'audit_anchor'");
    ok(isset(Json::decode((string)$setting)['mac']), 'the saved anchor is signed');
    $pdo = Db::pdo();
    $pdo->exec('DROP TRIGGER audit_no_update');
    $pdo->exec('DROP TRIGGER audit_no_delete');
    $tail = [];
    try {
        // A guard removed: the chain is intact, but it is reported and cron raises a flag.
        $g = Audit::verify();
        ok($g['ok'] && $g['guard'] === 'missing', 'guard missing reported: ' . json_encode($g));
        \KD\Cron\Jobs::daily();
        ok(Db::val("SELECT id FROM flag WHERE kind = 'audit_broken' AND dedupe_key = 'audit_guard' AND resolved_at IS NULL") !== null, 'the owner is told the guard is gone');
        $anchor = Db::tx(static fn() => Audit::anchorHead()); // the head after cron's own rows, handed out again
        $tail = Db::all('SELECT * FROM audit WHERE seq > :s ORDER BY seq', ['s' => $anchor['seq'] - 3]);
        // The attack in full: cut 3 rows off the end, repoint the head, rewrite the saved anchor to match (no key).
        Db::exec('DELETE FROM audit WHERE seq > :s', ['s' => $anchor['seq'] - 3]);
        $newLast = Db::one('SELECT seq, hash FROM audit WHERE seq = :s', ['s' => $anchor['seq'] - 3]);
        Db::exec('UPDATE audit_head SET seq = :s, hash = :h WHERE id = 1', ['s' => (int)$newLast['seq'], 'h' => $newLast['hash']]);
        Db::exec("UPDATE setting SET value_json = :v WHERE setting_key = 'audit_anchor'", ['v' => Json::encode(['seq' => (int)$newLast['seq'], 'hash' => $newLast['hash'], 'mac' => str_repeat('0', 64)])]);
        $r = Audit::verify();
        ok(!$r['ok'] && $r['problem'] === 'the saved anchor was changed outside Lead Desk', 'a forged saved anchor is caught: ' . json_encode($r));
        // Even with the saved anchor deleted (or written the old unsigned way), the outside anchor catches the cut.
        Db::exec("DELETE FROM setting WHERE setting_key = 'audit_anchor'");
        $r = Audit::verify();
        ok(!$r['ok'] && $r['problem'] === 'the log is shorter than when it was last anchored', 'truncation caught by the outside anchor: ' . json_encode($r));
        // A forged outside anchor (no key) is refused too.
        $path = Audit::fileAnchorPath();
        $keep = (string)file_get_contents($path);
        file_put_contents($path, Json::encode(['seq' => (int)$newLast['seq'], 'hash' => $newLast['hash'], 'guard' => false, 'mac' => str_repeat('a', 64)]));
        $r = Audit::verify();
        ok(!$r['ok'] && $r['problem'] === 'the anchor file was changed outside Lead Desk', json_encode($r));
        file_put_contents($path, $keep);
    } finally {
        $have = array_map('intval', array_column(Db::all('SELECT seq FROM audit WHERE seq > :s', ['s' => $anchor['seq'] - 3]), 'seq'));
        foreach ($tail as $t) {
            if (!in_array((int)$t['seq'], $have, true)) {
                Db::insert('audit', $t);
            }
        }
        Db::exec('UPDATE audit_head SET seq = :s, hash = :h WHERE id = 1', ['s' => $anchor['seq'], 'h' => $anchor['hash']]);
        Db::tx(static fn() => Audit::anchorHead());
        foreach ((require Harness::$apiDir . '/app/migrations/0003_audit_guard.php')['up'] as $sql) {
            $pdo->exec($sql);
        }
        Db::exec("UPDATE flag SET resolved_at = :t, resolved_by = 'system' WHERE kind = 'audit_broken' AND resolved_at IS NULL", ['t' => Clock::db()]);
    }
    $ok = Audit::verify();
    ok($ok['ok'] && $ok['guard'] === 'ok', 'restored: ' . json_encode($ok));
});

test('R11: a held audit_head lock gives a quick 503 busy (Retry-After), never a 500 after the 50-second default', static function (): void {
    eq(8, Db::lockWaitSeconds(), 'the default wait');
    $other = Harness::pdoServer();
    $other->exec('USE `' . Harness::dbName() . '`');
    $other->beginTransaction();
    $other->query('SELECT seq FROM audit_head WHERE id = 1 FOR UPDATE')->fetchAll();
    $old = Config::get('db.lock_wait_seconds');
    Config::set('db.lock_wait_seconds', 1);
    Db::use(null); // reconnect with the short wait
    $t0 = microtime(true);
    $err = null;
    try {
        Db::tx(static fn() => Audit::record('lock_test', 'test', 'rt-r11'));
    } catch (HttpError $e) {
        $err = $e;
    } finally {
        $other->rollBack();
        Config::set('db.lock_wait_seconds', $old);
        Db::use(null);
    }
    ok($err !== null && $err->status === 503 && $err->errorCode === 'busy', 'busy, not a 500: ' . ($err?->errorCode ?? 'no error'));
    eq('5', $err->headers['Retry-After'] ?? null);
    ok(microtime(true) - $t0 < 10, 'answered within seconds, not 50');
    ok(Audit::verify()['ok'], 'nothing half-written');
});

test('R12: the Apache configs the repo ships for tests and the upload check carry slow-client limits (mod_reqtimeout)', static function (): void {
    foreach (['/tests/apache_check.php', '/../tools/verify_upload_zip.py'] as $f) {
        $src = (string)file_get_contents(Harness::$apiDir . $f);
        ok(str_contains($src, 'LoadModule reqtimeout_module'), "$f loads mod_reqtimeout");
        ok((bool)preg_match('/RequestReadTimeout header=\d+-\d+,MinRate=\d+ body=\d+,MinRate=\d+/', $src), "$f sets header and body read limits");
        ok(str_contains($src, 'MaxRequestWorkers') && str_contains($src, 'KeepAliveTimeout'), "$f bounds workers and keep-alive");
    }
    $deploy = (string)file_get_contents(Harness::$apiDir . '/../DEPLOY.md');
    ok(str_contains($deploy, 'Slow clients'), 'DEPLOY says what LiteSpeed does for slow clients');
});

test('R13: 5 wrong passwords lock that account from that connection only; the owner signs in from hers; guesses from many connections lock the account', static function (): void {
    Actor::set(Actor::system());
    Clock::set(Harness::$now);
    $u = s3_user('Fiona Lockme', 'reception');
    $user = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => $u['id']]);
    $key = LoginGuard::emailKey($u['email']);
    $locked = static function (string $ip) use ($key, $u): bool {
        try {
            LoginGuard::precheck($key, $ip, Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => $u['id']]));
            return false;
        } catch (HttpError $e) {
            return $e->errorCode === 'account_locked';
        }
    };
    for ($i = 0; $i < 5; $i++) {
        Db::tx(static fn() => LoginGuard::fail($key, '198.51.100.7', $user));
    }
    ok($locked('198.51.100.7'), 'the guesser\'s connection is locked');
    ok(!$locked('203.0.113.20'), 'her own connection is not');
    eq(null, Db::val('SELECT locked_until FROM `user` WHERE id = :id', ['id' => $u['id']]), 'no account-wide lock');
    eq(1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'login_lockout' AND dedupe_key = :d AND resolved_at IS NULL", ['d' => 'user:' . $u['id']]), 'the owner is still told');
    // Spread over many connections (5 each from 6 more): the whole account locks.
    for ($n = 1; $n <= 5; $n++) {
        for ($i = 0; $i < 5; $i++) {
            Db::tx(static fn() => LoginGuard::fail($key, "198.51.100.1$n", $user));
        }
    }
    ok(Db::val('SELECT locked_until FROM `user` WHERE id = :id', ['id' => $u['id']]) !== null, 'account-wide lock after 30');
    ok($locked('203.0.113.20'), 'every connection now');
    // Through the server too: the test client is one connection, so the per-connection lock still answers account_locked.
    LoginGuard::clear(Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => $u['id']]));
    Kit::advance('+1 minute'); // after the unlock's own "ok" row
    $c = new Client();
    for ($i = 1; $i <= 4; $i++) {
        status(401, $c->post('/api/auth/login', ['email' => $u['email'], 'password' => "wrong-password-r13-$i"]), 'bad_credentials');
    }
    status(403, $c->post('/api/auth/login', ['email' => $u['email'], 'password' => 'wrong-password-r13-5']), 'account_locked');
    LoginGuard::clear(Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => $u['id']]));
    Db::exec('UPDATE `user` SET active = 0 WHERE id = :id', ['id' => $u['id']]);
});
