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
        'db' => ['host' => $d['host'], 'port' => $d['port'], 'name' => Harness::dbFor('mig'), 'user' => $d['user'], 'pass' => $d['pass']],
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
    return new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $d['host'], $d['port'], Harness::dbFor('mig')), $d['user'], $d['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
};

test('migrate.php creates the full schema on an empty database', static function () use ($migCfg, $migrate, $mig): void {
    Harness::recreateDatabase(Harness::dbFor('mig'));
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
        'role', 'role_permission', 'invite_link', 'idempotency', 'api_call_log', 'rate_limit',
        'handset_pairing', 'release_batch', 'schema_migration',
        // the direct Meta link (0008, 0009; META_INTEGRATION §2.1, §11)
        'meta_secret', 'meta_asset', 'meta_event', 'meta_lead_intake', 'meta_job', 'meta_capi_event',
    ];
    eq([], array_values(array_diff($want, $tables)), 'missing tables');
    ok(!in_array('phone_gram', $tables, true), 'phone_gram is dropped by 0013 (B3)');
});

test('every table is utf8mb4_unicode_ci (so joins such as meta_lead_intake.leadgen_id = lead.meta_lead_id never mix collations)', static function () use ($mig): void {
    $bad = $mig()->query("SELECT TABLE_NAME, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . Harness::dbFor('mig') . "' AND TABLE_COLLATION <> 'utf8mb4_unicode_ci'")->fetchAll(PDO::FETCH_KEY_PAIR);
    eq([], $bad, 'tables with another collation');
    $cols = $mig()->query("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '" . Harness::dbFor('mig') . "' AND COLLATION_NAME IS NOT NULL AND COLLATION_NAME NOT IN ('utf8mb4_unicode_ci', 'utf8mb4_bin')")->fetchAll(PDO::FETCH_COLUMN);
    eq([], $cols, 'columns with another collation (MariaDB keeps JSON columns as utf8mb4_bin)');
});

test('the Meta migrations seed every switch OFF, meta.manage for the owner only, R21, and the meta_down flag kind', static function () use ($mig): void {
    $p = $mig();
    $s = $p->query("SELECT setting_key, value_json FROM setting WHERE setting_key LIKE 'meta\\_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
    eq(['false', 'true', '5', 'false', 'false', 'false', '"1640383664300956"'],
        [$s['meta_leads_live'], $s['meta_opener_by_sheet'], $s['meta_poll_minutes'], $s['meta_inline_process'], $s['meta_sheet_alerts'], $s['meta_capi_enabled'], $s['meta_capi_dataset_id']]);
    eq(['owner'], $p->query("SELECT role_key FROM role_permission WHERE permission = 'meta.manage'")->fetchAll(PDO::FETCH_COLUMN));
    eq(['1', 'instant', '0'], array_map('strval', array_values($p->query("SELECT enabled, runs, locked FROM rule WHERE rule_key = 'R21'")->fetch(PDO::FETCH_ASSOC))));
    ok(str_contains((string)$p->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '" . Harness::dbFor('mig') . "' AND TABLE_NAME = 'flag' AND COLUMN_NAME = 'kind'")->fetchColumn(), "'meta_down'"));
});

test('0017/0018 (M40): a fresh install has only the encrypted names (name_enc, first_name_enc, last_name_enc, name_hmac with its index), no plain name column', static function () use ($mig): void {
    $p = $mig();
    $db = Harness::dbFor('mig');
    $cols = $p->query("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$db' AND TABLE_NAME IN ('lead', 'person')
        AND (COLUMN_NAME LIKE '%name%')")->fetchAll(PDO::FETCH_COLUMN);
    sort($cols);
    eq(['lead.ad_name', 'lead.alt_contact_name_enc', 'lead.first_name_enc', 'lead.name_enc', 'lead.name_hmac', 'person.first_name_enc', 'person.last_name_enc', 'person.name_hmac'], $cols);
    eq(2, (int)$p->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = '$db' AND INDEX_NAME IN ('ix_lead_name_hmac', 'ix_person_name_hmac')")->fetchColumn());
    eq(['0017_name_enc', '0018_drop_plain_names'], $p->query("SELECT version FROM schema_migration WHERE version IN ('0017_name_enc', '0018_drop_plain_names') AND status = 'applied' ORDER BY version")->fetchAll(PDO::FETCH_COLUMN));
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
    eq('true', $p->query("SELECT value_json FROM setting WHERE setting_key='owner_2fa_required'")->fetchColumn(), '0010 seeds "owner 2FA required" ON (the installer records the owner\'s choice)');
    ok((int)$p->query("SELECT COUNT(*) FROM template WHERE status='approved'")->fetchColumn() >= 28, 'approved templates');
    eq(0, (int)$p->query('SELECT seq FROM audit_head WHERE id = 1')->fetchColumn(), 'audit head starts at 0');
});

test('database enforces one text per lead, ever (L3)', static function () use ($mig): void {
    $p = $mig();
    $now = gmdate('Y-m-d H:i:s');
    $p->exec("INSERT INTO `lead` (public_id, signed_up_at, stage_entered_at, created_at, updated_at)
              VALUES ('01TESTLEAD0000000000000001', '$now', '$now', '$now', '$now')");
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

// ---------------------------------------------------------------- 0011: no-password device links (CONTRACT §2.2, M30)
$col = static function (PDO $p, string $t, string $c): ?string {
    $v = $p->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '" . Harness::dbFor('mig') . "' AND TABLE_NAME = '$t' AND COLUMN_NAME = '$c'")->fetchColumn();
    return $v === false ? null : (string)$v;
};

test('0011: the device-link columns and enums exist; flag.kind keeps meta_down and adds new_device; settings 90 and 30', static function () use ($mig, $col): void {
    $p = $mig();
    eq("enum('password','link')", $col($p, 'user', 'sign_in_method'));
    eq("enum('password','device')", $col($p, 'session', 'kind'));
    eq("enum('invite','reset','device')", $col($p, 'invite_link', 'purpose'));
    ok(str_starts_with((string)$col($p, 'invite_link', 'used_session_id'), 'bigint'), 'used_session_id');
    eq(0, (int)$p->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = '" . Harness::dbFor('mig') . "' AND TABLE_NAME = 'invite_link' AND COLUMN_NAME = 'used_session_id' AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchColumn(), 'no foreign key on used_session_id (the cron deletes old sessions)');
    ok(str_contains((string)$col($p, 'login_attempt', 'kind'), "'link'"), 'login_attempt.kind link');
    $fk = (string)$col($p, 'flag', 'kind');
    ok(str_contains($fk, "'meta_down'") && str_contains($fk, "'new_device'") && str_contains($fk, "'ask_hamza'"), $fk);
    $s = $p->query("SELECT setting_key, value_json FROM setting WHERE setting_key IN ('device_session_days','device_idle_days')")->fetchAll(PDO::FETCH_KEY_PAIR);
    ksort($s);
    eq(['device_idle_days' => '30', 'device_session_days' => '90'], $s);
    $now = gmdate('Y-m-d H:i:s');
    $p->exec("INSERT INTO `user` (public_id, name, email, role, created_at, updated_at) VALUES ('01TESTUSER0000000000000011', 'Mig', 'mig@example.test', 'reception', '$now', '$now')");
    eq('password', $p->query("SELECT sign_in_method FROM `user` WHERE email = 'mig@example.test'")->fetchColumn(), 'a new user defaults to password');
});

test('0011: a re-run is a no-op that keeps a changed setting', static function () use ($mig, $migrate, $col): void {
    $p = $mig();
    $p->exec("UPDATE setting SET value_json = '15' WHERE setting_key = 'device_idle_days'");
    $p->exec("DELETE FROM schema_migration WHERE version = '0011_device_links'");
    [$rc, $out] = $migrate(Harness::$facts['mig_cfg']);
    eq(0, $rc, $out);
    ok(str_contains($out, 'applied 0011_device_links'), $out);
    eq('15', $p->query("SELECT value_json FROM setting WHERE setting_key = 'device_idle_days'")->fetchColumn(), 'kept');
    eq(1, (int)$p->query("SELECT COUNT(*) FROM setting WHERE setting_key = 'device_session_days'")->fetchColumn());
    eq(1, substr_count((string)$col($p, 'flag', 'kind'), "'new_device'"), 'new_device only once');
    $p->exec("UPDATE setting SET value_json = '30' WHERE setting_key = 'device_idle_days'");
});

test('0011 on an existing install (columns missing, old enums): existing users and sessions get password', static function () use ($mig, $migrate, $col): void {
    $p = $mig();
    $p->exec('ALTER TABLE `user` DROP COLUMN sign_in_method');
    $p->exec('ALTER TABLE session DROP COLUMN kind');
    $p->exec('ALTER TABLE invite_link DROP COLUMN used_session_id');
    $p->exec("ALTER TABLE invite_link MODIFY COLUMN purpose ENUM('invite','reset') NOT NULL");
    $p->exec("ALTER TABLE login_attempt MODIFY COLUMN kind ENUM('password','totp','unlock','reauth') NOT NULL DEFAULT 'password'");
    $p->exec('ALTER TABLE flag MODIFY kind ' . str_replace(",'new_device'", '', (string)$col($p, 'flag', 'kind')) . ' NOT NULL');
    ok(!str_contains((string)$col($p, 'flag', 'kind'), 'new_device'), 'reverted');
    $now = gmdate('Y-m-d H:i:s');
    $p->exec("INSERT INTO `user` (public_id, name, email, role, created_at, updated_at) VALUES ('01TESTUSER0000000000000012', 'Old', 'old@example.test', 'reception', '$now', '$now')");
    $uid = (int)$p->lastInsertId();
    $p->exec("INSERT INTO session (id_hash, user_id, state, created_at, last_seen_at, last_active_at, expires_at, csrf_token)
              VALUES (REPEAT('b', 64), $uid, 'active', '$now', '$now', '$now', '$now', REPEAT('c', 64))");
    $p->exec("DELETE FROM schema_migration WHERE version = '0011_device_links'");
    [$rc, $out] = $migrate(Harness::$facts['mig_cfg']);
    eq(0, $rc, $out);
    eq('password', $p->query("SELECT sign_in_method FROM `user` WHERE id = $uid")->fetchColumn());
    eq('password', $p->query("SELECT kind FROM session WHERE user_id = $uid")->fetchColumn());
    $fk = (string)$col($p, 'flag', 'kind');
    ok(str_contains($fk, "'meta_down'") && str_contains($fk, "'new_device'"), $fk);
    eq("enum('invite','reset','device')", $col($p, 'invite_link', 'purpose'));
});

// ---------------------------------------------------------------- 0015: recovery codes, token connections, owner alerts (B5–B8, M35–M38)
test('0015: recovery_code and api_token_ip exist (HMACs only); flag.kind keeps every earlier kind and adds security and bulk_access; a re-run is a no-op', static function () use ($mig, $migrate, $col): void {
    $p = $mig();
    eq('binary(32)', $col($p, 'recovery_code', 'code_hmac'));
    eq('binary(32)', $col($p, 'api_token_ip', 'ip_hmac'));
    eq(null, $col($p, 'api_token_ip', 'ip'), 'never the IP itself');
    $fk = (string)$col($p, 'flag', 'kind');
    foreach (['ask_hamza', 'meta_down', 'new_device', 'unreadable', 'security', 'bulk_access'] as $k) {
        ok(str_contains($fk, "'$k'"), "$k in $fk");
    }
    $p->exec("DELETE FROM schema_migration WHERE version = '0015_access_erasure'");
    [$rc, $out] = $migrate(Harness::$facts['mig_cfg']);
    eq(0, $rc, $out);
    ok(str_contains($out, 'applied 0015_access_erasure'), $out);
    eq(1, substr_count((string)$col($p, 'flag', 'kind'), "'security'"), 'security only once');
    // An install from before 0015: the tables are made and the kinds appended.
    $p->exec('DROP TABLE recovery_code');
    $p->exec('DROP TABLE api_token_ip');
    $p->exec('ALTER TABLE flag MODIFY kind ' . str_replace([",'security'", ",'bulk_access'"], '', $fk) . ' NOT NULL');
    $p->exec("DELETE FROM schema_migration WHERE version = '0015_access_erasure'");
    [$rc, $out] = $migrate(Harness::$facts['mig_cfg']);
    eq(0, $rc, $out);
    ok($col($p, 'recovery_code', 'used_at') !== null && $col($p, 'api_token_ip', 'last_seen_at') !== null, 'made again');
    ok(str_contains((string)$col($p, 'flag', 'kind'), "'bulk_access'") && str_contains((string)$col($p, 'flag', 'kind'), "'unreadable'"), (string)$col($p, 'flag', 'kind'));
});

test('a failed migration never prints or stores the value the database quotes (on a live install it can be a patient\'s name)', static function () use ($mig, $migrate): void {
    eq("Duplicate entry '?' for key '?'", \KD\Core\Migrator::safeMessage("Duplicate entry 'Sarah Murray' for key 'ix_lead_name'"));
    eq("Incorrect string value: '?' for column `kd`.`lead`.`name` at row 1", \KD\Core\Migrator::safeMessage("Incorrect string value: '\\xF0\\x9F O\\'Neil' for column `kd`.`lead`.`name` at row 1"));
    eq('lead.name_enc is missing: migration 0017 must run first.', \KD\Core\Migrator::safeMessage('lead.name_enc is missing: migration 0017 must run first.'), 'our own messages unchanged');
    // End to end: re-running the seed fails on a duplicate key; the value is not in migrate.php's output.
    $p = $mig();
    $p->exec("DELETE FROM schema_migration WHERE version = '0002_seed'");
    try {
        [$rc, $out] = $migrate(Harness::$facts['mig_cfg']);
        eq(1, $rc, $out);
        ok(str_contains($out, 'FAILED 0002_seed') && str_contains($out, "Duplicate entry '?'"), $out);
        ok(!str_contains($out, "'owner'"), 'the duplicated value is not printed: ' . $out);
    } finally {
        $p->exec("INSERT INTO schema_migration (version, status, applied_at) VALUES ('0002_seed', 'applied', NOW(3))");
    }
    [$rc, $out] = $migrate(Harness::$facts['mig_cfg']);
    eq(0, $rc, $out);
});

// ---------------------------------------------------------------- 0020–0021: finding people and family fields (Dec 2026)
test('0020/0021: the family columns exist; S1F and Q_DELETE are seeded; a re-run is a no-op and never overwrites an edited template', static function () use ($mig, $migrate, $col): void {
    $p = $mig();
    eq('datetime(3)', $col($p, 'lead', 'family_more_asked_at'));
    eq("enum('no_one','added')", $col($p, 'lead', 'family_more_answer'));
    eq("enum('partner','child','parent','sibling','other')", $col($p, 'person', 'relationship'));
    eq('tinyint(1)', $col($p, 'person', 'phone_same'));
    eq('varbinary(255)', $col($p, 'person', 'phone_enc'));
    eq(null, $col($p, 'person', 'phone_hmac'), 'no keyed index of a family member\'s number (0020 no longer adds it; 0024 drops an older one)');
    eq(null, $col($p, 'person', 'phone'), 'never a plain number');
    $t = $p->query("SELECT template_key, channel, status FROM template WHERE template_key IN ('S1F', 'Q_DELETE') ORDER BY template_key")->fetchAll(PDO::FETCH_NUM);
    eq([['Q_DELETE', 'answer', 'approved'], ['S1F', 'script', 'approved']], $t);
    // The owner edits Q_DELETE; both migrations run again: no new columns, no duplicate, the edit stays.
    $p->exec("UPDATE template SET body = 'Edited by the owner.' WHERE template_key = 'Q_DELETE'");
    $p->exec("DELETE FROM schema_migration WHERE version IN ('0020_find_family', '0021_find_family_seed')");
    [$rc, $out] = $migrate(Harness::$facts['mig_cfg']);
    eq(0, $rc, $out);
    ok(str_contains($out, 'applied 0020_find_family') && str_contains($out, 'applied 0021_find_family_seed'), $out);
    eq('Edited by the owner.', $p->query("SELECT body FROM template WHERE template_key = 'Q_DELETE'")->fetchColumn());
    eq(1, (int)$p->query("SELECT COUNT(*) FROM template WHERE template_key = 'S1F'")->fetchColumn());
    // A database where an earlier 0020 made person.phone_hmac: 0024 drops it (and a re-run is a no-op).
    $p->exec('ALTER TABLE person ADD COLUMN phone_hmac BINARY(32) NULL AFTER phone_enc');
    $p->exec("DELETE FROM schema_migration WHERE version = '0024_drop_person_phone_hmac'");
    [$rc, $out] = $migrate(Harness::$facts['mig_cfg']);
    eq(0, $rc, $out);
    ok(str_contains($out, 'applied 0024_drop_person_phone_hmac'), $out);
    eq(null, $col($p, 'person', 'phone_hmac'), 'dropped');
});
