<?php
declare(strict_types=1);

namespace KD\Core;

/**
 * Append-only, hash-chained audit log (DESIGN.md §10.4).
 *
 *   Audit::record('stage_change', 'lead', $lead['public_id'],
 *       ['stage' => 'new'], ['stage' => 'tocall'],
 *       ['lead_id' => $leadId, 'reason' => 'No answer']);
 *
 * - An ALLOW-list, not a deny-list (B1, 17 Nov): only keys in SAFE_FIELDS (ids, codes, counts, times, switches)
 *   keep their values readable in before_json/after_json, checked at EVERY depth. Every other key, whether it is
 *   in PERSONAL_FIELDS or unknown, is replaced by {"$v": <value_hash>} and its values are stored encrypted in
 *   audit_value(seq, field), where field is the key's path ("dob", "patterns.0.start"). An unknown key is also
 *   logged (audit_unclassified, the key path only) so the test suite can fail on it. Pass the plain values in;
 *   this class does the split.
 * - CODE_FIELDS (reason, cancel_reason, ...) stay readable only while the value looks like a code (a-z, 0-9, _);
 *   free text under such a key is encrypted like any personal value. MAP_FIELDS (counts, forms) are maps of
 *   code => scalar; anything else under them is encrypted as a whole.
 * - The request context is personal too: reason (free text), ip and user_agent never sit in plain columns.
 *   They are stored encrypted in audit_value as "@reason", "@ip" and "@user_agent", and the row's ctx_json holds
 *   only their value hashes, so they are inside the chain (format kd-audit-v3, migration 0012).
 * - hash = HMAC-SHA-256, keyed with the 'audit:chain' subkey of the hmac key (config/secret.php,
 *   never in the database), over the length-prefixed parts:
 *     "kd-audit-v3", prev_hash, seq, at, actor_type:actor_id, session_id, action, entity, entity_id,
 *     canonical(before_json), canonical(after_json), canonical(ctx_json)
 *   Rows written before 0012 (ctx_json NULL) keep the "kd-audit-v2" parts (with ip, user_agent and reason) and
 *   still verify. Someone with only database access (phpMyAdmin, a restored dump) can't recompute either.
 * - The head is also anchored outside the database: every Claude run start/finish returns
 *   {seq, hash}, Claude writes it to the sheet's log tab, and the last one handed out is kept
 *   (setting audit_anchor), so verify() notices a truncated or rewritten tail.
 *   The value hashes are inside the canonical JSON, so erasing audit_value rows
 *   keeps the chain verifiable (§10.4).
 * - seq is assigned under a row lock on audit_head, inside the caller's
 *   transaction: the audit row commits or rolls back with the change it records.
 * - There is deliberately no update or delete method. Erasure removes only
 *   audit_value rows (eraseValues()).
 */
final class Audit
{
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    /**
     * Known personal (or secret) fields: always stored only encrypted in audit_value. Keys that are neither here
     * nor in SAFE_FIELDS are treated the same way; listing them here just says "classified on purpose".
     */
    public const PERSONAL_FIELDS = [
        'name', 'first_name', 'last_name', 'name_norm', 'name_enc', 'first_name_enc', 'last_name_enc', 'name_hmac',
        'phone', 'phone_e164', 'alt_contact_name',
        'alt_contact_phone', 'email', 'dob', 'address_line1', 'postcode', 'postcode_key', 'text', 'note', 'body',
        'callback_said', 'next_step_note', 'stop_reason', 'lost_note', 'background_notes', 'other_practice',
        'told_us', 'tracker_checks', // 0025 (V1.2 F1, F3)
        'hold_reason', // 0026 (V1.2 B9)
        'form_answers', 'family_hints', // 0027 (V1.2 E3, E5)
        'resolution_note', 'question_text', 'user_agent_full', 'totp_secret', 'password', 'birth_year',
        // A family member's relationship and whether they share the main number (0020): about the family, so encrypted
        // in audit_value and deleted with the person on erasure (never left in after_json as "the partner").
        'relationship', 'phone_same',
        // Free text from Claude or Dentally: can carry a patient's name (V11, V14).
        'error', 'dentally_error',
        // Not personal, but a live capability: kept out of the owner's audit viewer the same way.
        'lock_token',
    ];

    /**
     * The allow-list: keys whose values are never personal (ids, codes, counts, times, switches, setting values).
     * Ids include other systems' ids for the same record (dentally_patient_id, ref, sheet_row): they are the same
     * kind of pseudonymous id as our own public ids, which the chain has always carried in entity_id.
     * A container value under a safe key is checked again, key by key (lists keep their indexes).
     */
    public const SAFE_FIELDS = [
        // records, ids and people by id
        'action', 'ad_id', 'ad_name', 'app_id', 'dial_id', 'message_id', 'other_person', 'outbox', 'page_id',
        'ref', 'session', 'sheet_row', 'dentally_patient_id', 'view_id', 'lock_session_id', 'lock_user_id',
        'callback_booked_by', 'last_contact_by', 'next_step_user_id', 'stop_by', 'template_key', 'question_key',
        // the other lead and person columns Leads::update / Details may audit
        'id', 'public_id', 'lead_id', 'person_id', 'user_id', 'meta_lead_id', 'import_ref', 'release_batch_id', 'merged_into_id', 'owner_user_id',
        'consent_by_user_id', 'details_taken_by', 'booking_appointment_ref', 'created_by', 'updated_by', 'phone_type',
        'form_who_for', 'form_registered_elsewhere', 'family_closed', 'consent_text_version', 'marketing_opt_in',
        'booking_stage', 'sort_order', 'confirmed_read_back', 'family_more_asked_at', 'family_more_answer', 'signed_up_at', 'consent_at', 'marketing_opt_in_at',
        'text_hold_until', 'released_at', 'erased_at', 'created_at', 'updated_at', 'dentally_synced_at',
        'details_taken_at', 'booking_at',
        // codes and states
        'active', 'bands_tried', 'channel', 'check', 'choice', 'consent_source', 'dentally_status', 'details_source',
        'device', 'email_status', 'field', 'fields', 'key', 'kind', 'last_contact_channel', 'next_step_band',
        'next_step_source', 'next_step_type', 'number_used', 'phone_status', 'preferred_channel', 'role', 'scope',
        'scopes', 'sign_in_method', 'source', 'stage', 'state', 'status', 'stop_how', 'subscribed_fields', 'tag',
        'via', 'version', 'hint', 'patterns', 'weekday', 'start', 'end', 'totp',
        // switches and counts
        'attempts', 'attempts_since_reached', 'attempts_today', 'attempts_total', 'capi', 'chars', 'count',
        'error_count', 'events', 'final', 'form_people', 'i', 'intake', 'is_clinic_device', 'is_practice',
        'links_cancelled', 'lock_ack', 'manual', 'n', 'override', 'owner_totp', 'payloads', 'received', 'rows',
        'skip_count', 'stop_all', 'stop_call', 'stop_email', 'stop_whatsapp', 'text_skip', 'totp_enabled',
        'whatsapp_ok', 'leads', 'audit_values', 'what',
        // times
        'attempts_today_date', 'expires_at', 'first_email_sent_at', 'first_human_contact_at', 'fresh_until',
        'last_contact_at', 'lease_until', 'lock_expires_at', 'lock_since', 'locked_until', 'lost_at',
        'next_step_at', 'not_before', 'previously_claimed_at', 'reached_at', 'retention_review_at', 'rules_ack_at',
        'skip_until', 'stage_entered_at', 'stop_at', 'text_sent_at', 'voicemail_left_at', 'sent_at',
        // setting keys (setting_change audits {key: value}; every setting value is configuration)
        'calling_window_start', 'calling_window_end', 'last_callback_time', 'practice_mode', 'booking_mode_started_at',
        'release_size', 'claude_paused', 'hold_text_minutes', 'cooloff_hours', 'sunday_calls', 'call_hours', 'lock_minutes', 'dial_lock_minutes',
        'text_cost_pence', 'import_scope_expires_at', 'installed_at', 'owner_2fa_required', 'device_session_days',
        'device_idle_days', 'self_serve_live', 'staff_text_cap', 'meta_leads_live', 'meta_opener_by_sheet',
        'meta_poll_minutes', 'meta_inline_process', 'meta_sheet_alerts', 'meta_capi_enabled', 'meta_capi_dataset_id',
        'read_limit', 'read_people_limit', 'read_people_day_alert',
        'target_patients_day', 'target_complete_pct', 'target_calls_day', 'target_details_day', 'goal_total', 'goal_date',
    ];

    /** Readable only while the value is a code (CODE_PATTERN); free text under these keys is encrypted. */
    public const CODE_FIELDS = ['reason', 'cancel_reason', 'lost_reason', 'outcome', 'result'];

    /** Maps of code => scalar (Claude's run counts, Meta form id => mode). Anything else under them is encrypted. */
    public const MAP_FIELDS = ['counts', 'forms'];

    /** A code: what CODE_FIELDS values and MAP_FIELDS keys must look like to stay readable. */
    private const CODE_PATTERN = '/^[A-Za-z0-9_.:-]{1,64}$/';

    /** The request context, stored encrypted in audit_value under these names and chained through ctx_json. */
    public const CTX_FIELDS = ['@reason', '@ip', '@user_agent'];

    /**
     * @param array<string,mixed>|null $before
     * @param array<string,mixed>|null $after
     * @param array{reason?:?string, lead_id?:?int, person_id?:?int, personal?:list<string>, actor?:Actor} $opts
     * @return int the new seq
     */
    public static function record(
        string $action,
        ?string $entity = null,
        ?string $entityId = null,
        ?array $before = null,
        ?array $after = null,
        array $opts = []
    ): int {
        $actor = $opts['actor'] ?? Actor::current();
        $personal = $opts['personal'] ?? [];
        $reason = isset($opts['reason']) ? mb_substr((string)$opts['reason'], 0, 500) : null;
        $leadId = $opts['lead_id'] ?? null;
        $personId = $opts['person_id'] ?? null;

        return Db::tx(static function () use ($action, $entity, $entityId, $before, $after, $actor, $personal, $reason, $leadId, $personId): int {
            $head = Db::one('SELECT seq, hash FROM audit_head WHERE id = 1 FOR UPDATE');
            if ($head === null) {
                throw new \RuntimeException('audit_head missing (migrations not run?)');
            }
            $seq = (int)$head['seq'] + 1;
            $prev = (string)$head['hash'];
            $at = Clock::db();
            $userAgent = $actor->userAgent === null ? null : mb_substr($actor->userAgent, 0, 255);
            $v3 = Schema::auditCtxReady();

            $unclassified = [];
            [$b, $a, $values] = self::split($seq, $before, $after, $personal, $unclassified);
            foreach ($unclassified as $path) {
                Log::write('warn', 'audit_unclassified', ['action' => $action, 'key' => $path]);
            }
            // Round-trip once so the hash is computed on exactly what verify() will decode.
            $bJson = $b === null ? null : Json::canonical($b);
            $aJson = $a === null ? null : Json::canonical($a);

            $row = [
                'seq' => $seq,
                'at' => $at,
                'actor_type' => $actor->type,
                'actor_id' => $actor->auditId(),
                'session_id' => $actor->sessionId,
                'action' => $action,
                'entity' => $entity,
                'entity_id' => $entityId,
                'before_json' => $bJson,
                'after_json' => $aJson,
                'prev_hash' => $prev,
            ];
            $ctxValues = [];
            if ($v3) {
                // reason, ip and user_agent: encrypted values, chained through their hashes (kd-audit-v3).
                $ctx = [];
                foreach (['@reason' => $reason, '@ip' => $actor->ip, '@user_agent' => $userAgent] as $f => $v) {
                    if ($v === null || $v === '') {
                        continue;
                    }
                    $vh = self::valueHash($seq, $f, null, $v);
                    $ctx[substr($f, 1)] = ['$v' => $vh];
                    $ctxValues[$f] = [null, $v, $vh];
                }
                $row += ['ip' => null, 'user_agent' => null, 'reason' => null, 'ctx_json' => Json::canonical($ctx)];
            } else {
                // The minute between unpacking an update and running migrate.php (no ctx_json yet): the v2 layout.
                $row += ['ip' => $actor->ip, 'user_agent' => $userAgent, 'reason' => $reason];
            }
            $row['hash'] = self::hashRow($row);
            Db::insert('audit', $row);

            foreach ($values as $field => [$bv, $av, $vh]) {
                self::insertValue($seq, $field, $bv, $av, $vh, $leadId, $personId);
            }
            foreach ($ctxValues as $field => [$bv, $av, $vh]) {
                // The reason belongs to the record (erased with the lead); the staff member's ip and browser don't.
                $isReason = $field === '@reason';
                self::insertValue($seq, $field, $bv, $av, $vh, $isReason ? $leadId : null, $isReason ? $personId : null);
            }
            Db::exec('UPDATE audit_head SET seq = :s, hash = :h WHERE id = 1', ['s' => $seq, 'h' => $row['hash']]);
            return $seq;
        });
    }

    private static function insertValue(int $seq, string $field, mixed $bv, mixed $av, string $vh, mixed $leadId, mixed $personId): void
    {
        Db::insert('audit_value', [
            'seq' => $seq,
            'field' => $field,
            'before_enc' => $bv === null ? null : Crypto::encrypt(Json::encode($bv)),
            'after_enc' => $av === null ? null : Crypto::encrypt(Json::encode($av)),
            'value_hash' => $vh,
            'lead_id' => $leadId,
            'person_id' => $personId,
        ]);
    }

    /** @param array<string,mixed> $row */
    public static function hashRow(array $row): string
    {
        $canon = static function (mixed $json): string {
            if ($json === null) {
                return 'null';
            }
            return Json::canonical(is_string($json) ? Json::decode($json) : $json);
        };
        if (($row['ctx_json'] ?? null) !== null) {
            $parts = [
                'kd-audit-v3',
                (string)$row['prev_hash'],
                (string)$row['seq'],
                (string)$row['at'],
                $row['actor_type'] . ':' . ($row['actor_id'] ?? ''),
                (string)($row['session_id'] ?? ''),
                (string)$row['action'],
                (string)($row['entity'] ?? ''),
                (string)($row['entity_id'] ?? ''),
                $canon($row['before_json']),
                $canon($row['after_json']),
                $canon($row['ctx_json']),
            ];
        } else {
            $parts = [
                'kd-audit-v2',
                (string)$row['prev_hash'],
                (string)$row['seq'],
                (string)$row['at'],
                $row['actor_type'] . ':' . ($row['actor_id'] ?? ''),
                (string)($row['session_id'] ?? ''),
                (string)($row['ip'] ?? ''),
                (string)($row['user_agent'] ?? ''),
                (string)$row['action'],
                (string)($row['entity'] ?? ''),
                (string)($row['entity_id'] ?? ''),
                $canon($row['before_json']),
                $canon($row['after_json']),
                (string)($row['reason'] ?? ''),
            ];
        }
        $material = '';
        foreach ($parts as $p) {
            $material .= strlen($p) . ':' . $p . ';';
        }
        return Crypto::chainMac($material);
    }

    /**
     * How a key is treated: 'safe' (readable), 'code' (readable while the value is a code), 'map' (a code => scalar
     * map), 'personal' (classified personal) or 'unknown' (encrypted, and reported).
     * @param list<string> $extraPersonal
     */
    public static function classify(string $key, array $extraPersonal = []): string
    {
        if (in_array($key, $extraPersonal, true) || in_array($key, self::PERSONAL_FIELDS, true)) {
            return 'personal';
        }
        if (in_array($key, self::SAFE_FIELDS, true)) {
            return 'safe';
        }
        if (in_array($key, self::CODE_FIELDS, true)) {
            return 'code';
        }
        if (in_array($key, self::MAP_FIELDS, true)) {
            return 'map';
        }
        return 'unknown';
    }

    /**
     * Walk before and after together, key by key at every depth: readable values stay, the rest become {"$v": h}.
     * @param array<string,mixed>|null $before
     * @param array<string,mixed>|null $after
     * @param list<string> $personal extra personal keys from the caller
     * @param list<string> $unclassified out: paths of keys on neither list
     * @return array{0:?array<string,mixed>,1:?array<string,mixed>,2:array<string,array{0:mixed,1:mixed,2:string}>}
     */
    private static function split(int $seq, ?array $before, ?array $after, array $personal, array &$unclassified): array
    {
        $values = [];
        [$b, $a] = self::walk($seq, '', $before, $after, false, $personal, $values, $unclassified);
        return [$b, $a, $values];
    }

    /**
     * @param array<array-key,mixed>|null $before
     * @param array<array-key,mixed>|null $after
     * @param bool $isList the container is a list under a safe key: its indexes are structure, not keys
     * @param array<string,array{0:mixed,1:mixed,2:string}> $values
     * @param list<string> $unclassified
     * @return array{0:?array<array-key,mixed>,1:?array<array-key,mixed>}
     */
    private static function walk(int $seq, string $prefix, ?array $before, ?array $after, bool $isList, array $personal, array &$values, array &$unclassified): array
    {
        $keys = array_unique(array_merge(array_keys($before ?? []), array_keys($after ?? [])), SORT_REGULAR);
        $n = 0;
        foreach ($keys as $k) {
            $hasB = $before !== null && array_key_exists($k, $before);
            $hasA = $after !== null && array_key_exists($k, $after);
            $bv = $hasB ? $before[$k] : null;
            $av = $hasA ? $after[$k] : null;
            $key = (string)$k;
            $kind = $isList && is_int($k) ? 'safe' : self::classify($key, $personal);
            // A key that is not a plain identifier may itself be data (a name used as a key): hide the key too.
            $odd = !($isList && is_int($k)) && !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key);
            $path = $prefix === '' ? $key : $prefix . '.' . $key;
            $hide = match ($kind) {
                'safe' => false,
                'code' => !self::isCodeValue($bv) || !self::isCodeValue($av),
                'map' => !self::isCodeMap($bv) || !self::isCodeMap($av),
                default => true,
            };
            if ($kind === 'unknown') {
                $unclassified[] = $odd ? ($prefix === '' ? '$k' : $prefix . '.$k') : $path;
            }
            if (!$hide && (is_array($bv) || is_array($av)) && $kind === 'safe') {
                if (($bv !== null && !is_array($bv)) || ($av !== null && !is_array($av))) {
                    $hide = true; // a container on one side and a scalar on the other: no shape to check
                } else {
                    $list = (is_array($bv) && $bv !== [] ? array_is_list($bv) : true) && (is_array($av) && $av !== [] ? array_is_list($av) : true);
                    [$nb, $na] = self::walk($seq, $path, is_array($bv) ? $bv : null, is_array($av) ? $av : null, $list, $personal, $values, $unclassified);
                    if ($hasB) {
                        $before[$k] = $nb;
                    }
                    if ($hasA) {
                        $after[$k] = $na;
                    }
                    continue;
                }
            }
            if (!$hide) {
                continue;
            }
            if ($odd) {
                // Replace the key itself: the stored value is {key, value}, the readable side only "$k<n>".
                $n++;
                $field = self::fieldName($prefix === '' ? '$k' . $n : $prefix . '.$k' . $n);
                $bp = $hasB ? ['key' => $key, 'value' => $bv] : null;
                $ap = $hasA ? ['key' => $key, 'value' => $av] : null;
                $vh = self::valueHash($seq, $field, $bp, $ap);
                $values[$field] = [$bp, $ap, $vh];
                $ref = ['$v' => $vh];
                if ($hasB) {
                    unset($before[$k]);
                    $before['$k' . $n] = $ref;
                }
                if ($hasA) {
                    unset($after[$k]);
                    $after['$k' . $n] = $ref;
                }
                continue;
            }
            $field = self::fieldName($path);
            $vh = self::valueHash($seq, $field, $bv, $av);
            $values[$field] = [$bv, $av, $vh];
            if ($hasB) {
                $before[$k] = ['$v' => $vh];
            }
            if ($hasA) {
                $after[$k] = ['$v' => $vh];
            }
        }
        return [$before, $after];
    }

    private static function isCodeValue(mixed $v): bool
    {
        return $v === null || is_int($v) || is_bool($v) || (is_string($v) && preg_match(self::CODE_PATTERN, $v) === 1);
    }

    private static function isCodeMap(mixed $v): bool
    {
        if ($v === null) {
            return true;
        }
        if (!is_array($v)) {
            return false;
        }
        foreach ($v as $k => $x) {
            if (!preg_match(self::CODE_PATTERN, (string)$k) || !self::isCodeValue($x)) {
                return false;
            }
        }
        return true;
    }

    /** audit_value.field is 64 characters: a longer path keeps its start and a hash of the rest. */
    private static function fieldName(string $path): string
    {
        return strlen($path) <= 64 ? $path : substr($path, 0, 47) . '~' . substr(hash('sha256', $path), 0, 16);
    }

    public static function valueHash(int $seq, string $field, mixed $before, mixed $after): string
    {
        return Crypto::valueHash($seq . "\x1f" . $field . "\x1f" . Json::encode($before) . "\x1f" . Json::encode($after));
    }

    /**
     * The decrypted request context of audit rows (owner's viewer, tests): seq => {reason, ip, user_agent}.
     * Rows written before 0012 answer from their plain columns.
     * @param list<int> $seqs
     * @return array<int,array{reason:?string, ip:?string, user_agent:?string}>
     */
    public static function context(array $seqs): array
    {
        $out = [];
        $seqs = array_values(array_unique(array_map('intval', $seqs)));
        if ($seqs === []) {
            return $out;
        }
        $in = implode(',', $seqs); // ints only
        $cols = Schema::auditCtxReady() ? ', ctx_json' : '';
        foreach (Db::all("SELECT seq, ip, user_agent, reason$cols FROM audit WHERE seq IN ($in)") as $r) {
            $out[(int)$r['seq']] = ['reason' => $r['reason'], 'ip' => $r['ip'], 'user_agent' => $r['user_agent']];
        }
        foreach (Db::all("SELECT seq, field, after_enc FROM audit_value WHERE seq IN ($in) AND field IN ('@reason', '@ip', '@user_agent')") as $v) {
            $s = (int)$v['seq'];
            try {
                $val = $v['after_enc'] === null ? null : Json::decode(Crypto::decrypt($v['after_enc']));
            } catch (CryptoError) {
                $val = null;
            }
            if (isset($out[$s])) {
                $out[$s][substr((string)$v['field'], 1)] = is_string($val) ? $val : null;
            }
        }
        return $out;
    }

    /** The decrypted reason of one audit row (null when none, or erased). */
    public static function reasonOf(int $seq): ?string
    {
        return self::context([$seq])[$seq]['reason'] ?? null;
    }

    /**
     * Recompute the whole chain. Detects edited rows, deleted or inserted rows,
     * a rewritten head, and (deep) edited audit_value contents.
     *
     * @return array{ok:bool, checked:int, head_seq:int, head_hash:string, broken_at:?int, problem:?string}
     */
    public static function verify(bool $deep = true, bool $ignoreFileAnchor = false): array
    {
        $head = Db::one('SELECT seq, hash FROM audit_head WHERE id = 1');
        $headSeq = (int)($head['seq'] ?? 0);
        $headHash = (string)($head['hash'] ?? self::GENESIS);
        $prev = self::GENESIS;
        $expect = 1;
        $checked = 0;
        $fail = static function (int $seq, string $why) use (&$checked, $headSeq, $headHash): array {
            return [
                'ok' => false, 'checked' => $checked, 'head_seq' => $headSeq, 'head_hash' => $headHash,
                'broken_at' => $seq, 'problem' => $why,
            ];
        };
        $last = 0;
        while (true) {
            $rows = Db::all('SELECT * FROM audit WHERE seq > :s ORDER BY seq LIMIT 1000', ['s' => $last]);
            if ($rows === []) {
                break;
            }
            foreach ($rows as $r) {
                $seq = (int)$r['seq'];
                if ($seq !== $expect) {
                    return $fail($expect, 'missing or out-of-order row');
                }
                if ($r['prev_hash'] !== $prev) {
                    return $fail($seq, 'prev_hash does not match the previous row');
                }
                if (!hash_equals(self::hashRow($r), (string)$r['hash'])) {
                    return $fail($seq, 'row contents changed');
                }
                if ($deep && !self::verifyValues($r)) {
                    return $fail($seq, 'stored value changed');
                }
                $prev = (string)$r['hash'];
                $expect++;
                $checked++;
                $last = $seq;
            }
        }
        if ($last !== $headSeq || $prev !== $headHash) {
            return $fail($last + 1, 'head does not match the last row');
        }
        // Every anchor must still be in the chain, unchanged: the last one handed to Claude (setting audit_anchor, which
        // Claude also writes to the sheet) and the one kept OUTSIDE the database in the storage folder (fileAnchor),
        // which someone with only database access (stolen password, phpMyAdmin, an injection) can neither move back
        // nor delete. Without it, dropping the triggers, cutting rows off the end and repointing audit_head would
        // leave a shorter chain that verifies (red-team R9/R10).
        $dbAnchor = self::anchorRow();
        if ($dbAnchor === false) {
            return $fail($headSeq + 1, 'the saved anchor was changed outside Lead Desk');
        }
        $file = $ignoreFileAnchor ? null : self::fileAnchor();
        if ($file === false) {
            return $fail($headSeq + 1, 'the anchor file was changed outside Lead Desk');
        }
        foreach ([$file, $dbAnchor] as $anchor) {
            if ($anchor === null) {
                continue;
            }
            if ($headSeq < $anchor['seq']) {
                return $fail($headSeq + 1, 'the log is shorter than when it was last anchored');
            }
            $at = Db::val('SELECT hash FROM audit WHERE seq = :s', ['s' => $anchor['seq']]);
            if ($at === null || !hash_equals($anchor['hash'], (string)$at)) {
                return $fail($anchor['seq'], 'the anchored row changed');
            }
        }
        // The append-only triggers: reported, not a broken chain (the chain itself is intact); cron daily raises an
        // owner flag while they are missing.
        $guard = self::guardState();
        // A good check moves the outside anchor forward (never back). The first check on an install creates it.
        $created = $file === null;
        if ($ignoreFileAnchor) {
            self::replaceFileAnchor($headSeq, $headHash, $guard === 'ok');
        } else {
            self::writeFileAnchor($headSeq, $headHash, $guard === 'ok');
        }
        return ['ok' => true, 'checked' => $checked, 'head_seq' => $headSeq, 'head_hash' => $headHash, 'broken_at' => null, 'problem' => null,
            'anchor' => $created ? 'created' : 'checked', 'guard' => $guard];
    }

    /**
     * The append-only triggers (migration 0003): 'ok' both there, 'missing' 0003 applied but one is gone,
     * 'not_installed' 0003 was skipped on this host (no TRIGGER privilege).
     */
    public static function guardState(): string
    {
        try {
            $status = Db::val("SELECT status FROM schema_migration WHERE version = '0003_audit_guard'");
            $n = (int)Db::val("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()
                                 AND EVENT_OBJECT_TABLE = 'audit' AND TRIGGER_NAME IN ('audit_no_update','audit_no_delete')");
        } catch (\Throwable) {
            return 'not_installed';
        }
        if ($n === 2) {
            return 'ok';
        }
        return $status === 'applied' ? 'missing' : 'not_installed';
    }

    /** Where the outside anchor lives: the storage folder (never the database), one file per database. */
    public static function fileAnchorPath(): string
    {
        $db = Config::get('db');
        $id = is_array($db) ? ($db['host'] ?? '') . '|' . ($db['port'] ?? '') . '|' . ($db['socket'] ?? '') . '|' . ($db['name'] ?? '') : '';
        return Config::storageDir() . '/audit-anchor-' . substr(hash('sha256', $id), 0, 16) . '.json';
    }

    /**
     * The outside anchor: {seq, hash, guard} signed with the chain key; null when there is none yet, false when the
     * file is there but not ours (edited, or written without the key).
     * @return array{seq:int,hash:string,guard:bool}|null|false
     */
    public static function fileAnchor(): array|null|false
    {
        $path = self::fileAnchorPath();
        if (!is_file($path)) {
            return null;
        }
        $v = Json::decode((string)@file_get_contents($path));
        if (!is_array($v) || !is_int($v['seq'] ?? null) || !is_string($v['hash'] ?? null) || !is_string($v['mac'] ?? null)
            || !hash_equals(self::anchorMac('file', $v['seq'], $v['hash'], (bool)($v['guard'] ?? false)), $v['mac'])) {
            return false;
        }
        return ['seq' => $v['seq'], 'hash' => $v['hash'], 'guard' => (bool)($v['guard'] ?? false)];
    }

    /** Move the outside anchor forward (an older head never replaces a newer one). Best effort: a read-only disk logs. */
    private static function writeFileAnchor(int $seq, string $hash, bool $guard): void
    {
        $cur = self::fileAnchor();
        if (is_array($cur) && $cur['seq'] > $seq) {
            return;
        }
        if (is_array($cur) && $cur['seq'] === $seq && $cur['guard'] === $guard) {
            return;
        }
        $path = self::fileAnchorPath();
        $body = Json::encode(['seq' => $seq, 'hash' => $hash, 'guard' => $guard, 'at' => Clock::isoOf(Clock::now()),
            'mac' => self::anchorMac('file', $seq, $hash, $guard)]);
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $body) === false || !@chmod($tmp, 0600) || !@rename($tmp, $path)) {
            @unlink($tmp);
            Log::write('error', 'audit_anchor_file_unwritable', ['dir' => basename(dirname($path))]);
        }
    }

    /**
     * After the owner restored the database from a backup on purpose (DEPLOY "Restoring a backup"; `php app/cron.php
     * restored --yes`, which needs the server, not just the database): the old outside anchor points past the
     * restored log, so it is replaced by the restored head, but only when the restored chain checks out on its own
     * (rows, values and the anchor saved in the database). @return array<string,mixed> verify()'s result
     */
    public static function reanchorAfterRestore(): array
    {
        $before = self::fileAnchor();
        $r = self::verify(true, true);
        if ($r['ok']) {
            Log::write('warn', 'audit_reanchored_after_restore', ['old_seq' => is_array($before) ? $before['seq'] : null, 'head_seq' => $r['head_seq']]);
        }
        return $r;
    }

    private static function replaceFileAnchor(int $seq, string $hash, bool $guard): void
    {
        @unlink(self::fileAnchorPath());
        self::writeFileAnchor($seq, $hash, $guard);
    }

    private static function anchorMac(string $where, int $seq, string $hash, bool $guard = false): string
    {
        return Crypto::chainMac("kd-anchor-v1|$where|$seq|$hash|" . ($guard ? '1' : '0'));
    }

    /**
     * Anchor the head outside the database: returns {seq, hash} for Claude to write to the sheet's log
     * tab (and, later, the 6pm email), and remembers it for verify(). Not audited itself (it would
     * move the head it describes); the setting row is plain metadata.
     * @return array{seq:int,hash:string}
     */
    public static function anchorHead(): array
    {
        $h = self::head();
        if ($h['seq'] > 0) {
            // Signed with the chain key: a database-only attacker can't move it back to match a cut-off log.
            Db::exec(
                "INSERT INTO setting (setting_key, value_json, version, updated_at, updated_by) VALUES ('audit_anchor', :v, 1, :t, 'system')
                 ON DUPLICATE KEY UPDATE value_json = VALUES(value_json), version = version + 1, updated_at = VALUES(updated_at)",
                ['v' => Json::encode(['seq' => $h['seq'], 'hash' => $h['hash'], 'at' => Clock::isoOf(Clock::now()), 'mac' => self::anchorMac('db', $h['seq'], $h['hash'])]), 't' => Clock::db()]
            );
            // The same head goes to the outside anchor too (it only ever moves forward).
            $file = self::fileAnchor();
            self::writeFileAnchor($h['seq'], $h['hash'], is_array($file) ? $file['guard'] : self::guardState() === 'ok');
        }
        return $h;
    }

    /** @return array{seq:int,hash:string}|null */
    public static function anchor(): ?array
    {
        $a = self::anchorRow();
        return is_array($a) ? $a : null;
    }

    /**
     * The anchor kept in the database: null when none, false when its signature does not match (rewritten without the
     * key). One saved before signing (no mac) is still read as it is.
     * @return array{seq:int,hash:string}|null|false
     */
    private static function anchorRow(): array|null|false
    {
        $v = Json::decode((string)(Db::val("SELECT value_json FROM setting WHERE setting_key = 'audit_anchor'") ?? 'null'));
        if (!is_array($v) || !is_int($v['seq'] ?? null) || !is_string($v['hash'] ?? null)) {
            return null;
        }
        if (isset($v['mac']) && (!is_string($v['mac']) || !hash_equals(self::anchorMac('db', $v['seq'], $v['hash']), $v['mac']))) {
            return false;
        }
        return ['seq' => $v['seq'], 'hash' => $v['hash']];
    }

    /** @param array<string,mixed> $row */
    private static function verifyValues(array $row): bool
    {
        $vals = Db::all('SELECT field, before_enc, after_enc, value_hash FROM audit_value WHERE seq = :s', ['s' => (int)$row['seq']]);
        if ($vals === []) {
            return true; // none stored, or erased: the chain alone is the proof
        }
        $refs = [];
        foreach ([Json::decode($row['before_json']), Json::decode($row['after_json'])] as $j) {
            self::collectRefs('', $j, $refs);
        }
        $ctx = Json::decode($row['ctx_json'] ?? null);
        if (is_array($ctx)) {
            foreach ($ctx as $f => $v) {
                if (is_array($v) && isset($v['$v'])) {
                    $refs['@' . $f] = (string)$v['$v'];
                }
            }
        }
        foreach ($vals as $v) {
            $f = (string)$v['field'];
            if (!isset($refs[$f]) || !hash_equals($refs[$f], (string)$v['value_hash'])) {
                return false;
            }
            try {
                $bv = $v['before_enc'] === null ? null : Json::decode(Crypto::decrypt($v['before_enc']));
                $av = $v['after_enc'] === null ? null : Json::decode(Crypto::decrypt($v['after_enc']));
            } catch (CryptoError) {
                return false;
            }
            if (!hash_equals(self::valueHash((int)$row['seq'], $f, $bv, $av), (string)$v['value_hash'])) {
                return false;
            }
        }
        return true;
    }

    /** Every {"$v": hash} reference in a before/after document, by its audit_value field name. */
    private static function collectRefs(string $prefix, mixed $j, array &$refs): void
    {
        if (!is_array($j)) {
            return;
        }
        foreach ($j as $k => $v) {
            $path = $prefix === '' ? (string)$k : $prefix . '.' . $k;
            if (is_array($v) && isset($v['$v']) && is_string($v['$v']) && count($v) === 1) {
                $refs[self::fieldName($path)] = $v['$v'];
            } elseif (is_array($v)) {
                self::collectRefs($path, $v, $refs);
            }
        }
    }

    /** Erasure (§10.5): delete the personal values of a lead and/or its persons. The chain still verifies. */
    public static function eraseValues(?int $leadId, array $personIds = []): int
    {
        $n = 0;
        if ($leadId !== null) {
            $n += Db::exec('DELETE FROM audit_value WHERE lead_id = :l', ['l' => $leadId]);
        }
        foreach ($personIds as $pid) {
            $n += Db::exec('DELETE FROM audit_value WHERE person_id = :p', ['p' => (int)$pid]);
        }
        return $n;
    }

    /** @return array{seq:int,hash:string} */
    public static function head(): array
    {
        $h = Db::one('SELECT seq, hash FROM audit_head WHERE id = 1');
        return ['seq' => (int)($h['seq'] ?? 0), 'hash' => (string)($h['hash'] ?? self::GENESIS)];
    }
}
