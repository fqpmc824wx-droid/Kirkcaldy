<?php
declare(strict_types=1);

/**
 * Integration review (6 Dec, after merging the red-team fixes, the encrypted names and the redesign): one regression
 * test per confirmed finding that the earlier files do not already cover. Synthetic data only (07700 900xxx, *.test).
 * Runs last; the clock only moves forward.
 *   I1  person.proposed_enc and dentally_error_enc are bound (R3/M40): a proposal copied onto another person never
 *       reaches that person's record or Dentally, and no proposed name opens through the generic decrypt()
 *   I2  no keyed index of a family member's own number (person.phone_hmac gone, 0024)
 *   I3  (in test_99z) an erased family member's relationship is not left in plain text in the audit
 *   I4  `cron.php restored --yes`: after restoring a database backup on purpose, the storage folder's marker and
 *       audit anchor follow the restored database (only if the restored log checks out); without it, a restore
 *       reads as tampering
 *   I5  one unreadable DOB never takes People, Board, Lists, Today or Numbers down
 *   I6  /api/health shows the build (app/BUILD from tools/package.py; "dev" in a checkout)
 *   (I7 the {line1} placeholder is checked by the web smoke test; I8 the Saturday/Sunday "after HH:MM" by test_87)
 */

require_once __DIR__ . '/lib/DomainKit.php';

use KD\Core\Audit;
use KD\Core\Crypto;
use KD\Core\CryptoError;
use KD\Core\Db;
use KD\Domain\Household;
use KDTest\Client;
use KDTest\Harness;
use KDTest\Kit;

/** A lead whose main person is in Dentally with this DOB; returns [lead, main person row]. */
function rv_in_dentally(string $name, string $dob, string $pid): array
{
    $lead = Kit::lead(['name' => $name]);
    $main = Db::one("SELECT * FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$lead['id']]);
    Db::update('person', ['dob_enc' => Crypto::field($dob), 'dob_hmac' => Crypto::blindIndex('dob', $dob), 'birth_year' => (int)substr($dob, 0, 4),
        'dentally_status' => 'in_dentally', 'dentally_patient_id' => $pid], 'id = :id', ['id' => (int)$main['id']]);
    return [Kit::fresh($lead), Db::one('SELECT * FROM person WHERE id = :id', ['id' => (int)$main['id']])];
}

function rv_person(int $id): array
{
    return Db::one('SELECT * FROM person WHERE id = :id', ['id' => $id]);
}

test('I1: a proposal (details waiting to be confirmed) copied onto another person never reaches them or Dentally; "Use new" is refused, "Keep" still works', static function (): void {
    $amy = Kit::staff('amy');
    [$la, $alice] = rv_in_dentally('Alice Probeone', '1980-01-01', '71001');
    [$lb, $bella] = rv_in_dentally('Bella Probetwo', '1990-02-02', '71002');
    status(200, $amy->req('PATCH', '/api/persons/' . $alice['public_id'], ['version' => (int)$alice['version'], 'dob' => '1980-01-09', 'last_name' => 'Probenew']));
    status(200, $amy->req('PATCH', '/api/persons/' . $bella['public_id'], ['version' => (int)$bella['version'], 'dob' => '1990-02-03']));
    $aRow = rv_person((int)$alice['id']);
    ok($aRow['proposed_enc'] !== null, 'Alice has a proposal');
    eq("\x03", $aRow['proposed_enc'][0], 'stored bound (0x03), not in the generic 0x01 format');
    $generic = true;
    try {
        Crypto::decrypt($aRow['proposed_enc']);
    } catch (CryptoError) {
        $generic = false;
    }
    ok(!$generic, 'a proposed surname never opens through the generic decrypt()');
    ok(str_contains((string)Crypto::openRow('person', 'proposed_enc', $aRow), 'Probenew'), 'it opens for Alice');

    // The attack: a database-only user copies Alice's proposal onto Bella, then staff press "Use new" on Bella's flag.
    Db::exec('UPDATE person SET proposed_enc = (SELECT x FROM (SELECT proposed_enc x FROM person WHERE id = :a) t) WHERE id = :b', ['a' => (int)$alice['id'], 'b' => (int)$bella['id']]);
    $flag = Db::one("SELECT * FROM flag WHERE kind = 'details_differ' AND person_id = :p AND resolved_at IS NULL", ['p' => (int)$bella['id']]);
    ok($flag !== null, 'Bella has a details_differ flag');
    $r = $amy->post('/api/flags/' . $flag['public_id'] . '/resolve', ['action' => 'use_new', 'version' => (int)$flag['version']]);
    status(422, $r, 'not_allowed_now');
    $b = Household::hydrate(rv_person((int)$bella['id']));
    eq(['Probetwo', '1990-02-02', 'in_dentally'], [$b['last_name'], $b['dob'], $b['dentally_status']], 'Bella\'s record is unchanged');
    eq(0, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE person_id = :p AND action = 'push_dentally' AND status = 'queued'", ['p' => (int)$bella['id']]), 'nothing queued for Dentally');
    ok(str_contains($r->body, "can't be read"), 'staff are told why: ' . $r->body);
    // "Keep what Dentally has" still clears it.
    $flag = Db::one('SELECT * FROM flag WHERE id = :id', ['id' => (int)$flag['id']]);
    status(200, $amy->post('/api/flags/' . $flag['public_id'] . '/resolve', ['action' => 'keep_dentally', 'version' => (int)$flag['version']]));
    eq(null, rv_person((int)$bella['id'])['proposed_enc']);
    // Alice's own proposal still goes through.
    $fa = Db::one("SELECT * FROM flag WHERE kind = 'details_differ' AND person_id = :p AND resolved_at IS NULL", ['p' => (int)$alice['id']]);
    status(200, $amy->post('/api/flags/' . $fa['public_id'] . '/resolve', ['action' => 'use_new', 'version' => (int)$fa['version']]));
    $a = Household::hydrate(rv_person((int)$alice['id']));
    eq(['Probenew', '1980-01-09'], [$a['last_name'], $a['dob']]);
    // On the live update (a site on 0015), a proposal an older version stored as 0x01 is re-sealed by 0016.
    Db::exec('UPDATE person SET proposed_enc = :v WHERE id = :id', ['v' => Crypto::encrypt('{"dob":"1990-02-04","source":"staff_form"}'), 'id' => (int)$bella['id']]);
    $mig = require Harness::$apiDir . '/app/migrations/0016_bind_field_encryption.php';
    Db::tx(static fn() => $mig());
    $bRow = rv_person((int)$bella['id']);
    eq("\x03", $bRow['proposed_enc'][0], '0016 re-sealed it for Bella');
    eq('1990-02-04', \KD\Domain\Details::proposal($bRow, (int)$lb['id'])['dob'] ?? null);
    Db::exec('UPDATE person SET proposed_enc = NULL WHERE id = :id', ['id' => (int)$bella['id']]);
    // The export reads both bound columns.
    $ex = json_encode(\KD\Domain\Erase::export(Kit::fresh($la))) ?: '';
    ok(str_contains($ex, 'Probenew') && !str_contains($ex, '(unreadable)'), 'the export opens the bound columns');
});

test('I1: what Dentally said (dentally_error_enc) is bound too: copied to another person it reads "(unreadable)"', static function (): void {
    [$la, $a] = rv_in_dentally('Callum Errorone', '1975-03-03', '71003');
    [$lb, $b] = rv_in_dentally('Dora Errortwo', '1976-04-04', '71004');
    Db::exec("UPDATE person SET dentally_status = 'pending', dentally_patient_id = NULL WHERE id IN (:a, :b)", ['a' => (int)$a['id'], 'b' => (int)$b['id']]);
    status(200, Kit::claude('POST', '/api/v1/persons/' . $a['public_id'] . '/dentally', ['status' => 'error', 'error' => 'possible duplicate in Dentally']));
    $row = rv_person((int)$a['id']);
    eq("\x03", $row['dentally_error_enc'][0], 'bound');
    eq('possible duplicate in Dentally', \KD\Domain\Views::dentallyError($row));
    Db::exec('UPDATE person SET dentally_error_enc = (SELECT x FROM (SELECT dentally_error_enc x FROM person WHERE id = :a) t) WHERE id = :b', ['a' => (int)$a['id'], 'b' => (int)$b['id']]);
    eq(\KD\Domain\Views::UNREADABLE, \KD\Domain\Views::dentallyError(rv_person((int)$b['id'])), 'another person\'s error does not open as Dora\'s');
    Db::exec('UPDATE person SET dentally_error_enc = NULL WHERE id = :b', ['b' => (int)$b['id']]);
});

test('I2: a family member\'s own number has no keyed index: a database copy can\'t link them to a sign-up with the same number', static function (): void {
    $amy = Kit::staff('amy');
    $x = Kit::nextPhone();
    Kit::lead(['name' => 'Carol Signsup', 'phone' => $x]);
    $dan = Kit::lead(['name' => 'Dan Household', 'form_people' => 2, 'form_who_for' => 'family']);
    $r = $amy->post('/api/leads/' . $dan['public_id'] . '/persons', ['version' => (int)Kit::fresh($dan)['version'],
        'person' => ['first_name' => 'Eve', 'last_name' => 'Household', 'relationship' => 'partner', 'phone_same' => false, 'phone' => $x]]);
    status(200, $r);
    eq(0, (int)Db::val("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'person' AND COLUMN_NAME = 'phone_hmac'"), 'no person.phone_hmac');
    $eve = Db::one('SELECT * FROM person WHERE public_id = :p', ['p' => $r->json()['person']['id']]);
    ok($eve['phone_enc'] !== null && $eve['phone_enc'][0] === "\x03", 'the number is kept, bound');
    $src = (string)file_get_contents(Harness::$apiDir . '/app/src/Domain/Details.php');
    ok(!str_contains($src, "'phone_hmac' => \$after"), 'Details no longer writes one');
});

test('I5: one unreadable date of birth never takes People, Board, Lists, Today or Numbers down: "(unreadable)", a flag, and no push to Dentally', static function (): void {
    $owner = Kit::staff('owner');
    $amy = Kit::staff('amy');
    $l = Kit::lead(['name' => 'Fiona Baddob']);
    $p = Db::one("SELECT * FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$l['id']]);
    // An old-format (0x01) value after 0016: what 0016 leaves for a value it can't open, or a stale old copy writes.
    Db::exec('UPDATE person SET dob_enc = :v WHERE id = :id', ['v' => Crypto::encrypt('1981-06-06'), 'id' => (int)$p['id']]);
    foreach (['/api/people', '/api/board', '/api/lists', '/api/today', '/api/numbers'] as $path) {
        status(200, $owner->get($path), null);
        status(200, $amy->get($path), null);
    }
    $page = $owner->get('/api/leads/' . $l['public_id']);
    status(200, $page);
    $main = array_values(array_filter($page->json()['persons'], static fn($x) => $x['role'] === 'main'))[0];
    eq([false, true], [$main['has_dob'], $main['dob_unreadable']], 'the person page says it can\'t be read');
    ok((int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'unreadable' AND lead_id = :l AND resolved_at IS NULL", ['l' => (int)$l['id']]) >= 1, 'the owner is told');
    // A damaged 0x03 value (one byte flipped) is the same.
    $good = Crypto::sealField('person', 'dob_enc', (string)$p['public_id'], '1981-06-06');
    $bad = substr($good, 0, -1) . chr(ord($good[strlen($good) - 1]) ^ 1);
    Db::exec('UPDATE person SET dob_enc = :v WHERE id = :id', ['v' => $bad, 'id' => (int)$p['id']]);
    status(200, $owner->get('/api/people'));
    // A push to Dentally for her waits (never sent without her DOB, never the old one wiped).
    Db::exec("UPDATE person SET dentally_status = 'pending' WHERE id = :id", ['id' => (int)$p['id']]);
    $job = Kit::dentallyJob($l);
    Db::exec('UPDATE outbox SET person_id = :p WHERE id = :id', ['p' => (int)$p['id'], 'id' => $job]);
    $c = Kit::claude('POST', '/api/v1/outbox/claim', ['limit' => 50, 'actions' => ['push_dentally']]);
    status(200, $c);
    eq([], array_values(array_filter($c->json()['items'], static fn($i) => $i['person_id'] === $p['public_id'])), 'not handed to Claude');
    // Taking the DOB again puts it right.
    status(200, $amy->req('PATCH', '/api/persons/' . $p['public_id'], ['version' => (int)rv_person((int)$p['id'])['version'], 'dob' => '1981-06-06']));
    eq('1981-06-06', Household::hydrate(rv_person((int)$p['id']))['dob']);
    Db::exec("UPDATE outbox SET status = 'cancelled' WHERE person_id = :p AND status = 'queued'", ['p' => (int)$p['id']]);
});

test('I6: /api/health shows the version and the build (app/BUILD, written by tools/package.py; "dev" in a checkout)', static function (): void {
    $c = new Client();
    $r = $c->get('/api/health');
    status(200, $r);
    eq(KD_VERSION, $r->json()['version']);
    eq(is_file(Harness::$apiDir . '/app/BUILD') ? trim((string)file_get_contents(Harness::$apiDir . '/app/BUILD')) : 'dev', $r->json()['build']);
    ok(KD_VERSION !== '1.0.0-foundation', 'the version moved on from the first build');
    $pkg = (string)file_get_contents(Harness::$apiDir . '/../tools/package.py');
    ok(str_contains($pkg, 'def stamp_build') && str_contains($pkg, '"app/BUILD"'), 'package.py stamps every zip');
});

test('I4: after a database restore, `cron.php restored --yes` lets the re-seal marker and the audit anchor follow the restored database; without it the restore reads as tampering', static function (): void {
    $cron = static function (string $args): array {
        $cmd = 'KD_CONFIG_DIR=' . escapeshellarg(Harness::$configDir) . ' KD_STORAGE_DIR=' . escapeshellarg(Harness::$storageDir)
            . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(Harness::$apiDir . '/app/cron.php') . ' ' . $args . ' 2>&1';
        exec($cmd, $out, $rc);
        return [$rc, implode("\n", $out)];
    };
    $anchorPath = Audit::fileAnchorPath();
    eq(true, Audit::verify()['ok'], 'the chain verifies before');
    $saved = (string)file_get_contents($anchorPath);
    $head = Audit::head();
    // The newer database's anchor (the files kept after a restore): signed, but past the restored end of the log.
    $mk = new ReflectionMethod(Audit::class, 'anchorMac');
    $fake = ['seq' => $head['seq'] + 25, 'hash' => str_repeat('ab', 32), 'guard' => true, 'at' => Harness::nowIso()];
    $fake['mac'] = $mk->invoke(null, 'file', $fake['seq'], $fake['hash'], true);
    file_put_contents($anchorPath, json_encode($fake));
    try {
        $v = Audit::verify();
        eq([false, 'the log is shorter than when it was last anchored'], [$v['ok'], $v['problem']], 'a restore looks like a cut-off log');
        [$rc, $out] = $cron('restored');
        eq(2, $rc, 'asks for --yes: ' . $out);
        // The restored database is from before 0016 (its migration row is missing): the marker goes too.
        $mig = Db::one('SELECT * FROM schema_migration WHERE version = :v', ['v' => Crypto::RESEAL_MIGRATION]);
        Db::exec('DELETE FROM schema_migration WHERE version = :v', ['v' => Crypto::RESEAL_MIGRATION]);
        try {
            [$rc, $out] = $cron('restored --yes');
            eq(0, $rc, $out);
            ok(str_contains($out, 'run php app/migrate.php now') && str_contains($out, 'Tell Claude'), $out);
            ok(!is_file(Crypto::resealMarkerPath()), 'the re-seal marker followed the restored database');
        } finally {
            Db::insert('schema_migration', $mig);
            $m = require Harness::$apiDir . '/app/migrations/0016_bind_field_encryption.php';
            Db::tx(static fn() => $m()); // as migrate.php would after the restore: writes the marker again
            Crypto::resetCache();
        }
        ok(is_file(Crypto::resealMarkerPath()) && !Crypto::legacyFieldsAllowed(), 'marker back after the re-seal');
        $v = Audit::verify();
        eq(true, $v['ok'], 'the restored log verifies: ' . json_encode($v));
        eq($head['seq'], Audit::fileAnchor()['seq'] ?? null, 'the outside anchor points at the restored end');
        // A broken restored chain is refused: nothing re-anchored.
        file_put_contents($anchorPath, json_encode($fake));
        Db::exec("UPDATE setting SET value_json = '{\"seq\":1,\"hash\":\"00\",\"mac\":\"x\"}' WHERE setting_key = 'audit_anchor'");
        [$rc, $out] = $cron('restored --yes');
        eq(1, $rc, $out);
        eq($fake['seq'], Audit::fileAnchor()['seq'] ?? null, 'left as it was');
        Db::exec("DELETE FROM setting WHERE setting_key = 'audit_anchor'");
        Audit::anchorHead();
    } finally {
        file_put_contents($anchorPath, $saved);
        @chmod($anchorPath, 0600);
    }
    eq(true, Audit::verify()['ok'], 'all well again');
    $deploy = (string)file_get_contents(Harness::$apiDir . '/../DEPLOY.md');
    ok(str_contains($deploy, 'cron.php restored --yes') && str_contains($deploy, 'audit-anchor-') && str_contains($deploy, 'fields-bound-'), 'DEPLOY says what to do after a restore');
});
