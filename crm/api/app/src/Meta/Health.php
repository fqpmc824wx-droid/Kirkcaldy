<?php
declare(strict_types=1);

namespace KD\Meta;

use KD\Core\Actor;
use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Db;
use KD\Domain\Flags;
use KD\Meta\Transport\TransportError;

/**
 * The hourly health check (META_INTEGRATION §4.3, Phase A part) and the owner's set-up calls (17.21–17.26).
 * Every app-token call carries `{app_id}|{app_secret}` in the Authorization header, never in the query.
 * Results become lights (meta_asset.status, meta_secret.check_*, meta_job) and, where something is broken,
 * one meta_down flag per cause (dedupe keys token, subscription, lead_access, token_expiry, capi_token).
 */
final class Health
{
    /** The scopes the Phase A system user token must have (§7.3). */
    public const SCOPES_A = ['leads_retrieval', 'pages_show_list', 'pages_read_engagement', 'pages_manage_metadata', 'pages_manage_ads', 'ads_read', 'ads_management', 'business_management'];
    /** The Page fields subscribed for the live phases (Phase A: leadgen only). */
    public const PAGE_FIELDS = ['leadgen'];

    /** @return array<string,string> */
    public static function run(bool $now = false): array
    {
        $out = [];
        if (!$now && !JobState::due('health')) {
            return ['health' => 'not_due'];
        }
        JobState::set('health', ['next_at' => Clock::now()->modify('+1 hour'), 'last_at' => Clock::now()]);
        $out['system_token'] = self::checkToken('system_user_token');
        $out['page_token'] = self::checkPageToken();
        $out['app_secret_required'] = self::checkAppSecretRequired();
        $out['subscription'] = self::checkSubscription(true);
        $out['app_subscriptions'] = self::checkAppSubscriptions();
        $out['forms'] = self::discoverForms();
        $out['lead_access'] = self::checkLeadAccess();
        $out['capi'] = Capi::checkToken();
        JobState::set('health', ['last_result' => mb_substr(implode(',', array_map(static fn($k, $v) => "$k=$v", array_keys($out), $out)), 0, 64)]);
        return $out;
    }

    /** debug_token for a stored token: valid, expiry, scopes (Phase A list). Writes the secret's check columns. */
    public static function checkToken(string $key): string
    {
        $token = Secrets::get($key);
        if ($token === null) {
            return 'not_set';
        }
        if (Assets::appId() === null || Secrets::get('app_secret') === null) {
            Secrets::setCheck($key, ['status' => 'unknown', 'detail' => 'Checked once the app id and app secret are in']);
            return 'waiting';
        }
        try {
            $d = Graph::get('/debug_token', [], ['input_token' => $token], 'app')['data']['data'] ?? [];
        } catch (GraphError $e) {
            Secrets::setCheck($key, ['status' => 'invalid', 'detail' => "Meta refused it ({$e->code()}). Check the app secret, or make a new token."]);
            self::tokenFlag("Meta refused the {$key} check. Check the app secret, or make a new token and paste it in Settings › Meta connection.");
            return 'invalid';
        } catch (TransportError | MetaNotReady $e) {
            return 'unreachable';
        }
        $scopes = array_values(array_filter((array)($d['scopes'] ?? []), 'is_string'));
        $exp = (int)($d['expires_at'] ?? 0);
        $expAt = $exp > 0 ? Clock::db((new \DateTimeImmutable('@' . $exp))->setTimezone(Clock::utc())) : null;
        $ends = $exp > 0 ? 'Ends ' . Clock::london(new \DateTimeImmutable('@' . $exp))->format('j M') : 'Never expires';
        if (($d['is_valid'] ?? false) !== true) {
            Secrets::setCheck($key, ['status' => 'invalid', 'detail' => 'Not valid any more. Make a new token and paste it here.', 'scopes' => implode(',', $scopes), 'expires_at' => $expAt]);
            self::tokenFlag("The Meta system user token isn't valid any more. Make a new token (Meta Business Settings › System users) and paste it in Settings › Meta connection.");
            return 'invalid';
        }
        if ($key === 'system_user_token') {
            $missing = array_values(array_diff(self::SCOPES_A, $scopes));
            if ($missing !== []) {
                Secrets::setCheck($key, ['status' => 'warn', 'detail' => "Missing '" . implode("', '", $missing) . "'. Make a new token with it ticked.", 'scopes' => implode(',', $scopes), 'expires_at' => $expAt]);
                self::tokenFlag("The system user token has lost '" . $missing[0] . "'. Make a new token (Meta Business Settings › System users) and paste it in Settings › Meta connection.");
                return 'scopes';
            }
        }
        if ($exp > 0 && $exp < Clock::now()->modify('+14 days')->getTimestamp()) {
            Secrets::setCheck($key, ['status' => 'warn', 'detail' => "$ends: make a new one soon", 'scopes' => implode(',', $scopes), 'expires_at' => $expAt]);
            Flags::raise('meta_down', ['assignee' => 'owner', 'dedupe_key' => 'token_expiry',
                'text' => "The Meta system user token ends on " . Clock::london(new \DateTimeImmutable('@' . $exp))->format('D j M') . '. Make a new one and paste it in Settings › Meta connection.']);
            return 'expiring';
        }
        Secrets::setCheck($key, ['status' => 'ok', 'detail' => $ends . ' · ' . count($scopes) . ' permissions', 'scopes' => implode(',', $scopes), 'expires_at' => $expAt]);
        Flags::resolveByKey('meta_down', 'token', 'The token check passed');
        return 'ok';
    }

    private static function tokenFlag(string $text): void
    {
        Flags::raise('meta_down', ['assignee' => 'owner', 'dedupe_key' => 'token', 'text' => $text]);
    }

    /** The Page token must be a valid PAGE token; if not, it is made again from the system user token. */
    public static function checkPageToken(): string
    {
        $page = Assets::page();
        if ($page === null || Secrets::get('page_token') === null || Assets::appId() === null || Secrets::get('app_secret') === null) {
            return 'not_set';
        }
        try {
            $d = Graph::get('/debug_token', [], ['input_token' => (string)Secrets::get('page_token')], 'app')['data']['data'] ?? [];
            if (($d['is_valid'] ?? false) === true && strtoupper((string)($d['type'] ?? '')) === 'PAGE') {
                Secrets::setCheck('page_token', ['status' => 'ok', 'detail' => 'Made from the system user token']);
                return 'ok';
            }
        } catch (GraphError) {
            // fall through: make it again
        } catch (TransportError | MetaNotReady) {
            return 'unreachable';
        }
        return self::derivePageToken((string)$page['external_id']) ? 'renewed' : 'invalid';
    }

    /** GET /{page}?fields=access_token with the system user token → the Page token (stored, never shown). */
    public static function derivePageToken(string $pageId): bool
    {
        if (Secrets::get('system_user_token') === null || Secrets::get('app_secret') === null) {
            return false; // not set up yet: nothing to make it from, and nothing broken to flag
        }
        try {
            $t = Graph::get('/{page}', ['page' => $pageId], ['fields' => 'access_token'], 'system')['data']['access_token'] ?? null;
        } catch (GraphError | TransportError | MetaNotReady) {
            $t = null;
        }
        if (!is_string($t) || $t === '') {
            if (Secrets::row('page_token') !== null) {
                Secrets::setCheck('page_token', ['status' => 'invalid', 'detail' => "Couldn't make the Page token. Check the system user has the Page."]);
            }
            Flags::raise('meta_down', ['assignee' => 'owner', 'dedupe_key' => 'token',
                'text' => "Lead Desk couldn't get the Page's token from Meta. Check the Lead Desk system user still has the Page (Business Settings › System users)."]);
            return false;
        }
        Secrets::put('page_token', $t, 'derived', ['status' => 'ok', 'detail' => 'Made from the system user token'], false);
        return true;
    }

    /** "Require app secret" must be on: one cheap call WITHOUT appsecret_proof has to be refused. */
    public static function checkAppSecretRequired(): string
    {
        $page = Assets::page();
        if ($page === null || Secrets::get('page_token') === null) {
            return 'not_set';
        }
        try {
            Graph::get('/{page}', ['page' => (string)$page['external_id']], ['fields' => 'id'], 'page', ['proof' => false]);
            JobState::set('app_secret_required', ['last_at' => Clock::now(), 'last_result' => 'off']);
            return 'off';
        } catch (GraphError) {
            JobState::set('app_secret_required', ['last_at' => Clock::now(), 'last_result' => 'on']);
            return 'on';
        } catch (TransportError | MetaNotReady) {
            return 'unreachable';
        }
    }

    /**
     * GET /{page}/subscribed_apps: our app with the full field list. Missing or short → POST the full list again
     * ($fix; it messages nobody), audited meta_resubscribe as system. A flag if that fails.
     */
    public static function checkSubscription(bool $fix): string
    {
        $page = Assets::page();
        $appId = Assets::appId();
        if ($page === null || $appId === null || Secrets::get('page_token') === null) {
            return 'not_set';
        }
        try {
            $rows = Graph::get('/{page}/subscribed_apps', ['page' => (string)$page['external_id']], [], 'page')['data']['data'] ?? [];
        } catch (GraphError $e) {
            Assets::touch((int)$page['id'], ['status' => 'down', 'status_detail' => "Couldn't check the Page subscription ({$e->code()})"]);
            return 'error';
        } catch (TransportError | MetaNotReady) {
            return 'unreachable';
        }
        $fields = [];
        foreach ((array)$rows as $r) {
            if (is_array($r) && (string)($r['id'] ?? '') === $appId) {
                $fields = array_values(array_filter((array)($r['subscribed_fields'] ?? []), 'is_string'));
            }
        }
        if (array_diff(self::PAGE_FIELDS, $fields) === []) {
            Assets::touch((int)$page['id'], ['status' => 'ok', 'status_detail' => 'Page subscribed', 'subscribed_fields' => implode(',', $fields), 'last_ok_at' => Clock::db()]);
            Flags::resolveByKey('meta_down', 'subscription', 'The Page is subscribed again');
            return 'ok';
        }
        if (!$fix) {
            Assets::touch((int)$page['id'], ['status' => 'down', 'status_detail' => 'Page not subscribed', 'subscribed_fields' => implode(',', $fields)]);
            return 'missing';
        }
        try {
            self::subscribe((string)$page['external_id']);
            Audit::record('meta_resubscribe', 'meta_asset', (string)$page['public_id'], ['subscribed_fields' => $fields], ['subscribed_fields' => self::PAGE_FIELDS], ['actor' => Actor::system()]);
            return 'resubscribed';
        } catch (\Throwable $e) {
            Assets::touch((int)$page['id'], ['status' => 'down', 'status_detail' => 'Page not subscribed', 'subscribed_fields' => implode(',', $fields)]);
            Flags::raise('meta_down', ['assignee' => 'owner', 'dedupe_key' => 'subscription',
                'text' => "Facebook sign-ups aren't reaching Lead Desk instantly: the Page isn't subscribed. Press Connect Page in Settings › Meta connection. The 5-minute check still runs."]);
            return 'failed';
        }
    }

    /** POST /{page}/subscribed_apps with the full field list. @return list<string> */
    public static function subscribe(string $pageId): array
    {
        Graph::post('/{page}/subscribed_apps', ['page' => $pageId], ['subscribed_fields' => implode(',', self::PAGE_FIELDS)], null, 'page', 'config');
        $page = Assets::get('page', $pageId);
        if ($page !== null) {
            Assets::touch((int)$page['id'], ['status' => 'ok', 'status_detail' => 'Page subscribed', 'subscribed_fields' => implode(',', self::PAGE_FIELDS), 'last_ok_at' => Clock::db()]);
        }
        Flags::resolveByKey('meta_down', 'subscription', 'The Page is subscribed again');
        return self::PAGE_FIELDS;
    }

    /** GET /{app}/subscriptions (app token in the header): the page object, active, with leadgen. */
    public static function checkAppSubscriptions(): string
    {
        $app = Assets::app();
        if ($app === null || Secrets::get('app_secret') === null) {
            return 'not_set';
        }
        try {
            $rows = Graph::get('/{app}/subscriptions', ['app' => (string)$app['external_id']], [], 'app')['data']['data'] ?? [];
        } catch (GraphError $e) {
            Assets::touch((int)$app['id'], ['status' => 'down', 'status_detail' => "Meta refused the app check ({$e->code()}). Check the app secret."]);
            return 'error';
        } catch (TransportError | MetaNotReady) {
            return 'unreachable';
        }
        foreach ((array)$rows as $r) {
            if (is_array($r) && ($r['object'] ?? null) === 'page' && ($r['active'] ?? false) === true) {
                $names = array_map(static fn($f) => is_array($f) ? (string)($f['name'] ?? '') : (string)$f, (array)($r['fields'] ?? []));
                if (in_array('leadgen', $names, true)) {
                    Assets::touch((int)$app['id'], ['status' => 'ok', 'status_detail' => 'Webhook set up for Page sign-ups', 'last_ok_at' => Clock::db()]);
                    return 'ok';
                }
            }
        }
        Assets::touch((int)$app['id'], ['status' => 'warn', 'status_detail' => "The app's Page webhook isn't set up for leadgen yet (App Dashboard › Webhooks)"]);
        return 'missing';
    }

    /**
     * A3: the known Page's forms. A new form is stored as Ignored and listed as "New form: Live, Test or Ignore?":
     * nothing is fetched from it until the owner picks Live (its earlier webhook ids wait as ignored_form).
     */
    public static function discoverForms(): string
    {
        $page = Assets::page();
        if ($page === null || Secrets::get('page_token') === null) {
            return 'not_set';
        }
        try {
            $rows = Graph::get('/{page}/leadgen_forms', ['page' => (string)$page['external_id']], ['fields' => 'id,name,status,created_time', 'limit' => 100], 'page')['data']['data'] ?? [];
        } catch (GraphError | TransportError | MetaNotReady) {
            return 'error';
        }
        $new = 0;
        foreach ((array)$rows as $f) {
            if (!is_array($f) || !is_string($f['id'] ?? null) || !preg_match('/^\d{1,32}$/', $f['id'])) {
                continue;
            }
            $cur = Assets::get('lead_form', $f['id']);
            $extra = Assets::extra($cur);
            $extra['meta_status'] = is_string($f['status'] ?? null) ? mb_substr($f['status'], 0, 20) : null;
            if ($cur === null) {
                $extra['new'] = true;
                $new++;
            }
            Assets::upsert('lead_form', $f['id'], [
                'name' => is_string($f['name'] ?? null) ? mb_substr($f['name'], 0, 190) : null,
                'parent_id' => (int)$page['id'], 'extra_json' => $extra,
            ] + ($cur === null ? ['mode' => 'ignored', 'status' => 'unknown'] : []));
        }
        foreach (Assets::forms() as $f) {
            if (in_array($f['mode'], ['live', 'test'], true) && $f['form_map_json'] === null) {
                self::formQuestions((string)$f['external_id']);
            }
        }
        return $new > 0 ? "$new new" : 'ok';
    }

    /** A4: the form's question keys → form_map_json (keys and types only, no personal data). */
    public static function formQuestions(string $formId): bool
    {
        try {
            $d = Graph::get('/{form}', ['form' => $formId], ['fields' => 'id,name,questions{key,label,type,options{key,value}}'], 'page')['data'];
        } catch (GraphError | TransportError | MetaNotReady) {
            return false;
        }
        $map = FormMap::fromQuestions(array_values(array_filter((array)($d['questions'] ?? []), 'is_array')));
        $f = Assets::get('lead_form', $formId);
        if ($f !== null) {
            Assets::touch((int)$f['id'], ['form_map_json' => \KD\Core\Json::encode($map === [] ? (object)[] : $map)]);
        }
        return true;
    }

    /** Lead access (Leads Access Manager): can_access_lead false → leads down, with Meta's fix in plain words. */
    public static function checkLeadAccess(): string
    {
        $page = Assets::page();
        $su = Db::one("SELECT external_id FROM meta_asset WHERE kind = 'system_user' ORDER BY id DESC LIMIT 1");
        $appId = Assets::appId();
        if ($page === null || $su === null || $appId === null || Secrets::get('page_token') === null) {
            return 'not_set';
        }
        if (!JobState::due('lead_access')) {
            return 'not_due';
        }
        $field = 'has_lead_access.user_id(' . $su['external_id'] . ').app_id(' . $appId . ')';
        try {
            $d = Graph::get('/{page}', ['page' => (string)$page['external_id']], ['fields' => $field], 'page')['data']['has_lead_access'] ?? null;
        } catch (GraphError | TransportError | MetaNotReady) {
            return 'error';
        }
        JobState::set('lead_access', ['next_at' => Clock::now()->modify('+1 day'), 'last_at' => Clock::now()]);
        if (is_array($d) && ($d['can_access_lead'] ?? true) === false) {
            JobState::set('lead_access', ['last_result' => 'no']);
            Flags::raise('meta_down', ['assignee' => 'owner', 'dedupe_key' => 'lead_access',
                'text' => "Meta won't let Lead Desk read sign-ups. Business Settings › Integrations › Leads access › the Page › CRMs: assign Lead Desk."]);
            return 'no';
        }
        JobState::set('lead_access', ['last_result' => 'ok']);
        Flags::resolveByKey('meta_down', 'lead_access', 'Lead access is back');
        return 'ok';
    }
}
