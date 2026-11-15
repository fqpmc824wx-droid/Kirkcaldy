<?php
declare(strict_types=1);

use KDTest\Harness;

/**
 * php app/migrate.php against a fresh database: the full §6 schema, seeds,
 * idempotent re-run, and the constraints that live in the database itself.
 */

$migCfg = static function (): string {
    $dir = Harness::$tmp . '/mig-config';
    @mkdir($dir, 0700, true);
    $d = Harness::db();
    $cfg = [
        'env' => 'test',
        'db' => ['host' => $d['host'], 'port' => $d['port'], 'name' => 'kd_test_mig', 'user' => $d['user'], 'pass' => $d['pass']],
        'keys' => ['enc' => 'base64:' . base64_encode(random_bytes(32)), 'hmac' => 'base64:' . base64_encode(random_bytes(32))],
    ];
    file_put_contents("$dir/secret.php", '<?php return ' . var_export($cfg, true) . ';');
    return $dir;
};
$migrate = static function (string $cfgDir): array {
    $cmd = 'KD_CONFIG_DIR=' . escapeshellarg($cfgDir) . ' KD_STORAGE_DIR=' . escapeshellarg(Harness::$storageDir) . ' '
        . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(Harness::$apiDir . '/app/migrate.php') . ' 2>&1';
    exec($cmd, $out, $rc);
    return [$rc, implode("\n", $out)];
};
$mig = static function (): PDO {
    $d = Harness::db();
    return new PDO(sprintf('mysql:host=%s;port=%d;dbname=kd_test_mig;charset=utf8mb4', $d['host'], $d['port']), $d['user'], $d['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
};

test('migrate.php creates the full schema on an empty database', static function () use ($migCfg, $migrate, $mig): void {
    Harness::recreateDatabase('kd_test_mig');
    $dir = $migCfg();
    Harness::$facts['mig_cfg'] = $dir;
    [$rc, $out] = $migrate($dir);
    eq(0, $rc, "migrate exit code ($out)");
    ok(str_contains($out, 'applied 0001_schema') && str_contains($out, 'applied 0002_seed'), $out);
    $tables = $mig()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $want = [
        'user', 'session', 'shift_pattern', 'lead', 'person', 'activity', 'dial', 'outbox', 'flag', 'change_log',
        'audit', 'audit_value', 'audit_head', 'template', 'blocked_term', 'rule', 'rule_fire', 'link_token',
        'ad_metric', 'offline_cost', 'claude_run', 'api_token', 'setting', 'lead_tag', 'tag', 'login_attempt',
        'role', 'role_permission', 'invite_link', 'phone_gram', 'idempotency', 'api_call_log', 'rate_limit',
        'handset_pairing', 'release_batch', 'schema_migration',
    ];
    eq([], array_values(array_diff($want, $tables)), 'missing tables');
});

test('migrate.php is idempotent', static function () use ($migrate): void {
    [$rc, $out] = $migrate(Harness::$facts['mig_cfg']);
    eq(0, $rc, $out);
    ok(str_contains($out, 'Nothing to do'), $out);
});

test('seeds: roles, permissions, fixed tags, rules, settings and approved templates', static function () use ($mig): void {
    $p = $mig();
    eq(['owner', 'reception'], $p->query('SELECT role_key FROM role ORDER BY role_key')->fetchAll(PDO::FETCH_COLUMN));
    $rec = $p->query("SELECT permission FROM role_permission WHERE role_key='reception'")->fetchAll(PDO::FETCH_COLUMN);
    ok(in_array('queue.claim', $rec, true) && !in_array('audit.view', $rec, true) && !in_array('stop.undo', $rec, true), 'reception permissions');
    eq(5, (int)$p->query('SELECT COUNT(*) FROM tag WHERE fixed = 1')->fetchColumn(), 'fixed tags');
    eq(7, (int)$p->query("SELECT COUNT(*) FROM rule WHERE rule_key LIKE 'L%' AND locked = 1")->fetchColumn(), 'locked L1-L7');
    eq('"08:00"', $p->query("SELECT value_json FROM setting WHERE setting_key='calling_window_start'")->fetchColumn());
    eq(0, (int)$p->query("SELECT COUNT(*) FROM setting WHERE setting_key LIKE '%opening%'")->fetchColumn(), 'no opening date stored anywhere');
    ok((int)$p->query("SELECT COUNT(*) FROM template WHERE status='approved'")->fetchColumn() >= 28, 'approved templates');
    eq(0, (int)$p->query('SELECT seq FROM audit_head WHERE id = 1')->fetchColumn(), 'audit head starts at 0');
});

test('database enforces one text per lead, ever (L3)', static function () use ($mig): void {
    $p = $mig();
    $now = gmdate('Y-m-d H:i:s');
    $p->exec("INSERT INTO `lead` (public_id, signed_up_at, name, first_name, name_norm, stage_entered_at, created_at, updated_at)
              VALUES ('01TESTLEAD0000000000000001', '$now', 'Test Person', 'Test', 'test person', '$now', '$now', '$now')");
    $id = (int)$p->lastInsertId();
    $ins = $p->prepare("INSERT INTO outbox (public_id, lead_id, action, idempotency_key, created_at, not_before, status)
                        VALUES (:p, :l, 'send_text', :k, '$now', '$now', :s)");
    $ins->execute(['p' => '01TESTOUTBOX00000000000001', 'l' => $id, 'k' => 'text-1', 's' => 'cancelled']);
    $dup = false;
    try {
        $ins->execute(['p' => '01TESTOUTBOX00000000000002', 'l' => $id, 'k' => 'text-2', 's' => 'queued']);
    } catch (PDOException $e) {
        $dup = (int)$e->errorInfo[1] === 1062;
    }
    ok($dup, 'a second send_text for the same lead must be refused, even after the first was cancelled');
    // Emails are not limited by that key.
    $e = $p->prepare("INSERT INTO outbox (public_id, lead_id, action, idempotency_key, created_at, not_before) VALUES (:p, :l, 'send_email', :k, '$now', '$now')");
    $e->execute(['p' => '01TESTOUTBOX00000000000003', 'l' => $id, 'k' => 'email-1']);
    $e->execute(['p' => '01TESTOUTBOX00000000000004', 'l' => $id, 'k' => 'email-2']);
});

test('database keeps one open flag per dedupe key', static function () use ($mig): void {
    $p = $mig();
    $now = gmdate('Y-m-d H:i:s');
    $ins = $p->prepare("INSERT INTO flag (public_id, kind, created_at, dedupe_key) VALUES (:p, 'claude_down', '$now', 'claude_down')");
    $ins->execute(['p' => '01TESTFLAG0000000000000001']);
    $dup = false;
    try {
        $ins->execute(['p' => '01TESTFLAG0000000000000002']);
    } catch (PDOException $e) {
        $dup = (int)$e->errorInfo[1] === 1062;
    }
    ok($dup, 'second open claude_down refused');
    $p->exec("UPDATE flag SET resolved_at = '$now' WHERE public_id = '01TESTFLAG0000000000000001'");
    $ins->execute(['p' => '01TESTFLAG0000000000000003']); // allowed once the first is resolved
});

test('audit table refuses UPDATE and DELETE (trigger)', static function () use ($mig): void {
    $p = $mig();
    $status = $p->query("SELECT status FROM schema_migration WHERE version = '0003_audit_guard'")->fetchColumn();
    if ($status !== 'applied') {
        ok(true, 'triggers skipped on this server (no TRIGGER privilege): code-level guarantee only');
        return;
    }
    $p->exec("INSERT INTO audit (seq, at, actor_type, action, prev_hash, hash) VALUES (1, '2026-11-14 10:00:00.000', 'system', 'x', REPEAT('0',64), REPEAT('a',64))");
    foreach (["UPDATE audit SET action = 'y' WHERE seq = 1", 'DELETE FROM audit WHERE seq = 1'] as $sql) {
        $blocked = false;
        try {
            $p->exec($sql);
        } catch (PDOException $e) {
            $blocked = str_contains($e->getMessage(), 'append-only');
        }
        ok($blocked, "blocked: $sql");
    }
});
