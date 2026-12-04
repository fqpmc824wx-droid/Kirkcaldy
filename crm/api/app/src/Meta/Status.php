<?php
declare(strict_types=1);

namespace KD\Meta;

use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Db;
use KD\Domain\Hours;
use KD\Domain\Settings;
use KD\Domain\Views;

/**
 * MetaStatus for Settings › Meta connection (CONTRACT §17.3). No secret value, ever: secrets appear as
 * set / hint / check only. Lights: ok "Working" · warn "Needs a look" · down "Not working" · off "Not set up"/"Off".
 */
final class Status
{
    /** The Settings › Meta connection switches this build offers (PATCH /api/meta/settings). */
    public const SETTINGS = ['meta_leads_live', 'meta_opener_by_sheet', 'meta_poll_minutes', 'meta_inline_process', 'meta_sheet_alerts', 'meta_capi_enabled', 'meta_capi_dataset_id'];

    /** @return array<string,mixed> */
    public static function build(): array
    {
        $now = Clock::now();
        $today = Clock::db(Clock::london()->setTime(0, 0)->setTimezone(Clock::utc()));
        $app = Assets::app();
        $page = Assets::page();
        $server = self::server();
        $secrets = [];
        foreach (['app_secret', 'system_user_token', 'page_token', 'verify_token', 'capi_token'] as $k) {
            $r = Secrets::row($k);
            $set = $r !== null && $r['usable'] && Secrets::has($k);
            $secrets[] = [
                'key' => $k, 'label' => Secrets::LABELS[$k], 'set' => $set, 'pasted' => in_array($k, Secrets::PASTE_KEYS, true),
                'hint' => $set ? $r['hint'] : null, 'set_at' => $set ? Clock::iso($r['set_at']) : null,
                'set_by' => $set ? Views::actorFromTag((string)$r['set_by'])['name'] : null,
                'check' => ['status' => $set ? $r['check_status'] : 'unknown', 'detail' => $set ? $r['check_detail'] : null, 'expires_at' => $set ? Clock::iso($r['expires_at']) : null],
            ];
        }
        $sec = array_column($secrets, null, 'key');

        $forms = [];
        foreach (Assets::forms() as $f) {
            $x = Assets::extra($f);
            $forms[] = [
                'id' => (string)$f['external_id'], 'name' => (string)($f['name'] ?? $f['external_id']), 'status' => (string)($x['meta_status'] ?? ''),
                'mode' => (string)$f['mode'], 'new' => ($x['new'] ?? false) === true,
                'last_lead_at' => Clock::iso(Db::val("SELECT MAX(first_seen_at) FROM meta_lead_intake WHERE form_id = :f", ['f' => (string)$f['external_id']])),
            ];
        }
        $sigFails = (int)(Db::val("SELECT COALESCE(SUM(hits), 0) FROM rate_limit WHERE rl_key LIKE 'metasig:%' AND window_start >= :t", ['t' => substr($today, 0, 19)]) ?? 0);
        $unknown = (int)Db::val("SELECT COUNT(*) FROM meta_event WHERE error_code = 'unknown_asset' AND received_at >= :t", ['t' => $today]);
        $webhookLast = JobState::get('webhook_last')['last_at'];
        $verified = JobState::get('webhook_verified')['last_at'];
        $poll = JobState::get('poll');
        $caught = (int)Db::val("SELECT COUNT(*) FROM meta_lead_intake WHERE via = 'poll' AND first_seen_at >= :t", ['t' => Clock::db($now->modify('-24 hours'))]);
        $lastTest = JobState::get('last_test_lead');
        $lastSignup = Clock::fromDb(Db::val("SELECT MAX(upserted_at) FROM meta_lead_intake WHERE status = 'upserted'"));
        $held = (int)Db::val("SELECT COUNT(*) FROM meta_lead_intake WHERE status = 'held'");
        $waiting = (int)Db::val("SELECT COUNT(*) FROM meta_lead_intake WHERE status IN ('queued','failed')");
        $settings = [];
        foreach (self::SETTINGS as $k) {
            $settings[$k] = Settings::get($k);
        }
        $live = $settings['meta_leads_live'] === true;
        $hm = static fn(?\DateTimeImmutable $t): string => $t === null ? 'never' : Hours::dayInline($t) . ' ' . Hours::hm($t);

        $areas = [];
        $areas[] = ['key' => 'server', 'light' => $server['curl'] && $server['post_max_bytes'] >= 2097152 ? 'ok' : 'down', 'label' => 'Server',
            'detail' => 'cURL ' . ($server['curl'] ? '✓' : '✗') . ' · post_max_size ' . $server['post_max_size'] . ' · max_allowed_packet ' . self::mb($server['max_allowed_packet'])
                . ' · finish_request ' . ($server['finish_request'] ? '✓' : '–') . ' · memory ' . $server['memory_limit'],
            'fix' => $server['curl'] ? null : 'Turn on the PHP curl extension in hPanel › PHP Configuration.'];
        // App and webhook
        if ($app === null || !$sec['app_secret']['set']) {
            $areas[] = ['key' => 'app', 'light' => 'off', 'label' => 'App and webhook', 'detail' => 'Not set up', 'fix' => 'Paste the app secret, then press Find my Page and forms.'];
        } else {
            $light = $verified === null ? 'warn' : ((string)$app['status'] === 'down' ? 'down' : ($sigFails > 30 || (string)$app['status'] === 'warn' ? 'warn' : 'ok'));
            $areas[] = ['key' => 'app', 'light' => $light, 'label' => 'App and webhook',
                'detail' => 'Last event ' . $hm($webhookLast) . " · $sigFails failed signature check" . ($sigFails === 1 ? '' : 's') . " today · $unknown unknown-asset event" . ($unknown === 1 ? '' : 's'),
                'fix' => $verified === null ? 'Make a verify token and connect the webhook in the App Dashboard (Webhooks › Page › leadgen).' : ($light === 'ok' ? null : ($app['status_detail'] ?? 'Check the app secret.'))];
        }
        // Instant sign-ups
        if ($page === null) {
            $areas[] = ['key' => 'leads', 'light' => 'off', 'label' => 'Instant sign-ups', 'detail' => 'Not set up', 'fix' => null];
        } else {
            $sub = (string)$page['status'] === 'ok';
            $access = JobState::get('lead_access')['last_result'];
            $light = !$live ? 'off' : (!$sub || $access === 'no' ? 'down' : ($caught > 0 ? 'warn' : 'ok'));
            $areas[] = ['key' => 'leads', 'light' => $light, 'label' => 'Instant sign-ups',
                'detail' => ($sub ? 'Page subscribed' : 'Page not subscribed') . ' · last sign-up ' . $hm($lastSignup) . ' · last 5-minute check ' . $hm($poll['last_at'])
                    . " · the 5-minute check caught $caught sign-up" . ($caught === 1 ? '' : 's') . ' the instant link missed (24 h)' . ($live ? '' : ' · switched off'),
                'fix' => $access === 'no' ? 'Business Settings › Integrations › Leads access › the Page › CRMs: assign Lead Desk.'
                    : (!$sub ? 'Press Connect Page.' : null)];
        }
        // Keys
        $tok = $sec['system_user_token'];
        $req = JobState::get('app_secret_required')['last_result'];
        if (!$tok['set']) {
            $areas[] = ['key' => 'tokens', 'light' => 'off', 'label' => 'Keys', 'detail' => 'Not set up', 'fix' => null];
        } else {
            $light = match ($tok['check']['status']) { 'ok' => $req === 'off' ? 'warn' : 'ok', 'warn' => 'warn', 'invalid' => 'down', default => 'warn' };
            $areas[] = ['key' => 'tokens', 'light' => $light, 'label' => 'Keys',
                'detail' => 'System user token: ' . ($tok['check']['detail'] ?? 'not checked yet') . ' · Require app secret: ' . match ($req) { 'on' => 'on ✓', 'off' => 'OFF', default => 'not checked yet' },
                'fix' => $req === 'off' ? 'Turn on Require app secret in the Meta app (Settings › Advanced).' : ($light === 'ok' ? null : ($tok['check']['detail'] ?? null))];
        }
        $capi = Capi::status();
        $areas[] = $capi['area'];
        unset($capi['area']);
        foreach (['whatsapp' => 'WhatsApp', 'messenger' => 'Messenger', 'instagram' => 'Instagram'] as $k => $label) {
            $areas[] = ['key' => $k, 'light' => 'off', 'label' => $label, 'detail' => 'Coming later', 'fix' => null];
        }

        return [
            'graph_version' => Graph::version(),
            'send_live_on_server' => Config::get('meta.send_live') === true,
            'server' => array_diff_key($server, ['post_max_bytes' => 1]),
            'areas' => $areas,
            'secrets' => $secrets,
            'app' => [
                'app_id' => $app === null ? null : (string)$app['external_id'],
                'page' => $page === null ? null : ['id' => (string)$page['external_id'], 'name' => (string)$page['name']],
                'ad_account' => self::one('ad_account'),
                'instagram' => self::one('instagram'),
                'webhook_url' => rtrim((string)Config::get('app_url', ''), '/') . '/api/meta/webhook',
                'webhook_verified_at' => Clock::isoOf($verified),
            ],
            'forms' => $forms,
            'leads' => [
                'last_webhook_at' => Clock::isoOf($webhookLast), 'last_poll_at' => Clock::isoOf($poll['last_at']), 'caught_by_poll_24h' => $caught,
                'last_test' => $lastTest['last_at'] === null ? null : ['at' => Clock::isoOf($lastTest['last_at']), 'fields' => array_values(array_filter(explode(',', (string)$lastTest['last_result'])))],
                'held' => $held, 'waiting' => $waiting, 'opener' => 'sheet',
            ],
            'capi' => $capi,
            'settings' => $settings,
            'version' => JobState::adminVersion(),
        ];
    }

    /** @return array{id:string, name:?string}|null */
    private static function one(string $kind): ?array
    {
        $r = Db::one('SELECT external_id, name FROM meta_asset WHERE kind = :k ORDER BY id DESC LIMIT 1', ['k' => $kind]);
        return $r === null ? null : ['id' => (string)$r['external_id'], 'name' => $r['name']];
    }

    /** @return array{curl:bool, post_max_size:string, post_max_bytes:int, max_allowed_packet:int, finish_request:bool, memory_limit:string} */
    public static function server(): array
    {
        $pm = (string)ini_get('post_max_size');
        try {
            $packet = (int)Db::val('SELECT @@max_allowed_packet');
        } catch (\Throwable) {
            $packet = 0;
        }
        return [
            'curl' => extension_loaded('curl'),
            'post_max_size' => $pm,
            'post_max_bytes' => self::bytes($pm),
            'max_allowed_packet' => $packet,
            'finish_request' => \KD\Core\Http\Kernel::finishRequestAvailable(),
            'memory_limit' => (string)ini_get('memory_limit'),
        ];
    }

    private static function bytes(string $v): int
    {
        $v = trim($v);
        $n = (int)$v;
        return match (strtoupper(substr($v, -1))) { 'G' => $n * 1073741824, 'M' => $n * 1048576, 'K' => $n * 1024, default => $n };
    }

    private static function mb(int $b): string
    {
        return $b >= 1048576 ? intdiv($b, 1048576) . 'M' : (string)$b;
    }
}
