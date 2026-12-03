<?php
declare(strict_types=1);

namespace KDTest;

/**
 * The fake Graph server (META_INTEGRATION §8.2). TEST ONLY: never shipped (tools/package.py refuses tests/).
 * One route table, used two ways:
 *   - over HTTP: php -S 127.0.0.1:<port> api/tests/fake_graph/router.php, with KD_FAKE_GRAPH_DIR set and
 *     meta.graph_base = http://127.0.0.1:<port> in the instance's secret.php (env test);
 *   - in-process: new KD\Meta\Transport\FakeTransport([FakeGraph::class, 'handle']).
 * State lives in <dir>/fake-graph-state.json (tests edit it with FakeGraph::update()); every call is appended to
 * <dir>/fake-graph.log (method, path, which kind of token, whether an appsecret_proof came, and for POSTs the
 * JSON body), so the tests can see exactly what left Lead Desk. Token VALUES are never written to the log.
 *
 * Like Meta with "Require app secret" on, it refuses any call without a correct appsecret_proof (except the
 * app token, which is header only, and the Conversions API token, which belongs to Meta's own app), answers
 * only /v27.0/… paths, and refuses any token that doesn't start TEST_. Scripted: lead 444444444444 → 100/33,
 * token TEST_expired → 190, usage_pct → X-Business-Use-Case-Usage, fail.<route> → a chosen error.
 */
final class FakeGraph
{
    public const APP_ID = '900000000000001';
    public const PAGE_ID = '900000000000101';
    public const OTHER_PAGE_ID = '900000000000102';
    public const FORM_LIVE = '3049644222050365';
    public const FORM_TEST = '900000000000201';
    public const FORM_NEW = '900000000000202';
    public const SYSTEM_USER_ID = '900000000000301';
    public const IG_ID = '900000000000401';
    public const DATASET = '1640383664300956';
    public const SCOPES = ['leads_retrieval', 'pages_show_list', 'pages_read_engagement', 'pages_manage_metadata', 'pages_manage_ads', 'ads_read', 'ads_management', 'business_management'];

    public static function dir(): string
    {
        $d = getenv('KD_FAKE_GRAPH_DIR');
        if (!is_string($d) || $d === '') {
            throw new \RuntimeException('KD_FAKE_GRAPH_DIR is not set');
        }
        return rtrim($d, '/');
    }

    public static function stateFile(): string
    {
        return self::dir() . '/fake-graph-state.json';
    }

    public static function logFile(): string
    {
        return self::dir() . '/fake-graph.log';
    }

    /** A fresh world: the clinic's app, Page, forms, ad account, dataset and freshly made fake secrets. */
    public static function reset(array $over = []): array
    {
        $secret = bin2hex(random_bytes(16));
        $state = [
            'app' => ['id' => self::APP_ID, 'secret' => $secret],
            'require_proof' => true,
            'tokens' => [],
            'handed_out' => [],
            'system_user' => ['id' => self::SYSTEM_USER_ID, 'name' => 'Lead Desk'],
            'pages' => [
                ['id' => self::PAGE_ID, 'name' => 'Kirkcaldy Dental & Implant Center', 'tasks' => ['ADVERTISE', 'ANALYZE', 'MODERATE']],
                ['id' => self::OTHER_PAGE_ID, 'name' => 'Another Example Page', 'tasks' => ['ANALYZE']],
            ],
            'ad_accounts' => [['id' => 'act_1207154818311419', 'name' => 'Kirkcaldy ads'], ['id' => 'act_900000000000999', 'name' => 'Another account']],
            'instagram' => [self::PAGE_ID => ['id' => self::IG_ID, 'username' => 'example_clinic']],
            'forms' => [self::PAGE_ID => [
                ['id' => self::FORM_LIVE, 'name' => 'Waiting list form', 'status' => 'ACTIVE', 'created_time' => '2026-11-01T09:00:00+0000'],
                ['id' => self::FORM_TEST, 'name' => 'TEST – Lead Desk (do not use)', 'status' => 'ACTIVE', 'created_time' => '2026-11-14T09:00:00+0000'],
            ]],
            'questions' => [
                self::FORM_LIVE => [
                    ['key' => 'full_name', 'label' => 'Full name', 'type' => 'FULL_NAME'],
                    ['key' => 'phone_number', 'label' => 'Phone number', 'type' => 'PHONE'],
                    ['key' => 'email', 'label' => 'Email', 'type' => 'EMAIL'],
                    ['key' => 'post_code', 'label' => 'Postcode', 'type' => 'POST_CODE'],
                    ['key' => 'how_many_people_would_you_like_to_add?', 'label' => 'How many people?', 'type' => 'CUSTOM'],
                    ['key' => 'who_is_this_for?', 'label' => 'Who is this for?', 'type' => 'CUSTOM'],
                ],
                self::FORM_TEST => [
                    ['key' => 'full_name', 'label' => 'Full name', 'type' => 'FULL_NAME'],
                    ['key' => 'phone_number', 'label' => 'Phone number', 'type' => 'PHONE'],
                    ['key' => 'email', 'label' => 'Email', 'type' => 'EMAIL'],
                    ['key' => 'post_code', 'label' => 'Postcode', 'type' => 'POST_CODE'],
                ],
            ],
            'leads' => [],
            'subscribed' => [],
            'app_subscriptions' => [['object' => 'page', 'active' => true, 'fields' => [['name' => 'leadgen', 'version' => 'v27.0']], 'callback_url' => 'https://team.example/api/meta/webhook']],
            'lead_access' => true,
            'usage_pct' => 0,
            'datasets' => [self::DATASET => ['id' => self::DATASET, 'name' => 'Kirkcaldy Dental – website']],
            'fail' => [],
        ];
        $state = array_replace_recursive($state, $over);
        self::save($state);
        @file_put_contents(self::logFile(), '');
        return $state;
    }

    public static function state(): array
    {
        $j = is_file(self::stateFile()) ? json_decode((string)file_get_contents(self::stateFile()), true) : null;
        return is_array($j) ? $j : self::reset();
    }

    public static function save(array $s): void
    {
        file_put_contents(self::stateFile(), json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    /** @param callable(array):array $fn */
    public static function update(callable $fn): array
    {
        $s = $fn(self::state());
        self::save($s);
        return $s;
    }

    /** A new fake token (type SYSTEM_USER | PAGE | CAPI), recorded so the tests can grep for every one. */
    public static function token(string $type, array $o = []): string
    {
        $t = 'TEST_' . strtolower($type) . '_' . bin2hex(random_bytes(12));
        self::update(static function (array $s) use ($t, $type, $o): array {
            $s['tokens'][$t] = ['type' => $type, 'valid' => true, 'scopes' => $o['scopes'] ?? ($type === 'CAPI' ? [] : self::SCOPES), 'expires_at' => $o['expires_at'] ?? 0];
            $s['handed_out'][] = $t;
            return $s;
        });
        return $t;
    }

    /** @return list<array<string,mixed>> */
    public static function log(): array
    {
        $out = [];
        foreach (is_file(self::logFile()) ? file(self::logFile(), FILE_IGNORE_NEW_LINES) : [] as $l) {
            $j = json_decode($l, true);
            if (is_array($j)) {
                $out[] = $j;
            }
        }
        return $out;
    }

    public static function clearLog(): void
    {
        @file_put_contents(self::logFile(), '');
    }

    /**
     * One request. @param array<string,string> $headers lower-cased
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    public static function handle(string $method, string $url, array $headers, ?string $body): array
    {
        $s = self::state();
        $path = (string)parse_url($url, PHP_URL_PATH);
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        $auth = (string)($headers['authorization'] ?? '');
        $tok = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : null;
        $kind = 'none';
        if ($tok !== null) {
            if (str_contains($tok, '|')) {
                $kind = $tok === $s['app']['id'] . '|' . $s['app']['secret'] ? 'app' : 'bad_app';
            } else {
                $kind = strtolower((string)($s['tokens'][$tok]['type'] ?? (str_starts_with($tok, 'TEST_') ? 'unknown' : 'not_test')));
            }
        }
        $entry = ['method' => $method, 'path' => $path, 'query_keys' => array_keys($q), 'auth' => $kind, 'proof' => isset($q['appsecret_proof'])];
        if ($method === 'POST') {
            $entry['body'] = $body === null ? null : (json_decode($body, true) ?? '(not json)');
        }
        if (isset($q['subscribed_fields'])) {
            $entry['subscribed_fields'] = $q['subscribed_fields'];
        }
        file_put_contents(self::logFile(), json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);

        if (!preg_match('#^/v27\.0(/.*)$#', $path, $m)) {
            return self::err(400, 2635, null, 'Unsupported version');
        }
        $p = $m[1];
        if (isset($q['access_token'])) {
            return self::err(400, 100, null, 'Tokens go in the header');
        }
        if (str_contains($p, 'NEVER_FOLLOW')) {
            return self::err(400, 100, null, 'paging.next was followed');
        }
        if ($tok === null) {
            return self::err(400, 104, null, 'An access token is required');
        }
        if ($kind === 'bad_app' || $kind === 'not_test') {
            return self::err(400, 190, null, 'Invalid OAuth access token');
        }
        if ($tok === 'TEST_expired' || $kind === 'unknown' || ($kind !== 'app' && ($s['tokens'][$tok]['valid'] ?? false) !== true)) {
            return self::err(400, 190, 463, 'Error validating access token');
        }
        // "Require app secret": the app token is header-only; the Conversions API token is another app's.
        if ($kind !== 'app' && $kind !== 'capi' && ($s['require_proof'] ?? true)) {
            $want = hash_hmac('sha256', $tok, $s['app']['secret']);
            if (!isset($q['appsecret_proof'])) {
                return self::err(400, 100, null, 'API calls from the server require an appsecret_proof argument');
            }
            if (!hash_equals($want, (string)$q['appsecret_proof'])) {
                return self::err(400, 104, null, 'Invalid appsecret_proof');
            }
        }
        if ($kind === 'capi' && isset($q['appsecret_proof'])) {
            return self::err(400, 100, null, 'Invalid appsecret_proof for this token');
        }
        $route = $method . ' ' . preg_replace('#/\d+#', '/{id}', $p);
        if (isset($s['fail'][$route])) {
            $f = $s['fail'][$route];
            return self::err((int)($f['status'] ?? 400), (int)$f['code'], isset($f['subcode']) ? (int)$f['subcode'] : null, 'scripted');
        }
        $usage = ['x-business-use-case-usage' => json_encode([self::PAGE_ID => [['type' => 'leadgen', 'call_count' => (int)$s['usage_pct'], 'total_cputime' => 1, 'total_time' => 1, 'estimated_time_to_regain_access' => (int)$s['usage_pct'] >= 75 ? 7 : 0]]])];
        $fields = (string)($q['fields'] ?? '');

        if ($method === 'GET' && $p === '/debug_token') {
            if ($kind !== 'app') {
                return self::err(400, 100, null, 'debug_token needs the app token in the header');
            }
            $t = (string)($q['input_token'] ?? '');
            $info = $s['tokens'][$t] ?? null;
            return self::ok(['data' => [
                'app_id' => $s['app']['id'], 'type' => $info['type'] ?? 'USER', 'is_valid' => $info !== null && ($info['valid'] ?? false) && $t !== 'TEST_expired',
                'expires_at' => (int)($info['expires_at'] ?? 0), 'scopes' => $info['scopes'] ?? [],
                'granular_scopes' => array_map(static fn($sc) => ['scope' => $sc], $info['scopes'] ?? []),
            ]]);
        }
        if ($method === 'GET' && $p === '/me') {
            return self::ok($s['system_user']);
        }
        if ($method === 'GET' && $p === '/me/accounts') {
            return self::ok(['data' => $s['pages']]);
        }
        if ($method === 'GET' && $p === '/me/adaccounts') {
            return self::ok(['data' => $s['ad_accounts']]);
        }
        if (!preg_match('#^/(\d+)(/[a-z_]+)?$#', $p, $pm)) {
            return self::err(400, 100, 33, 'Unsupported request');
        }
        $id = $pm[1];
        $edge = $pm[2] ?? '';
        $isPage = in_array($id, array_column($s['pages'], 'id'), true);
        if ($isPage) {
            if ($edge === '' && $method === 'GET') {
                if (str_contains($fields, 'access_token')) {
                    if ($kind !== 'system_user') {
                        return self::err(400, 200, null, 'Needs the system user token');
                    }
                    $pt = 'TEST_page_' . bin2hex(random_bytes(12));
                    $s = self::update(static function (array $st) use ($pt): array {
                        $st['tokens'][$pt] = ['type' => 'PAGE', 'valid' => true, 'scopes' => [], 'expires_at' => 0];
                        $st['handed_out'][] = $pt;
                        return $st;
                    });
                    return self::ok(['id' => $id, 'access_token' => $pt]);
                }
                if (str_contains($fields, 'instagram_business_account')) {
                    return self::ok(['id' => $id] + (isset($s['instagram'][$id]) ? ['instagram_business_account' => $s['instagram'][$id]] : []));
                }
                if (str_contains($fields, 'has_lead_access')) {
                    return self::ok(['id' => $id, 'has_lead_access' => ['can_access_lead' => (bool)$s['lead_access']] + ($s['lead_access'] ? [] : ['failure_reason' => 'CRM not assigned', 'failure_resolution' => 'Assign the CRM in Leads Access Manager'])]);
                }
                return self::ok(['id' => $id, 'name' => 'Page']);
            }
            if ($edge === '/leadgen_forms' && $method === 'GET') {
                return self::ok(['data' => $s['forms'][$id] ?? []]);
            }
            if ($edge === '/subscribed_apps') {
                if ($kind !== 'page') {
                    return self::err(400, 210, null, 'A Page token is required');
                }
                if ($method === 'POST') {
                    $f = array_values(array_filter(explode(',', (string)($q['subscribed_fields'] ?? ''))));
                    self::update(static function (array $st) use ($id, $f): array {
                        $st['subscribed'][$id] = [$st['app']['id'] => $f];
                        return $st;
                    });
                    return self::ok(['success' => true]);
                }
                $rows = [];
                foreach (($s['subscribed'][$id] ?? []) as $app => $f) {
                    $rows[] = ['id' => (string)$app, 'name' => 'Lead Desk', 'subscribed_fields' => $f];
                }
                return self::ok(['data' => $rows]);
            }
        }
        if ($id === $s['app']['id'] && $edge === '/subscriptions' && $method === 'GET') {
            if ($kind !== 'app') {
                return self::err(400, 102, null, 'The app token is required');
            }
            return self::ok(['data' => $s['app_subscriptions']]);
        }
        foreach ($s['forms'] as $pageId => $forms) {
            foreach ($forms as $form) {
                if ($form['id'] !== $id) {
                    continue;
                }
                if ($edge === '' && $method === 'GET') {
                    return self::ok(['id' => $id, 'name' => $form['name'], 'questions' => $s['questions'][$id] ?? []]);
                }
                if ($edge === '/leads' && $method === 'GET') {
                    $since = 0;
                    $filt = json_decode((string)($q['filtering'] ?? '[]'), true);
                    foreach ((array)$filt as $f) {
                        if (is_array($f) && ($f['field'] ?? '') === 'time_created' && ($f['operator'] ?? '') === 'GREATER_THAN') {
                            $since = (int)$f['value'];
                        }
                    }
                    $all = array_values(array_filter($s['leads'], static fn($l) => ($l['form_id'] ?? '') === $id && strtotime((string)$l['created_time']) > $since));
                    usort($all, static fn($a, $b) => strcmp((string)$b['created_time'], (string)$a['created_time']));
                    $limit = max(1, min(100, (int)($q['limit'] ?? 25)));
                    $limit = min($limit, (int)($s['page_size'] ?? 100));
                    $off = isset($q['after']) ? (int)base64_decode((string)$q['after']) : 0;
                    $slice = array_slice($all, $off, $limit);
                    $res = ['data' => array_map(static fn($l) => array_diff_key($l, ['form_id' => 1]), $slice)];
                    if ($off + $limit < count($all)) {
                        $after = base64_encode((string)($off + $limit));
                        $res['paging'] = ['cursors' => ['before' => base64_encode((string)$off), 'after' => $after],
                            'next' => 'http://127.0.0.1/v27.0/NEVER_FOLLOW/leads?after=' . $after];
                    }
                    return self::ok($res, 200, $usage);
                }
            }
        }
        if (isset($s['datasets'][$id])) {
            if ($kind !== 'capi') {
                return self::err(400, 200, null, 'The Conversions API token is required');
            }
            if ($edge === '' && $method === 'GET') {
                if (!empty($s['dataset_get_refused'])) { // an Events Manager token that may send but not read
                    return self::err(400, 100, 33, 'Unsupported get request. Object does not exist or cannot be loaded');
                }
                return self::ok($s['datasets'][$id]);
            }
            if ($edge === '/events' && $method === 'POST') {
                $j = json_decode((string)$body, true);
                if (!is_array($j) || !is_array($j['data'] ?? null) || $j['data'] === []) {
                    return self::err(400, 100, null, 'data is required');
                }
                foreach ($j['data'] as $ev) {
                    if (!is_array($ev) || !is_string($ev['event_name'] ?? null) || !is_int($ev['event_time'] ?? null) || ($ev['action_source'] ?? '') !== 'system_generated'
                        || !is_int($ev['user_data']['lead_id'] ?? null)) {
                        return self::err(400, 100, 2804050, 'Invalid event');
                    }
                    if (in_array((string)$ev['user_data']['lead_id'], (array)($s['refuse_lead_ids'] ?? []), true)) {
                        return self::err(400, 100, 2804036, 'Invalid parameter', ['error_user_title' => 'Lead ID not found',
                            'error_user_msg' => 'The lead_id does not belong to a lead form of this Page.']);
                    }
                }
                return self::ok(['events_received' => count($j['data']), 'messages' => [], 'fbtrace_id' => 'FAKE' . bin2hex(random_bytes(4))]);
            }
        }
        if (isset($s['leads'][$id]) && $edge === '' && $method === 'GET') {
            if ($kind !== 'page') {
                return self::err(400, 200, null, 'A Page token is required');
            }
            $l = $s['leads'][$id];
            return self::ok($l);
        }
        return self::err(400, 100, 33, 'Unsupported get request. Object does not exist or cannot be loaded');
    }

    private static function ok(array $data, int $status = 200, array $headers = []): array
    {
        return ['status' => $status, 'headers' => $headers + ['content-type' => 'application/json'], 'body' => (string)json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
    }

    private static function err(int $status, int $code, ?int $sub, string $msg, array $extra = []): array
    {
        $e = ['message' => $msg, 'type' => 'OAuthException', 'code' => $code, 'fbtrace_id' => 'FAKE' . bin2hex(random_bytes(4))] + $extra;
        if ($sub !== null) {
            $e['error_subcode'] = $sub;
        }
        return ['status' => $status, 'headers' => ['content-type' => 'application/json'], 'body' => (string)json_encode(['error' => $e])];
    }
}
