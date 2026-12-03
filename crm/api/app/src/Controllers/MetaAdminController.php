<?php
declare(strict_types=1);

namespace KD\Controllers;

use KD\Auth\Ctx;
use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Request;
use KD\Core\RateLimiter;
use KD\Domain\Settings;
use KD\Meta\Assets;
use KD\Meta\Capi;
use KD\Meta\Graph;
use KD\Meta\GraphError;
use KD\Meta\Health;
use KD\Meta\JobState;
use KD\Meta\Leadgen;
use KD\Meta\MetaNotReady;
use KD\Meta\Secrets;
use KD\Meta\Status;
use KD\Meta\Transport\TransportError;

/**
 * Settings › Meta connection (owner, meta.manage; CONTRACT §17.3). Secrets are write-only: no route returns a
 * stored value, and the audit gets the key and a hint only. Every change needs a re-auth (except Find my Page and
 * forms, Check now and Send test event) and bumps MetaStatus.version (409 version_conflict on a stale write).
 * Only the Kirkcaldy assets are ever stored: anything else the token can see is counted, never written down.
 */
final class MetaAdminController
{
    /** GET /api/meta/status (17.20) */
    public static function status(Request $req, Ctx $ctx): array
    {
        return Status::build();
    }

    /** PUT /api/meta/secrets/{key} {value} (17.21) */
    public static function putSecret(Request $req, Ctx $ctx): array
    {
        $key = $req->param('key');
        if (in_array($key, Secrets::LATER_KEYS, true)) {
            throw HttpError::validation(['key' => 'That key is for WhatsApp, which comes later.']);
        }
        if (!in_array($key, Secrets::PASTE_KEYS, true)) {
            throw HttpError::notFound('No such key.');
        }
        $value = $req->str('value', true, 4000);
        $value = trim((string)$value);
        if ($value === '' || preg_match('/\s/', $value) || strlen($value) < 16) {
            throw HttpError::validation(['value' => 'Paste the whole key, with nothing else.']);
        }
        if ($key === 'app_secret' && !preg_match('/^[0-9a-f]{32}$/i', $value)) {
            throw HttpError::validation(['value' => 'An app secret is 32 letters and numbers (Settings › Basic › App secret).']);
        }
        $row = Db::tx(static function () use ($key, $value): array {
            $r = Secrets::put($key, $value, 'pasted');
            if ($key === 'system_user_token') {
                Secrets::clear('page_token', false); // made again from the new token
            }
            JobState::bumpAdmin();
            return $r;
        });
        // Checked at once, outside the transaction (a slow Meta must not hold locks). Never fails the save.
        $check = match ($key) {
            'system_user_token' => Health::checkToken('system_user_token'),
            'app_secret' => Secrets::get('system_user_token') !== null ? Health::checkToken('system_user_token') : 'waiting',
            'capi_token' => Capi::checkToken(),
            default => 'unknown',
        };
        if ($key === 'system_user_token' && ($page = Assets::page()) !== null) {
            Health::derivePageToken((string)$page['external_id']);
        }
        if ($key === 'app_secret') {
            Secrets::setCheck('app_secret', ['status' => in_array($check, ['ok', 'scopes', 'expiring'], true) ? 'ok' : 'unknown',
                'detail' => in_array($check, ['ok', 'scopes', 'expiring'], true) ? 'Meta accepted it' : 'Checked once the system user token is in']);
        }
        $row = Secrets::row($key) ?? $row;
        return ['key' => $key, 'set' => true, 'hint' => $row['hint'] ?? null, 'set_at' => Clock::iso($row['set_at'] ?? null),
            'check' => ['status' => $row['check_status'] ?? 'unknown', 'detail' => $row['check_detail'] ?? null, 'expires_at' => Clock::iso($row['expires_at'] ?? null)]];
    }

    /** DELETE /api/meta/secrets/{key} (17.22) */
    public static function deleteSecret(Request $req, Ctx $ctx): null
    {
        $key = $req->param('key');
        if (!in_array($key, array_merge(Secrets::PASTE_KEYS, ['verify_token']), true)) {
            throw HttpError::notFound('No such key.');
        }
        Db::tx(static function () use ($key): void {
            Secrets::clear($key);
            if ($key === 'system_user_token') {
                Secrets::clear('page_token', false);
            }
            JobState::bumpAdmin();
        });
        return null;
    }

    /** POST /api/meta/verify-token (17.23): shown once, to paste into Meta's Webhooks panel. */
    public static function verifyToken(Request $req, Ctx $ctx): array
    {
        $t = bin2hex(random_bytes(32));
        Db::tx(static function () use ($t): void {
            Secrets::put('verify_token', $t, 'generated', ['status' => 'ok', 'detail' => 'Made in Lead Desk']);
            JobState::bumpAdmin();
        });
        return ['verify_token' => $t, 'webhook_url' => rtrim((string)\KD\Core\Config::get('app_url', ''), '/') . '/api/meta/webhook'];
    }

    /**
     * POST /api/meta/discover (17.24): only the Kirkcaldy assets are returned and stored (the Page named
     * "Kirkcaldy Dental & Implant Clinic" (id 1421462957723791; the old name "…Center" also matches), its forms, act_1207154818311419, the Page's Instagram account).
     */
    public static function discover(Request $req, Ctx $ctx): array
    {
        try {
            $me = Graph::get('/me', [], ['fields' => 'id,name'], 'system')['data'];
            $pages = Graph::get('/me/accounts', [], ['fields' => 'id,name,tasks', 'limit' => 100], 'system')['data']['data'] ?? [];
            $ads = Graph::get('/me/adaccounts', [], ['fields' => 'id,name', 'limit' => 100], 'system')['data']['data'] ?? [];
        } catch (GraphError $e) {
            throw HttpError::rule('meta_refused', 'Meta refused (' . $e->code() . '). Check the system user token and the app secret.');
        } catch (TransportError) {
            throw new HttpError(503, 'meta_unavailable', "Can't reach Meta right now. Try again later.");
        } catch (MetaNotReady) {
            throw HttpError::rule('not_allowed_now', 'Paste the app secret and the system user token first.');
        }
        $page = null;
        $hiddenPages = 0;
        // The real Page (by id) wins over a same-named one; otherwise the first Page with a Kirkcaldy name.
        $pages = (array)$pages;
        usort($pages, static fn($a, $b) => (int)((is_array($b) ? ($b['id'] ?? null) : null) === Assets::PAGE_ID) <=> (int)((is_array($a) ? ($a['id'] ?? null) : null) === Assets::PAGE_ID));
        foreach ($pages as $p) {
            if (is_array($p) && $page === null && Assets::isKirkcaldyPage($p)) {
                $page = ['id' => $p['id'], 'name' => (string)($p['name'] ?? '')];
            } else {
                $hiddenPages++;
            }
        }
        $ad = null;
        $hiddenAds = 0;
        foreach ((array)$ads as $a) {
            if (is_array($a) && ($a['id'] ?? null) === Assets::AD_ACCOUNT) {
                $ad = ['id' => Assets::AD_ACCOUNT];
            } else {
                $hiddenAds++;
            }
        }
        $su = is_string($me['id'] ?? null) && preg_match('/^\d{1,32}$/', $me['id']) ? ['id' => $me['id'], 'name' => is_string($me['name'] ?? null) ? mb_substr($me['name'], 0, 80) : null] : null;
        Db::tx(static function () use ($page, $ad, $su): void {
            if ($su !== null) {
                Assets::upsert('system_user', $su['id'], ['name' => $su['name'], 'mode' => 'live', 'status' => 'ok']);
            }
            if ($ad !== null) {
                Assets::upsert('ad_account', $ad['id'], ['name' => null, 'mode' => 'live', 'status' => 'ok']);
            }
            if ($page !== null) {
                $cur = Assets::get('page', $page['id']);
                Assets::upsert('page', $page['id'], ['name' => mb_substr($page['name'], 0, 190), 'mode' => 'live'] + ($cur === null ? ['status' => 'unknown'] : []));
            }
            JobState::bumpAdmin();
        });
        $ig = null;
        $hiddenIg = 0;
        $forms = [];
        if ($page !== null && Health::derivePageToken($page['id'])) {
            Health::discoverForms();
            try {
                $igRow = Graph::get('/{page}', ['page' => $page['id']], ['fields' => 'instagram_business_account{id,username}'], 'page')['data']['instagram_business_account'] ?? null;
                if (is_array($igRow) && is_string($igRow['id'] ?? null) && preg_match('/^\d{1,32}$/', $igRow['id'])) {
                    $ig = ['id' => $igRow['id'], 'username' => is_string($igRow['username'] ?? null) ? mb_substr($igRow['username'], 0, 80) : null];
                    $p = Assets::get('page', $page['id']);
                    Assets::upsert('instagram', $ig['id'], ['name' => $ig['username'], 'mode' => 'live', 'parent_id' => (int)$p['id']]);
                }
            } catch (GraphError | TransportError | MetaNotReady) {
                $ig = null;
            }
        }
        foreach (Assets::forms() as $f) {
            $x = Assets::extra($f);
            $forms[] = ['id' => (string)$f['external_id'], 'name' => (string)$f['name'], 'status' => (string)($x['meta_status'] ?? ''), 'mode' => (string)$f['mode'], 'new' => ($x['new'] ?? false) === true];
        }
        return ['business' => null, 'system_user' => $su, 'page' => $page, 'forms' => $forms, 'ad_account' => $ad, 'instagram' => $ig,
            'hidden' => ['pages' => $hiddenPages, 'ad_accounts' => $hiddenAds, 'instagram' => $hiddenIg]];
    }

    /** PUT /api/meta/assets {app_id, page_id, forms:[{id, mode}], version} (17.25) */
    public static function putAssets(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        self::checkVersion($b['version'] ?? null);
        $appId = is_string($b['app_id'] ?? null) ? trim($b['app_id']) : '';
        if (!preg_match('/^\d{5,32}$/', $appId)) {
            throw HttpError::validation(['app_id' => 'The app id from App Dashboard › Settings › Basic (numbers only).']);
        }
        $pageId = is_string($b['page_id'] ?? null) ? $b['page_id'] : '';
        $page = Assets::get('page', $pageId);
        if ($page === null) {
            throw HttpError::validation(['page_id' => 'Press Find my Page and forms first.']);
        }
        $forms = $b['forms'] ?? [];
        if (!is_array($forms) || !array_is_list($forms)) {
            throw HttpError::validation(['forms' => 'A list of {id, mode}.']);
        }
        $modes = [];
        foreach ($forms as $i => $f) {
            $fid = is_array($f) && is_string($f['id'] ?? null) ? $f['id'] : '';
            $mode = is_array($f) ? ($f['mode'] ?? null) : null;
            $asset = Assets::get('lead_form', $fid);
            if ($asset === null || (int)$asset['parent_id'] !== (int)$page['id']) {
                throw HttpError::validation(["forms.$i.id" => 'Only forms that Find my Page and forms listed.']);
            }
            if (!in_array($mode, ['live', 'test', 'ignored'], true)) {
                throw HttpError::validation(["forms.$i.mode" => 'live, test or ignored.']);
            }
            $modes[$fid] = $mode;
        }
        $requeued = Db::tx(static function () use ($appId, $page, $modes): int {
            $before = [];
            Db::exec("UPDATE meta_asset SET status = 'off' WHERE kind = 'app' AND external_id <> :a", ['a' => $appId]);
            Assets::upsert('app', $appId, ['mode' => 'live', 'status' => 'unknown']);
            $n = 0;
            foreach ($modes as $fid => $mode) {
                $fid = (string)$fid; // numeric-string keys come back as ints
                $asset = Assets::get('lead_form', $fid);
                $before[$fid] = $asset['mode'];
                $x = Assets::extra($asset);
                unset($x['new']);
                $cols = ['mode' => $mode, 'extra_json' => $x];
                if ($mode === 'live' && $asset['poll_high_water'] === null) {
                    $cols['poll_high_water'] = Clock::db(Clock::now()->modify('-15 minutes'));
                }
                Assets::upsert('lead_form', $fid, $cols);
                if ($mode !== 'ignored' && $asset['mode'] === 'ignored') {
                    $n += Leadgen::requeueForm($fid);
                }
            }
            Audit::record('meta_assets_set', 'meta_asset', (string)$page['public_id'], ['forms' => $before], ['app_id' => $appId, 'page_id' => (string)$page['external_id'], 'forms' => $modes]);
            JobState::bumpAdmin();
            return $n;
        });
        Health::derivePageToken((string)$page['external_id']);
        foreach ($modes as $fid => $mode) {
            if ($mode !== 'ignored') {
                Health::formQuestions((string)$fid);
            }
        }
        return ['status' => Status::build(), 'requeued' => $requeued];
    }

    /** POST /api/meta/subscribe (17.26): the Page gets the full field list for the live phases (Phase A: leadgen). */
    public static function subscribe(Request $req, Ctx $ctx): array
    {
        $page = Assets::page();
        if ($page === null) {
            throw HttpError::rule('not_allowed_now', 'Press Find my Page and forms first.');
        }
        try {
            $fields = Health::subscribe((string)$page['external_id']);
        } catch (GraphError $e) {
            throw HttpError::rule('meta_refused', 'Meta refused (' . $e->code() . '). Check the system user has the Page with the Leads, Ads and Community activity tasks.');
        } catch (TransportError) {
            throw new HttpError(503, 'meta_unavailable', "Can't reach Meta right now. Try again later.");
        } catch (MetaNotReady) {
            throw HttpError::rule('not_allowed_now', 'Paste the app secret and the system user token first.');
        }
        Audit::record('meta_subscribe', 'meta_asset', (string)$page['public_id'], null, ['subscribed_fields' => $fields]);
        JobState::bumpAdmin();
        return ['subscribed_fields' => $fields];
    }

    /** POST /api/meta/check (17.27): the health check now, at most once a minute. */
    public static function check(Request $req, Ctx $ctx): array
    {
        [$ok, , $retry] = RateLimiter::hit('metacheck:' . ($ctx->user['id'] ?? 0), 1, 60);
        if (!$ok) {
            throw new HttpError(429, 'rate_limited', 'Checked a moment ago. Try again in a minute.', ['retry_after' => $retry], ['Retry-After' => (string)$retry]);
        }
        Health::run(true);
        return ['status' => Status::build()];
    }

    /**
     * PATCH /api/meta/settings {key: value…, version} (17.28). Only this build's switches; each change goes
     * through Settings::put, so it is audited once (setting_change).
     */
    public static function patchSettings(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        self::checkVersion($b['version'] ?? null);
        unset($b['version']);
        if ($b === [] || array_is_list($b)) {
            throw HttpError::validation(['_' => 'Send an object of setting => value.']);
        }
        $errors = [];
        foreach ($b as $k => $v) {
            if ($k === 'chat_daily_limit') {
                $errors[$k] = 'One message per person per day is fixed (L8).';
            } elseif (in_array($k, ['meta_wa_live', 'meta_fb_live', 'meta_ig_live', 'meta_send_enabled', 'meta_send_channels', 'meta_send_allowlist', 'chat_own_words', 'chat_read_receipts', 'chat_reply_exemption'], true)) {
                $errors[$k] = 'Chats come later.';
            } elseif (!in_array($k, Status::SETTINGS, true)) {
                $errors[$k] = 'Not a Meta setting.';
            } elseif (in_array($k, ['meta_leads_live', 'meta_opener_by_sheet', 'meta_inline_process', 'meta_sheet_alerts', 'meta_capi_enabled'], true) && !is_bool($v)) {
                $errors[$k] = 'true or false.';
            } elseif ($k === 'meta_poll_minutes' && (!is_int($v) || $v < 5 || $v > 15)) {
                $errors[$k] = '5 to 15 minutes.';
            } elseif ($k === 'meta_capi_dataset_id' && (!is_string($v) || !preg_match('/^\d{5,32}$/', $v))) {
                $errors[$k] = 'The dataset id from Events Manager (numbers only).';
            }
        }
        if ($errors !== []) {
            throw HttpError::validation($errors);
        }
        if (($b['meta_opener_by_sheet'] ?? true) === false) {
            throw HttpError::rule('not_allowed_now', 'The welcome text and email stay with the sign-up sheet until they have a new home (decision H2).');
        }
        if (($b['meta_leads_live'] ?? false) === true && (Assets::page() === null || Secrets::get('page_token') === null)) {
            throw HttpError::rule('not_allowed_now', 'Find your Page and forms, and connect the Page, first.');
        }
        if (($b['meta_capi_enabled'] ?? false) === true && Secrets::get('capi_token') === null) {
            throw HttpError::rule('not_allowed_now', 'Paste the Conversions API token first.');
        }
        Db::tx(static function () use ($b): void {
            foreach ($b as $k => $v) {
                if (Settings::get($k) === $v) {
                    continue;
                }
                Settings::put($k, $v);
                if ($k === 'meta_capi_enabled' && $v === true) {
                    Capi::startBackfill();
                }
                if ($k === 'meta_leads_live' && $v === true) {
                    foreach (Assets::forms() as $f) {
                        if ($f['mode'] === 'live' && $f['poll_high_water'] === null) {
                            Assets::touch((int)$f['id'], ['poll_high_water' => Clock::db(Clock::now()->modify('-15 minutes'))]);
                        }
                    }
                }
            }
            JobState::bumpAdmin();
        });
        Settings::reset();
        if (($b['meta_leads_live'] ?? false) === true) {
            Leadgen::releaseHeld();
        }
        return ['settings' => Status::build()['settings'], 'version' => JobState::adminVersion()];
    }

    /** POST /api/meta/capi/test {test_event_code, lead_id?} (17.34): one event with Meta's test code; a test lead id if given (e.g. from the Lead Ads Testing Tool), else a made-up one. */
    public static function capiTest(Request $req, Ctx $ctx): array
    {
        $code = trim((string)$req->str('test_event_code', true, 40));
        if (!preg_match('/^[A-Za-z0-9]{4,40}$/', $code)) {
            throw HttpError::validation(['test_event_code' => 'The test code from Events Manager › Test events (letters and numbers).']);
        }
        [$ok, , $retry] = RateLimiter::hit('capitest:' . ($ctx->user['id'] ?? 0), 5, 600);
        if (!$ok) {
            throw new HttpError(429, 'rate_limited', 'Five test events in 10 minutes is enough. Try again shortly.', ['retry_after' => $retry], ['Retry-After' => (string)$retry]);
        }
        $lead = trim((string)($req->str('lead_id', false, 20) ?? ''));
        $r = Capi::test($code, $lead === '' ? null : $lead);
        Audit::record('meta_capi_test', 'setting', 'meta_capi_enabled', null, ['received' => $r['received']]);
        return $r;
    }

    private static function checkVersion(mixed $v): void
    {
        if (!is_int($v)) {
            throw HttpError::validation(['version' => 'Send the version you loaded.']);
        }
        if ($v !== JobState::adminVersion()) {
            throw HttpError::conflict(Status::build(), 'Someone just changed the Meta connection. Reload.');
        }
    }
}
