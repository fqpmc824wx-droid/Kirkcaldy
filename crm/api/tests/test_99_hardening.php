<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/DomainKit.php';

use KD\Controllers\AdminController;
use KD\Core\Audit;
use KD\Core\Config;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Json;
use KD\Cron\Jobs;
use KD\Domain\Leads;
use KD\Domain\Views;
use KD\Install\Installer;
use KDTest\Client;
use KDTest\Harness;
use KDTest\Kit;

/**
 * Security hardening before go-live, stage 1 (docs/SECURITY-HARDENING-PLAN-2026-11-17.md B1 and B9; CONTRACT M31).
 * Runs LAST, after test_96 has moved the clock on (nothing here moves it back): the last three tests look at every
 * audit row the whole suite wrote. Synthetic data only.
 */

test('V14: what Dentally said is stored encrypted, never in the plain column; Claude and the person page still read it', static function (): void {
    $lead = Kit::lead(['name' => 'Morag Dentallyerr']);
    $p = Db::one("SELECT * FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$lead['id']]);
    $r = Kit::claude('POST', '/api/v1/persons/' . $p['public_id'] . '/dentally', ['status' => 'error', 'error' => 'Dentally said Morag Dentallyerr is a possible duplicate']);
    status(200, $r);
    $row = Db::one('SELECT public_id, dentally_error, dentally_error_enc FROM person WHERE id = :id', ['id' => (int)$p['id']]);
    eq(null, $row['dentally_error'], 'the plain column stays empty');
    eq('Dentally said Morag Dentallyerr is a possible duplicate', Crypto::openRow('person', 'dentally_error_enc', $row), 'bound to this person (integration review)');
    eq('Dentally said Morag Dentallyerr is a possible duplicate', $r->json()['person']['dentally_error'], 'the reply carries it');
    Kit::dentallyJob($lead);
    $read = Kit::claude('GET', '/api/v1/leads/' . $lead['public_id'])->json();
    eq('Dentally said Morag Dentallyerr is a possible duplicate', $read['persons'][0]['dentally_error'] ?? null, 'Claude reads it back');
    $view = Views::person(KD\Domain\Household::hydrate(Db::one('SELECT * FROM person WHERE id = :id', ['id' => (int)$p['id']])), Kit::fresh($lead));
    eq('Dentally said Morag Dentallyerr is a possible duplicate', $view['dentally']['error'], 'the person page shows it');
    $a = Db::one("SELECT * FROM audit WHERE action = 'dentally_status' AND entity_id = :e ORDER BY seq DESC LIMIT 1", ['e' => $p['public_id']]);
    ok(!str_contains((string)$a['after_json'], 'Dentallyerr'), 'not in the audit chain (V11 a)');
    // Back in Dentally: the error is cleared.
    status(200, Kit::claude('POST', '/api/v1/persons/' . $p['public_id'] . '/dentally', ['status' => 'in_dentally', 'patient_id' => '61990']));
    eq([null, null], array_values(Db::one('SELECT dentally_error, dentally_error_enc FROM person WHERE id = :id', ['id' => (int)$p['id']])));
});

test('V14: Claude\'s run errors are stored encrypted; reception sees only how many, the owner and Claude see them', static function (): void {
    $c = new Client();
    $c->sendOrigin = false;
    $h = ['Authorization' => 'Bearer ' . Harness::$facts['claude_token']];
    $start = $c->post('/api/v1/runs', ['started_at' => Harness::nowIso()], $h + ['Idempotency-Key' => 'hard-run-start-1']);
    status(200, $start);
    $id = $start->json()['run_id'];
    $fin = $c->post("/api/v1/runs/$id/finish", ['counts' => ['new' => 1], 'errors' => ['Row 12: Morag Runerror has no phone'], 'next_expected_at' => Harness::nowIso()],
        $h + ['Idempotency-Key' => 'hard-run-finish-1']);
    status(200, $fin);
    eq(['Row 12: Morag Runerror has no phone'], $fin->json()['run']['errors'], 'Claude gets its own errors back');
    eq(1, $fin->json()['run']['error_count']);
    $row = Db::one('SELECT * FROM claude_run WHERE public_id = :p', ['p' => $id]);
    eq(null, $row['errors_json'], 'no plain errors');
    eq(1, (int)$row['error_count']);
    eq(['Row 12: Morag Runerror has no phone'], Json::decode(Crypto::decrypt($row['errors_enc'])));
    eq([], AdminController::runView($row)['errors'], 'everyone else: no error text');
    eq(1, AdminController::runView($row)['error_count'], '… only the count');
    eq(['Row 12: Morag Runerror has no phone'], AdminController::runView($row, true)['errors'], 'the owner');
    $amy = Kit::staff('amy')->get('/api/claude/status');
    status(200, $amy);
    eq([[], 1], [$amy->json()['last_run']['errors'], $amy->json()['last_run']['error_count']], 'reception: the count, never the words');
    ok(!str_contains($amy->body, 'Runerror'), 'not anywhere in reception\'s reply');
});

test('V14: a failed outbox item never keeps Claude\'s error text on the outbox row', static function (): void {
    eq(0, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE result_json IS NOT NULL AND JSON_EXTRACT(result_json, '$.error') IS NOT NULL"), 'outbox rows with an error text');
    ok((int)Db::val("SELECT COUNT(*) FROM audit WHERE action = 'outbox_fail'") > 0, 'the suite did fail some items');
});

test('V17: a stored value that will not decrypt shows "(unreadable)" and raises one owner flag; the page still answers', static function (): void {
    $lead = Kit::lead(['name' => 'Morag Garbled']);
    $lead = Kit::set($lead, ['background_notes_enc' => random_bytes(60)]);
    $d = Views::leadDetail($lead, Kit::amyId());
    eq(Views::UNREADABLE, $d['lead']['background_notes'] ?? $d['background_notes'] ?? null);
    Views::leadDetail($lead, Kit::amyId());
    eq(1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'unreadable' AND lead_id = :l AND resolved_at IS NULL", ['l' => (int)$lead['id']]), 'one flag, however often it is opened');
    $f = Db::one("SELECT * FROM flag WHERE kind = 'unreadable' AND lead_id = :l", ['l' => (int)$lead['id']]);
    eq('owner', $f['assignee']);
    ok(str_contains((string)Crypto::decrypt($f['text_enc']), "background notes can't be read"), 'it says which value');
    $phone = Kit::set($lead, ['phone_enc' => random_bytes(60), 'background_notes_enc' => null]);
    $row = Views::leadRows([$phone], Kit::amyId())[0];
    ok(!isset($row['phone_e164']) || $row['phone_e164'] === null, 'an unreadable phone is left out of the list row, not a 500');
    Kit::set($lead, ['phone_enc' => Crypto::field('+447700900999')]);
    Db::exec("UPDATE flag SET resolved_at = :t, resolved_by = 'system' WHERE kind = 'unreadable' AND lead_id = :l", ['t' => KD\Core\Clock::db(), 'l' => (int)$lead['id']]);
});

test('V25: a staff password sign-in gets a browser-session cookie (no Max-Age, no Expires); the owner\'s full sign-in lasts 30 days; HttpOnly, SameSite=Strict', static function (): void {
    $c = new Client();
    $r = $c->post('/api/auth/login', ['email' => Harness::$facts['reception']['email'], 'password' => Harness::$facts['reception']['password']]);
    status(200, $r);
    $cookie = implode(' | ', $r->headers['set-cookie'] ?? []);
    ok($cookie !== '' && !preg_match('/max-age|expires/i', $cookie), 'no lifetime on the cookie: ' . preg_replace('/=[^;]{20,}/', '=…', $cookie));
    ok(str_contains($cookie, 'HttpOnly') && str_contains($cookie, 'SameSite=Strict'), $cookie);
    $o = new Client();
    $r = $o->post('/api/auth/login', ['email' => Harness::$facts['owner']['email'], 'password' => Harness::$facts['owner']['password']]);
    status(200, $r);
    eq('mfa_pending', $r->json()['state']);
    $o->csrf = $r->json()['csrf'] ?? null;
    ok(!preg_match('/max-age|expires/i', implode(' ', $r->headers['set-cookie'] ?? [])), 'the code step cookie has no lifetime either');
    Harness::advance('+31 seconds');
    $t = $o->post('/api/auth/totp', ['code' => Harness::totp(Harness::$facts['owner']['totp'])]);
    status(200, $t);
    $full = implode(' ', $t->headers['set-cookie'] ?? []);
    ok(preg_match('/max-age=(\d+)/i', $full, $m) === 1 && (int)$m[1] === 30 * 86400, 'the owner\'s full sign-in survives closing the browser for 30 days: ' . $full);
    ok(str_contains($full, 'HttpOnly') && str_contains($full, 'SameSite=Strict'), $full);
    Kit::sync();
});

test('V43, V19: the installer is locked by a file next to secret.php, fails closed on a database error, and refuses a production install without Argon2id', static function (): void {
    $lock = Harness::$configDir . '/' . Installer::LOCK_FILE;
    ok(is_file($lock), 'the install wrote its lock file');
    eq('0600', substr(sprintf('%o', fileperms($lock)), -4));
    $r = (new Client())->get('/install/', ['Accept' => 'text/html']);
    eq(403, $r->status);
    ok(str_contains($r->body, 'Already installed'));
    // Without the file, a database that can't be read still counts as installed.
    rename($lock, $lock . '.away');
    try {
        $d = Harness::db();
        Db::use(new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $d['host'], $d['port']), $d['user'], $d['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        ok(Installer::isLocked(), 'no database selected: locked (fails closed)');
        Db::use(null);
        ok(Installer::isLocked(), 'installed_at in the database: locked');
    } finally {
        rename($lock . '.away', $lock);
        Db::use(null);
    }
    ok(Installer::setupBlockers('production', false) !== [], 'production without Argon2id: refused');
    eq([], Installer::setupBlockers('production', true));
    eq([], Installer::setupBlockers('test', false), 'dev/test only warn');
});

test('V46: KD_CONFIG_DIR, KD_STORAGE_DIR, KD_APP_DIR and KD_INSTALL_ENV are honoured only from the command line or php -S, never over a production install', static function (): void {
    ok(Config::overridesAllowedFor('cli', false, null), 'tests and cron on a dev machine');
    ok(Config::overridesAllowedFor('cli-server', true, ['env' => 'test']), 'php -S over a test install');
    foreach (['litespeed', 'apache2handler', 'fpm-fcgi', 'cgi-fcgi'] as $sapi) {
        ok(!Config::overridesAllowedFor($sapi, false, null), "never under $sapi");
    }
    ok(!Config::overridesAllowedFor('cli', true, ['env' => 'production']), 'never over a production secret.php');
    ok(!Config::overridesAllowedFor('cli', true, ['keys' => []]), 'a secret.php without env counts as production');
    ok(!Config::overridesAllowedFor('cli', true, false), 'an unreadable secret.php counts as production');
    foreach (['api', 'd', 'install'] as $fc) {
        $src = (string)file_get_contents(Harness::$apiDir . "/public_html/$fc/index.php");
        ok(str_contains($src, "PHP_SAPI === 'cli-server' ? getenv('KD_APP_DIR') : false"), "$fc/index.php honours KD_APP_DIR only under php -S");
    }
    ok(str_contains((string)file_get_contents(Harness::$apiDir . '/app/src/Install/Installer.php'), "PHP_SAPI === 'cli-server' || PHP_SAPI === 'cli' ? getenv('KD_INSTALL_ENV') : false"));
});

test('V18, V20, V24: logs older than 60 days are deleted; PHP errors go to storage/logs; no error_log file is served; no X-Forwarded-Proto bypass', static function (): void {
    $dir = Config::storageDir() . '/logs';
    $old = "$dir/app-2020-01-01.log";
    $php = "$dir/php-error.log";
    $today = "$dir/app-" . gmdate('Y-m-d') . '.log';
    $other = "$dir/keep-me.txt";
    file_put_contents($old, "old\n");
    file_put_contents($php, "old php error\n");
    touch($php, time() - 61 * 86400);
    file_put_contents($other, "not a log\n");
    touch($other, time() - 400 * 86400);
    @file_put_contents($today, '', FILE_APPEND);
    $n = Jobs::purgeLogs();
    ok($n >= 2, "deleted $n");
    ok(!is_file($old) && !is_file($php), 'the 2020 log and the 61-day-old php-error.log are gone');
    ok(is_file($today) && is_file($other), "today's log and files that are not logs stay");
    @unlink($other);
    // php-error.log is appended to for ever (its time is always recent): it is renamed by date every day, then ages
    // out by name like the app logs; a second run the same day adds to that day's file.
    $rot = "$dir/php-error-" . gmdate('Y-m-d') . '.log';
    $oldRot = "$dir/php-error-2020-01-01.log";
    @unlink($rot);
    file_put_contents($php, "PHP Warning: one\n");
    file_put_contents($oldRot, "PHP Warning: long ago\n");
    Jobs::purgeLogs();
    ok(!is_file($php) && is_file($rot) && str_contains((string)file_get_contents($rot), 'one'), 'php-error.log renamed to today\'s php-error-<date>.log');
    ok(!is_file($oldRot), 'a php-error-<date>.log older than 60 days is deleted');
    file_put_contents($php, "PHP Warning: two\n");
    Jobs::purgeLogs();
    $txt = (string)file_get_contents($rot);
    ok(!is_file($php) && str_contains($txt, 'one') && str_contains($txt, 'two'), 'a second run the same day adds to it');
    @unlink($rot);
    $ini = (string)file_get_contents(Harness::$apiDir . '/public_html/.user.ini');
    ok((bool)preg_match('/^error_log = \S+\/storage\/logs\/php-error\.log$/m', $ini), '.user.ini: error_log in storage/logs');
    ok(str_contains($ini, 'zend.exception_ignore_args = On'), '.user.ini: no argument values in stack traces');
    $ht = (string)file_get_contents(Harness::$apiDir . '/public_html/.htaccess');
    ok((bool)preg_match('/<Files "error_log">\s*<IfModule mod_authz_core.c>\s*Require all denied/', $ht), '.htaccess: error_log denied');
    ok(!preg_match('/^\s*RewriteCond %\{HTTP:X-Forwarded-Proto\}/m', $ht), '.htaccess: no X-Forwarded-Proto exception (V24)');
    $boot = (string)file_get_contents(Harness::$apiDir . '/app/bootstrap.php');
    ok(str_contains($boot, "ini_set('error_log', KD\\Core\\Config::storageDir() . '/logs/php-error.log')"), 'bootstrap sets the same file at run time');
});

// ------------------------------------------------------------ the whole suite's audit rows (B1 tests)

test('B1, the whole suite: no audited action passed a key that is on neither list, at any depth', static function (): void {
    $bad = [];
    foreach (glob(Config::storageDir() . '/logs/app-*.log') ?: [] as $f) {
        foreach (file($f, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $j = json_decode($line, true);
            if (is_array($j) && ($j['event'] ?? '') === 'audit_unclassified' && !str_starts_with((string)($j['action'] ?? ''), 'test_')) {
                $bad[] = $j['action'] . ': ' . $j['key'];
            }
        }
    }
    eq([], array_values(array_unique($bad)), 'unclassified audit keys');
    ok((int)Db::val('SELECT COUNT(DISTINCT action) FROM audit') >= 60, 'the suite audited most actions: ' . Db::val('SELECT COUNT(DISTINCT action) FROM audit'));
});

test('B1, the whole suite: no plain personal value is anywhere in an audit row (names, phones, emails, postcodes, ip, user agent, reasons)', static function (): void {
    // test_51 writes two v2 rows on purpose (a legacy row, and one in the update window).
    $v2 = "(action = 'legacy_row' OR entity_id = '01TESTALLOW000000000000004')";
    eq(0, (int)Db::val("SELECT COUNT(*) FROM audit WHERE ctx_json IS NULL AND NOT $v2"), 'every row is kd-audit-v3');
    eq(0, (int)Db::val("SELECT COUNT(*) FROM audit WHERE NOT $v2 AND (ip IS NOT NULL OR user_agent IS NOT NULL OR reason IS NOT NULL)"), 'no plain context columns');
    $quoted = []; // whole JSON strings: names
    $sub = ['127.0.0.1', 'Mozilla/', 'curl/']; // anywhere: phones, emails, postcodes, the test client's ip and user agents
    foreach (\KD\Domain\Names::leads(Db::all('SELECT * FROM `lead`')) as $l) {
        foreach (['name' => $l['name'], 'first_name' => $l['first_name'], 'alt_contact_name' => KD\Domain\FreeText::get($l, 'alt_contact_name')] as $v) {
            if (is_string($v) && mb_strlen($v) >= 3) {
                $quoted[] = $v;
            }
        }
        foreach ([$l['postcode'], $l['postcode_key']] as $v) {
            if (is_string($v) && strlen($v) >= 5) {
                $sub[] = $v;
            }
        }
        try {
            foreach ([Leads::phone($l), Leads::altPhone($l), Leads::email($l)] as $v) {
                if (is_string($v) && $v !== '') {
                    $sub[] = $v;
                    if (str_starts_with($v, '+44')) {
                        $sub[] = '0' . substr($v, 3);
                    }
                }
            }
        } catch (KD\Core\CryptoError) {
            // the deliberately garbled test lead (V17)
        }
    }
    foreach (Db::all('SELECT * FROM person') as $p) {
        try {
            $p = \KD\Domain\Names::person($p); // names are encrypted (M40): the needles are the decrypted ones
        } catch (\Throwable) {
            continue;
        }
        foreach ([$p['first_name'], $p['last_name']] as $v) {
            if (is_string($v) && mb_strlen($v) >= 3) {
                $quoted[] = $v;
            }
        }
        if (is_string($p['postcode']) && strlen($p['postcode']) >= 5) {
            $sub[] = $p['postcode'];
        }
    }
    foreach (Db::all('SELECT name, email FROM `user`') as $u) {
        $quoted[] = $u['name'];
        $sub[] = $u['email'];
    }
    // Free text the suite typed: reasons, notes, Dentally and Claude errors.
    array_push($sub, 'Tapped by mistake', "Broke Amy's lock", 'possible duplicate in Dentally', 'Dentally 422', 'SMTP 451', 'synthetic note', 'Runerror', 'Dentallyerr');
    $quoted = array_values(array_unique($quoted));
    $sub = array_values(array_unique($sub));
    $hits = [];
    $last = 0;
    while (true) {
        $rows = Db::all("SELECT * FROM audit WHERE seq > :s AND NOT $v2 ORDER BY seq LIMIT 500", ['s' => $last]);
        if ($rows === []) {
            break;
        }
        foreach ($rows as $r) {
            $last = (int)$r['seq'];
            $bytes = implode("\n", array_map(static fn($v) => (string)$v, $r));
            foreach ($quoted as $q) {
                if (str_contains($bytes, Json::encode($q))) {
                    $hits[] = "seq {$r['seq']} {$r['action']}: name $q";
                }
            }
            foreach ($sub as $s) {
                if (str_contains($bytes, $s)) {
                    $hits[] = "seq {$r['seq']} {$r['action']}: $s";
                }
            }
        }
    }
    eq([], array_slice($hits, 0, 20), count($hits) . ' plain values in audit rows (first 20)');
    ok(count($quoted) > 20 && count($sub) > 20, 'the scan had values to look for: ' . count($quoted) . ' names, ' . count($sub) . ' others');
});

test('B1, the whole suite: the chain verifies (deep), and still verifies after a lead\'s values are erased', static function (): void {
    $r = Audit::verify(true);
    ok($r['ok'], json_encode($r));
    $leadId = (int)Db::val('SELECT lead_id FROM audit_value WHERE lead_id IS NOT NULL GROUP BY lead_id ORDER BY COUNT(*) DESC LIMIT 1');
    ok($leadId > 0, 'a lead with audit values');
    ok(Audit::eraseValues($leadId) > 0, 'erased');
    $r = Audit::verify(true);
    ok($r['ok'], 'after erasure: ' . json_encode($r));
});

test('B2/B3, the whole suite: no plain note column or value is left, every stored note decrypts and none is in an audit row; no phone_gram', static function (): void {
    eq(0, KD\Cron\Backfill::remaining(), 'nothing left for cron.php backfill');
    eq(0, (int)Db::val("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'phone_gram'"));
    $notes = [];
    foreach (KD\Domain\FreeText::COLUMNS as $table => $fields) {
        ok(!KD\Core\Schema::hasColumn($table, $fields[0]), "$table.{$fields[0]} is dropped");
        foreach (Db::all('SELECT public_id, ' . implode(', ', array_map(static fn($f) => "{$f}_enc", $fields)) . " FROM `$table`") as $row) {
            foreach ($row as $col => $blob) {
                if ($blob === null || $col === 'public_id') {
                    continue;
                }
                try {
                    $v = Crypto::isBound($table, (string)$col) ? Crypto::openRow($table, (string)$col, $row) : Crypto::decrypt($blob);
                } catch (KD\Core\CryptoError) {
                    continue; // test_40/test_97 store unreadable values on purpose
                }
                // A flag resolved without a note keeps the action code (e.g. keep_dentally): a code, not a note.
                if ($v !== null && mb_strlen($v) >= 6 && $v !== Views::UNREADABLE && !preg_match('/^[a-z_]+$/', $v)) {
                    $notes[$v] = $col;
                }
            }
        }
    }
    ok(count($notes) >= 8, 'notes written across the suite: ' . count($notes));
    $hits = [];
    foreach (Db::all('SELECT seq, action, before_json, after_json, ctx_json FROM audit') as $r) {
        $bytes = $r['before_json'] . "\n" . $r['after_json'] . "\n" . $r['ctx_json'];
        foreach ($notes as $v => $col) {
            if (str_contains($bytes, Json::encode($v))) {
                $hits[] = "seq {$r['seq']} {$r['action']}: $col";
            }
        }
    }
    eq([], array_slice($hits, 0, 20), 'notes in plain in the audit chain');
});

test('B7, the whole suite: every audit value of a flag about someone is tied to their lead and person, so erasing them removes it; no lead keeps a "Meta lead id" that is not one (except a fixture written straight to the table)', static function (): void {
    $loose = Db::all(
        "SELECT a.action, f.kind, COUNT(*) AS n FROM audit_value v JOIN audit a ON a.seq = v.seq JOIN flag f ON f.public_id = a.entity_id
          WHERE a.entity = 'flag' AND v.field NOT LIKE '@%'
            AND ((f.lead_id IS NOT NULL AND (v.lead_id IS NULL OR v.lead_id <> f.lead_id)) OR (f.person_id IS NOT NULL AND (v.person_id IS NULL OR v.person_id <> f.person_id)))
          GROUP BY a.action, f.kind"
    );
    eq([], $loose, 'flag audit values not tied to the flag\'s lead and person');
    ok((int)Db::val("SELECT COUNT(*) FROM audit_value v JOIN audit a ON a.seq = v.seq WHERE a.action IN ('flag_raise', 'flag_resolve') AND v.lead_id IS NOT NULL") > 10, 'and there are plenty that are');
    $bad = array_column(Db::all('SELECT meta_lead_id FROM `lead` WHERE meta_lead_id IS NOT NULL'), 'meta_lead_id');
    eq(['m-not-a-meta-id'], array_values(array_filter($bad, static fn($m) => !KD\Domain\Signups::isMetaLeadId((string)$m))), 'only test_95\'s direct fixture');
});
