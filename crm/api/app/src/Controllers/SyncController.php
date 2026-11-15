<?php
declare(strict_types=1);

namespace KD\Controllers;

use KD\Auth\Ctx;
use KD\Core\Audit;
use KD\Core\ChangeFeed;
use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Request;
use KD\Core\Json;
use KD\Core\Ulid;
use KD\Domain\Activity;
use KD\Domain\Callbacks;
use KD\Domain\ContactIndex;
use KD\Domain\Details;
use KD\Domain\Flags;
use KD\Domain\Household;
use KD\Domain\Leads;
use KD\Domain\Outbox;
use KD\Domain\Phone;
use KD\Domain\Rules;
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
    public static function upsert(Request $req, Ctx $ctx): array
    {
        $leads = $req->json()['leads'] ?? null;
        if (!is_array($leads) || !array_is_list($leads) || $leads === [] || count($leads) > 100) {
            throw HttpError::validation(['leads' => '1 to 100 sign-ups.']);
        }
        $norm = [];
        $errors = [];
        foreach ($leads as $i => $u) {
            try {
                $norm[] = self::normaliseSignup(is_array($u) ? $u : [], "leads.$i");
            } catch (HttpError $e) {
                $errors += $e->extra['fields'] ?? ["leads.$i" => 'Invalid.'];
            }
        }
        if ($errors !== []) {
            throw HttpError::validation($errors);
        }
        $results = [];
        foreach ($norm as $n) {
            $results[] = Db::tx(static fn() => self::upsertOne($n, false));
        }
        return ['results' => $results];
    }

    /** POST /api/v1/intake {lead} — create-only (the website form's Apps Script, week 1). */
    public static function intake(Request $req, Ctx $ctx): array
    {
        $u = $req->json()['lead'] ?? null;
        if (!is_array($u)) {
            throw HttpError::validation(['lead' => 'One sign-up.']);
        }
        $n = self::normaliseSignup($u, 'lead');
        return Db::tx(static fn() => self::upsertOne($n, true));
    }

    /** @return array<string,mixed> */
    private static function normaliseSignup(array $u, string $k): array
    {
        $e = [];
        $ref = $u['ref'] ?? null;
        if (!is_string($ref) || $ref === '' || strlen($ref) > 100) {
            $e["$k.ref"] = 'Your own reference for this row.';
        }
        $name = is_string($u['name'] ?? null) ? trim(preg_replace('/\s+/', ' ', $u['name']) ?? '') : '';
        if ($name === '' || mb_strlen($name) > 160) {
            $e["$k.name"] = 'Required.';
        }
        try {
            $signed = Clock::parseIso((string)($u['signed_up_at'] ?? ''));
        } catch (\Throwable) {
            $e["$k.signed_up_at"] = 'ISO-8601 with an offset.';
            $signed = null;
        }
        $consent = $u['consent'] ?? null;
        $cAt = null;
        if (!is_array($consent) || !in_array($consent['source'] ?? null, ['meta_form', 'website_form'], true)) {
            $e["$k.consent.source"] = 'meta_form or website_form.';
        } else {
            try {
                $cAt = Clock::parseIso((string)($consent['at'] ?? ''));
            } catch (\Throwable) {
                $e["$k.consent.at"] = 'ISO-8601 with an offset.';
            }
        }
        $phone = null;
        $phoneInvalid = false;
        if (isset($u['phone']) && $u['phone'] !== '' && $u['phone'] !== null) {
            $phone = is_string($u['phone']) ? Phone::toE164($u['phone']) : null;
            $phoneInvalid = $phone === null;
        }
        $email = null;
        if (isset($u['email']) && is_string($u['email']) && trim($u['email']) !== '') {
            $email = filter_var(trim($u['email']), FILTER_VALIDATE_EMAIL) ? trim($u['email']) : null;
        }
        $fp = $u['form_people'] ?? null;
        if ($fp !== null && (!is_int($fp) || $fp < 1 || $fp > 4)) {
            $e["$k.form_people"] = '1 to 4.';
        }
        $who = $u['form_who_for'] ?? null;
        if ($who !== null && !in_array($who, ['adult', 'child', 'family'], true)) {
            $e["$k.form_who_for"] = 'adult, child or family.';
        }
        $reg = $u['form_registered_elsewhere'] ?? null;
        if ($reg !== null && !in_array($reg, ['yes', 'no', 'not_sure'], true)) {
            $e["$k.form_registered_elsewhere"] = 'yes, no or not_sure.';
        }
        // "She already got the opener": the sign-up form's own script texted and emailed her when she signed
        // up. Left out = that happened (the default for every form sign-up); a time = it went then; null = it
        // didn't (the sheet says so). The tool never queues an opener text either way.
        $opener = ['email' => 'form', 'text' => 'form'];
        foreach (['first_email_sent_at' => 'email', 'text_sent_at' => 'text'] as $f => $kk) {
            if (!array_key_exists($f, $u)) {
                continue;
            }
            if ($u[$f] === null) {
                $opener[$kk] = null;
                continue;
            }
            try {
                $t = Clock::parseIso((string)$u[$f]);
                $opener[$kk] = $t > Clock::now() ? Clock::now() : $t;
            } catch (\Throwable) {
                $e["$k.$f"] = 'ISO-8601 with an offset, or null if it was not sent.';
            }
        }
        if ($e !== []) {
            throw HttpError::validation($e);
        }
        $source = in_array($u['source'] ?? null, self::SOURCES, true) ? $u['source'] : 'other';
        return [
            'ref' => $ref, 'name' => $name, 'signed_up_at' => $signed, 'source' => $source,
            'meta_lead_id' => is_string($u['meta_lead_id'] ?? null) && $u['meta_lead_id'] !== '' ? mb_substr($u['meta_lead_id'], 0, 64) : null,
            'sheet_row' => is_int($u['sheet_row'] ?? null) && $u['sheet_row'] > 0 ? $u['sheet_row'] : null,
            'ad_id' => is_string($u['ad_id'] ?? null) ? mb_substr($u['ad_id'], 0, 64) : null,
            'ad_name' => is_string($u['ad_name'] ?? null) ? mb_substr($u['ad_name'], 0, 190) : null,
            'phone' => $phone, 'phone_invalid' => $phoneInvalid, 'email' => $email,
            'postcode' => is_string($u['postcode'] ?? null) ? Text::postcode($u['postcode']) : null,
            'form_people' => $fp, 'form_who_for' => $who, 'form_registered_elsewhere' => $reg,
            'consent_source' => $consent['source'], 'consent_at' => $cAt,
            'consent_text_version' => is_string($consent['text_version'] ?? null) ? mb_substr($consent['text_version'], 0, 32) : null,
            'marketing_opt_in' => ($u['marketing_opt_in'] ?? false) === true,
            'opener_email' => $opener['email'], 'opener_text' => $opener['text'],
        ];
    }

    private static function matchExisting(array $n): array
    {
        $live = ' AND is_practice = 0 AND merged_into_id IS NULL AND erased_at IS NULL';
        foreach (['meta_lead_id', 'sheet_row'] as $kind) {
            if ($n[$kind] === null) {
                continue;
            }
            if ($l = Db::one("SELECT * FROM `lead` WHERE $kind = :m$live FOR UPDATE", ['m' => $n[$kind]])) {
                return [$l, 'stable'];
            }
            // Every sheet row / Facebook lead folded into one tracker person on Sunday (lead_key).
            if ($l = Db::one("SELECT l.* FROM `lead` l JOIN lead_key k ON k.lead_id = l.id WHERE k.kind = :k AND k.key_value = :m$live FOR UPDATE", ['k' => $kind, 'm' => (string)$n[$kind]])) {
                return [$l, 'stable'];
            }
        }
        if ($n['phone'] !== null && ($l = Db::one("SELECT * FROM `lead` WHERE phone_hmac = :h$live ORDER BY id LIMIT 1 FOR UPDATE", ['h' => Crypto::blindIndex('phone', $n['phone'])]))) {
            return [$l, 'contact'];
        }
        if ($n['email'] !== null && ($l = Db::one("SELECT * FROM `lead` WHERE email_hmac = :h$live ORDER BY id LIMIT 1 FOR UPDATE", ['h' => Crypto::emailIndex($n['email'])]))) {
            return [$l, 'contact'];
        }
        return [null, null];
    }

    private static function upsertOne(array $n, bool $createOnly): array
    {
        [$existing, $how] = self::matchExisting($n);
        $separate = $existing !== null && $how === 'contact' && (
            ($n['meta_lead_id'] !== null && $existing['meta_lead_id'] !== null && $existing['meta_lead_id'] !== $n['meta_lead_id'])
            || ($n['sheet_row'] !== null && $existing['sheet_row'] !== null && (int)$existing['sheet_row'] !== $n['sheet_row'])
        );
        if ($existing !== null && ($createOnly || $separate)) {
            if ($createOnly && !$separate) {
                return ['ref' => $n['ref'], 'id' => $existing['public_id'], 'result' => 'duplicate_suspected', 'flags' => []];
            }
        } elseif ($existing !== null) {
            return self::fillBlanks($existing, $n);
        }
        // Create (fires R1 and R18).
        [$first, $last] = Leads::splitName($n['name']);
        $row = [
            'source' => $n['source'], 'ad_id' => $n['ad_id'], 'ad_name' => $n['ad_name'],
            'meta_lead_id' => $separate && $existing['meta_lead_id'] === $n['meta_lead_id'] ? null : $n['meta_lead_id'],
            'sheet_row' => $separate && $existing['sheet_row'] !== null && (int)$existing['sheet_row'] === $n['sheet_row'] ? null : $n['sheet_row'],
            'signed_up_at' => Clock::db($n['signed_up_at']), 'name' => $n['name'], 'first_name' => $first, 'name_norm' => Text::nameNorm($n['name']),
            'postcode' => $n['postcode'], 'postcode_key' => Text::postcodeKey($n['postcode']),
            'form_people' => $n['form_people'], 'form_who_for' => $n['form_who_for'], 'form_registered_elsewhere' => $n['form_registered_elsewhere'],
            'consent_source' => $n['consent_source'], 'consent_at' => Clock::db($n['consent_at']), 'consent_text_version' => $n['consent_text_version'],
            'marketing_opt_in' => $n['marketing_opt_in'] ? 1 : 0, 'marketing_opt_in_at' => $n['marketing_opt_in'] ? Clock::db($n['consent_at']) : null,
            'stage' => 'new', 'next_step_type' => 'none',
        ] + ContactIndex::phoneColumns($n['phone']) + ContactIndex::emailColumns($n['email']);
        if ($n['phone'] === null) {
            $row['phone_type'] = $n['phone_invalid'] ? 'invalid' : 'unknown';
            $row['phone_status'] = 'unknown';
        }
        $lead = Leads::create($row, $first, $last, $n['phone']);
        Audit::record('lead_create', 'lead', (string)$lead['public_id'], null, [
            'name' => $n['name'], 'phone' => $n['phone'], 'email' => $n['email'], 'postcode' => $n['postcode'], 'source' => $n['source'], 'ref' => $n['ref'],
        ], ['lead_id' => (int)$lead['id']]);
        ChangeFeed::record('lead', (string)$lead['public_id'], 'create', ['source' => $n['source'], 'stage' => 'new']);
        Activity::add((int)$lead['id'], 'system', ['at' => $n['signed_up_at'], 'meta' => ['label' => 'Signed up · ' . ($n['form_people'] ?? 1) . ' ' . (($n['form_people'] ?? 1) === 1 ? 'person' : 'people') . ($n['ad_name'] ? ' · ' . $n['ad_name'] : '')]]);
        // One opener, one text and one Stop per person, not per lead: a second sign-up with the same mobile
        // or email keeps the earlier one's Stop (L1) and gets no second opener.
        $other = Rules::sameContact($lead);
        if ($other['stops'] !== []) {
            $lead = Stops::set($lead, $other['stops'], in_array($other['stop_how'], ['phone', 'whatsapp', 'email', 'sms', 'in_person', 'claude'], true) ? $other['stop_how'] : 'claude',
                'Stop carried over from an earlier sign-up with the same contact details')['lead'];
        }
        $matches = Rules::enabled('R18') ? Rules::duplicateMatches($lead) : [];
        $lead = Rules::firstContact($lead, Household::personsOf((int)$lead['id']), [
            'form_text' => $n['opener_text'] === 'form',
            'email_sent_at' => $n['opener_email'] === 'form' ? $n['signed_up_at'] : $n['opener_email'],
            'text_sent_at' => $n['opener_text'] === 'form' ? null : $n['opener_text'],
            'duplicate' => $separate || $matches !== [],
        ]);
        $dups = Rules::checkDuplicates($lead);
        return ['ref' => $n['ref'], 'id' => $lead['public_id'], 'result' => $dups !== [] || $separate ? 'duplicate_suspected' : 'created', 'flags' => $dups !== [] ? ['duplicate'] : []];
    }

    /** An update fills blank fields only; a changed non-blank value raises details_differ (§8.5). */
    private static function fillBlanks(array $lead, array $n): array
    {
        $set = [];
        $after = [];
        $differ = [];
        $fill = static function (string $col, mixed $v) use ($lead, &$set, &$differ): void {
            if ($v === null) {
                return;
            }
            $cur = $lead[$col];
            if ($cur === null || $cur === '') {
                $set[$col] = $v;
            } elseif ((string)$cur !== (string)$v) {
                $differ[] = $col;
            }
        };
        foreach (['ad_id', 'ad_name', 'form_people', 'form_who_for', 'form_registered_elsewhere'] as $c) {
            $fill($c, $n[$c]);
        }
        // Identifiers fill blanks only: a second sheet row or lead id for the same person is not a "detail".
        foreach (['meta_lead_id', 'sheet_row'] as $c) {
            if ($n[$c] !== null && $lead[$c] === null
                && (int)Db::val("SELECT COUNT(*) FROM `lead` WHERE $c = :v", ['v' => $n[$c]]) === 0) {
                $set[$c] = $n[$c];
            }
        }
        if ($n['postcode'] !== null) {
            if ($lead['postcode'] === null) {
                $set += ['postcode' => $n['postcode'], 'postcode_key' => Text::postcodeKey($n['postcode'])];
            } elseif ($lead['postcode'] !== $n['postcode']) {
                $differ[] = 'postcode';
            }
        }
        if ($n['phone'] !== null) {
            $cur = Leads::phone($lead);
            if ($cur === null) {
                $set += ContactIndex::phoneColumns($n['phone']) + ['phone_status' => 'ok'];
                $after['phone'] = $n['phone'];
            } elseif ($cur !== $n['phone']) {
                $differ[] = 'phone';
            }
        }
        if ($n['email'] !== null) {
            $cur = Leads::email($lead);
            if ($cur === null) {
                $set += ContactIndex::emailColumns($n['email']);
                $after['email'] = $n['email'];
            } elseif (mb_strtolower($cur) !== mb_strtolower($n['email'])) {
                $differ[] = 'email';
            }
        }
        if (Text::nameNorm($n['name']) !== $lead['name_norm']) {
            $differ[] = 'name';
        }
        $flags = [];
        if ($differ !== []) {
            Flags::raise('details_differ', [
                'lead_id' => (int)$lead['id'], 'assignee' => 'anyone', 'dedupe_key' => 'lead:' . $lead['public_id'],
                'text' => 'The sign-up sheet differs from the tracker · ' . Household::initials($lead['name']) . ': ' . implode(', ', array_unique($differ)) . '. The tracker was kept.',
            ]);
            $flags[] = 'details_differ';
        }
        if ($set === [] && $after === []) {
            return ['ref' => $n['ref'], 'id' => $lead['public_id'], 'result' => 'unchanged', 'flags' => $flags];
        }
        $lead = Leads::update($lead, $set, 'lead_upsert', ['after' => $after, 'op' => 'update']);
        if (isset($after['phone'])) {
            ContactIndex::writeGrams((int)$lead['id'], 'main', $after['phone']);
        }
        if (isset($after['phone']) || isset($after['email'])) {
            if (Rules::checkDuplicates($lead) !== []) {
                $flags[] = 'duplicate';
            }
        }
        return ['ref' => $n['ref'], 'id' => $lead['public_id'], 'result' => 'updated', 'flags' => $flags];
    }

    // ------------------------------------------------------------------ 12.2.5 read one lead (for Dentally)
    public static function lead(Request $req, Ctx $ctx): array
    {
        $lead = Leads::find($req->param('id'));
        if ((int)$lead['is_practice'] === 1) {
            throw HttpError::notFound('No such person.');
        }
        $persons = Household::personsOf((int)$lead['id']);
        Audit::record('view_sensitive', 'lead', (string)$lead['public_id'], null, ['fields' => ['phone', 'email', 'dob', 'address_line1']], ['lead_id' => (int)$lead['id'], 'reason' => 'Claude read for Dentally']);
        $alt = Leads::altPhone($lead);
        return [
            'id' => $lead['public_id'],
            'name' => $lead['name'],
            'first_name' => $lead['first_name'],
            'phone' => Leads::phone($lead),
            'phone_type' => $lead['phone_type'],
            'phone_status' => $lead['phone_status'],
            'email' => Leads::email($lead),
            'email_status' => $lead['email_status'],
            'alt_contact' => $alt === null && $lead['alt_contact_name'] === null ? null : ['name' => $lead['alt_contact_name'], 'phone' => $alt],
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
                'dob' => $p['dob'], 'address_line1' => $p['address_line1_enc'] === null ? null : Crypto::decrypt($p['address_line1_enc']),
                'postcode' => $p['postcode'] ?? $lead['postcode'], 'dentally_status' => $p['dentally_status'],
                'dentally_patient_id' => $p['dentally_patient_id'], 'dentally_error' => $p['dentally_error'],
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
            $p = Db::one('SELECT * FROM person WHERE public_id = :p AND erased_at IS NULL FOR UPDATE', ['p' => $req->param('id')]);
            $lead = $p === null ? null : Leads::byId((int)$p['lead_id']);
            if ($p === null || $lead === null || (int)$lead['is_practice'] === 1) {
                throw HttpError::notFound('No such person.');
            }
            $set = ['dentally_status' => $status, 'dentally_synced_at' => Clock::db(), 'version' => (int)$p['version'] + 1, 'updated_at' => Clock::db(), 'updated_by' => 'claude'];
            if ($status === 'in_dentally') {
                $set += ['dentally_patient_id' => $pid, 'dentally_error' => null];
            } else {
                $set['dentally_error'] = $error;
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
        return Db::tx(static function () use ($req, $b, $channel, $reading, $text, $ext, $received) {
            $lead = self::claudeLead($req->param('id'));
            $dupKey = 'reply:' . substr(hash('sha256', $ext), 0, 40);
            $seen = Db::one('SELECT * FROM activity WHERE lead_id = :l AND external_ref = :x', ['l' => (int)$lead['id'], 'x' => $ext]);
            if ($seen !== null) {
                $f = Db::one('SELECT public_id FROM flag WHERE dedupe_key = :d ORDER BY id DESC LIMIT 1', ['d' => $dupKey]);
                $meta = Json::decode($seen['meta_json']) ?? [];
                return ['result' => $meta['result'] ?? 'handled', 'activity_id' => $seen['public_id']] + ($f ? ['flag_id' => $f['public_id']] : []);
            }
            $result = 'flagged';
            $extracted = is_array($b['extracted'] ?? null) ? $b['extracted'] : [];
            if ($reading === 'stop') {
                Stops::set($lead, ['all'], $channel === 'sms' ? 'sms' : 'email', 'STOP reply');
                $result = 'handled';
            } else {
                if (isset($extracted['new_phone']) && is_string($extracted['new_phone']) && ($np = Phone::toE164($extracted['new_phone'])) !== null && $np !== Leads::phone($lead)) {
                    $old = Leads::phone($lead);
                    $set = ContactIndex::phoneColumns($np) + ['phone_status' => 'ok', 'whatsapp_ok' => 1];
                    if ($lead['phone_status'] === 'wrong' && in_array($lead['stage'], Leads::ACTIVE_STAGES, true)) {
                        $set += ['stage' => 'tocall', 'stage_entered_at' => Clock::db(), 'next_step_type' => 'ring', 'next_step_at' => Clock::db(), 'next_step_source' => 'rule'];
                    }
                    $lead = Leads::update($lead, $set, 'lead_update', ['before' => ['phone' => $old], 'after' => ['phone' => $np], 'op' => 'contact', 'reason' => 'Claude updated the phone from a reply']);
                    ContactIndex::writeGrams((int)$lead['id'], 'main', $np);
                    Activity::add((int)$lead['id'], 'claude', ['meta' => ['label' => 'Claude updated the phone from a reply']]);
                    Rules::checkDuplicates($lead);
                }
                if ($reading === 'details' && isset($extracted['persons']) && is_array($extracted['persons']) && $extracted['persons'] !== []) {
                    try {
                        $res = Details::save($lead, array_values($extracted['persons']), ['source' => 'claude_reply', 'confirmed_read_back' => false, 'user' => null]);
                        $lead = $res['lead'];
                        if ($res['household_complete']) {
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
                $sugg = array_intersect_key($sugg, array_flip(['kind', 'at', 'answer_key'])) + ['reading' => $reading, 'channel' => $channel];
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
    public static function adMetrics(Request $req, Ctx $ctx): array
    {
        $m = $req->json()['metrics'] ?? null;
        if (!is_array($m) || !array_is_list($m) || count($m) > 1000) {
            throw HttpError::validation(['metrics' => 'A list of daily rows (up to 1000).']);
        }
        $errors = [];
        foreach ($m as $i => $r) {
            if (!is_array($r) || !is_string($r['date'] ?? null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $r['date']) || !is_string($r['ad_id'] ?? null) || $r['ad_id'] === '' || !is_int($r['spend_pence'] ?? null) || $r['spend_pence'] < 0) {
                $errors["metrics.$i"] = '{date: YYYY-MM-DD, ad_id, spend_pence ≥ 0, …}';
            }
        }
        if ($errors !== []) {
            throw HttpError::validation($errors);
        }
        Db::tx(static function () use ($m): void {
            foreach ($m as $r) {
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
        $results = [];
        foreach ($leads as $i => $il) {
            if (!is_array($il)) {
                throw HttpError::validation(["leads.$i" => 'An object.']);
            }
            try {
                $results[] = Db::tx(static function () use ($il, $i, $dry) {
                    $r = self::importOne($il, "leads.$i");
                    if ($dry) {
                        throw new DryRunRollback($r);
                    }
                    return $r;
                });
            } catch (DryRunRollback $d) {
                $results[] = $d->result;
            }
        }
        return ['results' => $results, 'dry_run' => $dry];
    }

    private static function importOne(array $il, string $k): array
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
        if ($ex = Db::one('SELECT public_id FROM `lead` WHERE import_ref = :r', ['r' => $ref])) {
            return ['ref' => $ref, 'id' => $ex['public_id'], 'result' => 'skipped', 'persons' => [], 'warnings' => ['already_imported']];
        }
        $iso = static function (mixed $v, string $field) use (&$warn): ?\DateTimeImmutable {
            if ($v === null || $v === '') {
                return null;
            }
            try {
                return Clock::parseIso((string)$v);
            } catch (\Throwable) {
                $warn[] = "bad_time:$field";
                return null;
            }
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
        $keys = ['meta_lead_id' => [], 'sheet_row' => []];
        foreach (['meta_lead_id' => 'meta_lead_ids', 'sheet_row' => 'sheet_rows'] as $kind => $plural) {
            $vals = array_merge(array_key_exists($kind, $il) ? [$il[$kind]] : [], is_array($il[$plural] ?? null) ? array_values($il[$plural]) : []);
            foreach ($vals as $v) {
                $ok = $kind === 'sheet_row' ? is_int($v) && $v > 0 : is_string($v) && $v !== '' && strlen($v) <= 64;
                if (!$ok) {
                    if ($v !== null) {
                        $warn[] = "{$kind}_invalid";
                    }
                    continue;
                }
                $used = Db::val("SELECT id FROM `lead` WHERE $kind = :v", ['v' => $v]) ?? Db::val('SELECT lead_id FROM lead_key WHERE kind = :k AND key_value = :v', ['k' => $kind, 'v' => (string)$v]);
                if ($used !== null) {
                    $warn[] = 'key_in_use';
                    continue;
                }
                $keys[$kind][] = $v;
            }
            $keys[$kind] = array_values(array_unique($keys[$kind]));
        }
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
            'background_notes_enc' => is_string($il['background'] ?? null) && trim($il['background']) !== '' ? Crypto::encrypt(mb_substr($il['background'], 0, 20000)) : null,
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
        $main = Db::one("SELECT * FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$lead['id']]);
        $sort = 0;
        $mainSeen = false;
        foreach ((array)($il['persons'] ?? []) as $pi => $ip) {
            if (!is_array($ip)) {
                continue;
            }
            $isMain = ($ip['role'] ?? 'member') === 'main' && !$mainSeen;
            $mainSeen = $mainSeen || $isMain;
            $set = [];
            foreach (['first_name', 'last_name'] as $f) {
                if (is_string($ip[$f] ?? null) && trim($ip[$f]) !== '') {
                    $set[$f] = mb_substr(trim($ip[$f]), 0, 80);
                }
            }
            if (isset($ip['dob']) && $ip['dob'] !== null && $ip['dob'] !== '') {
                if (Details::dobError($ip['dob']) === null) {
                    $set['dob_enc'] = Crypto::encrypt($ip['dob']);
                    $set['dob_hmac'] = Crypto::blindIndex('dob', $ip['dob']);
                    $set['birth_year'] = (int)substr($ip['dob'], 0, 4);
                } else {
                    $warn[] = "dob_invalid:persons.$pi";
                }
            }
            if (is_string($ip['address_line1'] ?? null) && trim($ip['address_line1']) !== '') {
                $a = trim($ip['address_line1']);
                if (Details::addressError($a) === null) {
                    $set['address_line1_enc'] = Crypto::encrypt(mb_substr($a, 0, 120));
                } else {
                    $warn[] = "address_invalid:persons.$pi";
                }
            }
            if (is_string($ip['postcode'] ?? null) && ($pc = Text::postcode($ip['postcode'])) !== null) {
                $set['postcode'] = $pc;
                $set['postcode_key'] = Text::postcodeKey($pc);
            }
            $did = is_string($ip['dentally_patient_id'] ?? null) || is_int($ip['dentally_patient_id'] ?? null) ? mb_substr((string)$ip['dentally_patient_id'], 0, 32) : null;
            $pending = ($ip['pending'] ?? false) === true;
            $hasDetails = isset($set['dob_enc']) || isset($set['address_line1_enc']);
            $set['dentally_status'] = $did !== null && $did !== '' ? 'in_dentally' : ($pending ? 'pending' : 'not_yet');
            $set['dentally_patient_id'] = $did !== '' ? $did : null;
            $set['dentally_synced_at'] = $did !== null && $did !== '' ? Clock::db($now) : null;
            if ($hasDetails) {
                $set['details_source'] = 'import';
            }
            $set['name_norm'] = Text::nameNorm(trim(($set['first_name'] ?? ($isMain ? $main['first_name'] : '')) . ' ' . ($set['last_name'] ?? ($isMain ? $main['last_name'] : ''))));
            $set['updated_at'] = Clock::db($now);
            $set['updated_by'] = 'claude';
            if ($isMain) {
                Db::update('person', $set, 'id = :id', ['id' => (int)$main['id']]);
                $pid = (int)$main['id'];
                $pub = (string)$main['public_id'];
            } else {
                $sort++;
                $pub = Ulid::new();
                $pid = Db::insert('person', $set + ['public_id' => $pub, 'lead_id' => (int)$lead['id'], 'role' => 'member', 'sort_order' => $sort, 'created_at' => Clock::db($now)]);
            }
            $personIds[] = $pub;
            Audit::record('import_person', 'person', $pub, null, [
                'first_name' => $set['first_name'] ?? null, 'last_name' => $set['last_name'] ?? null, 'dob' => $ip['dob'] ?? null,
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
            if (!is_array($a)) {
                continue;
            }
            $at = $iso($a['at'] ?? null, "activity.$ai.at");
            if ($at === null) {
                continue;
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
            Activity::add((int)$lead['id'], $kind, [
                'at' => $at, 'actor' => $actorObj,
                'outcome' => is_string($a['outcome'] ?? null) ? mb_substr($a['outcome'], 0, 40) : null,
                'text' => is_string($a['text'] ?? null) ? mb_substr($a['text'], 0, 5000) : null,
                'meta' => ['imported' => true] + ($kind === 'system' && is_string($a['kind'] ?? null) ? ['label' => 'Earlier: ' . mb_substr((string)$a['kind'], 0, 60)] : []),
            ]);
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
}

/** Carries a dry-run result out of the transaction so everything is rolled back. */
final class DryRunRollback extends \RuntimeException
{
    public function __construct(public readonly array $result)
    {
        parent::__construct('dry run');
    }
}
