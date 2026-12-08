<?php
declare(strict_types=1);

use KD\Core\Actor;
use KD\Core\Audit;
use KD\Core\Config;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Json;
use KDTest\Harness;

/**
 * The audit allow-list (security hardening B1, V11; CONTRACT M31): only allow-listed keys stay readable in the chain,
 * at every depth; everything else, and the request context (reason, ip, user agent), is encrypted in audit_value and
 * chained through value hashes (kd-audit-v3). Older v2 rows still verify. Synthetic values only.
 * test_99 runs every audited action of the whole suite through the same checks.
 */

/** Everything an audit row stores in the clear, as one string. */
function al_row_bytes(int $seq): string
{
    $r = Db::one('SELECT * FROM audit WHERE seq = :s', ['s' => $seq]);
    return implode("\n", array_map(static fn($v) => (string)$v, $r ?? []));
}

/** The audit_unclassified log lines written since $since (by key). @return list<array<string,mixed>> */
function al_unclassified(): array
{
    $out = [];
    foreach (glob(Config::storageDir() . '/logs/app-*.log') ?: [] as $f) {
        foreach (file($f, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $j = json_decode($line, true);
            if (is_array($j) && ($j['event'] ?? '') === 'audit_unclassified') {
                $out[] = $j;
            }
        }
    }
    return $out;
}

test('audit allow-list: only allow-listed keys stay readable, at every depth; unknown keys, free text under code keys and odd key names are encrypted', static function (): void {
    $before = ['stage' => 'tocall', 'patterns' => [['weekday' => 1, 'start' => '09:00', 'end' => '17:00']]];
    $after = [
        'stage' => 'callback',
        'patterns' => [['weekday' => 1, 'start' => '09:00', 'end' => '17:00', 'nickname' => 'Morag Leakwell']],
        'counts' => ['new' => 2, 'texts' => 1],
        'forms' => ['Morag Leakwell form' => 'live'],
        'mystery' => 'Kirsty Notonlist',
        'cancel_reason' => 'stop_on',
        'reason' => 'Ailsa said her husband Doug rang',
        'Doug Keyname' => 'x',
        'postcode_key' => 'KY12XQ',
        'dentally_error' => 'Dentally 422: Morag Leakwell (patient #51299)',
    ];
    $seq = Audit::record('test_unclassified', 'lead', '01TESTALLOW000000000000001', $before, $after, ['lead_id' => 999101]);
    $bytes = al_row_bytes($seq);
    foreach (['Morag', 'Leakwell', 'Kirsty', 'Notonlist', 'Ailsa', 'Doug', 'KY12XQ', '51299'] as $plain) {
        ok(!str_contains($bytes, $plain), "'$plain' is not in the audit row: $bytes");
    }
    $a = Json::decode((string)Db::val('SELECT after_json FROM audit WHERE seq = :s', ['s' => $seq]));
    eq('callback', $a['stage'], 'a safe value stays readable');
    $item = array_diff_key($a['patterns'][0], ['nickname' => 1]);
    ksort($item);
    eq(['end' => '17:00', 'start' => '09:00', 'weekday' => 1], $item, 'a safe container is checked key by key');
    ok(isset($a['patterns'][0]['nickname']['$v']), 'an unknown key inside a list item is hidden');
    eq(['new' => 2, 'texts' => 1], $a['counts'], 'a code => number map stays readable');
    ok(isset($a['forms']['$v']), 'a map with a non-code key is hidden whole');
    ok(isset($a['mystery']['$v']), 'an unknown top-level key is hidden');
    eq('stop_on', $a['cancel_reason'], 'a code under a code key stays readable');
    ok(isset($a['reason']['$v']), 'free text under a code key is hidden');
    ok(isset($a['$k1']['$v']) && !array_key_exists('Doug Keyname', $a), 'a key that is not an identifier is renamed, so the key itself is hidden too');
    ok(isset($a['postcode_key']['$v']) && isset($a['dentally_error']['$v']), 'postcode_key and dentally_error are personal (V11 a, b)');
    $vals = Db::all('SELECT field, after_enc FROM audit_value WHERE seq = :s ORDER BY field', ['s' => $seq]);
    $byField = [];
    foreach ($vals as $v) {
        $byField[$v['field']] = Json::decode(Crypto::decrypt($v['after_enc']));
    }
    eq('Morag Leakwell', $byField['patterns.0.nickname']);
    eq('Kirsty Notonlist', $byField['mystery']);
    eq(['key' => 'Doug Keyname', 'value' => 'x'], $byField['$k1']);
    eq('KY12XQ', $byField['postcode_key']);
    $r = Audit::verify();
    ok($r['ok'], 'the chain (deep) verifies: ' . json_encode($r));
    // The unknown keys are reported by path, never the odd key's own text.
    $log = array_filter(al_unclassified(), static fn($j) => ($j['action'] ?? '') === 'test_unclassified');
    $keys = array_column($log, 'key');
    foreach (['patterns.0.nickname', 'mystery', '$k'] as $k) {
        ok(in_array($k, $keys, true), "unclassified '$k' is logged: " . json_encode($keys));
    }
    ok(!str_contains(json_encode($keys), 'Doug'), 'the odd key name is not logged');
    ok(!in_array('forms', $keys, true) && !in_array('reason', $keys, true) && !in_array('postcode_key', $keys, true), 'classified keys are not reported');
});

test('audit context: reason, ip and user agent are never plain columns; they are encrypted and chained (kd-audit-v3)', static function (): void {
    $prev = Actor::current();
    Actor::set(new Actor('user', 1, null, 77, '203.0.113.9', 'Mozilla/5.0 (TestPhone; Morven Agentname)'));
    try {
        $seq = Audit::record('lock_break', 'lead', '01TESTALLOW000000000000002', null, ['lock_user_id' => 2], [
            'lead_id' => 999102, 'reason' => "Broke Amy's lock: Morven Reasonsby rang back",
        ]);
    } finally {
        Actor::set($prev);
    }
    $row = Db::one('SELECT * FROM audit WHERE seq = :s', ['s' => $seq]);
    eq([null, null, null], [$row['ip'], $row['user_agent'], $row['reason']], 'the plain columns stay empty');
    $bytes = al_row_bytes($seq);
    foreach (['203.0.113.9', 'Morven', 'Agentname', 'Reasonsby', 'TestPhone'] as $plain) {
        ok(!str_contains($bytes, $plain), "'$plain' is not in the audit row");
    }
    $ctx = Json::decode((string)$row['ctx_json']);
    ok(isset($ctx['reason']['$v'], $ctx['ip']['$v'], $ctx['user_agent']['$v']), 'ctx_json holds only value hashes: ' . $row['ctx_json']);
    eq(['reason' => "Broke Amy's lock: Morven Reasonsby rang back", 'ip' => '203.0.113.9', 'user_agent' => 'Mozilla/5.0 (TestPhone; Morven Agentname)'],
        Audit::context([$seq])[$seq], 'the owner can read them back (viewer, tests)');
    ok(Audit::verify()['ok'], 'verifies');
    // The reason is part of the chain: change ctx_json and the row breaks.
    $pdo = Db::pdo();
    $guarded = (int)Db::val("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'audit_no_update'") > 0;
    if ($guarded) {
        $pdo->exec('DROP TRIGGER audit_no_update');
    }
    Db::exec('UPDATE audit SET ctx_json = :c WHERE seq = :s', ['c' => '{}', 's' => $seq]);
    $r = Audit::verify();
    ok(!$r['ok'] && $r['broken_at'] === $seq, 'a removed context is caught: ' . json_encode($r));
    Db::exec('UPDATE audit SET ctx_json = :c WHERE seq = :s', ['c' => $row['ctx_json'], 's' => $seq]);
    // Putting the values back into the plain columns (a v2 look-alike) is caught too.
    Db::exec('UPDATE audit SET ctx_json = NULL, ip = :i WHERE seq = :s', ['i' => '203.0.113.9', 's' => $seq]);
    ok(!Audit::verify()['ok'], 'a v2 look-alike is caught');
    Db::exec('UPDATE audit SET ctx_json = :c, ip = NULL WHERE seq = :s', ['c' => $row['ctx_json'], 's' => $seq]);
    if ($guarded) {
        $pdo->exec("CREATE TRIGGER audit_no_update BEFORE UPDATE ON audit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit is append-only'");
    }
    ok(Audit::verify()['ok'], 'restored');
    // An edited encrypted reason is caught by the deep check.
    $v = Db::one("SELECT after_enc FROM audit_value WHERE seq = :s AND field = '@reason'", ['s' => $seq]);
    Db::exec("UPDATE audit_value SET after_enc = :e WHERE seq = :s AND field = '@reason'", ['e' => Crypto::encrypt('"nothing happened"'), 's' => $seq]);
    ok(!Audit::verify(true)['ok'], 'an edited reason is caught');
    Db::exec("UPDATE audit_value SET after_enc = :e WHERE seq = :s AND field = '@reason'", ['e' => $v['after_enc'], 's' => $seq]);
    // Erasure of the lead removes its reason (the staff member's ip and browser are not the patient's): the chain still verifies.
    Audit::eraseValues(999102);
    eq(['@ip', '@user_agent'], array_column(Db::all('SELECT field FROM audit_value WHERE seq = :s ORDER BY field', ['s' => $seq]), 'field'));
    eq(null, Audit::reasonOf($seq), 'the reason is gone');
    ok(Audit::verify(true)['ok'], 'the chain verifies after erasure');
});

test('audit: rows written before migration 0012 (kd-audit-v2, plain context columns) still verify in the same chain as v3 rows', static function (): void {
    Db::tx(static function (): void {
        $head = Db::one('SELECT seq, hash FROM audit_head WHERE id = 1 FOR UPDATE');
        $row = [
            'seq' => (int)$head['seq'] + 1, 'at' => KD\Core\Clock::db(), 'actor_type' => 'system', 'actor_id' => null, 'session_id' => null,
            'ip' => '192.0.2.1', 'user_agent' => 'legacy', 'action' => 'legacy_row', 'entity' => null, 'entity_id' => null,
            'before_json' => null, 'after_json' => Json::canonical(['n' => 1]), 'reason' => 'written by the old code', 'prev_hash' => (string)$head['hash'],
        ];
        $row['hash'] = Audit::hashRow($row);
        Db::insert('audit', $row);
        Db::exec('UPDATE audit_head SET seq = :s, hash = :h WHERE id = 1', ['s' => $row['seq'], 'h' => $row['hash']]);
    });
    $seq = Audit::record('note_add', 'lead', '01TESTALLOW000000000000003', null, ['n' => 2], ['lead_id' => 999103]);
    ok(Audit::verify(true)['ok'], 'mixed chain verifies');
    eq('written by the old code', Audit::reasonOf($seq - 1), 'a v2 row answers from its plain column');
    ok(Db::val('SELECT ctx_json FROM audit WHERE seq = :s', ['s' => $seq]) !== null, 'new rows are v3');
});

test('audit allow-list: every literal key passed to Audit::record in the code is classified (personal, safe, code or map)', static function (): void {
    $opts = ['reason', 'lead_id', 'person_id', 'personal', 'actor'];
    $missing = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(Harness::$apiDir . '/app/src', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $f) {
        if (!str_ends_with((string)$f, '.php') || str_ends_with((string)$f, 'Core/Audit.php')) {
            continue;
        }
        $src = (string)file_get_contents((string)$f);
        $off = 0;
        while (($p = strpos($src, 'Audit::record(', $off)) !== false) {
            // The call's text, up to its matching ")".
            $depth = 0;
            $end = $p + strlen('Audit::record');
            for ($i = $end, $n = strlen($src); $i < $n; $i++) {
                $ch = $src[$i];
                if ($ch === '(') {
                    $depth++;
                } elseif ($ch === ')' && --$depth === 0) {
                    break;
                }
            }
            // match (…) { 'a' => 'action_a', … } picks the action name: its arms are not data keys.
            $call = (string)preg_replace('/match\s*\([^)]*\)\s*\{[^}]*\}/s', '', substr($src, $p, $i - $p));
            $off = $i;
            preg_match_all("/'([a-z_][a-z0-9_]*)'\\s*=>/", $call, $m);
            foreach ($m[1] as $k) {
                if (!in_array($k, $opts, true) && Audit::classify($k) === 'unknown') {
                    $missing[] = basename((string)$f) . ": $k";
                }
            }
        }
    }
    eq([], array_values(array_unique($missing)), 'unclassified keys in Audit::record calls');
});

test('audit, the update window (new code, migration 0012 not run yet): writes keep working in the v2 layout and the chain still verifies', static function (): void {
    $prop = new ReflectionProperty(KD\Core\Schema::class, 'auditCtx');
    $prop->setValue(null, false);
    try {
        $seq = Audit::record('note_add', 'lead', '01TESTALLOW000000000000004', null, ['n' => 3], ['lead_id' => 999104, 'reason' => 'window']);
    } finally {
        KD\Core\Schema::reset();
    }
    $row = Db::one('SELECT ctx_json, reason FROM audit WHERE seq = :s', ['s' => $seq]);
    eq([null, 'window'], [$row['ctx_json'], $row['reason']], 'the old layout for that minute');
    ok(Audit::verify(true)['ok'], 'verifies');
    $next = Audit::record('note_add', 'lead', '01TESTALLOW000000000000005', null, ['n' => 4], ['lead_id' => 999104]);
    ok(Db::val('SELECT ctx_json FROM audit WHERE seq = :s', ['s' => $next]) !== null, 'back to v3 once the schema has it');
});
