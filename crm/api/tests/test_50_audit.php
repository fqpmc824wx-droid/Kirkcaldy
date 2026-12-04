<?php
declare(strict_types=1);

use KD\Core\Audit;
use KD\Core\Crypto;
use KD\Core\Db;
use KDTest\Client;
use KDTest\Harness;

/**
 * The append-only, hash-chained audit log (§10.4): personal values only in
 * encrypted audit_value rows, the chain verifies, any edit/delete/insert is
 * detected, and erasure keeps the chain intact.
 */

test('personal values never reach before_json/after_json; they sit encrypted in audit_value', static function (): void {
    $seq = Audit::record('details_save', 'person', '01TESTPERSON00000000000001',
        ['dob' => null, 'dentally_status' => 'not_yet'],
        ['dob' => '1984-08-12', 'dentally_status' => 'pending'],
        ['lead_id' => 999001]);
    $row = Db::one('SELECT * FROM audit WHERE seq = :s', ['s' => $seq]);
    // The full date, not '1984': the value hash is random hex and can contain any 4 digits.
    ok(!str_contains((string)$row['after_json'], '1984-08-12'), 'DOB not in after_json');
    ok(str_contains((string)$row['after_json'], '"$v"'), 'value reference instead');
    ok(str_contains((string)$row['after_json'], '"pending"'), 'non-personal values stay readable');
    $v = Db::one('SELECT * FROM audit_value WHERE seq = :s AND field = \'dob\'', ['s' => $seq]);
    eq('"1984-08-12"', Crypto::decrypt($v['after_enc']));
    $r = Audit::verify();
    ok($r['ok'], 'chain verifies: ' . json_encode($r));
    Harness::$facts['audit_dob_seq'] = $seq;
});

test('the chain detects an edited row, a deleted row, a forged head and an edited stored value', static function (): void {
    for ($i = 0; $i < 5; $i++) {
        Audit::record('note_add', 'lead', '01TESTLEAD00000000000000' . sprintf('%02d', $i), null, ['note' => "synthetic note $i", 'n' => $i], ['lead_id' => 999002]);
    }
    ok(Audit::verify()['ok'], 'intact before tampering');
    $pdo = Db::pdo();
    $guarded = Db::val("SELECT status FROM schema_migration WHERE version = '0003_audit_guard'") === 'applied';
    if ($guarded) {
        $blocked = false;
        try {
            $pdo->exec("UPDATE audit SET action = 'x' WHERE seq = 2");
        } catch (PDOException) {
            $blocked = true;
        }
        ok($blocked, 'the trigger blocks UPDATE for the app user');
        // Simulate someone with direct database access removing the guard.
        $pdo->exec('DROP TRIGGER audit_no_update');
        $pdo->exec('DROP TRIGGER audit_no_delete');
    }
    $head = Audit::head();
    $target = $head['seq'] - 2;
    $orig = Db::one('SELECT * FROM audit WHERE seq = :s', ['s' => $target]);

    // 1. Edit a non-personal value.
    Db::exec('UPDATE audit SET after_json = :j WHERE seq = :s', ['j' => str_replace('"n":', '"n":1', (string)$orig['after_json']), 's' => $target]);
    $r = Audit::verify();
    ok(!$r['ok'] && $r['broken_at'] === $target && $r['problem'] === 'row contents changed', 'edit detected: ' . json_encode($r));
    Db::exec('UPDATE audit SET after_json = :j WHERE seq = :s', ['j' => $orig['after_json'], 's' => $target]);
    ok(Audit::verify()['ok'], 'restored');

    // 2. Change who did it.
    Db::exec("UPDATE audit SET actor_type = 'claude' WHERE seq = :s", ['s' => $target]);
    ok(!Audit::verify()['ok'], 'actor change detected');
    Db::exec('UPDATE audit SET actor_type = :a WHERE seq = :s', ['a' => $orig['actor_type'], 's' => $target]);

    // 3. Delete a row.
    Db::exec('DELETE FROM audit WHERE seq = :s', ['s' => $target]);
    $r = Audit::verify();
    ok(!$r['ok'] && $r['broken_at'] === $target, 'deletion detected: ' . json_encode($r));
    Db::insert('audit', $orig);
    ok(Audit::verify()['ok'], 'restored');

    // 4. Rewrite the last row and the head consistently but without the chain key material: prev_hash breaks.
    $last = Db::one('SELECT * FROM audit WHERE seq = :s', ['s' => $head['seq']]);
    $forged = $last;
    $forged['action'] = 'forged';
    $forged['hash'] = Audit::hashRow(['prev_hash' => str_repeat('f', 64)] + $forged);
    Db::exec('DELETE FROM audit WHERE seq = :s', ['s' => $head['seq']]);
    Db::insert('audit', $forged);
    Db::exec('UPDATE audit_head SET hash = :h WHERE id = 1', ['h' => $forged['hash']]);
    ok(!Audit::verify()['ok'], 'forged last row detected');
    Db::exec('DELETE FROM audit WHERE seq = :s', ['s' => $head['seq']]);
    Db::insert('audit', $last);
    Db::exec('UPDATE audit_head SET hash = :h WHERE id = 1', ['h' => $head['hash']]);
    ok(Audit::verify()['ok'], 'restored');

    // 5. Swap an encrypted stored value.
    $seq = Harness::$facts['audit_dob_seq'];
    $v = Db::one("SELECT after_enc FROM audit_value WHERE seq = :s AND field = 'dob'", ['s' => $seq]);
    Db::exec("UPDATE audit_value SET after_enc = :e WHERE seq = :s AND field = 'dob'", ['e' => Crypto::encrypt('"1990-01-01"'), 's' => $seq]);
    $r = Audit::verify();
    ok(!$r['ok'] && $r['problem'] === 'stored value changed', 'value swap detected: ' . json_encode($r));
    Db::exec("UPDATE audit_value SET after_enc = :e WHERE seq = :s AND field = 'dob'", ['e' => $v['after_enc'], 's' => $seq]);
    ok(Audit::verify()['ok'], 'restored');

    if ($guarded) {
        foreach ((require Harness::$apiDir . '/app/migrations/0003_audit_guard.php')['up'] as $sql) {
            $pdo->exec($sql);
        }
    }
});

test('the chain is keyed and anchored outside the database: a keyless rewrite or a cut-off tail is caught', static function (): void {
    for ($i = 0; $i < 4; $i++) {
        Audit::record('note_add', 'lead', '01TESTLEAD00000000000001' . $i, null, ['n' => $i], ['lead_id' => 999003]);
    }
    // 1. Without the key, plain SHA-256 over the same material does not reproduce a stored hash.
    $row = Db::one('SELECT * FROM audit WHERE seq = :s', ['s' => Audit::head()['seq']]);
    $canon = static fn($j) => $j === null ? 'null' : KD\Core\Json::canonical(KD\Core\Json::decode($j));
    $material = '';
    foreach (['kd-audit-v1', $row['prev_hash'], $row['seq'], $row['at'], $row['actor_type'] . ':' . ($row['actor_id'] ?? ''), $row['session_id'] ?? '', $row['ip'] ?? '',
        $row['user_agent'] ?? '', $row['action'], $row['entity'] ?? '', $row['entity_id'] ?? '', $canon($row['before_json']), $canon($row['after_json']), $row['reason'] ?? ''] as $p) {
        $material .= strlen((string)$p) . ':' . $p . ';';
    }
    ok(hash('sha256', $material) !== $row['hash'] && hash('sha256', str_replace('11:kd-audit-v1', '11:kd-audit-v2', $material)) !== $row['hash'], 'keyless hash does not match');
    // 2. The head handed to Claude is remembered; cutting rows off the end (and fixing the head) is caught.
    $anchor = Audit::anchorHead();
    eq($anchor, Audit::anchor());
    ok(Audit::verify()['ok'], 'intact');
    $pdo = Db::pdo();
    $guarded = Db::val("SELECT status FROM schema_migration WHERE version = '0003_audit_guard'") === 'applied'
        && (int)Db::val("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'audit_no_delete'") > 0;
    if ($guarded) {
        $pdo->exec('DROP TRIGGER audit_no_update');
        $pdo->exec('DROP TRIGGER audit_no_delete');
    }
    $tail = Db::all('SELECT * FROM audit WHERE seq > :s ORDER BY seq', ['s' => $anchor['seq'] - 3]);
    Db::exec('DELETE FROM audit WHERE seq > :s', ['s' => $anchor['seq'] - 3]);
    $newLast = Db::one('SELECT seq, hash FROM audit WHERE seq = :s', ['s' => $anchor['seq'] - 3]);
    Db::exec('UPDATE audit_head SET seq = :s, hash = :h WHERE id = 1', ['s' => (int)$newLast['seq'], 'h' => $newLast['hash']]);
    $r = Audit::verify();
    ok(!$r['ok'] && $r['problem'] === 'the log is shorter than when it was last anchored', 'truncation caught: ' . json_encode($r));
    foreach ($tail as $t) {
        Db::insert('audit', $t);
    }
    Db::exec('UPDATE audit_head SET seq = :s, hash = :h WHERE id = 1', ['s' => $anchor['seq'], 'h' => $anchor['hash']]);
    ok(Audit::verify()['ok'], 'restored');
    if ($guarded) {
        foreach ((require Harness::$apiDir . '/app/migrations/0003_audit_guard.php')['up'] as $sql) {
            $pdo->exec($sql);
        }
    }
});

test('erasing a person deletes their stored values and the chain still verifies', static function (): void {
    $before = (int)Db::val('SELECT COUNT(*) FROM audit_value WHERE lead_id = 999002');
    ok($before > 0, 'values to erase');
    Audit::eraseValues(999002);
    eq(0, (int)Db::val('SELECT COUNT(*) FROM audit_value WHERE lead_id = 999002'));
    ok(Audit::verify()['ok'], 'chain intact after erasure');
});

test('concurrent writers get consecutive seqs (row lock on audit_head)', static function (): void {
    $start = Audit::head()['seq'];
    $script = Harness::$tmp . '/audit-writer.php';
    file_put_contents($script, '<?php require ' . var_export(Harness::$apiDir . '/app/bootstrap.php', true) . ';'
        . 'for ($i = 0; $i < 25; $i++) { KD\Core\Audit::record("concurrency", "test", (string)getmypid(), null, ["i" => $i]); }');
    $procs = [];
    for ($p = 0; $p < 4; $p++) {
        $procs[] = proc_open([PHP_BINARY, $script], [], $pipes, null, ['KD_CONFIG_DIR' => Harness::$configDir, 'KD_STORAGE_DIR' => Harness::$storageDir, 'PATH' => getenv('PATH')]);
    }
    foreach ($procs as $pr) {
        proc_close($pr);
    }
    eq($start + 100, Audit::head()['seq'], '100 rows appended');
    $r = Audit::verify();
    ok($r['ok'], 'chain verifies after concurrent writes: ' . json_encode($r));
});

test('owner viewer lists entries with personal fields hidden; verify endpoint agrees', static function (): void {
    $c = new Client();
    $o = Harness::$facts['owner'];
    status(200, $c->login($o['email'], $o['password'], $o['totp']));
    $r = $c->get('/api/audit?limit=200');
    status(200, $r);
    ok(count($r->json()['items']) > 10, 'entries listed');
    $hidden = false;
    foreach ($r->json()['items'] as $it) {
        foreach ($it['changes'] as $ch) {
            if (($ch['field'] ?? '') === 'dob') {
                $hidden = ($ch['hidden'] ?? false) === true && !array_key_exists('after', $ch);
            }
        }
    }
    ok($hidden, 'dob shown as hidden');
    ok(!str_contains($r->body, '1984-08-12'), 'no DOB in the viewer');
    $logins = array_filter($r->json()['items'], static fn($i) => $i['action'] === 'login');
    ok($logins !== [], 'logins are in the audit log');
    $v = $c->get('/api/audit/verify');
    status(200, $v);
    eq(true, $v->json()['ok']);
    eq(64, strlen($v->json()['head_hash']));
});
