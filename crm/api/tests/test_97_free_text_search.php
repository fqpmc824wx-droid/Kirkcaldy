<?php
declare(strict_types=1);

/**
 * Security hardening stage 2 (docs/SECURITY-HARDENING-PLAN-2026-11-17.md; CONTRACT M32–M34):
 *   B2  the short notes staff type are stored only encrypted (*_enc); `cron.php backfill`; 0014 drops the plain
 *       columns only once none holds a value
 *   B3  no phone_gram (see also test_40)
 *   B4  search text never in an address: POST /api/search and POST /api/people with a JSON body
 */

require_once __DIR__ . '/lib/DomainKit.php';

use KD\Core\Crypto;
use KD\Core\Db;
use KD\Domain\FreeText;
use KD\Domain\Flags;
use KD\Domain\Leads;
use KD\Domain\Stops;
use KDTest\Kit;
use KDTest\Harness;

/** Every text column in the schema, classified. A new one must be added here, encrypted or with a reason. */
const B2_PLAIN_TEXT_ALLOWED = [
    // ids, codes, hashes, enums-as-text, actor tags ("12", "claude"), keys and labels the team sets (no patient data)
    'codes' => [
        'activity.public_id', 'activity.outcome', 'activity.template_key', 'activity.external_ref', 'ad_metric.ad_id', 'ad_metric.ad_name',
        'api_call_log.method', 'api_call_log.path', 'api_token.public_id', 'api_token.name', 'api_token.token_hash', 'api_token.token_hint',
        'api_token.created_by', 'audit.actor_id', 'audit.action', 'audit.entity', 'audit.entity_id', 'audit.prev_hash', 'audit.hash',
        'audit_head.hash', 'audit_value.field', 'audit_value.value_hash', 'blocked_term.term', 'change_log.entity_id', 'change_log.op',
        'claude_run.public_id', 'dial.public_id', 'flag.public_id', 'flag.created_by', 'flag.dedupe_key', 'flag.resolved_by', 'flag.open_key',
        'handset_pairing.code_hash', 'idempotency.idem_key', 'idempotency.method', 'idempotency.path', 'idempotency.request_hash',
        'invite_link.token_hash', 'lead.public_id', 'lead.ad_id', 'lead.ad_name', 'lead.meta_lead_id', 'lead.import_ref', 'lead.created_by',
        'lead.consent_text_version', 'lead.last_contact_by', 'lead.stop_by', 'lead.lock_token', 'lead.updated_by', 'lead.told_us_by', 'lead.hold_by', 'activity.answered_by', 'lead_key.key_value',
        'lead_tag.tag_key', 'lead_tag.created_by', 'link_token.token_hash', 'link_token.sent_via', 'meta_asset.public_id', 'meta_asset.app_key',
        'meta_asset.external_id', 'meta_asset.name', 'meta_asset.status_detail', 'meta_asset.subscribed_fields', 'meta_asset.updated_by',
        'meta_capi_event.event_id', 'meta_capi_event.meta_lead_id', 'meta_capi_event.cancel_reason', 'meta_capi_event.last_error',
        'meta_event.app_key', 'meta_event.field', 'meta_event.dedupe_key', 'meta_event.entry_id', 'meta_event.error_code', 'meta_job.job_key',
        'meta_job.last_result', 'meta_lead_intake.leadgen_id', 'meta_lead_intake.form_id', 'meta_lead_intake.page_id', 'meta_lead_intake.ad_id',
        'meta_lead_intake.adgroup_id', 'meta_lead_intake.mapped_fields', 'meta_lead_intake.last_error', 'meta_secret.secret_key',
        'meta_secret.hint', 'meta_secret.check_detail', 'meta_secret.scopes', 'meta_secret.set_by', 'offline_cost.source', 'offline_cost.note',
        'outbox.public_id', 'outbox.template_key', 'outbox.idempotency_key', 'outbox.created_by', 'outbox.override_by', 'outbox.cancel_reason',
        'person.public_id', 'person.dentally_patient_id', 'person.booking_appointment_ref', 'person.updated_by', 'rate_limit.rl_key',
        'role.role_key', 'role.label', 'role_permission.role_key', 'role_permission.permission', 'rule.rule_key', 'rule.name', 'rule.updated_by',
        'rule_fire.rule_key', 'schema_migration.version', 'schema_migration.status', 'schema_migration.note', 'session.id_hash',
        'session.revoked_reason', 'session.csrf_token', 'setting.setting_key', 'setting.updated_by', 'shift_pattern.updated_by',
        'staff_message.public_id', 'staff_message.template_key', 'staff_message.answer_key', 'tag.tag_key', 'tag.label',
        'template.template_key', 'template.name', 'template.use_key', 'template.subject', 'template.body', 'template.approval_note',
        'template.updated_by', 'user.public_id', 'user.role', 'user.password_hash', 'user.updated_by',
    ],
    // structured JSON written by code (keys and codes; personal values go encrypted, e.g. audit_value)
    'json' => [
        'activity.meta_json', 'api_token.scopes', 'audit.before_json', 'audit.after_json', 'audit.ctx_json', 'change_log.fields_json',
        'claude_run.counts_json', 'flag.suggested_action_json', 'meta_asset.form_map_json', 'meta_asset.extra_json', 'outbox.payload_json',
        'outbox.result_json', 'rule.params_json', 'setting.value_json',
    ],
    // written NULL since 0012 (B1/B9); kept only so older rows still read and verify
    'legacy_null' => ['audit.ip', 'audit.user_agent', 'audit.reason', 'person.dentally_error', 'claude_run.errors_json'],
    // names and postcodes: S2, approved for the next batch (search and dedupe use them)
    // postcodes: S2's other half, approved for a later batch (search and dedupe use them). The names are encrypted
    // since 0017/0018 (M40): lead.name, first_name, name_norm and person.first_name, last_name, name_norm are gone.
    'deferred_s2' => ['lead.postcode', 'lead.postcode_key', 'person.postcode', 'person.postcode_key'],
    // staff, not patients: S4
    'staff_s4' => ['user.name', 'user.email', 'session.ip', 'session.user_agent', 'session.device_label', 'login_attempt.ip', 'api_token.last_used_ip'],
];

test('B2: every text column is either encrypted (*_enc) or on the explicit plain allow-list; the six notes are BLOB *_enc only', static function (): void {
    $cols = array_column(Db::all("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) AS c FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE IN ('varchar','char','text','tinytext','mediumtext','longtext')"), 'c');
    $allowed = array_merge(...array_values(B2_PLAIN_TEXT_ALLOWED));
    eq(count($allowed), count(array_unique($allowed)), 'each column listed once');
    sort($cols);
    eq([], array_values(array_diff($cols, $allowed)), 'text columns that are neither encrypted nor allowed (encrypt them, or add them here with a reason)');
    eq([], array_values(array_diff($allowed, $cols)), 'allow-list entries that no longer exist (remove them)');
    foreach (FreeText::COLUMNS as $table => $fields) {
        foreach ($fields as $f) {
            eq('blob', Db::val('SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c', ['t' => $table, 'c' => $f . '_enc']), "$table.{$f}_enc");
            eq(0, (int)Db::val('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c', ['t' => $table, 'c' => $f]), "$table.$f is dropped (0014)");
        }
    }
    eq('applied', Db::val("SELECT status FROM schema_migration WHERE version = '0014_drop_plain_text'"));
});

test('B2: every writer stores the notes encrypted, and the screens, Claude\'s read and undo still show them', static function (): void {
    if (Harness::$now === null) {
        Kit::at('2026-11-24T10:00:00Z'); // a filtered run
    }
    Kit::ensureStaff();
    $at = gmdate('Y-m-d\\T10:00:00\\Z', Harness::$now->getTimestamp() + 86400);
    $amy = Kit::staff('amy');
    $lead = Kit::lead(['name' => 'Test Notes Person', 'next_step_note' => 'Fixture note B2-n0', 'alt_contact_name' => 'Test Altname B2']);
    $raw = static fn() => Db::one('SELECT * FROM `lead` WHERE id = :id', ['id' => (int)$lead['id']]);
    eq('Fixture note B2-n0', Crypto::openRow('lead', 'next_step_note_enc', $raw()), 'create() encrypts');
    // Next step through the API, twice, then undo the second: the encrypted note comes back.
    $put = static fn(string $note) => $amy->req('PUT', '/api/leads/' . $lead['public_id'] . '/next-step',
        ['version' => (int)Kit::fresh($lead)['version'], 'type' => 'whatsapp', 'at' => $at, 'note' => $note]);
    status(200, $put('Ring after the school run B2-n1'));
    $second = $put('Ask about the twins B2-n2');
    status(200, $second);
    eq('Ask about the twins B2-n2', Crypto::openRow('lead', 'next_step_note_enc', $raw()));
    $detail = $amy->get('/api/leads/' . $lead['public_id'])->json();
    eq('Ask about the twins B2-n2', $detail['lead']['next_step']['note'], 'LeadDetail decrypts');
    eq('Test Altname B2', $detail['lead']['alt_contact']['name'] ?? null, 'other contact name decrypts');
    status(200, $amy->post('/api/activity/' . $second->json()['activity_id'] . '/undo'));
    eq('Ring after the school run B2-n1', $amy->get('/api/leads/' . $lead['public_id'])->json()['lead']['next_step']['note'], 'undo restores the encrypted note');
    // Not going ahead with a note, then back: the note is stored encrypted, then cleared.
    status(200, $amy->post('/api/leads/' . $lead['public_id'] . '/stage', ['stage' => 'lost', 'version' => (int)Kit::fresh($lead)['version'], 'lost_reason' => 'other', 'lost_note' => 'Moving to Perth B2-l']));
    eq('Moving to Perth B2-l', Crypto::openRow('lead', 'lost_note_enc', $raw()));
    eq('Moving to Perth B2-l', $amy->get('/api/leads/' . $lead['public_id'])->json()['lead']['lost']['note']);
    // Other contact through the API.
    status(200, $amy->req('PATCH', '/api/leads/' . $lead['public_id'], ['version' => (int)Kit::fresh($lead)['version'], 'alt_contact' => ['name' => 'Test Gran B2', 'phone' => '07700 900871']]));
    eq('Test Gran B2', Crypto::openRow('lead', 'alt_contact_name_enc', $raw()));
    Kit::dentallyJob($lead);
    $claude = Kit::claude('GET', '/api/v1/leads/' . $lead['public_id']);
    if ($claude->status === 200) {
        eq('Test Gran B2', $claude->json()['alt_contact']['name'] ?? null, 'Claude\'s read decrypts');
    }
    // Stop with a note (in-process, as the route does), and a Stop without one keeps it.
    $stopLead = Kit::lead(['name' => 'Test Stop Notes']);
    Db::tx(static fn() => Stops::set(Leads::byId((int)$stopLead['id']), ['email'], 'phone', 'Asked us to stop emails B2-s'));
    Db::tx(static fn() => Stops::set(Leads::byId((int)$stopLead['id']), ['whatsapp'], 'phone', null));
    $sr = Db::one('SELECT public_id, stop_reason_enc FROM `lead` WHERE id = :id', ['id' => (int)$stopLead['id']]);
    eq('Asked us to stop emails B2-s', Crypto::openRow('lead', 'stop_reason_enc', $sr), 'Stop note encrypted and kept');
    eq('Asked us to stop emails B2-s', $amy->get('/api/leads/' . $stopLead['public_id'])->json()['lead']['stop_detail']['reason']);
    // A flag resolved with a note.
    $f = Flags::raise('ask_hamza', ['lead_id' => (int)$lead['id'], 'text' => 'Test flag B2']);
    Flags::resolve((int)$f['id'], (string)$f['public_id'], 'Rang back, all sorted B2-f');
    $fr = Db::one('SELECT * FROM flag WHERE id = :id', ['id' => (int)$f['id']]);
    eq('Rang back, all sorted B2-f', FreeText::get($fr, 'resolution_note'));
    ok(!str_contains((string)$fr['resolution_note_enc'], 'sorted'), 'flag note encrypted');
    // Nothing readable anywhere in the lead or flag tables.
    foreach (['B2-n1', 'B2-n2', 'B2-l', 'Test Gran B2', 'B2-s', 'B2-f'] as $needle) {
        foreach (['lead', 'flag'] as $t) {
            foreach (Db::all("SELECT * FROM `$t`") as $row) {
                foreach ($row as $k => $v) {
                    ok(!is_string($v) || !str_contains($v, $needle), "$t.$k holds '$needle' in plain");
                }
            }
        }
    }
});

test('B2: a value that will not decrypt shows "(unreadable)" with one owner flag, not a 500', static function (): void {
    Kit::ensureStaff();
    $amy = Kit::staff('amy');
    $lead = Kit::lead(['name' => 'Test Broken Note', 'next_step_note' => 'Fine for now']);
    Db::exec('UPDATE `lead` SET next_step_note_enc = :x WHERE id = :id', ['x' => "\x01" . str_repeat('z', 60), 'id' => (int)$lead['id']]);
    $r = $amy->get('/api/leads/' . $lead['public_id']);
    status(200, $r);
    eq('(unreadable)', $r->json()['lead']['next_step']['note']);
    $amy->get('/api/leads/' . $lead['public_id']);
    eq(1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'unreadable' AND lead_id = :l AND resolved_at IS NULL", ['l' => (int)$lead['id']]));
});

// ---------------------------------------------------------------- B2: the update path on its own database
// An install from before 0013 (plain columns, phone_gram), then: the update window, 0013, the waiting 0014,
// cron.php backfill (twice), and 0014 once nothing is left.
$b2 = new class {
    public string $cfg = '';
    public string $key = '';

    public function pdo(): PDO
    {
        $d = Harness::db();
        return new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $d['host'], $d['port'], Harness::dbFor('b2')), $d['user'], $d['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    /** @return array{0:int,1:string} */
    public function cli(string $script, string ...$args): array
    {
        $cmd = 'KD_CONFIG_DIR=' . escapeshellarg($this->cfg) . ' KD_STORAGE_DIR=' . escapeshellarg(Harness::$storageDir) . ' '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . implode('', array_map(static fn($a) => ' ' . escapeshellarg($a), $args)) . ' 2>&1';
        exec($cmd, $out, $rc);
        return [$rc, implode("\n", $out)];
    }

    public function migrate(): array
    {
        return $this->cli(Harness::$apiDir . '/app/migrate.php');
    }

    public function backfill(): array
    {
        return $this->cli(Harness::$apiDir . '/app/cron.php', 'backfill');
    }

    /** Runs Leads::update / FreeText::get in the app against this database. */
    public function app(int $leadId, array $set = []): array
    {
        [$rc, $out] = $this->cli(Harness::$tmp . '/b2-app.php', Harness::$apiDir, (string)$leadId, json_encode($set));
        $j = json_decode($out, true);
        if ($rc !== 0 || !is_array($j)) {
            throw new RuntimeException("b2-app failed ($rc): $out");
        }
        return $j;
    }

    /** A 0x01 value, or a lead's bound 0x03 value ($col, $pub: its column and the lead's public_id; red-team R3). */
    public function decrypt(?string $blob, string $col = '', string $pub = ''): ?string
    {
        if ($blob === null) {
            return null;
        }
        if ($blob[0] === "\x03") {
            $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
            $p = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($blob, 1 + $n), "kd-field-v3\0lead\0$col\0$pub", substr($blob, 1, $n),
                hash_hmac('sha256', 'kd-v1:enc:field-v3', $this->key, true));
            return $p === false ? 'BAD' : $p;
        }
        $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        $p = sodium_crypto_secretbox_open(substr($blob, 1 + $n), substr($blob, 1, $n), $this->key);
        return $p === false ? 'BAD' : $p;
    }

    /** The re-seal marker 0016 writes for this database (Crypto::resealMarkerPath with this config). */
    public function markerPath(): string
    {
        $d = Harness::db();
        return Harness::$storageDir . '/fields-bound-' . substr(hash('sha256', $d['host'] . '|' . $d['port'] . '||' . Harness::dbFor('b2')), 0, 16) . '.json';
    }

    /** An old-style (before 0016) unbound 0x01 value. */
    public function seal01(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return "\x01" . $nonce . sodium_crypto_secretbox($plain, $nonce, $this->key);
    }

    /** A bound 0x03 value of $table.$col for row $pub (names unpadded). */
    public function open3(?string $blob, string $table, string $col, string $pub): ?string
    {
        if ($blob === null || $blob === '' || $blob[0] !== "\x03") {
            return 'BAD';
        }
        $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        $p = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($blob, 1 + $n), "kd-field-v3\0$table\0$col\0$pub", substr($blob, 1, $n), hash_hmac('sha256', 'kd-v1:enc:field-v3', $this->key, true));
        if ($p !== false && in_array($col, ['name_enc', 'first_name_enc', 'last_name_enc'], true)) {
            $p = sodium_unpad($p, 64);
        }
        return $p === false ? 'BAD' : $p;
    }

    public function has(string $t, string $c): bool
    {
        return (int)$this->pdo()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '" . Harness::dbFor('b2') . "' AND TABLE_NAME = '$t' AND COLUMN_NAME = '$c'")->fetchColumn() > 0;
    }

    public function lead(string $tag, array $plain): int
    {
        $p = $this->pdo();
        $now = gmdate('Y-m-d H:i:s');
        $cols = ['public_id' => substr('01TESTBTWO' . strtoupper(bin2hex(random_bytes(10))), 0, 26), 'signed_up_at' => $now, 'name' => "Test $tag",
            'first_name' => 'Test', 'name_norm' => 'test ' . strtolower($tag), 'stage_entered_at' => $now, 'created_at' => $now, 'updated_at' => $now] + $plain;
        $st = $p->prepare('INSERT INTO `lead` (' . implode(',', array_keys($cols)) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
        $st->execute(array_values($cols));
        return (int)$p->lastInsertId();
    }
};

test('B2 update path: an install from before 0013 keeps working in the update window (plain written, plain read)', static function () use ($b2): void {
    Harness::recreateDatabase(Harness::dbFor('b2'));
    $b2->cfg = Harness::$tmp . '/b2-config';
    @mkdir($b2->cfg, 0700, true);
    $d = Harness::db();
    $b2->key = random_bytes(32);
    file_put_contents($b2->cfg . '/secret.php', '<?php return ' . var_export([
        'env' => 'test',
        'db' => ['host' => $d['host'], 'port' => $d['port'], 'name' => Harness::dbFor('b2'), 'user' => $d['user'], 'pass' => $d['pass']],
        'keys' => ['enc' => 'base64:' . base64_encode($b2->key), 'hmac' => 'base64:' . base64_encode(random_bytes(32))],
    ], true) . ';');
    file_put_contents(Harness::$tmp . '/b2-app.php', <<<'PHP'
<?php
require $argv[1] . '/app/bootstrap.php';
KD\Core\Actor::set(KD\Core\Actor::system());
$lead = KD\Domain\Leads::byId((int)$argv[2]);
$set = json_decode($argv[3], true);
if ($set) {
    $lead = KD\Core\Db::tx(static fn() => KD\Domain\Leads::update($lead, $set, 'lead_update'));
}
$out = [];
foreach (KD\Domain\FreeText::COLUMNS['lead'] as $f) {
    $out[$f] = KD\Domain\FreeText::get($lead, $f);
}
echo json_encode($out);
PHP);
    [$rc, $out] = $b2->migrate();
    eq(0, $rc, $out);
    // Back to the layout of an install from before 0013.
    $p = $b2->pdo();
    $p->exec('ALTER TABLE `lead` DROP COLUMN alt_contact_name_enc, DROP COLUMN next_step_note_enc, DROP COLUMN callback_said_enc, DROP COLUMN stop_reason_enc, DROP COLUMN lost_note_enc,
        ADD COLUMN alt_contact_name VARCHAR(80) NULL, ADD COLUMN next_step_note VARCHAR(255) NULL, ADD COLUMN callback_said VARCHAR(140) NULL,
        ADD COLUMN stop_reason VARCHAR(255) NULL, ADD COLUMN lost_note VARCHAR(255) NULL');
    $p->exec('ALTER TABLE flag DROP COLUMN resolution_note_enc, ADD COLUMN resolution_note VARCHAR(500) NULL');
    $p->exec("CREATE TABLE phone_gram (lead_id BIGINT UNSIGNED NOT NULL, kind ENUM('main','alt') NOT NULL, gram BINARY(8) NOT NULL, PRIMARY KEY (lead_id, kind, gram))");
    $p->exec("DELETE FROM schema_migration WHERE version IN ('0013_free_text_enc', '0014_drop_plain_text')");
    // ... and from before 0017 (plain names): the update path now meets 0017/0018 too (M40).
    foreach (Kit::preNamesSql() as $sql) {
        $p->exec($sql);
    }
    // ... and from before 0016 and the redesign (0020-0023): the live site on 6 Dec was on 0015.
    foreach (Kit::pre0016Sql() as $sql) {
        $p->exec($sql);
    }
    @unlink($b2->markerPath());
    // Old rows, with plain notes (several, more than one batch would hold if the batch were tiny).
    Harness::$facts['b2_old'] = $b2->lead('Old One', ['next_step_note' => 'Old note B2W', 'callback_said' => 'after six B2W', 'alt_contact_name' => 'Test Old Alt', 'lost_note' => 'Old lost B2W',
        'email_enc' => $b2->seal01('old.one.b2w@example.test')]);
    for ($i = 0; $i < 7; $i++) {
        $b2->lead("Old Many $i", ['stop_reason' => "Old stop $i B2W"]);
    }
    $p->exec("INSERT INTO flag (public_id, kind, created_at, resolved_at, resolution_note) VALUES ('01TESTBTWOFLAG000000000001', 'ask_hamza', NOW(), NOW(), 'Old flag note B2W')");
    // The update window: the new code on the old schema.
    $got = $b2->app(Harness::$facts['b2_old'], ['callback_said' => 'after seven B2W']);
    eq(['Old note B2W', 'after seven B2W', 'Test Old Alt'], [$got['next_step_note'], $got['callback_said'], $got['alt_contact_name']]);
    eq('after seven B2W', $p->query('SELECT callback_said FROM `lead` WHERE id = ' . (int)Harness::$facts['b2_old'])->fetchColumn(), 'written plain: there is no encrypted column yet');
});

test('B2 update path: 0013 adds *_enc and drops phone_gram; 0014 waits (exit 3) while plain notes remain; new writes are encrypted', static function () use ($b2): void {
    [$rc, $out] = $b2->migrate();
    eq(3, $rc, $out);
    ok(str_contains($out, 'applied 0013_free_text_enc') && str_contains($out, 'waiting 0014_drop_plain_text') && str_contains($out, '12 saved notes are still in plain text'), $out);
    ok(str_contains($out, 'php app/cron.php backfill'), 'says what to run');
    $p = $b2->pdo();
    ok($b2->has('lead', 'next_step_note') && $b2->has('lead', 'next_step_note_enc') && $b2->has('flag', 'resolution_note_enc'), 'both columns exist');
    eq(0, (int)$p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . Harness::dbFor('b2') . "' AND TABLE_NAME = 'phone_gram'")->fetchColumn(), 'phone_gram dropped');
    eq(0, (int)$p->query("SELECT COUNT(*) FROM schema_migration WHERE version = '0014_drop_plain_text'")->fetchColumn(), '0014 not recorded');
    // Old values still read; a write goes to *_enc and clears the plain copy.
    $id = (int)Harness::$facts['b2_old'];
    $got = $b2->app($id, ['next_step_note' => 'New note B2W']);
    eq(['New note B2W', 'after seven B2W'], [$got['next_step_note'], $got['callback_said']]);
    $row = $p->query("SELECT public_id, next_step_note, next_step_note_enc, callback_said FROM `lead` WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
    eq(null, $row['next_step_note'], 'plain copy cleared');
    eq('New note B2W', $b2->decrypt($row['next_step_note_enc'], 'next_step_note_enc', $row['public_id']));
    eq('BAD', $b2->decrypt($row['next_step_note_enc'], 'lost_note_enc', $row['public_id']), 'bound to its column');
    eq('after seven B2W', $row['callback_said'], 'an untouched old value waits for the backfill');
    [$rc2, $out2] = $b2->migrate();
    eq(3, $rc2, 'still waiting: ' . $out2);
});

test('B2 update path: cron.php backfill encrypts every plain note, reports 0 left, and a second run changes nothing', static function () use ($b2): void {
    [$rc, $out] = $b2->backfill();
    eq(0, $rc, $out);
    ok(str_contains($out, 'Encrypted 11 saved notes') && str_contains($out, 'Still in plain text: 0'), $out);
    $p = $b2->pdo();
    $plain = 0;
    foreach (FreeText::COLUMNS as $t => $fields) {
        foreach ($fields as $f) {
            $plain += (int)$p->query("SELECT COUNT(*) FROM `$t` WHERE `$f` IS NOT NULL")->fetchColumn();
        }
    }
    eq(0, $plain, 'no plain value left');
    $id = (int)Harness::$facts['b2_old'];
    $row = $p->query("SELECT * FROM `lead` WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
    $open = static fn(string $c) => $b2->decrypt($row[$c], $c, $row['public_id']);
    eq(['New note B2W', 'after seven B2W', 'Test Old Alt', 'Old lost B2W'], [$open('next_step_note_enc'), $open('callback_said_enc'),
        $open('alt_contact_name_enc'), $open('lost_note_enc')]);
    eq('Old flag note B2W', $b2->decrypt($p->query("SELECT resolution_note_enc FROM flag WHERE public_id = '01TESTBTWOFLAG000000000001'")->fetchColumn()));
    eq(7, (int)$p->query("SELECT COUNT(*) FROM `lead` WHERE stop_reason_enc IS NOT NULL")->fetchColumn());
    $versions = $p->query('SELECT id, version, stop_reason_enc FROM `lead` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    // Idempotent: same rows, same blobs, same versions.
    [$rc2, $out2] = $b2->backfill();
    eq(0, $rc2, $out2);
    ok(str_contains($out2, 'Encrypted 0 saved notes') && str_contains($out2, 'Still in plain text: 0'), $out2);
    eq($versions, $p->query('SELECT id, version, stop_reason_enc FROM `lead` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'a re-run changes nothing');
    [$rc3, $json] = $b2->cli(Harness::$apiDir . '/app/cron.php', 'backfill', '--print');
    $j = json_decode($json, true);
    eq(['status' => 'done', 'encrypted' => 0, 'cleared' => 0, 'remaining' => 0], array_diff_key($j, ['names' => 1]), $json);
    eq('waiting_for_migration', $j['names']['status'] ?? null, 'names wait for 0017 (migrate stops at 0014 first): ' . $json);
    $old = $b2->app($id);
    eq('after seven B2W', $old['callback_said'], 'the app reads the backfilled value');
});

test('B2 update path: 0014 drops the plain columns once none holds a value; backfill then has nothing to do', static function () use ($b2): void {
    [$rc, $out] = $b2->migrate();
    // 0014 applies; then 0017 adds the encrypted names and 0018 waits for their backfill (M40).
    eq(3, $rc, $out);
    // From 0015: 0016 re-seals first, then 0017 adds the name columns; 0018 waits, and so do 0020-0023 behind it.
    ok(str_contains($out, 'applied 0014_drop_plain_text') && str_contains($out, 'applied 0016_bind_field_encryption') && str_contains($out, 'applied 0017_name_enc') && str_contains($out, 'waiting 0018_drop_plain_names'), $out);
    ok(strpos($out, 'applied 0016_bind_field_encryption') < strpos($out, 'applied 0017_name_enc'), 'the re-seal runs before the names');
    ok(!str_contains($out, '0020_find_family'), 'the redesign migrations wait behind 0018: ' . $out);
    ok(is_file($b2->markerPath()), '0016 wrote its marker');
    $p = $b2->pdo();
    $id = (int)Harness::$facts['b2_old'];
    $row = $p->query("SELECT public_id, email_enc FROM `lead` WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
    eq('old.one.b2w@example.test', $b2->open3($row['email_enc'], 'lead', 'email_enc', $row['public_id']), 'the old 0x01 email was re-sealed as a bound 0x03 value');
    // The update window between the two migrate runs: the redesign's code runs without its 0020/0022 columns.
    $got = $b2->app($id, ['next_step_note' => 'Window note B2W']);
    eq('Window note B2W', $got['next_step_note']);
    [$rcb, $outb] = $b2->backfill();
    eq(0, $rcb, $outb);
    ok(str_contains($outb, 'Still in plain text: 0'), $outb);
    // The backfill wrote bound name values (the same 0x03 as every other bound column), after 0016's re-seal.
    $row = $p->query("SELECT public_id, name_enc, first_name_enc FROM `lead` WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
    eq(['Test Old One', 'Test'], [$b2->open3($row['name_enc'], 'lead', 'name_enc', $row['public_id']), $b2->open3($row['first_name_enc'], 'lead', 'first_name_enc', $row['public_id'])]);
    eq('BAD', $b2->open3($row['name_enc'], 'lead', 'email_enc', $row['public_id']), 'a name is bound to its column');
    [$rc, $out] = $b2->migrate();
    eq(0, $rc, $out);
    ok(str_contains($out, 'applied 0018_drop_plain_names'), $out);
    foreach (['0020_find_family', '0021_find_family_seed', '0022_other_practice', '0023_family_question_seed'] as $v) {
        ok(str_contains($out, "applied $v"), "$v applied after 0018: $out");
    }
    ok($b2->has('person', 'relationship') && $b2->has('person', 'phone_enc') && $b2->has('lead', 'other_practice_enc') && $b2->has('lead', 'family_more_asked_at'), 'the redesign columns exist');
    eq('last_name_enc', $p->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '" . Harness::dbFor('b2') . "' AND TABLE_NAME = 'person' AND ORDINAL_POSITION = (SELECT ORDINAL_POSITION - 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '" . Harness::dbFor('b2') . "' AND TABLE_NAME = 'person' AND COLUMN_NAME = 'relationship')")->fetchColumn(), '0020 put relationship after the encrypted surname');
    eq(['S1F', 'S3N', 'Q_DELETE'], $p->query("SELECT template_key FROM template WHERE template_key IN ('S1F', 'S3N', 'Q_DELETE') ORDER BY FIELD(template_key, 'S1F', 'S3N', 'Q_DELETE')")->fetchAll(PDO::FETCH_COLUMN));
    foreach (FreeText::COLUMNS as $t => $fields) {
        foreach ($fields as $f) {
            ok(!$b2->has($t, $f) && $b2->has($t, $f . '_enc'), "$t.$f gone, {$f}_enc kept");
        }
    }
    [$rc2, $out2] = $b2->backfill();
    eq(0, $rc2, $out2);
    ok(str_contains($out2, 'Nothing to do'), $out2);
    $got = $b2->app((int)Harness::$facts['b2_old'], ['lost_note' => 'After the drop B2W']);
    eq(['Window note B2W', 'After the drop B2W'], [$got['next_step_note'], $got['lost_note']]);
    [$rc3, $out3] = $b2->migrate();
    eq(0, $rc3, $out3);
    ok(str_contains($out3, 'Nothing to do'), 'a re-run is a no-op');
    Harness::pdoServer()->exec('DROP DATABASE IF EXISTS `' . Harness::dbFor('b2') . '`');
});

// ---------------------------------------------------------------- B4: search text never in an address
test('B4: search is POST with a JSON body; GET /api/search is refused, GET /api/people with q is refused', static function (): void {
    Kit::ensureStaff();
    $amy = Kit::staff('amy');
    Kit::lead(['name' => 'Test Searchable Brodie']);
    $r = $amy->post('/api/search', ['q' => 'brodie']);
    status(200, $r);
    ok(count($r->json()['rows']) >= 1 && $r->json()['q'] === 'brodie', (string)$r);
    status(405, $amy->get('/api/search?q=brodie'), 'method_not_allowed');
    status(405, $amy->get('/api/search'), 'method_not_allowed');
    status(400, $amy->get('/api/people?q=brodie'), 'validation_failed');
    status(400, $amy->post('/api/search', ['q' => ['brodie']]), 'validation_failed');
    $people = $amy->post('/api/people', ['q' => 'brodie', 'per_page' => 5]);
    status(200, $people);
    ok($people->json()['total'] >= 1 && count($people->json()['rows']) <= 5, (string)$people);
    status(200, $amy->get('/api/people?stage=tocall')); // filters without search text stay a GET
    eq(['q' => '', 'rows' => []], array_intersect_key($amy->post('/api/search', [])->json(), ['q' => 1, 'rows' => 1]), 'no text: nothing');
});

test('B4: the search POST goes through the CSRF and Origin checks, and is never stored as an idempotent reply', static function (): void {
    Kit::ensureStaff();
    $amy = Kit::staff('amy');
    $csrf = $amy->csrf;
    $amy->csrf = null;
    status(403, $amy->post('/api/search', ['q' => 'brodie']));
    status(403, $amy->post('/api/people', ['q' => 'brodie']));
    $amy->csrf = $csrf;
    $amy->origin = 'https://evil.example.test';
    status(403, $amy->post('/api/search', ['q' => 'brodie']), 'origin_failed');
    $amy->origin = $amy->base;
    $before = (int)Db::val('SELECT COUNT(*) FROM idempotency');
    status(200, $amy->post('/api/search', ['q' => 'brodie'], ['Idempotency-Key' => 'search-key-0001']));
    status(200, $amy->post('/api/people', ['q' => 'brodie'], ['Idempotency-Key' => 'search-key-0002']));
    eq($before, (int)Db::val('SELECT COUNT(*) FROM idempotency'), 'no idempotency rows for search');
    eq(0, (int)Db::val("SELECT COUNT(*) FROM idempotency WHERE path LIKE '%search%' OR path LIKE '/api/people%'"));
    eq(0, (int)Db::val("SELECT COUNT(*) FROM api_call_log WHERE path LIKE '%brodie%'"), 'never in the call log');
    // Every search route is declared that way.
    foreach (KD\Core\Http\Kernel::router()->all() as $rt) {
        if (in_array($rt['pattern'], ['/api/search', '/api/people'], true) && $rt['method'] === 'POST') {
            eq(false, $rt['opts']['idem'] ?? null, $rt['pattern']);
        }
        ok(!($rt['pattern'] === '/api/search' && $rt['method'] === 'GET'), 'no GET /api/search');
    }
});
