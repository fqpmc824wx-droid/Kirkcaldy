<?php
declare(strict_types=1);

namespace KD\Domain;

use KD\Core\Audit;
use KD\Core\ChangeFeed;
use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Http\HttpError;

/**
 * One door for every sign-up (META_INTEGRATION §1.7): Claude's upsert and intake (CONTRACT 12.2.4, 12.2.17),
 * the Meta webhook and the 5-minute safety poll. Moved here from SyncController (unchanged behaviour), plus:
 *
 * - withLock(): a server-wide named lock, GET_LOCK(CONCAT(DATABASE(), ':kd_signup'), 10), taken BEFORE the
 *   transaction and released in `finally` after it (never inside Db::tx, whose 1213/1205 retry would take
 *   the re-entrant lock twice and leave it held). If it can't be had: SignupBusy (Claude: 503 busy;
 *   webhook/poll: the intake row stays queued with a 1-minute backoff).
 * - the race fallback: an insert that still hits 1062 on uq_lead_meta re-reads the lead and fills blanks.
 * - `erased`: a sign-up whose Meta lead id belongs to someone who was erased is never recreated.
 * - opener reconciliation (§1.7.5, M28): the first time Claude's sheet row matches a person the webhook
 *   created on the assumption that the sheet sent her opener, the assumption is checked against the sheet.
 */
final class Signups
{
    public const LOCK = ':kd_signup';

    /**
     * Run $fn (which opens its own transaction) under the sign-up lock.
     * @template T
     * @param callable():T $fn
     * @return T
     * @throws SignupBusy
     */
    public static function withLock(callable $fn, ?int $wait = null): mixed
    {
        if (Db::inTx()) {
            throw new \LogicException('Signups::withLock must be taken outside a transaction');
        }
        $wait ??= max(0, (int)Config::get('meta.signup_lock_wait', 10));
        $got = Db::val('SELECT GET_LOCK(CONCAT(DATABASE(), :n), :w)', ['n' => self::LOCK, 'w' => $wait]);
        if ((int)$got !== 1) {
            throw new SignupBusy();
        }
        try {
            return $fn();
        } finally {
            Db::val('SELECT RELEASE_LOCK(CONCAT(DATABASE(), :n))', ['n' => self::LOCK]);
        }
    }

    /**
     * Validate one UpsertLead (CONTRACT 12.2.4). Throws 400 validation_failed with fields under $k.
     * @return array<string,mixed>
     */
    public static function normalise(array $u, string $k): array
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
        // 0025 (V1.2 F1): what they've told us, {channel: line|null}. Checked against the lead when it is written
        // (a line that can't be kept is dropped with a warning, never failing the sign-up); only the shape here.
        $toldUs = null;
        if (array_key_exists('told_us', $u) && $u['told_us'] !== null) {
            if (!is_array($u['told_us']) || ($u['told_us'] !== [] && array_is_list($u['told_us']))) {
                $e["$k.told_us"] = ToldUs::MSG_SHAPE;
            } else {
                $toldUs = $u['told_us'];
            }
        }
        // V1.2 E3/E5 (0027): what they typed on the form and hints for unnamed family members; only the shape here
        // (a value that can't be kept is dropped with a warning when it is written, never failing the sign-up).
        $formAnswers = $u['form_answers'] ?? null;
        if ($formAnswers !== null && !is_array($formAnswers)) {
            $e["$k.form_answers"] = 'An object of question: answer, or a list of {label, value}.';
        }
        $hints = $u['family_hints'] ?? null;
        if ($hints !== null && (!is_array($hints) || ($hints !== [] && !array_is_list($hints)))) {
            $e["$k.family_hints"] = 'A list of short hints such as "Son, 9".';
        }
        if ($e !== []) {
            throw HttpError::validation($e);
        }
        $metaId = is_string($u['meta_lead_id'] ?? null) && trim($u['meta_lead_id']) !== '' ? trim($u['meta_lead_id']) : null;
        $metaWarn = [];
        if ($metaId !== null && !self::isMetaLeadId($metaId)) {
            $metaId = null;
            $metaWarn[] = 'meta_lead_id_ignored';
        }
        $source = in_array($u['source'] ?? null, \KD\Controllers\SyncController::SOURCES, true) ? $u['source'] : 'other';
        return [
            'ref' => $ref, 'name' => $name, 'signed_up_at' => $signed, 'source' => $source,
            // Only a real Meta lead id (15-17 digits). Anything else in the sheet's Lead ID cell (her mobile, a date of
            // birth, a row number from a mis-mapped column) is dropped with a warning: it would be a personal value
            // kept in plain text, and kept even after an erasure (B7).
            'meta_lead_id' => $metaId,
            'warnings' => $metaWarn,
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
            'told_us' => $toldUs,
            'form_answers' => $formAnswers, 'family_hints' => $hints, 'has_family_hints' => array_key_exists('family_hints', $u),
        ];
    }

    /**
     * Match order: meta_lead_id → sheet_row (each also against lead_key) → phone → email.
     * @return array{0:?array<string,mixed>, 1:?string, 2:?string} [lead, 'stable'|'contact', the key that matched]
     */
    public static function matchExisting(array $n): array
    {
        $live = ' AND is_practice = 0 AND merged_into_id IS NULL AND erased_at IS NULL';
        foreach (['meta_lead_id', 'sheet_row'] as $kind) {
            if ($n[$kind] === null) {
                continue;
            }
            if ($l = Db::one("SELECT * FROM `lead` WHERE $kind = :m$live FOR UPDATE", ['m' => $n[$kind]])) {
                return [Names::lead($l), 'stable', $kind];
            }
            // Every sheet row / Facebook lead folded into one tracker person on Sunday (lead_key).
            if ($l = Db::one("SELECT l.* FROM `lead` l JOIN lead_key k ON k.lead_id = l.id WHERE k.kind = :k AND k.key_value = :m$live FOR UPDATE", ['k' => $kind, 'm' => (string)$n[$kind]])) {
                return [Names::lead($l), 'stable', $kind];
            }
        }
        if ($n['phone'] !== null && ($l = Db::one("SELECT * FROM `lead` WHERE phone_hmac = :h$live ORDER BY id LIMIT 1 FOR UPDATE", ['h' => Crypto::blindIndex('phone', $n['phone'])]))) {
            return [Names::lead($l), 'contact', 'phone'];
        }
        if ($n['email'] !== null && ($l = Db::one("SELECT * FROM `lead` WHERE email_hmac = :h$live ORDER BY id LIMIT 1 FOR UPDATE", ['h' => Crypto::emailIndex($n['email'])]))) {
            return [Names::lead($l), 'contact', 'email'];
        }
        return [null, null, null];
    }

    /** Was this Meta lead id erased? Then nothing may recreate her (META_INTEGRATION §1.7.9, §7.6). */
    public static function erasedMetaLead(?string $metaLeadId): bool
    {
        if ($metaLeadId === null) {
            return false;
        }
        return Db::val("SELECT 1 FROM meta_lead_intake WHERE leadgen_id = :m AND status = 'erased'", ['m' => $metaLeadId]) !== null
            || Db::val('SELECT 1 FROM `lead` WHERE meta_lead_id = :m AND erased_at IS NOT NULL', ['m' => $metaLeadId]) !== null
            // a second Facebook sign-up of hers, kept as a lead_key by the import or a merge
            || Db::val("SELECT 1 FROM lead_key k JOIN `lead` l ON l.id = k.lead_id WHERE k.kind = 'meta_lead_id' AND k.key_value = :m AND l.erased_at IS NOT NULL LIMIT 1", ['m' => $metaLeadId]) !== null;
    }

    /** A real Meta lead id: 15-17 digits, no leading zero (never a phone number, a date of birth or a row number). */
    public static function isMetaLeadId(string $id): bool
    {
        return preg_match(\KD\Meta\Capi::LEAD_ID_RE, $id) === 1;
    }

    /**
     * Is this the sheet row of someone who was erased (B7)? Then Claude's next sync of her row must not recreate her
     * before its cells are cleared: the upsert answers `erased`, like an erased Meta lead id. A row number alone is
     * not enough (a deleted sheet row moves every later row up, and the next sign-up may land on the number): it
     * counts only when the row's sign-up time is the erased person's too (erase keeps signed_up_at), and the caller
     * checks this only when no live person matches the row.
     */
    public static function erasedSheetRow(?int $sheetRow, ?\DateTimeImmutable $signedUpAt = null): bool
    {
        if ($sheetRow === null || $signedUpAt === null) {
            return false;
        }
        $p = ['r' => $sheetRow, 's' => Clock::db($signedUpAt)];
        return Db::val('SELECT 1 FROM `lead` WHERE sheet_row = :r AND signed_up_at = :s AND erased_at IS NOT NULL LIMIT 1', $p) !== null
            || Db::val("SELECT 1 FROM lead_key k JOIN `lead` l ON l.id = k.lead_id WHERE k.kind = 'sheet_row' AND k.key_value = :r AND l.signed_up_at = :s AND l.erased_at IS NOT NULL LIMIT 1",
                ['r' => (string)$sheetRow, 's' => $p['s']]) !== null;
    }

    /**
     * Upsert one normalised sign-up, in the caller's transaction.
     * @param array{path?:string, reason?:?string} $o path: claude (default) | meta_webhook | meta_poll
     * @return array{ref:string, id:?string, result:string, flags:list<string>, lead_id?:int}
     */
    public static function upsertOne(array $n, bool $createOnly, array $o = []): array
    {
        $path = $o['path'] ?? 'claude';
        $r = self::upsertInner($n, $createOnly, $path, $o);
        $warnings = $n['warnings'] ?? [];
        $existingOnly = ($r['_existing'] ?? false) === true; // a create-only call that found her already here: nothing is written
        unset($r['_existing']);
        if (($n['told_us'] ?? null) !== null && isset($r['lead_id']) && !$existingOnly
            && in_array($r['result'], ['created', 'updated', 'unchanged', 'duplicate_suspected'], true)) {
            [$changed, $w] = self::setToldUs((int)$r['lead_id'], $n['told_us'], 'claude');
            $warnings = array_merge($warnings, $w);
            if ($changed && $r['result'] === 'unchanged') {
                $r['result'] = 'updated';
            }
        }
        if (isset($r['lead_id']) && !$existingOnly && in_array($r['result'], ['created', 'updated', 'unchanged', 'duplicate_suspected'], true)) {
            foreach (['form_answers' => 'setAnswers', 'family_hints' => 'setHints'] as $f => $fn) {
                if ($f === 'form_answers' ? ($n[$f] ?? null) === null : ($n['has_family_hints'] ?? false) !== true) {
                    continue;
                }
                [$changed, $w] = PatientFile::$fn((int)$r['lead_id'], $n[$f]);
                $warnings = array_merge($warnings, $w);
                if ($changed && $r['result'] === 'unchanged') {
                    $r['result'] = 'updated';
                }
            }
        }
        return $r + ($warnings === [] ? [] : ['warnings' => array_values(array_unique($warnings))]);
    }

    /**
     * Claude or the import sets lines of "what they've told us" (V1.2 F1) on a lead, in the caller's transaction:
     * each given channel's line is overwritten (null or "" removes it). A line that can't be kept (NHS wording, a
     * blocked name, health details, too long, unknown channel) is dropped with the warning told_us_refused:<channel>.
     * Before migration 0025 nothing is written (told_us_not_saved). Returns [changed, warnings].
     * @return array{0:bool, 1:list<string>}
     */
    public static function setToldUs(int $leadId, mixed $in, string $by): array
    {
        if (!ToldUs::ready()) {
            return [false, ['told_us_not_saved']];
        }
        $lead = Leads::byId($leadId, true);
        if ($lead === null) {
            return [false, []];
        }
        [$changes, $errors] = ToldUs::parse($in, $lead);
        $warn = array_map(static fn($k) => 'told_us_refused:' . (substr((string)$k, strlen('told_us.')) ?: 'all'), array_keys($errors));
        if ($changes === []) {
            return [false, $warn];
        }
        [$cols, $old, $new] = ToldUs::apply($lead, $changes, $by);
        if ($cols === []) {
            return [false, $warn];
        }
        Leads::update($lead, $cols, 'lead_update', ['before' => ['told_us' => $old], 'after' => ['told_us' => $new], 'op' => 'update']);
        return [true, $warn];
    }

    /** @return array{ref:string, id:?string, result:string, flags:list<string>, lead_id?:int} */
    private static function upsertInner(array $n, bool $createOnly, string $path, array $o): array
    {
        if (self::erasedMetaLead($n['meta_lead_id'])) {
            return ['ref' => $n['ref'], 'id' => null, 'result' => 'erased', 'flags' => []];
        }
        [$existing, $how, $kind] = self::matchExisting($n);
        // A live person matching on her Meta lead id, phone or email always wins over an erased row number.
        if ($existing === null && self::erasedSheetRow($n['sheet_row'], $n['signed_up_at'])) {
            return ['ref' => $n['ref'], 'id' => null, 'result' => 'erased', 'flags' => []];
        }
        $separate = $existing !== null && $how === 'contact' && (
            ($n['meta_lead_id'] !== null && $existing['meta_lead_id'] !== null && $existing['meta_lead_id'] !== $n['meta_lead_id'])
            || ($n['sheet_row'] !== null && $existing['sheet_row'] !== null && (int)$existing['sheet_row'] !== $n['sheet_row'])
        );
        if ($existing !== null && ($createOnly || $separate)) {
            if ($createOnly && !$separate) {
                return ['ref' => $n['ref'], 'id' => $existing['public_id'], 'result' => 'duplicate_suspected', 'flags' => [], 'lead_id' => (int)$existing['id'], '_existing' => true];
            }
        } elseif ($existing !== null) {
            $r = self::fillBlanks($existing, $n);
            if ($path === 'claude') {
                self::reconcileOpener(Leads::byId((int)$existing['id']) ?? $existing, $n, $kind);
            }
            return $r + ['lead_id' => (int)$existing['id']];
        }
        // Create (fires R1 and R18).
        if ($n['sheet_row'] !== null) {
            // Someone else now sits on an erased person's row number (the sheet's rows moved up, or a new sign-up
            // landed there): the erased tombstone gives the number up, so it can't block her or match her later.
            Db::exec('UPDATE `lead` SET sheet_row = NULL WHERE sheet_row = :r AND erased_at IS NOT NULL', ['r' => $n['sheet_row']]);
            Db::exec("DELETE k FROM lead_key k JOIN `lead` l ON l.id = k.lead_id WHERE k.kind = 'sheet_row' AND k.key_value = :r AND l.erased_at IS NOT NULL", ['r' => (string)$n['sheet_row']]);
        }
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
        try {
            $lead = Leads::create($row, $first, $last, $n['phone']);
        } catch (\PDOException $e) {
            // The race fallback (§1.7.3): another path inserted the same Meta lead id between our match and
            // our insert. MySQL rolled back only this statement, so re-read her and fill blanks instead.
            if ((int)($e->errorInfo[1] ?? 0) === 1062 && str_contains($e->getMessage(), 'uq_lead_meta') && $n['meta_lead_id'] !== null) {
                $l = Names::leadOrNull(Db::one('SELECT * FROM `lead` WHERE meta_lead_id = :m FOR UPDATE', ['m' => $n['meta_lead_id']]));
                if ($l !== null && $l['erased_at'] === null) {
                    return self::fillBlanks($l, $n) + ['lead_id' => (int)$l['id']];
                }
                return ['ref' => $n['ref'], 'id' => null, 'result' => 'erased', 'flags' => []];
            }
            throw $e;
        }
        Audit::record('lead_create', 'lead', (string)$lead['public_id'], null, [
            'name' => $n['name'], 'phone' => $n['phone'], 'email' => $n['email'], 'postcode' => $n['postcode'], 'source' => $n['source'], 'ref' => $n['ref'],
        ], ['lead_id' => (int)$lead['id'], 'reason' => $o['reason'] ?? null]);
        ChangeFeed::record('lead', (string)$lead['public_id'], 'create', ['source' => $n['source'], 'stage' => 'new']);
        Activity::add((int)$lead['id'], 'system', ['at' => $n['signed_up_at'], 'meta' => ['label' => 'Signed up · ' . ($n['form_people'] ?? 1) . ' ' . (($n['form_people'] ?? 1) === 1 ? 'person' : 'people') . ($n['ad_name'] ? ' · ' . $n['ad_name'] : '')]]);
        // One opener, one text and one Stop per person, not per lead: a second sign-up with the same mobile
        // or email keeps the earlier one's Stop (L1) and gets no second opener.
        $other = Rules::sameContact($lead);
        if ($other['stops'] !== []) {
            $lead = Stops::set($lead, $other['stops'], in_array($other['stop_how'], Stops::HOWS, true) ? $other['stop_how'] : 'claude',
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
        return ['ref' => $n['ref'], 'id' => $lead['public_id'], 'result' => $dups !== [] || $separate ? 'duplicate_suspected' : 'created', 'flags' => $dups !== [] ? ['duplicate'] : [], 'lead_id' => (int)$lead['id']];
    }

    /** An update fills blank fields only; a changed non-blank value raises details_differ (§8.5). */
    public static function fillBlanks(array $lead, array $n): array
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
        if (isset($after['phone']) || isset($after['email'])) {
            if (Rules::checkDuplicates($lead) !== []) {
                $flags[] = 'duplicate';
            }
        }
        return ['ref' => $n['ref'], 'id' => $lead['public_id'], 'result' => 'updated', 'flags' => $flags];
    }

    /**
     * Opener reconciliation (META_INTEGRATION §1.7.5, CONTRACT M28). A person the Meta webhook (or the poll)
     * created was given the sheet's opener on trust (`opener_assumed`). The first time Claude's sheet row matches
     * her (by Meta lead id; or, until meta-leads.gs writes the Lead ID, by phone or email when Claude's row is a
     * Facebook/Instagram sign-up within ±10 minutes of hers) the trust is checked:
     *  - Claude says the sheet's email did not go (`first_email_sent_at: null`): the assumed time is cleared and
     *    the C1 decision runs once, as for any new sign-up (an email, no opener for that contact, not stopped,
     *    not a suspected duplicate; deferred to the next 08:00 if she was contacted today). Never a text.
     *  - Claude sends a time: it replaces the assumed one.
     * This is the only case where an update touches opener fields.
     */
    public static function reconcileOpener(array $lead, array $n, ?string $matchedOn): void
    {
        $intake = Db::one('SELECT * FROM meta_lead_intake WHERE lead_id = :l AND opener_assumed = 1 AND sheet_matched_at IS NULL ORDER BY first_seen_at LIMIT 1 FOR UPDATE', ['l' => (int)$lead['id']]);
        if ($intake === null) {
            return;
        }
        $byId = $matchedOn === 'meta_lead_id' && $n['meta_lead_id'] !== null && $n['meta_lead_id'] === (string)$intake['leadgen_id'];
        $signed = Clock::fromDb((string)$lead['signed_up_at']);
        $byContact = in_array($matchedOn, ['phone', 'email'], true) && in_array($n['source'], ['facebook', 'instagram'], true)
            && $n['meta_lead_id'] === null && $signed !== null && $n['signed_up_at'] !== null
            && abs($signed->getTimestamp() - $n['signed_up_at']->getTimestamp()) <= 600;
        if (!$byId && !$byContact) {
            return;
        }
        Db::exec('UPDATE meta_lead_intake SET sheet_matched_at = :t WHERE leadgen_id = :g', ['t' => Clock::db(), 'g' => $intake['leadgen_id']]);
        $email = $n['opener_email'];
        if ($email instanceof \DateTimeImmutable) {
            if ($lead['first_email_sent_at'] !== null && Clock::db($email) !== $lead['first_email_sent_at']) {
                Leads::update($lead, ['first_email_sent_at' => Clock::db($email)], 'opener_reconciled', ['reason' => 'The sign-up sheet says when its email went', 'feed' => false]);
            }
            return;
        }
        if ($email !== null) {
            return; // left out: the sheet sent it, as assumed
        }
        // The sheet says its email did not go: one C1 decision now, never a text.
        $lead = Leads::update($lead, ['first_email_sent_at' => null], 'opener_reconciled', ['reason' => 'The sign-up sheet says its email did not go', 'feed' => false]);
        $other = Rules::sameContact($lead);
        $dupOpen = (int)Db::val("SELECT COUNT(*) FROM flag WHERE lead_id = :l AND kind = 'duplicate' AND resolved_at IS NULL", ['l' => (int)$lead['id']]) > 0;
        if ($lead['email_enc'] === null || $lead['email_status'] === 'bounced' || Leads::stopOn($lead, 'email')
            || $other['email_used'] || $other['stopped_email'] || $dupOpen || !Rules::enabled('R1')) {
            return;
        }
        $notBefore = Clock::now();
        $last = Clock::fromDb($lead['last_contact_at'] ?? null);
        if ($last !== null && Clock::london($last)->format('Y-m-d') === Clock::london()->format('Y-m-d')) {
            $notBefore = Clock::london()->modify('tomorrow')->setTime(8, 0)->setTimezone(Clock::utc());
        }
        Outbox::enqueue($lead, 'send_email', ['template_key' => 'C1', 'not_before' => $notBefore, 'key' => 'r1-reconciled', 'by' => 'system']);
    }
}
