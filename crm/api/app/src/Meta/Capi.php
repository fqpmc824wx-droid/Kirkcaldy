<?php
declare(strict_types=1);

namespace KD\Meta;

use DateTimeImmutable;
use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Domain\Flags;
use KD\Domain\Hours;
use KD\Domain\Leads;
use KD\Domain\Settings;
use KD\Meta\Transport\TransportError;

/**
 * "Share lead quality with Meta" (META_INTEGRATION §11, CONTRACT §17.6): tell Meta what happened to each
 * lead-form sign-up, so Meta can optimise for conversion leads. Owner switch, default OFF.
 *
 *   POST /v27.0/{dataset_id}/events  {"data":[{event_name, event_time, action_source:"system_generated", event_id,
 *        user_data:{lead_id:<Meta's lead id, an integer>}, custom_data:{event_source:"crm", lead_event_source:"Kirkcaldy Lead Desk"}}]}
 *
 * That is ALL that goes: Meta's own lead id and the stage. Never a name, number, email, date of birth, address,
 * note or health detail. Never for the Practice Patient, test data, erased or merged people, or anyone without a
 * Meta lead id. The token (made in Events Manager) is a write-only meta_secret; it belongs to Meta's own
 * Conversions API app, so no appsecret_proof goes with it.
 *
 * Mechanics: a scan of the sign-ups that changed (lead or main person updated since the last minute) works out
 * each person's funnel facts and queues any stage not queued yet (one row per Meta lead id and stage, so each is
 * sent once; a deterministic event_id lets Meta drop repeats too). Switching on runs the same scan over everyone
 * once (the backfill: each person's current stage history, once). The minute cron sends in batches of 20 with
 * backoff (1, 5, 15, 60, 240 minutes, then 6-hourly) and dead-letters after 8 tries. Off production nothing
 * leaves the server (SendGuard; tests use the fake Graph server). Meta refuses events more than 7 days old, so
 * an older stage is not sent (cancelled `too_old`).
 *
 * Undo: a stage that Undo can still take back (10 s + grace) is not queued until its window has closed, and
 * every row is checked again at send time, so an undone outcome or Got details never reaches Meta (`undone`).
 * Sent rows are kept as long as the person is (ids and the stage only): they are what keeps each stage to once.
 */
final class Capi
{
    /** Stable custom event names (Events Manager shows them; Meta optimises for "Details complete"). */
    public const EVENTS = [
        'signed_up' => 'Signed up',
        'details_complete' => 'Details complete',
        'not_interested' => 'Not interested',
        'wrong_number' => 'Wrong number',
        'booked' => 'Booked',
    ];
    public const LEAD_EVENT_SOURCE = 'Kirkcaldy Lead Desk';
    public const DATASET_DEFAULT = '1640383664300956';
    public const MAX_AGE_DAYS = 7;
    public const BATCH = 20;
    public const DEAD_AFTER = 8;
    /** A made-up lead id for "Send test event": the test never carries a real person's id. */
    public const TEST_LEAD_ID = '100000000000000';
    /**
     * What a Meta lead id looks like: 15–17 digits, no leading zero. Never a UK phone number in any form
     * (11 digits with a leading 0, 12 in E.164, 14 with 00), a date of birth or a sheet row, so a mis-mapped
     * sheet column can't put a person's number on the wire as user_data.lead_id.
     */
    public const LEAD_ID_RE = '/^[1-9]\d{14,16}$/';
    /** Seconds after an action before its stage is queued: Undo's window, its grace and a margin. */
    public const UNDO_HOLD_SECONDS = \KD\Domain\Undo::WINDOW_SECONDS + \KD\Domain\Undo::GRACE_SECONDS + 3;
    /** A stage time within this many seconds of an imported lead's creation is the import's stamp, not real. */
    public const IMPORT_STAMP_SECONDS = 120;

    public static function enabled(): bool
    {
        return Settings::get('meta_capi_enabled', false) === true;
    }

    public static function datasetId(): ?string
    {
        $d = Settings::get('meta_capi_dataset_id', self::DATASET_DEFAULT);
        return is_string($d) && preg_match('/^\d{5,32}$/', $d) ? $d : null;
    }

    /** Deterministic: the same person and stage always give the same id (dedupe here and at Meta). */
    public static function eventId(string $metaLeadId, string $stage): string
    {
        return substr(hash('sha256', 'kd-capi-v1:' . $metaLeadId . ':' . $stage), 0, 32);
    }

    /**
     * Why a sign-up may not be shared, or null if it may.
     * @param array<string,mixed>|null $lead
     */
    public static function excluded(?array $lead): ?string
    {
        if ($lead === null) {
            return 'gone';
        }
        if ($lead['erased_at'] !== null) {
            return 'erased';
        }
        if ((int)$lead['is_practice'] === 1) {
            return 'practice';
        }
        if ($lead['merged_into_id'] !== null) {
            return 'merged';
        }
        $id = $lead['meta_lead_id'];
        if (!is_string($id) || !preg_match(self::LEAD_ID_RE, $id)) {
            return 'no_meta_lead';
        }
        // Test data: a lead from a Test form or a Lead Ads Testing Tool lead never becomes a person, but a test
        // sign-up can still reach Lead Desk through the sheet: organic, no ad and an example.com email (A5).
        $intake = Db::one('SELECT status, form_id FROM meta_lead_intake WHERE leadgen_id = :g', ['g' => $id]);
        if ($intake !== null && $intake['status'] === 'erased') {
            return 'erased';
        }
        if ($intake !== null && in_array($intake['status'], ['ignored_test', 'sample'], true)) {
            return 'test';
        }
        if ($intake !== null) {
            $form = Assets::get('lead_form', (string)$intake['form_id']);
            if ($form !== null && $form['mode'] === 'test') {
                return 'test';
            }
        }
        $email = strtolower((string)(Leads::email($lead) ?? ''));
        if (($lead['ad_id'] === null || $lead['ad_id'] === '') && (str_ends_with($email, '@example.com') || str_ends_with($email, '.example.com'))) {
            return 'test';
        }
        // Meta's Lead Ads Testing Tool fills every field with "<test lead: dummy data for …>" and test@fb.com
        // (FormMap treats the same values as test on the webhook path); such a lead can reach us via the sheet.
        if (preg_match('/test lead|dummy data/i', (string)\KD\Domain\Names::lead($lead)['name']) || $email === 'test@fb.com') {
            return 'test';
        }
        return null;
    }

    /**
     * A sign-up's funnel stages so far, each with the time it happened (no personal values).
     * @return array<string,DateTimeImmutable>
     */
    public static function facts(array $lead): array
    {
        $f = ['signed_up' => Clock::fromDb((string)$lead['signed_up_at'])];
        $main = Db::one("SELECT dob_enc IS NOT NULL AS has_dob, address_line1_enc IS NOT NULL AS has_line1, details_taken_at, updated_at
                           FROM person WHERE lead_id = :l AND role = 'main' AND erased_at IS NULL LIMIT 1", ['l' => (int)$lead['id']]);
        if ($main !== null && (int)$main['has_dob'] === 1 && (int)$main['has_line1'] === 1) {
            $f['details_complete'] = Clock::fromDb($main['details_taken_at'] ?? null) ?? Clock::fromDb((string)$main['updated_at']);
        }
        if ($lead['stage'] === 'lost' && !in_array($lead['lost_reason'], ['duplicate', 'couldnt_reach'], true)) {
            $f['not_interested'] = Clock::fromDb($lead['lost_at'] ?? null) ?? Clock::fromDb((string)$lead['stage_entered_at']);
        }
        $wrong = Db::val("SELECT MIN(at) FROM activity WHERE lead_id = :l AND outcome = 'wrong_number' AND undone_at IS NULL", ['l' => (int)$lead['id']])
            ?? Db::val("SELECT created_at FROM lead_tag WHERE lead_id = :l AND tag_key = 'wrong_number'", ['l' => (int)$lead['id']]);
        if ($wrong !== null) {
            $f['wrong_number'] = Clock::fromDb((string)$wrong);
        }
        // Booked only once booking mode exists, and only for a booking made after it started (an imported
        // "Booked in" from the prototype is not one).
        if ($lead['stage'] === 'booked' && Settings::get('practice_mode', 'waiting_list') === 'booking') {
            $entered = Clock::fromDb((string)$lead['stage_entered_at']);
            $since = Clock::fromDb(Db::val("SELECT updated_at FROM setting WHERE setting_key = 'practice_mode'"));
            if ($entered !== null && ($since === null || $entered >= $since)) {
                $f['booked'] = $entered;
            }
        }
        $f = array_filter($f, static fn($t) => $t !== null);
        // Imported from the prototype (Sunday's import): the import stamps a later stage with the moment of the
        // import, not when it happened, so only "Signed up" (whose real time the sheet kept) goes for those.
        if (($lead['import_ref'] ?? null) !== null && ($made = Clock::fromDb((string)$lead['created_at'])) !== null) {
            $cut = $made->modify('+' . self::IMPORT_STAMP_SECONDS . ' seconds');
            $f = array_filter($f, static fn($t, $stage) => $stage === 'signed_up' || $t > $cut, ARRAY_FILTER_USE_BOTH);
        }
        return $f;
    }

    /** Queue the stages of one sign-up not queued yet. @return int rows added */
    public static function queueLead(array $lead, string $origin): int
    {
        if (self::excluded($lead) !== null) {
            return 0;
        }
        $n = 0;
        $now = Clock::db();
        $hold = Clock::now()->modify('-' . self::UNDO_HOLD_SECONDS . ' seconds');
        foreach (self::facts($lead) as $stage => $at) {
            // Still inside Undo's window: wait. The next scan overlaps the last by a minute, so it picks it up.
            if ($stage !== 'signed_up' && $at > $hold) {
                continue;
            }
            $eid = self::eventId((string)$lead['meta_lead_id'], $stage);
            // A stage that was undone before it went, and has now happened again, goes after all (once).
            $n += Db::exec(
                "UPDATE meta_capi_event SET status = 'queued', cancel_reason = NULL, attempts = 0, event_time = :t, origin = :o, next_try_at = :n, updated_at = :n2
                  WHERE event_id = :e AND status = 'cancelled' AND cancel_reason = 'undone'",
                ['t' => Clock::db($at), 'o' => $origin, 'n' => $now, 'n2' => $now, 'e' => $eid]
            );
            $n += Db::exec(
                'INSERT INTO meta_capi_event (event_id, lead_id, meta_lead_id, stage, event_time, origin, status, attempts, next_try_at, created_at, updated_at)
                 VALUES (:e, :l, :m, :s, :t, :o, \'queued\', 0, :n, :n2, :n3) ON DUPLICATE KEY UPDATE id = id',
                ['e' => $eid, 'l' => (int)$lead['id'], 'm' => (string)$lead['meta_lead_id'],
                    's' => $stage, 't' => Clock::db($at), 'o' => $origin, 'n' => $now, 'n2' => $now, 'n3' => $now]
            );
        }
        return $n;
    }

    /** Switching on: the one-off backfill (each sign-up's current stage history, once) starts at the next minute. */
    public static function startBackfill(): void
    {
        JobState::set('capi_backfill', ['last_at' => Clock::now(), 'last_result' => 'cursor:0', 'next_at' => null]);
    }

    /**
     * The minute's scan: the backfill while it runs, then the sign-ups changed since the last scan.
     * @return array<string,int|string>
     */
    public static function scan(float $deadline): array
    {
        if (!self::enabled()) {
            return ['scan' => 'off'];
        }
        $live = 'l.meta_lead_id IS NOT NULL AND l.is_practice = 0 AND l.erased_at IS NULL AND l.merged_into_id IS NULL';
        $bf = JobState::get('capi_backfill');
        if (is_string($bf['last_result']) && str_starts_with($bf['last_result'], 'cursor:')) {
            $cursor = (int)substr($bf['last_result'], 7);
            $ids = array_map('intval', array_column(Db::all("SELECT l.id FROM `lead` l WHERE $live AND l.id > :c ORDER BY l.id LIMIT 200", ['c' => $cursor]), 'id'));
            $added = 0;
            foreach ($ids as $id) {
                if (microtime(true) > $deadline) {
                    break;
                }
                $l = Leads::byId($id);
                $added += $l === null ? 0 : self::queueLead($l, 'backfill');
                $cursor = $id;
            }
            if ($ids === [] || count($ids) < 200 && $cursor === end($ids)) {
                // Done: later changes are picked up from the moment the backfill started.
                JobState::set('capi_backfill', ['last_result' => 'done', 'next_at' => Clock::now()]);
                JobState::set('capi_scan', ['last_at' => $bf['last_at'] ?? Clock::now()]);
            } else {
                JobState::set('capi_backfill', ['last_result' => 'cursor:' . $cursor]);
            }
            return ['backfill' => $added];
        }
        $start = Clock::now();
        $since = JobState::get('capi_scan')['last_at'] ?? $start->modify('-1 day');
        $w = Clock::db($since->modify('-60 seconds'));
        $ids = array_map('intval', array_column(Db::all(
            "SELECT DISTINCT l.id FROM `lead` l LEFT JOIN person p ON p.lead_id = l.id AND p.role = 'main'
              WHERE $live AND (l.updated_at >= :w OR l.created_at >= :w2 OR p.updated_at >= :w3) ORDER BY l.id LIMIT 2000",
            ['w' => $w, 'w2' => $w, 'w3' => $w]
        ), 'id'));
        $added = 0;
        foreach ($ids as $id) {
            $l = Leads::byId($id);
            $added += $l === null ? 0 : self::queueLead($l, 'live');
        }
        JobState::set('capi_scan', ['last_at' => $start, 'last_result' => count($ids) . ' looked at']);
        return ['queued' => $added];
    }

    /** @return array<string,mixed> one event as Meta wants it: the Meta lead id and the stage, nothing else */
    public static function payload(string $metaLeadId, string $stage, DateTimeImmutable $at, string $eventId): array
    {
        if (!preg_match(self::LEAD_ID_RE, $metaLeadId) || !isset(self::EVENTS[$stage])) {
            throw new \LogicException('capi: refusing a payload that is not a Meta lead id and a stage');
        }
        return [
            'event_name' => self::EVENTS[$stage],
            'event_time' => $at->getTimestamp(),
            'action_source' => 'system_generated',
            'event_id' => $eventId,
            'user_data' => ['lead_id' => (int)$metaLeadId],
            'custom_data' => ['event_source' => 'crm', 'lead_event_source' => self::LEAD_EVENT_SOURCE],
        ];
    }

    /**
     * Send what is due. Never while the switch is off.
     * @return array<string,int|string>
     */
    public static function send(float $deadline): array
    {
        if (!self::enabled()) {
            return ['send' => 'off'];
        }
        $dataset = self::datasetId();
        if ($dataset === null || Secrets::get('capi_token') === null) {
            return ['send' => 'not_set_up'];
        }
        if (!JobState::due('capi_throttle')) {
            return ['send' => 'throttled']; // Meta asked us to slow down: nothing goes until the hold ends
        }
        $now = Clock::now();
        // A batch whose answer never came back (the lease ran out) goes again: Meta drops repeats by event_id.
        Db::exec("UPDATE meta_capi_event SET status = 'failed', lease_until = NULL, updated_at = :n WHERE status = 'sending' AND lease_until < :t", ['n' => Clock::db(), 't' => Clock::db()]);
        $out = ['sent' => 0, 'failed' => 0, 'cancelled' => 0];
        while (microtime(true) < $deadline) {
            $rows = Db::all("SELECT * FROM meta_capi_event WHERE status IN ('queued','failed') AND next_try_at <= :n ORDER BY attempts, event_time, id LIMIT " . self::BATCH, ['n' => Clock::db()]);
            if ($rows === []) {
                break;
            }
            // A row that failed before goes on its own, so one bad event can't hold the rest back.
            if ((int)$rows[0]['attempts'] > 0) {
                $rows = [$rows[0]];
            } else {
                $rows = array_values(array_filter($rows, static fn($r) => (int)$r['attempts'] === 0));
            }
            $batch = [];
            foreach ($rows as $r) {
                $lead = Leads::byId((int)$r['lead_id']);
                $why = self::excluded($lead);
                if ($why === null && (string)$lead['meta_lead_id'] !== (string)$r['meta_lead_id']) {
                    $why = 'changed';
                }
                // Still true? An outcome or Got details undone after it was queued never goes.
                if ($why === null && !isset(self::facts($lead)[(string)$r['stage']])) {
                    $why = 'undone';
                }
                $at = Clock::fromDb((string)$r['event_time']);
                if ($why === null && $at < $now->modify('-' . self::MAX_AGE_DAYS . ' days')) {
                    $why = 'too_old';
                }
                if ($why !== null) {
                    Db::exec("UPDATE meta_capi_event SET status = 'cancelled', cancel_reason = :c, updated_at = :n WHERE id = :id", ['c' => $why, 'n' => Clock::db(), 'id' => (int)$r['id']]);
                    $out['cancelled']++;
                    continue;
                }
                $batch[] = $r;
            }
            if ($batch === []) {
                continue;
            }
            $ids = array_map(static fn($r) => (int)$r['id'], $batch);
            $in = implode(',', $ids);
            Db::exec("UPDATE meta_capi_event SET status = 'sending', lease_until = :l, updated_at = :n WHERE id IN ($in)", ['l' => Clock::db(Clock::now()->modify('+2 minutes')), 'n' => Clock::db()]);
            $data = array_map(static fn($r) => self::payload((string)$r['meta_lead_id'], (string)$r['stage'], Clock::fromDb((string)$r['event_time']), (string)$r['event_id']), $batch);
            try {
                $res = Graph::post('/{dataset}/events', ['dataset' => $dataset], [], ['data' => $data], 'capi', 'capi');
                $received = (int)($res['data']['events_received'] ?? count($data));
                Db::exec("UPDATE meta_capi_event SET status = 'sent', sent_at = :t, lease_until = NULL, last_error = NULL, updated_at = :n WHERE id IN ($in)", ['t' => Clock::db(), 'n' => Clock::db()]);
                $out['sent'] += count($batch);
                JobState::set('capi_send', ['last_at' => Clock::now(), 'last_result' => $received . ' received']);
                Flags::resolveByKey('meta_down', 'capi_token', 'Lead quality is reaching Meta again');
            } catch (GraphError $e) {
                if ($e->isThrottle()) {
                    // Rate limited: stop for now and try again in 15 minutes. Not a try, so a long throttle can't
                    // dead-letter real events.
                    Db::exec("UPDATE meta_capi_event SET status = 'queued', lease_until = NULL, next_try_at = :t, last_error = :e, updated_at = :n WHERE id IN ($in)",
                        ['t' => Clock::db(Clock::now()->modify('+15 minutes')), 'e' => $e->code(), 'n' => Clock::db()]);
                    JobState::set('capi_error', ['last_at' => Clock::now(), 'last_result' => $e->code()]);
                    JobState::set('capi_throttle', ['next_at' => Clock::now()->modify('+15 minutes'), 'last_at' => Clock::now(), 'last_result' => $e->code()]);
                    $out['throttled'] = count($batch);
                    break;
                }
                self::failBatch($batch, $e->code());
                $out['failed'] += count($batch);
                if ($e->isAuth()) {
                    Flags::raise('meta_down', ['assignee' => 'owner', 'dedupe_key' => 'capi_token',
                        'text' => 'Meta refused the Conversions API token, so lead quality isn\'t reaching Meta. Make a new token in Events Manager and paste it in Settings › Meta connection.']);
                    break;
                }
                if ($e->httpStatus >= 500) {
                    break; // Meta is having trouble: the rest wait for the next minute
                }
            } catch (TransportError $e) {
                self::failBatch($batch, 'net:' . $e->kind);
                $out['failed'] += count($batch);
                break;
            } catch (HttpError $e) {
                // The send guard: nothing leaves this server. Leave them waiting.
                Db::exec("UPDATE meta_capi_event SET status = 'queued', lease_until = NULL, updated_at = :n WHERE id IN ($in)", ['n' => Clock::db()]);
                JobState::set('capi_error', ['last_at' => Clock::now(), 'last_result' => 'guard:' . $e->errorCode]);
                break;
            } catch (MetaNotReady $e) {
                Db::exec("UPDATE meta_capi_event SET status = 'queued', lease_until = NULL, updated_at = :n WHERE id IN ($in)", ['n' => Clock::db()]);
                break;
            }
        }
        return $out;
    }

    /** @param list<array<string,mixed>> $batch */
    private static function failBatch(array $batch, string $code): void
    {
        foreach ($batch as $r) {
            $a = min(250, (int)$r['attempts'] + 1);
            $dead = $a >= self::DEAD_AFTER;
            Db::exec(
                'UPDATE meta_capi_event SET status = :s, attempts = :a, last_error = :e, next_try_at = :t, lease_until = NULL, updated_at = :n WHERE id = :id',
                ['s' => $dead ? 'dead' : 'failed', 'a' => $a, 'e' => mb_substr($code, 0, 64), 't' => Clock::db(Leadgen::backoff($a)), 'n' => Clock::db(), 'id' => (int)$r['id']]
            );
            if ($dead) {
                Flags::raise('meta_down', ['assignee' => 'owner', 'dedupe_key' => 'capi_dead',
                    'text' => 'Some lead-quality updates could not be sent to Meta after 8 tries. Check Settings › Meta connection.']);
            }
        }
        JobState::set('capi_error', ['last_at' => Clock::now(), 'last_result' => mb_substr($code, 0, 64)]);
    }

    /**
     * "Send test event" with Meta's test_event_code (Events Manager › Test events). A made-up lead id, the
     * "Signed up" stage, nothing else. Works while the switch is off (it shares nobody's data).
     * @return array{received:int, at:string}
     */
    public static function test(string $code, ?string $leadId = null): array
    {
        $leadId = $leadId === null || $leadId === '' ? self::TEST_LEAD_ID : $leadId;
        if (!preg_match(self::LEAD_ID_RE, $leadId)) {
            throw HttpError::validation(['lead_id' => 'A Meta lead id: 15 to 17 digits, e.g. a lead from the Lead Ads Testing Tool.']);
        }
        $dataset = self::datasetId();
        if ($dataset === null) {
            throw HttpError::rule('not_allowed_now', 'Set the dataset id first.');
        }
        if (Secrets::get('capi_token') === null) {
            throw HttpError::rule('not_allowed_now', 'Paste the Conversions API token first.');
        }
        $ev = self::payload($leadId, 'signed_up', Clock::now(), 'kd-test-' . bin2hex(random_bytes(8)));
        try {
            $res = Graph::post('/{dataset}/events', ['dataset' => $dataset], [], ['data' => [$ev], 'test_event_code' => $code], 'capi', 'capi');
        } catch (GraphError $e) {
            JobState::set('capi_test', ['last_at' => Clock::now(), 'last_result' => 'refused:' . $e->code()]);
            $why = $e->userText !== null ? ' Meta says: ' . $e->userText : '';
            $trace = $e->fbtrace !== null ? ' (fbtrace ' . $e->fbtrace . ')' : '';
            $hint = $e->isAuth() ? ' Check the token and the dataset id.' : ' The token works; Meta did not like the event itself.';
            throw HttpError::rule('meta_refused', 'Meta refused the test event (' . $e->code() . ').' . $why . $trace . $hint);
        } catch (TransportError) {
            throw new HttpError(503, 'meta_unavailable', "Can't reach Meta right now. Nothing was sent. Try again later.");
        } catch (MetaNotReady) {
            throw HttpError::rule('not_allowed_now', 'Paste the Conversions API token first.');
        }
        $received = (int)($res['data']['events_received'] ?? 0);
        JobState::set('capi_test', ['last_at' => Clock::now(), 'last_result' => "received:$received"]);
        if ($received > 0 && (Secrets::row('capi_token')['check_status'] ?? '') !== 'ok') {
            Secrets::setCheck('capi_token', ['status' => 'ok', 'detail' => 'Meta took the last test event']);
        }
        return ['received' => $received, 'at' => (string)Clock::isoOf(Clock::now())];
    }

    /** Hourly (and on save): the token can read the dataset. */
    public static function checkToken(): string
    {
        $dataset = self::datasetId();
        if (Secrets::get('capi_token') === null || $dataset === null) {
            return 'not_set';
        }
        try {
            $d = Graph::get('/{dataset}', ['dataset' => $dataset], ['fields' => 'id,name'], 'capi')['data'];
        } catch (GraphError $e) {
            if ($e->isAuth()) {
                Secrets::setCheck('capi_token', ['status' => 'invalid', 'detail' => "Meta refused it for this dataset ({$e->code()}). Make a new one in Events Manager."]);
                return 'invalid';
            }
            // Not a token problem (e.g. 100: an Events Manager token may send events but not read the dataset):
            // don't call it refused. "Send test event" is the real check.
            $tested = str_starts_with((string)(JobState::get('capi_test')['last_result'] ?? ''), 'received:');
            Secrets::setCheck('capi_token', $tested
                ? ['status' => 'ok', 'detail' => 'Meta took the last test event']
                : ['status' => 'unknown', 'detail' => "Saved. Meta won't show the dataset name to this token ({$e->code()}), which is normal; use Send test event to check it."]);
            return $tested ? 'ok' : 'unchecked';
        } catch (TransportError | MetaNotReady) {
            return 'unreachable';
        }
        $name = is_string($d['name'] ?? null) ? mb_substr($d['name'], 0, 80) : $dataset;
        Secrets::setCheck('capi_token', ['status' => 'ok', 'detail' => 'Dataset ' . $name]);
        return 'ok';
    }

    /** Erasure: a person who was erased leaves nothing behind here (queued or sent). @return int rows removed */
    public static function forgetLead(int $leadId): int
    {
        return Db::exec('DELETE FROM meta_capi_event WHERE lead_id = :l', ['l' => $leadId]);
    }

    /** @return array<string,mixed> the CAPI block of MetaStatus, plus its light under 'area' */
    public static function status(): array
    {
        $on = self::enabled();
        $tok = Secrets::row('capi_token');
        $tokSet = $tok !== null && Secrets::has('capi_token');
        $sent = JobState::get('capi_send');
        $err = JobState::get('capi_error');
        $test = JobState::get('capi_test');
        $bf = JobState::get('capi_backfill');
        $waiting = (int)Db::val("SELECT COUNT(*) FROM meta_capi_event WHERE status IN ('queued','failed','sending')");
        $dead = (int)Db::val("SELECT COUNT(*) FROM meta_capi_event WHERE status = 'dead'");
        $sent24 = (int)Db::val("SELECT COUNT(*) FROM meta_capi_event WHERE status = 'sent' AND sent_at >= :t", ['t' => Clock::db(Clock::now()->modify('-24 hours'))]);
        $hm = static fn(?DateTimeImmutable $t): string => $t === null ? 'never' : Hours::dayInline($t) . ' ' . Hours::hm($t);
        $errorNewer = $err['last_at'] !== null && ($sent['last_at'] === null || $err['last_at'] > $sent['last_at']);
        $light = match (true) {
            !$on => 'off',
            !$tokSet || ($tok['check_status'] ?? '') === 'invalid' => 'down',
            $dead > 0 || $errorNewer => 'warn',
            default => 'ok',
        };
        $area = [
            'key' => 'capi', 'light' => $light, 'label' => 'Lead quality to Meta',
            'detail' => $on ? 'Last sent ' . $hm($sent['last_at']) . " · $waiting waiting · last error " . ($err['last_at'] === null ? 'none' : $hm($err['last_at']) . ' (' . $err['last_result'] . ')') : 'Off',
            'fix' => !$on ? null : (!$tokSet ? 'Paste the Conversions API token from Events Manager.' : ($light === 'ok' ? null : 'Check the Conversions API token and the dataset id, then press Send test event.')),
        ];
        return [
            'area' => $area,
            'enabled' => $on,
            'dataset_id' => self::datasetId(),
            'token_set' => $tokSet,
            'events' => array_values(self::EVENTS),
            'last_sent_at' => Clock::isoOf($sent['last_at']),
            'last_error' => $err['last_at'] === null ? null : ['at' => Clock::isoOf($err['last_at']), 'code' => (string)$err['last_result']],
            'waiting' => $waiting,
            'dead' => $dead,
            'sent_24h' => $sent24,
            'backfill' => $bf['last_result'] === null ? null : (str_starts_with((string)$bf['last_result'], 'cursor:') ? 'running' : 'done'),
            'last_test' => $test['last_at'] === null ? null : ['at' => Clock::isoOf($test['last_at']), 'result' => (string)$test['last_result']],
        ];
    }
}
