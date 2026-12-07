<?php
declare(strict_types=1);

namespace KD\Controllers;

use KD\Auth\Ctx;
use KD\Core\Audit;
use KD\Core\ChangeFeed;
use KD\Core\Config;
use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Request;
use KD\Core\Json;
use KD\Core\Schema;
use KD\Core\Ulid;
use KD\Domain\Activity;
use KD\Domain\Callbacks;
use KD\Domain\ContactIndex;
use KD\Domain\FreeText;
use KD\Domain\Details;
use KD\Domain\Flags;
use KD\Domain\Household;
use KD\Domain\Names;
use KD\Domain\Leads;
use KD\Domain\Outbox;
use KD\Domain\Phone;
use KD\Domain\Rules;
use KD\Domain\SignupBusy;
use KD\Domain\Signups;
use KD\Domain\Stops;
use KD\Domain\Text;
use KD\Domain\Views;

/**
 * Claude's endpoints under /api/v1 (CONTRACT §12, DESIGN §8). Token auth, scopes and
 * Idempotency-Key are enforced by the Kernel. Every write here is audited as
 * actor_type = claude. The Practice Patient is invisible to Claude (404, never in the feed).
 */
final class SyncController
{
    public const SOURCES = ['facebook', 'instagram', 'website', 'banner', 'leaflet', 'fbgroups', 'phone', 'walk_in', 'word_of_mouth', 'other'];
    public const STAGE_ALIASES = ['new' => 'new', 'waiting for reply' => 'awaiting', 'waiting' => 'awaiting', 'awaiting' => 'awaiting',
        'to call' => 'tocall', 'tocall' => 'tocall', 'call back' => 'callback', 'callback' => 'callback', 'on the list' => 'complete',
        'complete' => 'complete', 'booked in' => 'booked', 'booked' => 'booked', 'not going ahead' => 'lost', 'lost' => 'lost'];
    public const TAG_ALIASES = ['wrong number' => 'wrong_number', 'wrong_number' => 'wrong_number', 'asked about private' => 'asked_private',
        'asked_private' => 'asked_private', 'moved away' => 'moved_away', 'moved_away' => 'moved_away', 'duplicate' => 'duplicate',
        'phone not working: use email' => 'phone_not_working', 'phone_not_working' => 'phone_not_working'];

    // ------------------------------------------------------------------ 12.2.4 upsert
    // The sign-up logic lives in KD\Domain\Signups (moved there unchanged, META_INTEGRATION 0.7), the one door
    // shared with the Meta webhook and poll. Every batch runs under the sign-up lock (503 busy if it is held).
    public static function upsert(Request $req, Ctx $ctx): array
    {
        $leads = $req->json()['leads'] ?? null;
        if (!is_array($leads) || !array_is_list($leads) || $leads === [] || count($leads) > 100) {
            throw HttpError::validation(['leads' => '1 to 100 sign-ups.']);
        }
        self::createBudget($ctx, count($leads), false);
        $norm = [];
        $errors = [];
        foreach ($leads as $i => $u) {
            try {
                $norm[] = Signups::normalise(is_array($u) ? $u : [], "leads.$i");
            } catch (HttpError $e) {
                $errors += $e->extra['fields'] ?? ["leads.$i" => 'Invalid.'];
            }
        }
        if ($errors !== []) {
            throw HttpError::validation($errors);
        }
        $results = self::locked(static function () use ($norm): array {
            $out = [];
            foreach ($norm as $n) {
                $out[] = Db::tx(static fn() => Signups::upsertOne($n, false));
            }
            return $out;
        });
        return ['results' => array_map([self::class, 'result'], $results)];
    }

    /** POST /api/v1/intake {lead} — create-only (the website form's Apps Script, week 1). */
    public static function intake(Request $req, Ctx $ctx): array
    {
        $u = $req->json()['lead'] ?? null;
        if (!is_array($u)) {
            throw HttpError::validation(['lead' => 'One sign-up.']);
        }
        $n = Signups::normalise($u, 'lead');
        self::createBudget($ctx, 1, true);
        return self::result(self::locked(static fn() => Db::tx(static fn() => Signups::upsertOne($n, true))));
    }

    /**
     * The per-token daily sign-up budget (red-team R7; config api.creates_per_day, api.intake_creates_per_day): a
     * leaked token can't bury the real sign-ups under thousands of made-up ones. Over it: 429 until the next UTC day
     * and one owner bulk_access flag a day for that token.
     */
    private static function createBudget(Ctx $ctx, int $n, bool $intake): void
    {
        $token = (array)$ctx->token;
        if (!isset($token['id']) || $n < 1) {
            return;
        }
        $cap = $intake ? max(1, (int)Config::get('api.intake_creates_per_day', 150)) : max(1, (int)Config::get('api.creates_per_day', 1500));
        [$ok, $hits, $retry] = \KD\Core\RateLimiter::hit(($intake ? 'intake_creates:' : 'creates:') . (int)$token['id'], $cap, 86400, $n);
        if ($ok) {
            return;
        }
        $f = Flags::alert('bulk_access', 'creates:' . ($token['public_id'] ?? $token['id']) . ':' . Clock::london(Clock::now())->format('Y-m-d'), 'API token "' . ($token['name'] ?? '?')
            . "\" sent over $cap sign-ups today and was stopped until tomorrow. Not expected? Settings › Claude & API.");
        if ($f !== null && $f['created']) {
            Audit::record('bulk_access', 'api_token', isset($token['public_id']) ? (string)$token['public_id'] : null, null, ['count' => $hits, 'scope' => 'creates']);
        }
        throw new HttpError(429, 'rate_limited', "Daily limit: $cap sign-ups for this token.", ['retry_after' => $retry], ['Retry-After' => (string)$retry]);
    }

    /** @template T @param callable():T $fn @return T */
    private static function locked(callable $fn): mixed
    {
        try {
            return Signups::withLock($fn);
        } catch (SignupBusy) {
            throw new HttpError(503, 'busy', 'Another sign-up is being saved. Try again in a few seconds.', ['retry_after' => 5], ['Retry-After' => '5']);
        }
    }

    /** The CONTRACT 12.2.4 result shape (the internal lead id stays inside). */
    private static function result(array $r): array
    {
        unset($r['lead_id']);
        return $r;
    }

    // ------------------------------------------------------------------ 12.2.5 read one lead (for Dentally)
    public static function lead(Request $req, Ctx $ctx): array
    {
        $lead = Leads::find($req->param('id'));
        if ((int)$lead['is_practice'] === 1) {
            throw HttpError::notFound('No such person.');
        }
        // B8 (V37): Claude reads someone's details only to do a waiting Dentally job for them, at most
        // api.lead_reads_per_day a day. The job must have been HANDED to Claude (queued by staff or the system):
        // one Claude queued itself (a Stop or a reply it posted queues a Dentally note, an import queues a push)
        // never opens the read, or a token holding stop:write could unlock any household's details on demand.
        // Claude's own jobs carry what they need in the claim payload.
        $open = Db::val(
            "SELECT 1 FROM outbox WHERE lead_id = :l AND action IN ('push_dentally','dentally_note') AND status IN ('queued','claimed')
               AND (created_by IS NULL OR created_by <> 'claude') LIMIT 1",
            ['l' => (int)$lead['id']]
        );
        if ($open === null) {
            throw HttpError::forbidden('Claude may read a person\'s details only while a Dentally update or note for them is waiting.');
        }
        \KD\Auth\ReadGuard::claudeLeadRead((array)$ctx->token);
        $persons = Household::personsOf((int)$lead['id']);
        Audit::record('view_sensitive', 'lead', (string)$lead['public_id'], null, ['fields' => ['phone', 'email', 'dob', 'address_line1']], ['lead_id' => (int)$lead['id'], 'reason' => 'Claude read for Dentally']);
        $alt = Leads::altPhone($lead);
        $altName = FreeText::get($lead, 'alt_contact_name');
        return [
            'id' => $lead['public_id'],
            'name' => $lead['name'],
            'first_name' => $lead['first_name'],
            'phone' => Leads::phone($lead),
            'phone_type' => $lead['phone_type'],
            'phone_status' => $lead['phone_status'],
            'email' => Leads::email($lead),
            'email_status' => $lead['email_status'],
            'alt_contact' => $alt === null && $altName === null ? null : ['name' => $altName, 'phone' => $alt],
            'postcode' => $lead['postcode'],
            'source' => $lead['source'],
            'ad_name' => $lead['ad_name'],
            'signed_up_at' => Clock::iso($lead['signed_up_at']),
            'stage' => $lead['stage'],
            'stop' => Leads::stopFlags($lead),
            'first_email_sent_at' => Clock::iso($lead['first_email_sent_at']),
            'text_sent_at' => Clock::iso($lead['text_sent_at']),
            'text_skip' => (int)$lead['text_skip'] === 1,
            'household_complete' => Household::complete($lead, $persons),
            'persons' => array_map(static fn($p) => [
                'id' => $p['public_id'], 'role' => $p['role'], 'first_name' => $p['first_name'], 'last_name' => $p['last_name'],
                'dob' => $p['dob'], 'address_line1' => $p['address_line1_enc'] === null ? null : Crypto::openRow('person', 'address_line1_enc', $p),
                'postcode' => $p['postcode'] ?? $lead['postcode'], 'dentally_status' => $p['dentally_status'],
                'dentally_patient_id' => $p['dentally_patient_id'], 'dentally_error' => Views::dentallyError($p),
                'details_source' => $p['details_source'], 'confirmed_read_back' => (int)$p['confirmed_read_back'] === 1,
            ], $persons),
            'version' => (int)$lead['version'],
        ];
    }

    // ------------------------------------------------------------------ 12.2.6 change feed
    public static function changes(Request $req, Ctx $ctx): array
    {
        $since = max(0, (int)($req->query['since'] ?? 0));
        $limit = max(1, min(500, (int)($req->query['limit'] ?? 500)));
        $rows = Db::all('SELECT * FROM change_log WHERE seq > :s ORDER BY seq LIMIT ' . $limit, ['s' => $since]);
        $head = (int)(Db::val('SELECT MAX(seq) FROM change_log') ?? 0);
        return [
            'changes' => array_map(static fn($r) => [
                'seq' => (int)$r['seq'], 'at' => Clock::iso($r['at']), 'entity' => $r['entity'], 'id' => $r['entity_id'],
                'op' => $r['op'], 'fields' => Json::decode($r['fields_json']) ?? (object)[],
            ], $rows),
            'next' => $rows === [] ? max($since, 0) : (int)end($rows)['seq'],
            'head' => $head,
        ];
    }

    // ------------------------------------------------------------------ 12.2.7–12.2.9 outbox
    public static function outboxClaim(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $limit = $b['limit'] ?? 20;
        if (!is_int($limit) || $limit < 1 || $limit > 100) {
            throw HttpError::validation(['limit' => '1 to 100.']);
        }
        $actions = $b['actions'] ?? null;
        $all = ['send_email', 'send_text', 'staff_text', 'push_dentally', 'dentally_note', 'summary_email'];
        if (!is_array($actions) || $actions === [] || array_diff($actions, $all) !== []) {
            throw HttpError::validation(['actions' => 'Some of ' . implode(', ', $all) . '.']);
        }
        return Outbox::claim($limit, array_values($actions));
    }

    public static function outboxComplete(Request $req, Ctx $ctx): array
    {
        return Outbox::complete($req->param('id'), $req->json());
    }

    public static function outboxFail(Request $req, Ctx $ctx): array
    {
        return Outbox::fail($req->param('id'), $req->json());
    }

    // ------------------------------------------------------------------ 12.2.10 Dentally result (R9)
    public static function dentally(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $status = $b['status'] ?? null;
        if (!in_array($status, ['in_dentally', 'error'], true)) {
            throw HttpError::validation(['status' => 'in_dentally or error.']);
        }
        $pid = is_string($b['patient_id'] ?? null) || is_int($b['patient_id'] ?? null) ? mb_substr((string)$b['patient_id'], 0, 32) : null;
        if ($status === 'in_dentally' && ($pid === null || $pid === '')) {
            throw HttpError::validation(['patient_id' => 'The Dentally patient id.']);
        }
        $error = is_string($b['error'] ?? null) ? mb_substr(\KD\Core\Log::scrub($b['error']), 0, 255) : null;
        if ($status === 'error' && ($error === null || $error === '')) {
            throw HttpError::validation(['error' => 'What went wrong (no patient values).']);
        }
        return Db::tx(static function () use ($req, $status, $pid, $error) {
            $p = \KD\Domain\Names::personOrNull(Db::one('SELECT * FROM person WHERE public_id = :p AND erased_at IS NULL FOR UPDATE', ['p' => $req->param('id')]));
            $lead = $p === null ? null : Leads::byId((int)$p['lead_id']);
            if ($p === null || $lead === null || (int)$lead['is_practice'] === 1) {
                throw HttpError::notFound('No such person.');
            }
            $set = ['dentally_status' => $status, 'dentally_synced_at' => Clock::db(), 'version' => (int)$p['version'] + 1, 'updated_at' => Clock::db(), 'updated_by' => 'claude'];
            // What Dentally said can name the patient (V14): stored encrypted, never in the plain column.
            $set += Schema::auditCtxReady() ? ['dentally_error' => null, 'dentally_error_enc' => $error === null || $status === 'in_dentally' ? null : Crypto::field($error)]
                : ['dentally_error' => $status === 'in_dentally' ? null : $error];
            if ($status === 'in_dentally') {
                $set['dentally_patient_id'] = $pid;
            }
            Db::update('person', $set, 'id = :id', ['id' => (int)$p['id']]);
            Audit::record('dentally_status', 'person', (string)$p['public_id'], ['dentally_status' => $p['dentally_status']],
                ['dentally_status' => $status, 'dentally_patient_id' => $pid, 'dentally_error' => $error], ['lead_id' => (int)$lead['id'], 'person_id' => (int)$p['id']]);
            ChangeFeed::record('person', (string)$p['public_id'], 'dentally', ['lead_id' => $lead['public_id'], 'dentally_status' => $status]);
            if ($status === 'error') {
                Flags::raise('dentally_error', ['lead_id' => (int)$lead['id'], 'person_id' => (int)$p['id'], 'assignee' => 'anyone', 'dedupe_key' => 'person:' . $p['public_id'],
                    'text' => 'Dentally error · ' . Household::initials(trim($p['first_name'] . ' ' . $p['last_name'])) . ': ' . $error]);
                Rules::fired('R9', (int)$lead['id']);
            } else {
                Flags::resolveByKey('dentally_error', 'person:' . $p['public_id'], 'In Dentally');
            }
            Db::exec('UPDATE `lead` SET version = version + 1, updated_at = :t, updated_by = \'claude\' WHERE id = :id', ['t' => Clock::db(), 'id' => (int)$lead['id']]);
            return ['person' => ['id' => $p['public_id'], 'dentally_status' => $status, 'dentally_patient_id' => $status === 'in_dentally' ? $pid : $p['dentally_patient_id'], 'dentally_error' => $status === 'error' ? $error : null]];
        });
    }

    // ------------------------------------------------------------------ 12.2.11 contact events
    public static function contactEvents(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $kind = $b['kind'] ?? null;
        if (!in_array($kind, ['email_bounced', 'text_failed'], true)) {
            throw HttpError::validation(['kind' => 'email_bounced or text_failed.']);
        }
        return Db::tx(static function () use ($req, $kind) {
            $lead = self::claudeLead($req->param('id'));
            if ($kind === 'email_bounced') {
                $lead = Leads::update($lead, ['email_status' => 'bounced'], 'email_bounced', ['op' => 'contact']);
                Outbox::cancelOpen($lead, ['send_email'], 'not_needed');
                Activity::add((int)$lead['id'], 'system', ['meta' => ['label' => 'Email bounced']]);
            } else {
                Activity::add((int)$lead['id'], 'system', ['meta' => ['label' => 'The text could not be delivered']]);
                Audit::record('text_failed', 'lead', (string)$lead['public_id'], null, ['kind' => $kind], ['lead_id' => (int)$lead['id']]);
            }
            return ['lead' => ['id' => $lead['public_id'], 'email_status' => $lead['email_status'], 'phone_status' => $lead['phone_status']]];
        });
    }

    private static function claudeLead(string $pub): array
    {
        $lead = Leads::find($pub, true);
        if ((int)$lead['is_practice'] === 1) {
            throw HttpError::notFound('No such person.');
        }
        return $lead;
    }

    // ------------------------------------------------------------------ 12.2.12 replies (R12)
    public static function replies(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $channel = $b['channel'] ?? null;
        $reading = $b['reading'] ?? null;
        $text = $b['text'] ?? null;
        $ext = $b['external_ref'] ?? null;
        $e = [];
        if (!in_array($channel, ['email', 'sms'], true)) {
            $e['channel'] = 'email or sms.';
        }
        if (!in_array($reading, ['details', 'stop', 'callback', 'question', 'other'], true)) {
            $e['reading'] = 'details, stop, callback, question or other.';
        }
        if (!is_string($text) || mb_strlen($text) > 5000) {
            $e['text'] = 'The patient\'s words (up to 5000 characters).';
        }
        if (!is_string($ext) || $ext === '' || strlen($ext) > 190) {
            $e['external_ref'] = 'The message id, for de-duplication.';
        }
        try {
            $received = Clock::parseIso((string)($b['received_at'] ?? ''));
        } catch (\Throwable) {
            $e['received_at'] = 'ISO-8601 with an offset.';
        }
        if ($e !== []) {
            throw HttpError::validation($e);
        }
        // A reply never does more than the token's other scopes allow: a "stop" reading sets a Stop only for a token
        // that also holds stop:write (else a person checks it), and a new number never replaces one already on file.
        $mayStop = $ctx->hasScope('stop:write');
        return Db::tx(static function () use ($req, $b, $channel, $reading, $text, $ext, $received, $mayStop) {
            $lead = self::claudeLead($req->param('id'));
            $dupKey = 'reply:' . substr(hash('sha256', $ext), 0, 40);
            $seen = Db::one('SELECT * FROM activity WHERE lead_id = :l AND external_ref = :x', ['l' => (int)$lead['id'], 'x' => $ext]);
            if ($seen !== null) {
                $f = Db::one('SELECT public_id FROM flag WHERE dedupe_key = :d ORDER BY id DESC LIMIT 1', ['d' => $dupKey]);
                $meta = Json::decode($seen['meta_json']) ?? [];
                return ['result' => $meta['result'] ?? 'handled', 'activity_id' => $seen['public_id']] + ($f ? ['flag_id' => $f['public_id']] : []);
            }
            $result = 'flagged';
            $check = null; // why a person must look at this reply even though Claude read it
            $extracted = is_array($b['extracted'] ?? null) ? $b['extracted'] : [];
            if ($reading === 'stop' && !$mayStop) {
                $check = 'stop'; // replies:write alone never sets a Stop: a person reads it and sets one
            } elseif ($reading === 'stop') {
                Stops::set($lead, ['all'], $channel === 'sms' ? 'sms' : 'email', 'STOP reply');
                $result = 'handled';
            } else {
                $np = isset($extracted['new_phone']) && is_string($extracted['new_phone']) ? Phone::toE164($extracted['new_phone']) : null;
                if ($np !== null && $lead['phone_enc'] !== null && $np !== Leads::phone($lead)) {
                    // §8.5, as for a sign-up (Signups::fillBlanks): a different number never replaces the one on file
                    // without a person reading it back. The reply is flagged; its words (encrypted) carry the number.
                    $check = 'new_phone';
                } elseif ($np !== null && $lead['phone_enc'] === null) {
                    $old = null;
                    $set = ContactIndex::phoneColumns($np) + ['phone_status' => 'ok', 'whatsapp_ok' => 1];
                    if ($lead['phone_status'] === 'wrong' && in_array($lead['stage'], Leads::ACTIVE_STAGES, true)) {
                        $set += ['stage' => 'tocall', 'stage_entered_at' => Clock::db(), 'next_step_type' => 'ring', 'next_step_at' => Clock::db(), 'next_step_source' => 'rule'];
                    }
                    $lead = Leads::update($lead, $set, 'lead_update', ['before' => ['phone' => $old], 'after' => ['phone' => $np], 'op' => 'contact', 'reason' => 'Claude added the phone from a reply (none was on file)']);
                    Activity::add((int)$lead['id'], 'claude', ['meta' => ['label' => 'Claude added the phone from a reply']]);
                    Rules::checkDuplicates($lead);
                }
                if ($reading === 'details' && isset($extracted['persons']) && is_array($extracted['persons']) && $extracted['persons'] !== []) {
                    try {
                        $res = Details::save($lead, array_values($extracted['persons']), ['source' => 'claude_reply', 'confirmed_read_back' => false, 'user' => null]);
                        $lead = $res['lead'];
                        if ($res['household_complete'] && $check === null) {
                            $result = 'handled';
                        }
                    } catch (HttpError $he) {
                        // Details Claude couldn't make valid go to a person to check, never silently dropped.
                        $result = 'flagged';
                    }
                }
            }
            $act = Activity::add((int)$lead['id'], 'reply', ['text' => $text, 'at' => $received, 'external_ref' => $ext,
                'meta' => ['channel' => $channel, 'reading' => $reading, 'result' => $result]]);
            $out = ['result' => $result, 'activity_id' => $act['public_id']];
            if ($result === 'flagged') {
                $sugg = is_array($b['suggested_action'] ?? null) ? $b['suggested_action'] : ['kind' => 'ask_hamza'];
                $sugg = array_intersect_key($sugg, array_flip(['kind', 'at', 'answer_key'])) + ['reading' => $reading, 'channel' => $channel]
                    + ($check === null ? [] : ['check' => $check]);
                $f = Flags::raise('reply_to_check', ['lead_id' => (int)$lead['id'], 'assignee' => 'anyone', 'dedupe_key' => $dupKey,
                    'text' => mb_substr($text, 0, 1000), 'suggested' => $sugg]);
                if ($received < Clock::now()) {
                    Db::update('flag', ['created_at' => Clock::db($received)], 'id = :id', ['id' => $f['id']]); // response time runs from the reply arriving
                }
                $out['flag_id'] = $f['public_id'];
            }
            Rules::fired('R12', (int)$lead['id']);
            return $out;
        });
    }

    // ------------------------------------------------------------------ 12.2.13 Stop from a reply
    public static function stop(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $channels = Stops::channels($b['channels'] ?? null);
        $how = $b['how'] ?? null;
        if (!in_array($how, ['sms', 'email'], true)) {
            throw HttpError::validation(['how' => 'sms or email.']);
        }
        $note = is_string($b['note'] ?? null) ? mb_substr($b['note'], 0, 255) : null;
        return Db::tx(static function () use ($req, $channels, $how, $note) {
            $lead = self::claudeLead($req->param('id'));
            $r = Stops::set($lead, $channels, $how, $note);
            return ['lead' => ['id' => $r['lead']['public_id'], 'stop' => Leads::stopFlags($r['lead']), 'stop_at' => Clock::iso($r['lead']['stop_at'])], 'cancelled_outbox' => $r['cancelled']];
        });
    }

    // ------------------------------------------------------------------ 12.2.14 ad metrics
    /** Upper bounds of one ad's day (£20,000 spend): over them the row is refused. */
    public const AD_MAX = ['spend_pence' => 2_000_000, 'impressions' => 50_000_000, 'clicks' => 10_000_000, 'meta_leads' => 100_000];
    public const AD_MAX_AGE_DAYS = 730;
    public const AD_ALERT_FLOOR_PENCE = 20_000;

    public static function adMetrics(Request $req, Ctx $ctx): array
    {
        $m = $req->json()['metrics'] ?? null;
        if (!is_array($m) || !array_is_list($m) || count($m) > 1000) {
            throw HttpError::validation(['metrics' => 'A list of daily rows (up to 1000).']);
        }
        $errors = [];
        // Sane bounds (red-team R8): a metrics:write token can't poison spend and cost-per-lead with absurd numbers,
        // dates far away or junk ad ids. A believable but unusual day is saved and the owner is told (below).
        $latest = Clock::london(Clock::now()->modify('+1 day'))->format('Y-m-d');
        $earliest = Clock::london(Clock::now()->modify('-' . self::AD_MAX_AGE_DAYS . ' days'))->format('Y-m-d');
        foreach ($m as $i => $r) {
            if (!is_array($r) || !is_string($r['date'] ?? null) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $r['date'], $dm) || !checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1])
                || $r['date'] > $latest || $r['date'] < $earliest
                || !is_string($r['ad_id'] ?? null) || !preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $r['ad_id'])
                || !is_int($r['spend_pence'] ?? null) || $r['spend_pence'] < 0 || $r['spend_pence'] > self::AD_MAX['spend_pence']) {
                $errors["metrics.$i"] = '{date: YYYY-MM-DD (the last ' . self::AD_MAX_AGE_DAYS . ' days), ad_id (letters, digits, _ . : -), spend_pence 0 to ' . self::AD_MAX['spend_pence'] . ', …}';
                continue;
            }
            foreach (['impressions', 'clicks', 'meta_leads'] as $k) {
                if (array_key_exists($k, $r) && $r[$k] !== null && (!is_int($r[$k]) || $r[$k] < 0 || $r[$k] > self::AD_MAX[$k])) {
                    $errors["metrics.$i.$k"] = '0 to ' . self::AD_MAX[$k] . '.';
                }
            }
            if (is_int($r['clicks'] ?? null) && is_int($r['impressions'] ?? null) && $r['clicks'] > $r['impressions']) {
                $errors["metrics.$i.clicks"] = 'No more than the impressions.';
            }
        }
        if ($errors !== []) {
            throw HttpError::validation($errors);
        }
        Db::tx(static function () use ($m): void {
            foreach ($m as $r) {
                // An outlier is saved (Meta's numbers are the truth) but the owner is told once per ad and day: over
                // £200 and 5× that ad's highest day in the 4 weeks before.
                if ($r['spend_pence'] > self::AD_ALERT_FLOOR_PENCE) {
                    $prev = (int)(Db::val('SELECT MAX(spend_pence) FROM ad_metric WHERE ad_id = :a AND date < :d AND date >= :f', [
                        'a' => $r['ad_id'], 'd' => $r['date'], 'f' => (new \DateTimeImmutable($r['date']))->modify('-28 days')->format('Y-m-d'),
                    ]) ?? 0);
                    if ($r['spend_pence'] > 5 * $prev) {
                        Flags::alert('security', mb_substr('adspend:' . $r['ad_id'] . ':' . $r['date'], 0, 64), 'Claude sent an ad spend of £'
                            . number_format($r['spend_pence'] / 100, 2) . ' for ad ' . $r['ad_id'] . ' on ' . $r['date'] . ', far above that ad\'s usual. Check it against Meta before trusting Numbers.');
                    }
                }
                Db::exec(
                    'INSERT INTO ad_metric (date, ad_id, ad_name, spend_pence, impressions, clicks, meta_leads, pushed_at) VALUES (:d, :a, :n, :s, :i, :c, :l, :p)
                     ON DUPLICATE KEY UPDATE ad_name = VALUES(ad_name), spend_pence = VALUES(spend_pence), impressions = VALUES(impressions),
                       clicks = VALUES(clicks), meta_leads = VALUES(meta_leads), pushed_at = VALUES(pushed_at)',
                    ['d' => $r['date'], 'a' => mb_substr($r['ad_id'], 0, 64), 'n' => is_string($r['ad_name'] ?? null) ? mb_substr($r['ad_name'], 0, 190) : null,
                        's' => $r['spend_pence'], 'i' => is_int($r['impressions'] ?? null) ? $r['impressions'] : null, 'c' => is_int($r['clicks'] ?? null) ? $r['clicks'] : null,
                        'l' => is_int($r['meta_leads'] ?? null) ? $r['meta_leads'] : null, 'p' => Clock::db()]
                );
            }
            Audit::record('ad_metrics', 'ad_metric', null, null, ['rows' => count($m)]);
        });
        return ['upserted' => count($m)];
    }

    // ------------------------------------------------------------------ 12.2.15 the Sunday import
    public static function import(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $leads = $b['leads'] ?? null;
        if (!is_array($leads) || !array_is_list($leads) || $leads === [] || count($leads) > 100) {
            throw HttpError::validation(['leads' => '1 to 100 people from the prototype.']);
        }
        $dry = ($b['dry_run'] ?? false) === true;
        if (!$dry) {
            // 7 Dec: only people not imported before count as new sign-ups (the hourly refresh re-sends everyone).
            $refs = array_values(array_filter(array_map(static fn($l) => is_array($l) && is_string($l['ref'] ?? null) ? $l['ref'] : null, $leads)));
            $known = 0;
            foreach ($refs as $r) {
                if (Db::one('SELECT id FROM `lead` WHERE import_ref = :r', ['r' => $r])) {
                    $known++;
                }
            }
            self::createBudget($ctx, count($leads) - $known, false);
        }
        if (array_key_exists('refresh', $b) && !is_bool($b['refresh'])) {
            throw HttpError::validation(['refresh' => 'true or false.']);
        }
        // refresh: a lead already imported (by ref) is brought up to date instead of skipped (12.2.15).
        $refresh = ($b['refresh'] ?? false) === true;
        $run = static function () use ($leads, $dry, $refresh): array {
            $results = [];
            foreach ($leads as $i => $il) {
                if (!is_array($il)) {
                    throw HttpError::validation(["leads.$i" => 'An object.']);
                }
                $one = static function () use ($il, $i, $dry, $refresh) {
                    try {
                        return Db::tx(static function () use ($il, $i, $dry, $refresh) {
                            $r = self::importOne($il, "leads.$i", $refresh);
                            if ($dry) {
                                throw new DryRunRollback($r);
                            }
                            return $r;
                        });
                    } catch (DryRunRollback $d) {
                        return $d->result;
                    }
                };
                $results[] = $refresh ? self::locked($one) : $one();
            }
            return $results;
        };
        // A refresh changes phones, emails and keys that the sign-up door matches on: each lead is refreshed under
        // the sign-up lock, taken and released per lead so Meta's webhook and Claude's upsert wait one lead at most.
        $results = $run();
        return ['results' => $results, 'dry_run' => $dry, 'refresh' => $refresh];
    }

    private static function isoField(mixed $v, string $field, array &$warn): ?\DateTimeImmutable
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return Clock::parseIso((string)$v);
        } catch (\Throwable) {
            $warn[] = "bad_time:$field";
            return null;
        }
    }

    /**
     * One ImportLead person, checked. Invalid details are dropped with a warning, never guessed.
     * @return array{first_name?:string, last_name?:string, dob?:string, address_line1?:string, postcode?:string, did:?string, pending:bool}
     */
    private static function parsePerson(array $ip, int|string $pi, array &$warn): array
    {
        $p = [];
        foreach (['first_name', 'last_name'] as $f) {
            if (is_string($ip[$f] ?? null) && trim($ip[$f]) !== '') {
                $p[$f] = mb_substr(trim($ip[$f]), 0, 80);
            }
        }
        if (isset($ip['dob']) && $ip['dob'] !== null && $ip['dob'] !== '') {
            if (Details::dobError($ip['dob']) === null) {
                $p['dob'] = (string)$ip['dob'];
            } else {
                $warn[] = "dob_invalid:persons.$pi";
            }
        }
        if (is_string($ip['address_line1'] ?? null) && trim($ip['address_line1']) !== '') {
            $a = trim($ip['address_line1']);
            if (Details::addressError($a) === null) {
                $p['address_line1'] = mb_substr($a, 0, 120);
            } else {
                $warn[] = "address_invalid:persons.$pi";
            }
        }
        if (is_string($ip['postcode'] ?? null) && ($pc = Text::postcode($ip['postcode'])) !== null) {
            $p['postcode'] = $pc;
        }
        $did = is_string($ip['dentally_patient_id'] ?? null) || is_int($ip['dentally_patient_id'] ?? null) ? mb_substr((string)$ip['dentally_patient_id'], 0, 32) : null;
        $p['did'] = $did !== null && $did !== '' ? $did : null;
        $p['pending'] = ($ip['pending'] ?? false) === true;
        return $p;
    }

    /** The person columns for checked details: encrypted DOB with its blind index, encrypted first line, postcode. */
    private static function personDetailCols(array $p): array
    {
        $set = [];
        if (isset($p['dob'])) {
            $set['dob_enc'] = Crypto::field($p['dob']);
            $set['dob_hmac'] = Crypto::blindIndex('dob', $p['dob']);
            $set['birth_year'] = (int)substr($p['dob'], 0, 4);
        }
        if (isset($p['address_line1'])) {
            $set['address_line1_enc'] = Crypto::field($p['address_line1']);
        }
        if (isset($p['postcode'])) {
            $set['postcode'] = $p['postcode'];
            $set['postcode_key'] = Text::postcodeKey($p['postcode']);
        }
        return $set;
    }

    /**
     * Every Facebook lead id and sheet row folded into this tracker person that no other lead holds yet
     * ($own: keys this lead already holds are left out silently).
     * @return array{meta_lead_id:list<string>, sheet_row:list<int>}
     */
    private static function importKeys(array $il, array &$warn, ?int $own = null): array
    {
        $keys = ['meta_lead_id' => [], 'sheet_row' => []];
        foreach (['meta_lead_id' => 'meta_lead_ids', 'sheet_row' => 'sheet_rows'] as $kind => $plural) {
            $vals = array_merge(array_key_exists($kind, $il) ? [$il[$kind]] : [], is_array($il[$plural] ?? null) ? array_values($il[$plural]) : []);
            foreach ($vals as $v) {
                // A Meta lead id must be one (15-17 digits): her mobile or DOB from a mis-mapped column is dropped (B7).
                $ok = $kind === 'sheet_row' ? is_int($v) && $v > 0 : is_string($v) && Signups::isMetaLeadId($v);
                if (!$ok) {
                    if ($v !== null) {
                        $warn[] = "{$kind}_invalid";
                    }
                    continue;
                }
                $used = Db::val("SELECT id FROM `lead` WHERE $kind = :v", ['v' => $v]) ?? Db::val('SELECT lead_id FROM lead_key WHERE kind = :k AND key_value = :v', ['k' => $kind, 'v' => (string)$v]);
                if ($used !== null) {
                    if ($own === null || (int)$used !== $own) {
                        $warn[] = 'key_in_use';
                    }
                    continue;
                }
                $keys[$kind][] = $v;
            }
            $keys[$kind] = array_values(array_unique($keys[$kind]));
        }
        return $keys;
    }

    /**
     * One history row of an ImportLead, as the import stores it (its original time and who did it).
     * @return array{0:string, 1:array<string,mixed>}|null [kind, Activity::add options]
     */
    private static function importActivity(mixed $a, int|string $ai, array &$warn): ?array
    {
        if (!is_array($a)) {
            return null;
        }
        $at = self::isoField($a['at'] ?? null, "activity.$ai.at", $warn);
        if ($at === null) {
            return null;
        }
        $actor = (string)($a['actor'] ?? 'system');
        $actorObj = new \KD\Core\Actor('system');
        if ($actor === 'claude') {
            $actorObj = new \KD\Core\Actor('claude');
        } elseif (str_starts_with($actor, 'user:')) {
            $uid = Db::val('SELECT id FROM `user` WHERE email = :e', ['e' => mb_strtolower(substr($actor, 5))]);
            $actorObj = $uid === null ? new \KD\Core\Actor('system') : new \KD\Core\Actor('user', (int)$uid);
        }
        $kind = in_array($a['kind'] ?? null, ['call_out', 'call_in', 'whatsapp', 'email', 'text', 'note', 'details', 'stage', 'next_step', 'stop', 'reply', 'claude', 'system', 'question'], true) ? $a['kind'] : 'system';
        return [$kind, [
            'at' => $at, 'actor' => $actorObj,
            'outcome' => is_string($a['outcome'] ?? null) ? mb_substr($a['outcome'], 0, 40) : null,
            'text' => is_string($a['text'] ?? null) ? mb_substr($a['text'], 0, 5000) : null,
            'meta' => ['imported' => true] + (($a['question'] ?? false) === true ? ['question' => true] : []) + ($kind === 'system' && is_string($a['kind'] ?? null) ? ['label' => 'Earlier: ' . mb_substr((string)$a['kind'], 0, 60)] : []),
        ]];
    }

    /**
     * The refresh's de-duplication key for a history row: kind + time (to the second) + outcome + the words, as a
     * keyed blind index (stored readable in activity.external_ref, so a guessed note can't be tested against it).
     */
    private static function historyKey(string $kind, string $atDb, ?string $outcome, ?string $text): string
    {
        return 'import:' . substr(bin2hex(Crypto::blindIndex('activity', $kind . "\n" . substr($atDb, 0, 19) . "\n" . ($outcome ?? '') . "\n" . ($text ?? ''))), 0, 40);
    }

    private static function importOne(array $il, string $k, bool $refresh = false): array
    {
        $warn = [];
        $ref = $il['ref'] ?? null;
        if (!is_string($ref) || $ref === '' || strlen($ref) > 64) {
            throw HttpError::validation(["$k.ref" => 'The prototype id (up to 64 characters).']);
        }
        $name = is_string($il['name'] ?? null) ? trim(preg_replace('/\s+/', ' ', $il['name']) ?? '') : '';
        if ($name === '') {
            throw HttpError::validation(["$k.name" => 'Required.']);
        }
        if ($ex = \KD\Domain\Names::leadOrNull(Db::one('SELECT * FROM `lead` WHERE import_ref = :r', ['r' => $ref]))) {
            if ($refresh) {
                return self::refreshOne($il, $k, $ref, $name, $ex);
            }
            return ['ref' => $ref, 'id' => $ex['public_id'], 'result' => 'skipped', 'persons' => [], 'warnings' => ['already_imported']];
        }
        $iso = static function (mixed $v, string $field) use (&$warn): ?\DateTimeImmutable {
            return self::isoField($v, $field, $warn);
        };
        $signed = $iso($il['signed_up_at'] ?? null, 'signed_up_at');
        if ($signed === null) {
            throw HttpError::validation(["$k.signed_up_at" => 'ISO-8601 with an offset.']);
        }
        $stageIn = is_string($il['stage'] ?? null) ? mb_strtolower(trim($il['stage'])) : '';
        $stage = self::STAGE_ALIASES[$stageIn] ?? null;
        if ($stage === null) {
            throw HttpError::validation(["$k.stage" => 'One of the 7 stages.']);
        }
        $phone = null;
        if (isset($il['phone']) && $il['phone'] !== '' && $il['phone'] !== null) {
            $phone = is_string($il['phone']) ? Phone::toE164($il['phone']) : null;
            if ($phone === null) {
                $warn[] = 'phone_invalid';
            }
        }
        $email = is_string($il['email'] ?? null) && filter_var(trim($il['email']), FILTER_VALIDATE_EMAIL) ? trim($il['email']) : null;
        if (isset($il['email']) && $il['email'] !== '' && $il['email'] !== null && $email === null) {
            $warn[] = 'email_invalid';
        }
        $live = ' AND is_practice = 0 AND merged_into_id IS NULL AND erased_at IS NULL';
        $clash = null;
        if ($phone !== null) {
            $clash = Db::one("SELECT public_id FROM `lead` WHERE phone_hmac = :h$live LIMIT 1", ['h' => Crypto::blindIndex('phone', $phone)]);
        }
        if ($clash === null && $email !== null) {
            $clash = Db::one("SELECT public_id FROM `lead` WHERE email_hmac = :h$live LIMIT 1", ['h' => Crypto::emailIndex($email)]);
        }
        if ($clash !== null) {
            return ['ref' => $ref, 'id' => $clash['public_id'], 'result' => 'skipped', 'persons' => [], 'warnings' => ['matches_existing_lead']];
        }
        $now = Clock::now();
        $postcode = is_string($il['postcode'] ?? null) ? Text::postcode($il['postcode']) : null;
        $fp = is_int($il['form_people'] ?? null) && $il['form_people'] >= 1 ? min(4, $il['form_people']) : null;
        $who = in_array($il['form_who_for'] ?? null, ['adult', 'child', 'family'], true) ? $il['form_who_for'] : null;
        $firstEmail = $iso($il['first_email_sent_at'] ?? null, 'first_email_sent_at');
        $textSent = $iso($il['text_sent_at'] ?? null, 'text_sent_at');
        $consent = is_array($il['consent'] ?? null) ? $il['consent'] : [];
        $cSource = in_array($consent['source'] ?? null, ['meta_form', 'website_form', 'staff_phone', 'staff_in_person', 'import'], true) ? $consent['source'] : 'import';
        $cAt = $iso($consent['at'] ?? null, 'consent.at') ?? $signed;
        $owner = null;
        if (is_string($il['owner_email'] ?? null)) {
            $owner = Db::val('SELECT id FROM `user` WHERE email = :e', ['e' => mb_strtolower(trim($il['owner_email']))]);
            if ($owner === null) {
                $warn[] = 'owner_unknown';
            }
        }
        $attempts = is_int($il['attempts'] ?? null) && $il['attempts'] >= 0 ? min(50, $il['attempts']) : 0;
        // Every Facebook lead id and sheet row folded into this tracker person, so Monday's upsert of any of
        // her rows matches on a stable key and fills blanks, instead of making a second lead (and a second opener).
        $keys = self::importKeys($il, $warn);
        [$first, $last] = Leads::splitName($name);
        $row = [
            'import_ref' => $ref,
            'meta_lead_id' => $keys['meta_lead_id'][0] ?? null,
            'sheet_row' => $keys['sheet_row'][0] ?? null,
            'source' => in_array($il['source'] ?? null, self::SOURCES, true) ? $il['source'] : 'other',
            'ad_name' => is_string($il['ad_name'] ?? null) ? mb_substr($il['ad_name'], 0, 190) : null,
            'signed_up_at' => Clock::db($signed), 'name' => $name, 'first_name' => $first, 'name_norm' => Text::nameNorm($name),
            'postcode' => $postcode, 'postcode_key' => Text::postcodeKey($postcode),
            'form_people' => $fp, 'form_who_for' => $who,
            'consent_source' => $cSource, 'consent_at' => Clock::db($cAt), 'consent_text_version' => 'import',
            'stage' => $stage, 'stage_entered_at' => Clock::db($now),
            'attempts_total' => $attempts, 'attempts_since_reached' => in_array($stage, ['complete', 'lost', 'booked'], true) ? 0 : $attempts,
            'first_email_sent_at' => $firstEmail === null ? null : Clock::db($firstEmail),
            'text_sent_at' => $textSent === null ? null : Clock::db($textSent),
            'owner_user_id' => $owner === null ? null : (int)$owner,
            'background_notes_enc' => is_string($il['background'] ?? null) && trim($il['background']) !== '' ? Crypto::field(mb_substr($il['background'], 0, 20000)) : null,
            'next_step_type' => 'none',
        ] + ContactIndex::phoneColumns($phone) + ContactIndex::emailColumns($email);
        if ($phone === null) {
            $row['phone_type'] = isset($il['phone']) && $il['phone'] ? 'invalid' : 'unknown';
            $row['phone_status'] = 'unknown';
        }
        if ($stage === 'lost') {
            $row += ['lost_at' => Clock::db($now), 'retention_review_at' => Clock::db($now->modify('+6 months'))];
        }
        // Tags (the prototype's "Phone not working: use email" means phone_status = wrong).
        $tags = [];
        foreach ((array)($il['tags'] ?? []) as $t) {
            $key = is_string($t) ? (self::TAG_ALIASES[mb_strtolower(trim($t))] ?? null) : null;
            if ($key === null) {
                $warn[] = 'tag_unknown';
                continue;
            }
            $tags[] = $key;
            if (in_array($key, ['phone_not_working', 'wrong_number'], true)) {
                $row['phone_status'] = 'wrong';
            }
        }
        // Next step from followUp (with a time → a call-back).
        $fu = is_array($il['follow_up'] ?? null) ? $il['follow_up'] : null;
        $fuAt = $fu === null ? null : $iso($fu['at'] ?? null, 'follow_up.at');
        if (in_array($stage, ['new', 'awaiting', 'tocall', 'callback'], true)) {
            if ($fuAt !== null && ($fu['has_time'] ?? false) === true) {
                // Anyone on shift then (null): the rota isn't entered yet on Sunday, so assigning now would give
                // every imported call-back to Hamza and hide it from Amy's Today and Ring next.
                $row += ['next_step_type' => 'callback', 'next_step_at' => Clock::db($fuAt), 'next_step_user_id' => null, 'next_step_source' => 'import'];
                $row['next_step_type'] = 'callback';
                if ($stage !== 'callback') {
                    $row['stage'] = 'callback';
                }
            } else {
                $row['next_step_type'] = 'ring';
                $row['next_step_at'] = Clock::db($fuAt ?? $now);
                $row['next_step_source'] = 'import';
                if ($stage === 'callback') {
                    $row['stage'] = 'tocall';
                    $warn[] = 'callback_without_time';
                }
            }
        }
        $lead = Leads::create($row, $first, $last, $phone);
        foreach ($keys as $kind => $vals) {
            foreach ($vals as $v) {
                Db::insert('lead_key', ['kind' => $kind, 'key_value' => (string)$v, 'lead_id' => (int)$lead['id'], 'created_at' => Clock::db($now)]);
            }
        }
        foreach (array_unique($tags) as $t) {
            Db::exec('INSERT IGNORE INTO lead_tag (lead_id, tag_key, created_at, created_by) VALUES (:l, :t, :a, \'claude\')', ['l' => (int)$lead['id'], 't' => $t, 'a' => Clock::db()]);
        }
        // Persons (main + members). Invalid details are dropped with a warning, never guessed.
        $personIds = [];
        $main = Household::hydrate(Db::one("SELECT * FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$lead['id']]));
        $sort = 0;
        $mainSeen = false;
        foreach ((array)($il['persons'] ?? []) as $pi => $ip) {
            if (!is_array($ip)) {
                continue;
            }
            $isMain = ($ip['role'] ?? 'member') === 'main' && !$mainSeen;
            $mainSeen = $mainSeen || $isMain;
            $pp = self::parsePerson($ip, $pi, $warn);
            $set = self::personDetailCols($pp);
            $did = $pp['did'];
            $pending = $pp['pending'];
            $hasDetails = isset($set['dob_enc']) || isset($set['address_line1_enc']);
            $set['dentally_status'] = $did !== null ? 'in_dentally' : ($pending ? 'pending' : 'not_yet');
            $set['dentally_patient_id'] = $did;
            $set['dentally_synced_at'] = $did !== null ? Clock::db($now) : null;
            if ($hasDetails) {
                $set['details_source'] = 'import';
            }
            $set['updated_at'] = Clock::db($now);
            $set['updated_by'] = 'claude';
            // The name (encrypted, M40): the main person keeps the sign-up's name for a part the import leaves out.
            $pFirst = array_key_exists('first_name', $pp) ? $pp['first_name'] : ($isMain ? $main['first_name'] : null);
            $pLast = array_key_exists('last_name', $pp) ? $pp['last_name'] : ($isMain ? $main['last_name'] : null);
            if ($isMain) {
                $pub = (string)$main['public_id'];
                Db::update('person', $set + Names::personColumns($pFirst, $pLast, $pub), 'id = :id', ['id' => (int)$main['id']]);
                $pid = (int)$main['id'];
            } else {
                $sort++;
                $pub = Ulid::new();
                $pid = Db::insert('person', $set + Names::personColumns($pFirst, $pLast, $pub) + ['public_id' => $pub, 'lead_id' => (int)$lead['id'], 'role' => 'member', 'sort_order' => $sort, 'created_at' => Clock::db($now)]);
            }
            $personIds[] = $pub;
            Audit::record('import_person', 'person', $pub, null, [
                'first_name' => $pp['first_name'] ?? null, 'last_name' => $pp['last_name'] ?? null, 'dob' => $ip['dob'] ?? null,
                'address_line1' => $ip['address_line1'] ?? null, 'dentally_status' => $set['dentally_status'],
            ], ['lead_id' => (int)$lead['id'], 'person_id' => $pid, 'reason' => 'Claude (import)']);
            if ($set['dentally_status'] === 'pending') {
                Outbox::enqueue($lead, 'push_dentally', ['person_id' => $pid, 'key' => 'import:' . $pub]);
            }
        }
        if ($personIds === []) {
            $personIds[] = (string)$main['public_id'];
        }
        // "She already got the opener": no R1. The one-text slot is taken now, so the database
        // refuses any later send_text for this person (a done row if texted, else cancelled).
        Db::insert('outbox', [
            'public_id' => Ulid::new(), 'lead_id' => (int)$lead['id'], 'action' => 'send_text', 'template_key' => 'T1',
            'idempotency_key' => 'send_text:' . $lead['public_id'] . ':import', 'created_at' => Clock::db($now), 'created_by' => 'claude',
            'not_before' => Clock::db($now), 'status' => $textSent !== null ? 'done' : 'cancelled', 'cancel_reason' => $textSent !== null ? null : 'imported',
            'completed_at' => $textSent === null ? null : Clock::db($textSent), 'result_json' => Json::encode(['imported' => true]),
        ]);
        // History with its original timestamps.
        foreach ((array)($il['activity'] ?? []) as $ai => $a) {
            $row = self::importActivity($a, $ai, $warn);
            if ($row !== null) {
                Activity::add((int)$lead['id'], $row[0], $row[1]);
            }
        }
        // The prototype's own staff texts (its Dentally outbox): sent ones count toward the 3-per-person
        // limit and show as Sent; ones still waiting are queued here for Claude to send through Dentally,
        // with every re-check at claim time (CONTRACT §12.2.15, README I10). Words that break the house
        // rules are not carried over: they stay in the history and the import warns. Neither is a waiting text
        // that would break "one waiting at a time" or the 3-per-person cap (sent ones are counted first).
        $lead = Leads::byId((int)$lead['id']);
        $tx = array_slice((array)($il['staff_texts'] ?? []), 0, 10, true);
        $sentFirst = static fn($k) => [is_array($tx[$k]) && ($tx[$k]['status'] ?? '') === 'sent' ? 0 : 1, $k];
        uksort($tx, static fn($a, $b) => $sentFirst($a) <=> $sentFirst($b));
        foreach ($tx as $ti => $t) {
            if (!is_array($t) || !is_string($t['body'] ?? null)) {
                $warn[] = "staff_text_invalid:staff_texts.$ti";
                continue;
            }
            $tb = \KD\Domain\Texts::normalise($t['body']);
            $sentAt = ($t['status'] ?? 'queued') === 'sent' ? ($iso($t['sent_at'] ?? null, "staff_texts.$ti.sent_at") ?? $signed) : null;
            if ($sentAt === null && \KD\Domain\HouseRules::smsProblems($tb, \KD\Domain\Texts::wordingOf($tb, $lead)) !== []) {
                $warn[] = "staff_text_dropped:staff_texts.$ti";
                Activity::add((int)$lead['id'], 'note', ['text' => 'Text waiting in the old tracker, not carried over (house rules): ' . mb_substr($tb, 0, 500), 'meta' => ['imported' => true]]);
                continue;
            }
            $tc = \KD\Domain\Texts::counts($lead);
            if ($sentAt === null && ($tc['waiting'] > 0 || $tc['sent'] + $tc['waiting'] >= \KD\Domain\Texts::cap())) {
                $warn[] = "staff_text_dropped:staff_texts.$ti";
                Activity::add((int)$lead['id'], 'note', ['text' => 'Text waiting in the old tracker, not carried over (one at a time, ' . \KD\Domain\Texts::cap() . ' per person): ' . mb_substr($tb, 0, 500), 'meta' => ['imported' => true]]);
                continue;
            }
            $by = 'claude';
            if (is_string($t['by'] ?? null) && str_starts_with($t['by'], 'user:')) {
                $uid = Db::val('SELECT id FROM `user` WHERE email = :e', ['e' => mb_strtolower(substr($t['by'], 5))]);
                $by = $uid === null ? 'claude' : (string)$uid;
            }
            \KD\Domain\Texts::insert($lead, $tb, null, $by, null, ['sent_at' => $sentAt, 'queued_at' => $iso($t['queued_at'] ?? null, "staff_texts.$ti.queued_at"), 'imported' => true]);
            if ($sentAt === null) {
                $warn[] = 'staff_text_queued';
                Activity::add((int)$lead['id'], 'text', ['text' => $tb, 'meta' => ['label' => 'Text waiting in the old tracker: Claude sends it through Dentally from here', 'imported' => true]]);
            }
        }
        // What they've told us and the old tracker's checks (V1.2 F1, F3): "CONFIRM NAME (could be …)" is never dropped.
        $nSet = $nBefore = $nAfter = $nChanged = [];
        self::importNotes($lead, $il, false, $warn, $nSet, $nBefore, $nAfter, $nChanged);
        self::importFile($lead, $il, $warn, $nSet, $nBefore, $nAfter, $nChanged);
        if ($nSet !== []) {
            $lead = Leads::update($lead, $nSet, 'import_update', ['before' => $nBefore, 'after' => $nAfter, 'reason' => 'Claude (import)', 'op' => 'import', 'bump' => false]);
        }
        Activity::add((int)$lead['id'], 'system', ['meta' => ['label' => 'Imported from the prototype tracker']]);
        $lead = Leads::byId((int)$lead['id']);
        Audit::record('import_lead', 'lead', (string)$lead['public_id'], null, [
            'name' => $name, 'phone' => $phone, 'email' => $email, 'postcode' => $postcode, 'stage' => $lead['stage'], 'ref' => $ref,
            'first_email_sent_at' => $lead['first_email_sent_at'], 'text_sent_at' => $lead['text_sent_at'],
        ], ['lead_id' => (int)$lead['id'], 'reason' => 'Claude (import)']);
        ChangeFeed::record('lead', (string)$lead['public_id'], 'import', ['stage' => $lead['stage'], 'source' => $lead['source']]);
        if (Rules::checkDuplicates($lead) !== []) {
            $warn[] = 'possible_duplicate';
        }
        return ['ref' => $ref, 'id' => $lead['public_id'], 'result' => 'created', 'persons' => $personIds, 'warnings' => array_values(array_unique($warn))];
    }

    /**
     * The import's told_us ({channel: line}) and needs (the old tracker's "needs" list) for one lead, added to the
     * caller's $set/$before/$after (V1.2 F1, F3). Needs the Lead Desk works out itself (DOB, address, family) are
     * left out; the rest ("CONFIRM NAME (could be …)") become the lead's tracker checks, shown under Still needed.
     * After work in the Lead Desk ($worked) the stored checks and told-us lines are kept and only empty ones are
     * filled (crm_newer:tracker_checks, crm_newer:told_us.<channel>). Before migration 0025: told_us_not_saved.
     */
    private static function importNotes(array $lead, array $il, bool $worked, array &$warn, array &$set, array &$before, array &$after, array &$changed): void
    {
        $hasTold = array_key_exists('told_us', $il) && $il['told_us'] !== null;
        $hasNeeds = array_key_exists('needs', $il) && $il['needs'] !== null;
        if (!$hasTold && !$hasNeeds) {
            return;
        }
        if (!\KD\Domain\ToldUs::ready()) {
            $warn[] = 'told_us_not_saved';
            return;
        }
        if ($hasNeeds) {
            if (!is_array($il['needs'])) {
                $warn[] = 'needs_invalid';
            } else {
                $in = \KD\Domain\ToldUs::trackerChecks($il['needs']);
                $cur = \KD\Domain\ToldUs::checks($lead);
                if ($in !== $cur && $in !== []) {
                    if ($worked && $cur !== []) {
                        $warn[] = 'crm_newer:tracker_checks';
                    } else {
                        $set += \KD\Domain\ToldUs::checkColumns($in);
                        $before['tracker_checks'] = $cur === [] ? null : implode("\n", $cur);
                        $after['tracker_checks'] = implode("\n", $in);
                        $changed[] = 'tracker_checks';
                    }
                }
            }
        }
        if ($hasTold) {
            [$changes, $errors] = \KD\Domain\ToldUs::parse($il['told_us'], $lead);
            foreach (array_keys($errors) as $ek) {
                $warn[] = 'told_us_refused:' . (substr((string)$ek, strlen('told_us.')) ?: 'all');
            }
            if ($worked) {
                $lines = \KD\Domain\ToldUs::lines($lead);
                foreach ($changes as $ch => $v) {
                    if (isset($lines[$ch]) && $lines[$ch]['text'] !== $v) {
                        $warn[] = "crm_newer:told_us.$ch";
                        unset($changes[$ch]);
                    }
                }
            }
            [$cols, $old, $new] = $changes === [] ? [[], null, null] : \KD\Domain\ToldUs::apply($lead, $changes, 'claude');
            if ($cols !== []) {
                $set += $cols;
                $before['told_us'] = $old;
                $after['told_us'] = $new;
                $changed[] = 'told_us';
            }
        }
    }

    /**
     * The import's form_answers (what they typed on the form) and family_hints ("Son, 9") for one lead (V1.2 E3, E5,
     * migration 0027), added to the caller's $set/$before/$after. Form answers only fill a blank (what they typed
     * doesn't change); hints are replaced (staff never edit them). A value that names another practice, the group,
     * NHS wording or health details is left out with a warning. Before 0027: form_answers_not_saved.
     */
    private static function importFile(array $lead, array $il, array &$warn, array &$set, array &$before, array &$after, array &$changed): void
    {
        $hasForm = isset($il['form_answers']);
        $hasHints = array_key_exists('family_hints', $il);
        if (!$hasForm && !$hasHints) {
            return;
        }
        if (!\KD\Domain\PatientFile::ready()) {
            $warn[] = 'form_answers_not_saved';
            return;
        }
        if ($hasForm && ($lead['form_answers_enc'] ?? null) === null) {
            [$list, $w] = \KD\Domain\PatientFile::parseAnswers($il['form_answers'], $lead);
            array_push($warn, ...$w);
            if ($list !== []) {
                $set += \KD\Domain\PatientFile::answerColumns($list);
                $before['form_answers'] = null;
                $after['form_answers'] = \KD\Domain\PatientFile::flat($list);
                $changed[] = 'form_answers';
            }
        }
        if ($hasHints) {
            [$list, $w] = $il['family_hints'] === null ? [[], []] : \KD\Domain\PatientFile::parseHints($il['family_hints'], $lead);
            array_push($warn, ...$w);
            $cur = \KD\Domain\PatientFile::hints($lead);
            if ($list !== $cur && !($list === [] && $w !== [])) {
                $set += \KD\Domain\PatientFile::hintColumns($list);
                $before['family_hints'] = $cur === [] ? null : implode("\n", $cur);
                $after['family_hints'] = $list === [] ? null : implode("\n", $list);
                $changed[] = 'family_hints';
            }
        }
    }

    /** Claude's own changes that come from the person (a reply) and so are newer than the prototype. */
    private const CLAUDE_FROM_PERSON = ['lead_update', 'person_add', 'person_details', 'details_proposed', 'family_closed', 'stage_change', 'details_rules'];

    /**
     * Has the Lead Desk worked on this lead (or one of its people) since it was imported? Any change by staff or by
     * the patient (their own form), or Claude's changes from a reply. Reads never count. Counted from the import,
     * not the last refresh, so work a refresh kept is kept by every later refresh too.
     */
    private static function workedSinceImport(array $lead): bool
    {
        $since = Db::val("SELECT MIN(at) FROM audit WHERE entity = 'lead' AND entity_id = :p AND action = 'import_lead'", ['p' => (string)$lead['public_id']])
            ?? (string)$lead['created_at'];
        $in = implode(',', array_map(static fn($a) => Db::pdo()->quote($a), self::CLAUDE_FROM_PERSON));
        return Db::val(
            "SELECT 1 FROM audit WHERE at >= :s
               AND ((actor_type IN ('user', 'patient') AND action NOT IN ('view_lead', 'view_sensitive', 'export')) OR (actor_type = 'claude' AND action IN ($in)))
               AND ((entity = 'lead' AND entity_id = :p) OR (entity = 'person' AND entity_id IN (SELECT public_id FROM person WHERE lead_id = :l)))
             LIMIT 1",
            ['s' => $since, 'p' => (string)$lead['public_id'], 'l' => (int)$lead['id']]
        ) !== null;
    }

    /** A tag in the old tracker that means the person said stop (as the import tool reads it). */
    private const STOP_TAG = '/\b(stop|stopped|do not contact|don\'?t contact|unsubscribed?|opted out)\b/i';

    /**
     * refresh: bring a lead an earlier import made up to date from the prototype (CONTRACT 12.2.15).
     * Fills and updates; never deletes a person, never lifts a Stop, never removes a tag, never changes a
     * person's Dentally id or status except to fill an empty one, and never queues anything in the outbox.
     * Every change is audited as Claude, reason "Claude (import)". Runs in the caller's transaction.
     */
    private static function refreshOne(array $il, string $k, string $ref, string $name, array $ex): array
    {
        $warn = [];
        $reason = 'Claude (import)';
        $done = static function (string $result, array $persons = []) use (&$warn, $ref, $ex): array {
            return ['ref' => $ref, 'id' => $ex['public_id'], 'result' => $result, 'persons' => $persons, 'warnings' => array_values(array_unique($warn))];
        };
        if ($ex['erased_at'] !== null || (int)$ex['is_practice'] === 1) {
            $warn[] = 'erased';
            return $done('skipped');
        }
        if ($ex['merged_into_id'] !== null) {
            $warn[] = 'merged';
            return $done('skipped');
        }
        $lead = Leads::byId((int)$ex['id'], true);
        // The same checks as a new import.
        if (self::isoField($il['signed_up_at'] ?? null, 'signed_up_at', $warn) === null) {
            throw HttpError::validation(["$k.signed_up_at" => 'ISO-8601 with an offset.']);
        }
        $stageIn = is_string($il['stage'] ?? null) ? mb_strtolower(trim($il['stage'])) : '';
        $stage = self::STAGE_ALIASES[$stageIn] ?? null;
        if ($stage === null) {
            throw HttpError::validation(["$k.stage" => 'One of the 7 stages.']);
        }
        $phone = null;
        if (isset($il['phone']) && $il['phone'] !== '' && $il['phone'] !== null) {
            $phone = is_string($il['phone']) ? Phone::toE164($il['phone']) : null;
            if ($phone === null) {
                $warn[] = 'phone_invalid';
            }
        }
        $email = is_string($il['email'] ?? null) && filter_var(trim($il['email']), FILTER_VALIDATE_EMAIL) ? trim($il['email']) : null;
        if (isset($il['email']) && $il['email'] !== '' && $il['email'] !== null && $email === null) {
            $warn[] = 'email_invalid';
        }
        $now = Clock::now();
        $changed = [];
        $set = [];
        $before = [];
        $after = [];
        // Worked in the Lead Desk since this lead was imported (staff, the patient's own form, or
        // Claude from a reply): that work is newer than the prototype, so the refresh keeps the Lead Desk's
        // stage, next step, name, phone, email, postcode and person details, fills only empty ones, and reports
        // each difference as crm_newer:<field> for a person to decide. Reads (view_*, export) don't count.
        $worked = self::workedSinceImport($lead);
        $erasedPersons = (int)Db::val('SELECT COUNT(*) FROM person WHERE lead_id = :l AND erased_at IS NOT NULL', ['l' => (int)$lead['id']]);

        // ---- the lead's own fields (an empty incoming value never blanks a stored one)
        if ($lead['name'] === Views::UNREADABLE) {
            $warn[] = 'name_unreadable'; // the stored name won't decrypt (owner flag raised): never written over blind
        } elseif ($name !== $lead['name']) {
            if ($worked) {
                $warn[] = 'crm_newer:name';
            } else {
                [$first] = Leads::splitName($name);
                $set += ['name' => $name, 'first_name' => $first, 'name_norm' => Text::nameNorm($name)];
                $changed[] = 'name';
            }
        }
        $curPhone = Leads::phone($lead);
        if ($phone !== null && $phone !== $curPhone) {
            if ($worked && $curPhone !== null) {
                $warn[] = 'crm_newer:phone';
            } else {
                // A number marked wrong stays marked wrong until a person checks the new one.
                $set += ContactIndex::phoneColumns($phone) + ($lead['phone_status'] === 'wrong' ? ['phone_status' => 'wrong'] : ['phone_status' => 'ok']);
                if ($lead['phone_status'] === 'wrong') {
                    $warn[] = 'phone_still_marked_wrong';
                }
                $before['phone'] = $curPhone;
                $after['phone'] = $phone;
                $changed[] = 'phone';
            }
        }
        $curEmail = Leads::email($lead);
        if ($email !== null && $email !== $curEmail) {
            if ($worked && $curEmail !== null) {
                $warn[] = 'crm_newer:email';
            } else {
                $set += ContactIndex::emailColumns($email);
                $before['email'] = $curEmail;
                $after['email'] = $email;
                $changed[] = 'email';
            }
        }
        $postcode = is_string($il['postcode'] ?? null) ? Text::postcode($il['postcode']) : null;
        if ($postcode !== null && $postcode !== $lead['postcode']) {
            if ($worked && $lead['postcode'] !== null) {
                $warn[] = 'crm_newer:postcode';
            } else {
                $set += ['postcode' => $postcode, 'postcode_key' => Text::postcodeKey($postcode)];
                $changed[] = 'postcode';
            }
        }
        $src = $il['source'] ?? null;
        if (in_array($src, self::SOURCES, true) && $src !== 'other' && $src !== $lead['source']) {
            $set['source'] = $src;
            $changed[] = 'source';
        }
        if (is_string($il['ad_name'] ?? null) && trim($il['ad_name']) !== '' && mb_substr($il['ad_name'], 0, 190) !== $lead['ad_name']) {
            $set['ad_name'] = mb_substr($il['ad_name'], 0, 190);
            $changed[] = 'ad_name';
        }
        $fp = is_int($il['form_people'] ?? null) && $il['form_people'] >= 1 ? min(4, $il['form_people']) : null;
        if ($fp !== null && $fp !== ($lead['form_people'] === null ? null : (int)$lead['form_people'])) {
            $set['form_people'] = $fp;
            $changed[] = 'form_people';
        }
        $who = in_array($il['form_who_for'] ?? null, ['adult', 'child', 'family'], true) ? $il['form_who_for'] : null;
        if ($who !== null && $who !== $lead['form_who_for']) {
            $set['form_who_for'] = $who;
            $changed[] = 'form_who_for';
        }
        // Background notes are written only by the import (staff can't edit them), so the newer text replaces the older.
        if (is_string($il['background'] ?? null) && trim($il['background']) !== '') {
            $bg = mb_substr($il['background'], 0, 20000);
            $curBg = $lead['background_notes_enc'] === null ? null : Crypto::openRow('lead', 'background_notes_enc', $lead);
            if ($bg !== $curBg) {
                $set['background_notes_enc'] = Crypto::field($bg);
                $before['background_notes'] = $curBg;
                $after['background_notes'] = $bg;
                $changed[] = 'background';
            }
        }

        // ---- tags (added, never removed) and Stop (set, never lifted)
        $tags = [];
        $stopHow = null;
        foreach ((array)($il['tags'] ?? []) as $t) {
            $key = is_string($t) ? (self::TAG_ALIASES[mb_strtolower(trim($t))] ?? null) : null;
            if ($key === null) {
                if (is_string($t) && preg_match(self::STOP_TAG, $t)) {
                    $stopHow = preg_match('/e-?mail/i', $t) ? 'email' : ($stopHow ?? 'sms');
                } else {
                    $warn[] = 'tag_unknown';
                }
                continue;
            }
            $tags[] = $key;
            if (in_array($key, ['phone_not_working', 'wrong_number'], true) && ($set['phone_status'] ?? $lead['phone_status']) !== 'wrong') {
                $set['phone_status'] = 'wrong';
                $changed[] = 'phone_status';
            }
        }
        $stopIn = $il['stop'] ?? null;
        if ($stopIn === true) {
            $stopHow ??= 'sms';
        } elseif ($stopIn === 'sms' || $stopIn === 'email') {
            $stopHow = $stopIn;
        } elseif ($stopIn !== null && $stopIn !== false) {
            $warn[] = 'stop_invalid';
        }
        $willStop = $stopHow !== null && (int)$lead['stop_all'] !== 1;
        $noCalls = $willStop || (int)$lead['stop_all'] === 1 || (int)$lead['stop_call'] === 1;

        // ---- stage and next step, mapped as on a new import. A next step the Lead Desk set is kept unless the
        // prototype gives a follow-up, the stage leaves the active ones, or the lead comes back into them.
        $active = in_array($stage, Leads::ACTIVE_STAGES, true);
        $wasActive = in_array($lead['stage'], Leads::ACTIVE_STAGES, true);
        $curType = (string)$lead['next_step_type'];
        $fu = is_array($il['follow_up'] ?? null) ? $il['follow_up'] : null;
        $fuAt = $fu === null ? null : self::isoField($fu['at'] ?? null, 'follow_up.at', $warn);
        $newStage = $stage;
        $ns = null;
        if ($active) {
            if ($fuAt !== null && ($fu['has_time'] ?? false) === true) {
                $newStage = 'callback';
                $ns = ['next_step_type' => 'callback', 'next_step_at' => Clock::db($fuAt)];
            } elseif ($stage === 'callback' && $curType === 'callback' && $fuAt === null) {
                // The Lead Desk already holds this call-back with its time: kept.
            } else {
                if ($stage === 'callback') {
                    $newStage = 'tocall';
                    $warn[] = 'callback_without_time';
                }
                if ($fuAt !== null) {
                    $ns = ['next_step_type' => 'ring', 'next_step_at' => Clock::db($fuAt)];
                } elseif (!$wasActive || $curType === 'callback' || ($curType === 'none' && $newStage !== $lead['stage'])) {
                    $ns = ['next_step_type' => 'ring', 'next_step_at' => Clock::db($now)];
                }
            }
            if ($noCalls) {
                $ns = null; // a Stop keeps the next step cleared
            }
        } elseif ($curType !== 'none') {
            if ($worked) {
                $warn[] = 'crm_newer:next_step';
            } else {
                $set += Leads::clearedNextStep();
                $changed[] = 'next_step';
            }
        }
        if ($ns !== null && ($ns['next_step_type'] !== $curType || $ns['next_step_at'] !== $lead['next_step_at'])) {
            if ($worked) {
                // The Lead Desk's own next step (a call-back staff booked, or none on a booked lead) is kept.
                $warn[] = 'crm_newer:next_step';
            } else {
                // Anyone on shift then (as on a new import).
                $set += $ns + ['next_step_user_id' => null, 'next_step_band' => null, 'next_step_source' => 'import'];
                $changed[] = 'next_step';
            }
        }
        if ($newStage !== $lead['stage'] && $worked) {
            // Booked, Complete or Lost in the Lead Desk is never sent back by an older prototype stage.
            $warn[] = 'crm_newer:stage';
        } elseif ($newStage !== $lead['stage']) {
            $set += ['stage' => $newStage, 'stage_entered_at' => Clock::db($now)];
            if ($newStage === 'lost') {
                $set += ['lost_at' => Clock::db($now), 'retention_review_at' => Clock::db($now->modify('+6 months'))];
            } elseif ($lead['stage'] === 'lost') {
                $set += ['lost_at' => null, 'retention_review_at' => null];
            }
            $changed[] = 'stage';
        }
        // ---- what they've told us and the old tracker's checks (V1.2 F1, F3)
        self::importNotes($lead, $il, $worked, $warn, $set, $before, $after, $changed);
        self::importFile($lead, $il, $warn, $set, $before, $after, $changed);
        if ($set !== [] || $after !== []) {
            $lead = Leads::update($lead, $set, 'import_update', ['before' => $before, 'after' => $after, 'reason' => $reason, 'op' => 'import']);
        }
        $bumped = $set !== [] || $after !== [];

        // ---- Facebook lead ids and sheet rows this lead doesn't hold yet (Monday's upsert matches on them)
        $keys = self::importKeys($il, $warn, (int)$lead['id']);
        $newKeys = 0;
        foreach ($keys as $kind => $vals) {
            foreach ($vals as $v) {
                Db::insert('lead_key', ['kind' => $kind, 'key_value' => (string)$v, 'lead_id' => (int)$lead['id'], 'created_at' => Clock::db($now)]);
                $newKeys++;
            }
        }
        if ($newKeys > 0) {
            $changed[] = 'keys';
        }
        foreach (array_unique($tags) as $t) {
            $n = Db::exec('INSERT IGNORE INTO lead_tag (lead_id, tag_key, created_at, created_by) VALUES (:l, :t, :a, \'claude\')', ['l' => (int)$lead['id'], 't' => $t, 'a' => Clock::db()]);
            if ($n > 0) {
                Audit::record('tag_add', 'lead', (string)$lead['public_id'], null, ['tag' => $t], ['lead_id' => (int)$lead['id'], 'reason' => $reason]);
                $changed[] = 'tags';
            }
        }
        if ($willStop) {
            // The same Stop as POST /api/v1/leads/{id}/stop, without the Dentally "Do not contact" note: a refresh
            // queues nothing. The warning says when that note would have gone, so a person can add it.
            $inDentally = (int)Db::val("SELECT COUNT(*) FROM person WHERE lead_id = :l AND (dentally_patient_id IS NOT NULL OR dentally_status = 'in_dentally') AND erased_at IS NULL", ['l' => (int)$lead['id']]);
            $lead = Stops::set($lead, ['all'], $stopHow, 'Carried over from the prototype tracker', false)['lead'];
            if ($inDentally > 0) {
                $warn[] = 'stop_dentally_note_not_queued';
            }
            $changed[] = 'stop';
            $bumped = true;
        }

        // ---- persons: matched by Dentally id, else name + DOB, else DOB (a spelling fixed on one side), else name
        // (the same role first), else the main person. Updated, or added. Never deleted, never re-added once erased.
        $existing = Household::personsOf((int)$lead['id']);
        $taken = [];
        $personIds = [];
        $sort = (int)(Db::val('SELECT COALESCE(MAX(sort_order), 0) FROM person WHERE lead_id = :l', ['l' => (int)$lead['id']]) ?? 0);
        $main = null;
        foreach ($existing as $e) {
            if ($e['role'] === 'main') {
                $main = $e;
                break;
            }
        }
        $mainSeen = false;
        $personsTouched = false;
        $unmatched = [];
        foreach ((array)($il['persons'] ?? []) as $pi => $ip) {
            if (!is_array($ip)) {
                continue;
            }
            $isMain = ($ip['role'] ?? 'member') === 'main' && !$mainSeen;
            $mainSeen = $mainSeen || $isMain;
            $pp = self::parsePerson($ip, $pi, $warn);
            $fn = $pp['first_name'] ?? ($isMain && $main !== null ? $main['first_name'] : null);
            $ln = $pp['last_name'] ?? ($isMain && $main !== null ? $main['last_name'] : null);
            // The same match key as name_hmac (Text::nameKey: accents, ß, apostrophes and hyphens aside), so
            // "Siobhan O’Neil" in the tracker is the "Siobhan O'Neil" the Lead Desk holds.
            $norm = Text::nameKey(trim(($fn ?? '') . ' ' . ($ln ?? '')));
            $keyOf = static fn(array $e): string => Text::nameKey(trim(($e['first_name'] ?? '') . ' ' . ($e['last_name'] ?? '')));
            $role = $isMain ? 'main' : 'member';
            $didOk = static fn(array $e): bool => $pp['did'] === null || $e['dentally_patient_id'] === null || $e['dentally_patient_id'] === '' || (string)$e['dentally_patient_id'] === $pp['did'];
            $pick = static function (callable $test) use ($existing, &$taken): ?array {
                foreach ($existing as $e) {
                    if (!isset($taken[(int)$e['id']]) && $test($e)) {
                        return $e;
                    }
                }
                return null;
            };
            $m = $pp['did'] === null ? null : $pick(static fn($e) => (string)$e['dentally_patient_id'] === $pp['did']);
            if ($m === null && $norm !== '' && isset($pp['dob'])) {
                $m = $pick(static fn($e) => $keyOf($e) === $norm && $e['dob'] === $pp['dob'] && $didOk($e));
            }
            if ($m === null && isset($pp['dob'])) {
                $m = $pick(static fn($e) => $e['role'] === $role && $e['dob'] === $pp['dob'] && $didOk($e));
                if ($m !== null) {
                    $warn[] = "person_name_differs:persons.$pi"; // the Lead Desk's spelling is kept
                }
            }
            if ($m === null && $norm !== '') {
                // Two people with the same name (a father and son): the same role first, so details never swap.
                $m = $pick(static fn($e) => $keyOf($e) === $norm && $e['role'] === $role && $didOk($e))
                    ?? $pick(static fn($e) => $keyOf($e) === $norm && $didOk($e));
            }
            if ($m === null && $isMain) {
                $m = $pick(static fn($e) => $e['role'] === 'main' && $didOk($e));
            }
            if ($m === null) {
                $unmatched[] = [$pi, $pp, $norm];
                continue;
            }
            $taken[(int)$m['id']] = true;
            $personIds[] = (string)$m['public_id'];
            $upd = [];
            $b = [];
            $a = [];
            $curAddr = $m['address_line1_enc'] === null ? null : Crypto::openRow('person', 'address_line1_enc', $m);
            // Details the Lead Desk holds and has worked on since the import are kept (only empty ones filled).
            $keep = static function (mixed $cur) use ($worked): bool {
                return $worked && $cur !== null && $cur !== '';
            };
            $kept = false;
            if (isset($pp['dob']) && $pp['dob'] !== $m['dob']) {
                if ($keep($m['dob'])) {
                    $kept = true;
                } else {
                    $upd += self::personDetailCols(['dob' => $pp['dob']]);
                    [$b['dob'], $a['dob']] = [$m['dob'], $pp['dob']];
                }
            }
            if (isset($pp['address_line1']) && $pp['address_line1'] !== $curAddr) {
                if ($keep($curAddr)) {
                    $kept = true;
                } else {
                    $upd += self::personDetailCols(['address_line1' => $pp['address_line1']]);
                    [$b['address_line1'], $a['address_line1']] = [$curAddr, $pp['address_line1']];
                }
            }
            if (isset($pp['postcode']) && $pp['postcode'] !== $m['postcode']) {
                if ($keep($m['postcode'])) {
                    $kept = true;
                } else {
                    $upd += self::personDetailCols(['postcode' => $pp['postcode']]);
                    [$b['postcode'], $a['postcode']] = [$m['postcode'], $pp['postcode']];
                }
            }
            if ($kept) {
                $warn[] = "crm_newer:persons.$pi";
            }
            $detailsChanged = $upd !== [];
            $hadDid = $m['dentally_patient_id'] !== null && $m['dentally_patient_id'] !== '';
            if ($detailsChanged && ($hadDid || $m['dentally_status'] === 'in_dentally')) {
                $warn[] = "dentally_not_updated:persons.$pi"; // the refresh queues no Dentally update
            }
            if ($pp['did'] !== null && !$hadDid) {
                // Filled, never changed: marked in Dentally as a new import would.
                $upd += ['dentally_patient_id' => $pp['did'], 'dentally_status' => 'in_dentally', 'dentally_synced_at' => Clock::db($now), 'dentally_error' => null]
                    + (Schema::auditCtxReady() ? ['dentally_error_enc' => null] : []);
                $b += ['dentally_status' => $m['dentally_status'], 'dentally_patient_id' => null];
                $a += ['dentally_status' => 'in_dentally', 'dentally_patient_id' => $pp['did']];
            } elseif ($pp['did'] !== null && (string)$m['dentally_patient_id'] !== $pp['did']) {
                $warn[] = "dentally_id_differs:persons.$pi";
            }
            if ($upd === []) {
                continue;
            }
            if ($detailsChanged && $m['details_source'] === null) {
                $upd['details_source'] = 'import';
            }
            $upd += ['version' => (int)$m['version'] + 1, 'updated_at' => Clock::db($now), 'updated_by' => 'claude'];
            Db::update('person', $upd, 'id = :id', ['id' => (int)$m['id']]);
            Audit::record('import_person_update', 'person', (string)$m['public_id'], $b, $a, ['lead_id' => (int)$lead['id'], 'person_id' => (int)$m['id'], 'reason' => $reason]);
            if (isset($upd['dentally_patient_id'])) {
                // Already in Dentally: a push still waiting for them would make a second patient there. One Claude
                // has already claimed is cancelled too, and reported: Claude may be creating them right now.
                foreach (Db::all("SELECT * FROM outbox WHERE person_id = :p AND action = 'push_dentally' AND status IN ('queued','claimed') FOR UPDATE", ['p' => (int)$m['id']]) as $o) {
                    if ($o['status'] === 'claimed') {
                        $warn[] = "dentally_push_in_flight:persons.$pi";
                    }
                    Outbox::cancel($o, 'not_needed');
                }
                Flags::resolveByKey('dentally_error', 'person:' . $m['public_id'], 'In Dentally');
            }
            $personsTouched = true;
            $changed[] = 'persons';
        }
        // Someone new in the family: added as a new import adds them, without any Dentally push. Not when the
        // household holds someone erased (they can't be told apart from a newcomer), and not when the Lead Desk
        // has worked on the lead and someone there is still unmatched (renamed there, most likely).
        $leftOver = array_filter($existing, static fn($e) => !isset($taken[(int)$e['id']]));
        foreach ($unmatched as [$pi, $pp, $norm]) {
            if ($norm === '') {
                $warn[] = "person_without_name:persons.$pi";
                continue;
            }
            if ($erasedPersons > 0) {
                $warn[] = "person_not_added_erased:persons.$pi";
                continue;
            }
            if ($worked && $leftOver !== []) {
                $warn[] = "person_unmatched:persons.$pi";
                continue;
            }
            $hasDetails = isset($pp['dob']) || isset($pp['address_line1']);
            $pub = Ulid::new();
            $ins = self::personDetailCols($pp) + [
                'dentally_status' => $pp['did'] !== null ? 'in_dentally' : 'not_yet',
                'dentally_patient_id' => $pp['did'],
                'dentally_synced_at' => $pp['did'] !== null ? Clock::db($now) : null,
                'updated_at' => Clock::db($now), 'updated_by' => 'claude',
            ] + ($hasDetails ? ['details_source' => 'import'] : []) + Names::personColumns($pp['first_name'] ?? null, $pp['last_name'] ?? null, $pub);
            if ($pp['did'] === null && $pp['pending']) {
                $warn[] = "push_dentally_not_queued:persons.$pi";
            }
            $pid = Db::insert('person', $ins + ['public_id' => $pub, 'lead_id' => (int)$lead['id'], 'role' => 'member', 'sort_order' => min(255, ++$sort), 'created_at' => Clock::db($now)]);
            Audit::record('import_person', 'person', $pub, null, [
                'first_name' => $pp['first_name'] ?? null, 'last_name' => $pp['last_name'] ?? null, 'dob' => $pp['dob'] ?? null,
                'address_line1' => $pp['address_line1'] ?? null, 'dentally_status' => $ins['dentally_status'],
            ], ['lead_id' => (int)$lead['id'], 'person_id' => $pid, 'reason' => $reason]);
            $taken[$pid] = true;
            $personIds[] = $pub;
            $personsTouched = true;
            $changed[] = 'persons_added';
        }
        if ($personIds === [] && $main !== null) {
            $personIds[] = (string)$main['public_id'];
        }

        // ---- history: only rows not already there (kind + time + outcome + words), never twice. None while the
        // household holds someone erased: their words were removed from the history and must not come back.
        $seen = [];
        foreach (Db::all('SELECT kind, at, outcome, text_enc, external_ref FROM activity WHERE lead_id = :l', ['l' => (int)$lead['id']]) as $r) {
            if (is_string($r['external_ref']) && str_starts_with($r['external_ref'], 'import:')) {
                $seen[$r['external_ref']] = true;
            }
            $seen[self::historyKey((string)$r['kind'], (string)$r['at'], $r['outcome'], $r['text_enc'] === null ? null : Crypto::decrypt($r['text_enc']))] = true;
        }
        $added = 0;
        foreach ((array)($il['activity'] ?? []) as $ai => $a) {
            $row = self::importActivity($a, $ai, $warn);
            if ($row === null) {
                continue;
            }
            [$kind, $o] = $row;
            $hk = self::historyKey($kind, Clock::db($o['at']), $o['outcome'], $o['text'] === '' ? null : $o['text']);
            if (isset($seen[$hk])) {
                continue;
            }
            $seen[$hk] = true;
            if ($erasedPersons > 0) {
                $warn[] = 'history_not_added_erased';
                continue;
            }
            Activity::add((int)$lead['id'], $kind, $o + ['external_ref' => $hk]);
            $added++;
        }
        if ($added > 0) {
            $changed[] = 'history';
        }
        if (is_array($il['staff_texts'] ?? null) && $il['staff_texts'] !== []) {
            $warn[] = 'staff_texts_not_refreshed'; // a refresh never queues a text
        }

        if ($changed === []) {
            return $done('unchanged', $personIds);
        }
        $changed = array_values(array_unique($changed));
        if (!$bumped) {
            Db::exec('UPDATE `lead` SET version = version + 1, updated_at = :t, updated_by = \'claude\' WHERE id = :id', ['t' => Clock::db(), 'id' => (int)$lead['id']]);
        }
        Activity::add((int)$lead['id'], 'system', ['meta' => ['label' => 'Updated from the prototype tracker']]);
        Audit::record('import_refresh', 'lead', (string)$lead['public_id'], null, ['ref' => $ref, 'fields' => $changed, 'count' => $added],
            ['lead_id' => (int)$lead['id'], 'reason' => $reason]);
        if ($personsTouched || !$bumped) {
            ChangeFeed::record('lead', (string)$lead['public_id'], 'import', ['changed' => array_values(array_intersect($changed, ['persons', 'persons_added', 'tags', 'keys', 'history']))]);
        }
        if (array_intersect($changed, ['name', 'phone', 'email', 'postcode', 'persons', 'persons_added']) !== [] && Rules::checkDuplicates(Leads::byId((int)$lead['id'])) !== []) {
            $warn[] = 'possible_duplicate';
        }
        return $done('updated', $personIds);
    }
}

/** Carries a dry-run result out of the transaction so everything is rolled back. */
final class DryRunRollback extends \RuntimeException
{
    public function __construct(public readonly array $result)
    {
        parent::__construct('dry run');
    }
}
