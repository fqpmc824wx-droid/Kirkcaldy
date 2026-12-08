<?php
declare(strict_types=1);

namespace KDTest;

use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Db;
use KD\Domain\Settings;
use KD\Meta\Assets;
use KD\Meta\Graph;
use KD\Meta\JobState;
use KD\Meta\Secrets;

require_once __DIR__ . '/DomainKit.php';
require_once dirname(__DIR__) . '/fake_graph/FakeGraph.php';

/**
 * Helpers for the Meta tests (test_90–95). Everything runs against the fake Graph server
 * (api/tests/fake_graph), started once on a free loopback port; the instance's secret.php gets
 * meta.graph_base pointing at it (env test), so both the PHP server and this process reach only the fake.
 * Synthetic data only: Ofcom drama numbers +447700900xxx and example.com / example.test addresses.
 */
final class MetaKit
{
    /** @var resource|null */
    private static $server = null;
    public static string $fakeBase = '';
    private static int $leadSeq = 0;

    public static function fixture(string $name, array $vars = []): string
    {
        $raw = (string)file_get_contents(dirname(__DIR__) . '/fixtures/meta/' . $name);
        $vars += [
            'PAGE_ID' => FakeGraph::PAGE_ID, 'FORM_ID' => FakeGraph::FORM_LIVE, 'TEST_FORM_ID' => FakeGraph::FORM_TEST,
            'TIME' => (string)(Harness::$now ?? new \DateTimeImmutable())->getTimestamp(),
            'ISO' => (Harness::$now ?? new \DateTimeImmutable())->format('Y-m-d\TH:i:sO'),
        ];
        foreach ($vars as $k => $v) {
            $raw = str_replace('{{' . $k . '}}', (string)$v, $raw);
        }
        return $raw;
    }

    /** Start the fake Graph server and point the instance at it (idempotent). */
    public static function start(): void
    {
        if (self::$server !== null) {
            return;
        }
        putenv('KD_FAKE_GRAPH_DIR=' . Harness::$storageDir);
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string)stream_socket_get_name($sock, false);
        fclose($sock);
        $port = (int)substr($name, strrpos($name, ':') + 1);
        self::$fakeBase = 'http://127.0.0.1:' . $port;
        $env = ['KD_FAKE_GRAPH_DIR' => Harness::$storageDir, 'PATH' => getenv('PATH') ?: '/usr/bin:/bin'];
        $cmd = [PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:' . $port, dirname(__DIR__) . '/fake_graph/router.php'];
        self::$server = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', Harness::$tmp . '/fake-graph-server.log', 'a'], 2 => ['file', Harness::$tmp . '/fake-graph-server.log', 'a']], $pipes, dirname(__DIR__), $env);
        FakeGraph::reset();
        for ($i = 0; $i < 50; $i++) {
            usleep(100000);
            if (@fsockopen('127.0.0.1', $port) !== false) {
                break;
            }
        }
        register_shutdown_function(static function (): void {
            if (self::$server !== null) {
                proc_terminate(self::$server);
                proc_close(self::$server);
                self::$server = null;
            }
        });
        self::config(['graph_base' => self::$fakeBase, 'signup_lock_wait' => 1]);
    }

    /** Merge values into secret.php's `meta` block (the PHP server re-reads it on every request). */
    public static function config(array $meta): void
    {
        $file = Harness::$configDir . '/secret.php';
        $cfg = require $file;
        $cfg['meta'] = array_replace($cfg['meta'] ?? [], $meta);
        // Atomic (temp file + rename), like the installer: the PHP server must never read a half-written file,
        // which OPcache could then keep (same mtime second) and answer 503 not_installed for the rest of the run.
        $tmp = $file . '.tmp' . getmypid();
        file_put_contents($tmp, '<?php return ' . var_export($cfg, true) . ';');
        chmod($tmp, 0600);
        rename($tmp, $file);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
        Config::reload();
        // The PHP built-in server runs under OPcache (opcache.enable, revalidate_freq 2 s): give it time to see the file.
        usleep(2200000);
    }

    /**
     * Lead Desk set up in-process, as the owner would leave it: app id + secret, system user token, the
     * Kirkcaldy Page with its Page token, the forms (waiting list Live, TEST form Test), a verify token,
     * subscribed. Instant sign-ups on unless $live = false. Returns the fake secrets handed out.
     * @return array{app_secret:string, system:string, verify:string}
     */
    public static function setUp(bool $live = true): array
    {
        self::start();
        Graph::useTransport(null);
        $st = FakeGraph::reset();
        foreach (['meta_lead_intake', 'meta_event', 'meta_asset', 'meta_secret', 'meta_job', 'meta_capi_event'] as $t) {
            Db::exec("DELETE FROM $t");
        }
        Db::exec("DELETE FROM rate_limit WHERE rl_key LIKE 'metasig:%' OR rl_key LIKE 'metacheck:%' OR rl_key LIKE 'capitest:%' OR rl_key LIKE 'metaverify:%'");
        $system = FakeGraph::token('SYSTEM_USER');
        $verify = bin2hex(random_bytes(32));
        Db::tx(static function () use ($st, $system, $verify, $live): void {
            Secrets::put('app_secret', $st['app']['secret'], 'pasted', ['status' => 'ok'], false);
            Secrets::put('system_user_token', $system, 'pasted', ['status' => 'ok', 'detail' => 'Never expires · 8 permissions'], false);
            Secrets::put('verify_token', $verify, 'generated', ['status' => 'ok'], false);
            Assets::upsert('app', FakeGraph::APP_ID, ['mode' => 'live', 'status' => 'ok']);
            Assets::upsert('system_user', FakeGraph::SYSTEM_USER_ID, ['name' => 'Lead Desk', 'mode' => 'live', 'status' => 'ok']);
            $page = Assets::upsert('page', FakeGraph::PAGE_ID, ['name' => 'Kirkcaldy Dental & Implant Center', 'mode' => 'live', 'status' => 'ok', 'subscribed_fields' => 'leadgen']);
            Assets::upsert('lead_form', FakeGraph::FORM_LIVE, ['name' => 'Waiting list form', 'mode' => 'live', 'parent_id' => (int)$page['id'],
                'poll_high_water' => Clock::db(Clock::now()->modify('-15 minutes'))]);
            Assets::upsert('lead_form', FakeGraph::FORM_TEST, ['name' => 'TEST – Lead Desk (do not use)', 'mode' => 'test', 'parent_id' => (int)$page['id']]);
            Settings::put('meta_leads_live', $live);
            Settings::put('meta_capi_enabled', false);
            Settings::put('meta_sheet_alerts', false);
            JobState::set('webhook_verified', ['last_at' => Clock::now(), 'last_result' => 'ok']);
        });
        Settings::reset();
        \KD\Meta\Health::derivePageToken(FakeGraph::PAGE_ID);
        \KD\Meta\Health::formQuestions(FakeGraph::FORM_LIVE);
        \KD\Meta\Health::formQuestions(FakeGraph::FORM_TEST);
        FakeGraph::update(static function (array $s): array {
            $s['subscribed'][FakeGraph::PAGE_ID] = [FakeGraph::APP_ID => ['leadgen']];
            return $s;
        });
        FakeGraph::clearLog();
        return ['app_secret' => $st['app']['secret'], 'system' => $system, 'verify' => $verify];
    }

    public static function appSecret(): string
    {
        return (string)FakeGraph::state()['app']['secret'];
    }

    /** A fresh fake Meta lead id (16 digits, never a JS number). */
    public static function nextLeadId(): string
    {
        return '7' . str_pad((string)(++self::$leadSeq + random_int(100000, 999999) * 1000), 15, '0', STR_PAD_LEFT);
    }

    /**
     * Put a lead in the fake's lead store (what GET /{leadgen_id} and /{form}/leads answer).
     * @param array<string,string> $fields field_data name → value
     */
    public static function fakeLead(string $id, array $fields, array $over = []): array
    {
        if ($fields === [] && isset($over['field_data'])) {
            // A whole fixture: used as it is (no default ad, so organic and no-ad-name leads stay that way).
            $lead = $over + ['id' => $id, 'form_id' => FakeGraph::FORM_LIVE];
            FakeGraph::update(static function (array $s) use ($id, $lead): array {
                $s['leads'][$id] = $lead;
                return $s;
            });
            return $lead;
        }
        $lead = $over + [
            'id' => $id,
            'created_time' => (Harness::$now ?? new \DateTimeImmutable())->format('Y-m-d\TH:i:sO'),
            'ad_id' => '120200000000001', 'ad_name' => 'Ad A', 'adset_id' => '120200000000011', 'campaign_id' => '120200000000021',
            'form_id' => FakeGraph::FORM_LIVE, 'platform' => 'fb', 'is_organic' => false,
            'field_data' => array_map(static fn($k, $v) => ['name' => $k, 'values' => [$v]], array_keys($fields), $fields),
            'custom_disclaimer_responses' => [['checkbox_key' => 'marketing', 'is_checked' => '']],
        ];
        $lead = array_filter($lead, static fn($v) => $v !== null);
        FakeGraph::update(static function (array $s) use ($id, $lead): array {
            $s['leads'][$id] = $lead;
            return $s;
        });
        return $lead;
    }

    /** The leadgen webhook body for one or more lead ids. */
    public static function leadgenBody(array $ids, ?string $formId = null, ?int $time = null, ?string $pageId = null): string
    {
        $t = $time ?? (Harness::$now ?? new \DateTimeImmutable())->getTimestamp();
        $changes = array_map(static fn($id) => ['field' => 'leadgen', 'value' => [
            'ad_id' => '120200000000001', 'form_id' => $formId ?? FakeGraph::FORM_LIVE, 'leadgen_id' => $id,
            'created_time' => $t, 'page_id' => $pageId ?? FakeGraph::PAGE_ID, 'adgroup_id' => '120200000000001',
        ]], $ids);
        // Raw JSON text with the ids as JSON numbers, as Meta sends them (15–17 digits).
        $json = json_encode(['object' => 'page', 'entry' => [['id' => $pageId ?? FakeGraph::PAGE_ID, 'time' => $t, 'changes' => $changes]]], JSON_UNESCAPED_SLASHES);
        return (string)preg_replace('/"(leadgen_id|form_id|page_id|ad_id|adgroup_id)":"(\d+)"/', '"$1":$2', (string)$json);
    }

    /** POST a body to the webhook, signed with $secret (null: the current app secret; false: no signature). */
    public static function post(string $raw, string|false|null $secret = null, array $headers = []): Resp
    {
        $c = new Client();
        $c->sendOrigin = false;
        $h = ['Content-Type' => 'application/json'];
        if ($secret !== false) {
            $h['X-Hub-Signature-256'] = 'sha256=' . hash_hmac('sha256', $raw, $secret ?? self::appSecret());
        }
        return $c->req('POST', '/api/meta/webhook', $raw, $headers + $h);
    }

    /** Run the Meta minute job in-process at the virtual time. */
    public static function minute(): array
    {
        Kit::sync();
        return \KD\Meta\Jobs::minute();
    }

    /** cron.php minute as hPanel runs it, at the virtual time. @return array<string,mixed> */
    public static function cron(string $job = 'minute'): array
    {
        $cmd = 'KD_CONFIG_DIR=' . escapeshellarg(Harness::$configDir) . ' KD_STORAGE_DIR=' . escapeshellarg(Harness::$storageDir)
            . ' KD_TEST_NOW=' . escapeshellarg(Harness::nowIso()) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(Harness::$apiDir . '/app/cron.php') . " $job --print 2>&1";
        exec($cmd, $out, $rc);
        if ($rc !== 0) {
            throw new \RuntimeException("cron $job failed ($rc): " . implode("\n", $out));
        }
        Settings::reset();
        return json_decode((string)end($out), true) ?: [];
    }

    /** @return list<array<string,mixed>> */
    public static function graphCalls(?string $pathContains = null): array
    {
        return array_values(array_filter(FakeGraph::log(), static fn($e) => $pathContains === null || str_contains((string)$e['path'], $pathContains)));
    }

    public static function intake(string $id): ?array
    {
        return Db::one('SELECT * FROM meta_lead_intake WHERE leadgen_id = :g', ['g' => $id]);
    }

    public static function leadByMeta(string $id): ?array
    {
        return \KD\Domain\Names::leadOrNull(Db::one('SELECT * FROM `lead` WHERE meta_lead_id = :m', ['m' => $id]));
    }

    public static function setting(string $k, mixed $v): void
    {
        Settings::put($k, $v);
        Settings::reset();
    }
}
