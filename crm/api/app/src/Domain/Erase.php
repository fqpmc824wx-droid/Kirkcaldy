<?php
declare(strict_types=1);

namespace KD\Domain;

use KD\Core\Actor;
use KD\Core\Audit;
use KD\Core\ChangeFeed;
use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Json;
use KD\Core\Schema;
use KD\Meta\Erasure as MetaErasure;

/**
 * Erasure and the single-person export (security hardening B7, V21/V32; DESIGN §10.5; CONTRACT M37).
 *
 * erase($lead) removes every personal value of a sign-up and everyone on it (the main person and each family
 * member), and of any older record merged into it, in one transaction. What it keeps: the row ids, codes, times and
 * counts (so the numbers stay right), the other systems' ids (meta_lead_id, sheet_row, Dentally ids: an erased Meta
 * lead or sheet row is then never recreated by the webhook, the poll or Claude's upsert), and the audit rows, whose
 * personal values are only hashes (their encrypted values are deleted by Audit::eraseValues, and the chain still
 * verifies). eraseMember($person) does the same for one family member, leaving the rest of the household.
 *
 * PLAN is the list of every table and column that holds a person's values, as data: the test checks that every
 * *_enc and *_hmac column in the schema is in it or in NOT_ABOUT_A_SIGN_UP.
 */
final class Erase
{
    /** Why someone is erased (a code, readable in the audit; the owner never types free text here). */
    public const WHY = ['asked', 'retention', 'duplicate', 'test', 'other'];

    /** What an erased name reads as on any screen that still counts the row. */
    public const TOMBSTONE = '(erased)';

    /**
     * table => [key column, the personal columns and what each becomes]. Plain columns that only exist before
     * migration 0014 (the old free-text copies) are skipped when the schema no longer has them.
     */
    public const PLAN = [
        'lead' => ['id', [
            'name' => self::TOMBSTONE, 'first_name' => self::TOMBSTONE, 'name_norm' => '',
            'phone_enc' => null, 'phone_hmac' => null, 'email_enc' => null, 'email_hmac' => null,
            'postcode' => null, 'postcode_key' => null,
            'alt_contact_name_enc' => null, 'alt_contact_phone_enc' => null, 'alt_contact_phone_hmac' => null,
            'next_step_note_enc' => null, 'callback_said_enc' => null, 'stop_reason_enc' => null, 'lost_note_enc' => null,
            'background_notes_enc' => null,
            // before 0014 only
            'alt_contact_name' => null, 'next_step_note' => null, 'callback_said' => null, 'stop_reason' => null, 'lost_note' => null,
        ]],
        'person' => ['lead_id', [
            'first_name' => null, 'last_name' => null, 'name_norm' => '', 'dob_enc' => null, 'dob_hmac' => null, 'birth_year' => null,
            'address_line1_enc' => null, 'postcode' => null, 'postcode_key' => null,
            'dentally_error' => null, 'dentally_error_enc' => null, 'proposed_enc' => null,
        ]],
        // History stays (who called when, counts) without the words: notes, replies, undo snapshots, mailbox refs.
        'activity' => ['lead_id', ['text_enc' => null, 'undo_enc' => null, 'external_ref' => null]],
        'flag' => ['lead_id', ['text_enc' => null, 'resolution_note_enc' => null, 'suggested_action_json' => null, 'resolution_note' => null]],
        // Waiting messages are cancelled ('erased'); every message keeps only its kind, time and status.
        'outbox' => ['lead_id', ['body_enc' => null, 'payload_json' => null, 'result_json' => null]],
    ];

    /** Deleted outright: the /d link tokens (they would open her page). */
    public const DELETE = ['link_token' => 'lead_id'];

    /**
     * Encrypted or keyed columns that are not about a sign-up, or that erase() handles its own way:
     * table.column => why.
     */
    public const NOT_ABOUT_A_SIGN_UP = [
        'user.totp_secret_enc' => 'staff: their own 2FA secret',
        'user.totp_pending_enc' => 'staff: a half-made 2FA set-up',
        'login_attempt.email_hmac' => 'staff: sign-in tries',
        'meta_secret.value_enc' => 'the clinic\'s Meta keys',
        'meta_event.payload_enc' => 'Meta webhook receipts: deleted by Meta\\Erasure::forLead',
        'idempotency.response_enc' => 'Claude\'s stored replies: the rows naming her are deleted (idempotencyRows)',
        'claude_run.errors_enc' => 'Claude\'s run errors: entries naming her are removed (scrubRunErrors)',
        'audit_value.before_enc' => 'the audit\'s encrypted values: deleted by Audit::eraseValues',
        'audit_value.after_enc' => 'the audit\'s encrypted values: deleted by Audit::eraseValues',
        'recovery_code.code_hmac' => 'staff: 2FA recovery codes',
        'api_token_ip.ip_hmac' => 'the connections Claude\'s token used',
    ];

    /**
     * Erase one sign-up: the lead, everyone on it and anything merged into it. Call inside a transaction.
     * @return array{leads:int, persons:int, audit_values:int, outbox_cancelled:int, idempotency:int, meta:array<string,int>}
     */
    public static function lead(array $lead, string $why): array
    {
        $now = Clock::db();
        $ids = self::withMerged((int)$lead['id']);
        $persons = array_map('intval', array_column(
            Db::all('SELECT id FROM person WHERE lead_id IN (' . implode(',', $ids) . ')'),
            'id'
        ));
        $values = self::valuesOf($ids);
        $out = ['leads' => count($ids), 'persons' => count($persons), 'audit_values' => 0, 'outbox_cancelled' => 0, 'idempotency' => 0, 'meta' => []];
        foreach ($ids as $id) {
            $row = Leads::byId($id, true);
            if ($row === null) {
                continue;
            }
            $out['outbox_cancelled'] += Db::exec(
                "UPDATE outbox SET status = 'cancelled', cancel_reason = 'erased' WHERE lead_id = :l AND status IN ('queued','claimed')",
                ['l' => $id]
            );
            foreach (self::PLAN as $table => [$key, $cols]) {
                self::blank($table, $key === 'id' ? 'id' : $key, $id, $cols);
            }
            foreach (self::DELETE as $table => $key) {
                Db::exec("DELETE FROM `$table` WHERE `$key` = :v", ['v' => $id]);
            }
            Db::exec('UPDATE flag SET resolved_at = :t, resolved_by = :b WHERE lead_id = :l AND resolved_at IS NULL', ['t' => $now, 'b' => Actor::current()->tag(), 'l' => $id]);
            Db::exec('UPDATE person SET erased_at = :t, version = version + 1, updated_at = :t WHERE lead_id = :l', ['t' => $now, 'l' => $id]);
            Db::exec(
                "UPDATE `lead` SET erased_at = COALESCE(erased_at, :t), next_step_type = 'none', next_step_at = NULL, next_step_band = NULL,
                        lock_user_id = NULL, lock_session_id = NULL, lock_token = NULL, lock_expires_at = NULL,
                        version = version + 1, updated_at = :t, updated_by = :b WHERE id = :id",
                ['t' => $now, 'b' => Actor::current()->tag(), 'id' => $id]
            );
            $meta = MetaErasure::forLead($row);
            foreach ($meta as $k => $n) {
                $out['meta'][$k] = ($out['meta'][$k] ?? 0) + $n;
            }
            $out['audit_values'] += Audit::eraseValues($id);
        }
        $out['audit_values'] += Audit::eraseValues(null, $persons);
        self::otherFlags($values['ids']);
        $out['idempotency'] = self::idempotencyRows($values);
        self::scrubRunErrors($values);
        // No lead_id and no typed text: this row stays whole after the erasure it records ($why is a code, WHY).
        Audit::record('erase', 'lead', (string)$lead['public_id'], null, [
            'reason' => $why, 'count' => $out['persons'], 'leads' => $out['leads'], 'audit_values' => $out['audit_values'],
        ]);
        ChangeFeed::record('erase', (string)$lead['public_id'], 'erase', ['persons' => $out['persons']]);
        return $out;
    }

    /**
     * Erase one family member (never the main person: erase the sign-up instead). Call inside a transaction.
     * @return array{audit_values:int}
     */
    public static function member(array $person, string $why): array
    {
        $now = Clock::db();
        $pid = (int)$person['id'];
        $values = ['ids' => [(string)$person['public_id']], 'strings' => array_values(array_filter([
            $person['first_name'], $person['last_name'], trim(($person['first_name'] ?? '') . ' ' . ($person['last_name'] ?? '')),
        ], static fn($v) => is_string($v) && mb_strlen($v) >= 3))];
        self::blank('person', 'id', $pid, self::PLAN['person'][1]);
        Db::exec('UPDATE person SET erased_at = :t, version = version + 1, updated_at = :t WHERE id = :id', ['t' => $now, 'id' => $pid]);
        self::blank('activity', 'person_id', $pid, self::PLAN['activity'][1]);
        // Undo snapshots hold the whole household: none of the lead's can be kept.
        Db::exec('UPDATE activity SET undo_enc = NULL WHERE lead_id = :l', ['l' => (int)$person['lead_id']]);
        self::blank('flag', 'person_id', $pid, self::PLAN['flag'][1]);
        Db::exec('UPDATE flag SET resolved_at = :t, resolved_by = :b WHERE person_id = :p AND resolved_at IS NULL', ['t' => $now, 'b' => Actor::current()->tag(), 'p' => $pid]);
        Db::exec("UPDATE outbox SET status = 'cancelled', cancel_reason = 'erased' WHERE person_id = :p AND status IN ('queued','claimed')", ['p' => $pid]);
        self::blank('outbox', 'person_id', $pid, self::PLAN['outbox'][1]);
        $n = Audit::eraseValues(null, [$pid]);
        self::idempotencyRows($values);
        self::scrubRunErrors($values);
        $lead = Leads::byId((int)$person['lead_id']);
        Db::exec('UPDATE `lead` SET version = version + 1, updated_at = :t WHERE id = :id', ['t' => $now, 'id' => (int)$person['lead_id']]);
        Audit::record('erase', 'person', (string)$person['public_id'], null, ['reason' => $why, 'role' => 'member', 'audit_values' => $n]);
        ChangeFeed::record('erase', (string)$person['public_id'], 'erase', ['lead_id' => $lead['public_id'] ?? null]);
        return ['audit_values' => $n];
    }

    /** The lead and every record merged into it (and into those), oldest first. @return list<int> */
    private static function withMerged(int $id): array
    {
        $all = [$id];
        $todo = [$id];
        while ($todo !== []) {
            $next = array_map('intval', array_column(Db::all('SELECT id FROM `lead` WHERE merged_into_id IN (' . implode(',', $todo) . ')'), 'id'));
            $next = array_values(array_diff($next, $all));
            $all = array_merge($all, $next);
            $todo = $next;
        }
        return $all;
    }

    /** @param array<string,mixed> $cols */
    private static function blank(string $table, string $key, int $value, array $cols): void
    {
        $set = [];
        $p = ['v' => $value];
        $i = 0;
        foreach ($cols as $c => $to) {
            if (!Schema::hasColumn($table, $c)) {
                continue;
            }
            $set[] = "`$c` = :c$i";
            $p["c$i"] = $to;
            $i++;
        }
        if ($set !== []) {
            Db::exec("UPDATE `$table` SET " . implode(', ', $set) . " WHERE `$key` = :v", $p);
        }
    }

    /**
     * The public ids and the values (name, phones, email) that other tables could hold as text, read before blanking.
     * @param list<int> $leadIds
     * @return array{ids:list<string>, strings:list<string>}
     */
    private static function valuesOf(array $leadIds): array
    {
        $in = implode(',', $leadIds);
        $ids = [];
        $strings = [];
        foreach (Db::all("SELECT * FROM `lead` WHERE id IN ($in)") as $l) {
            $ids[] = (string)$l['public_id'];
            $strings[] = (string)$l['name'];
            foreach ([Crypto::decrypt($l['phone_enc'] ?? null), Crypto::decrypt($l['alt_contact_phone_enc'] ?? null)] as $ph) {
                if ($ph !== null) {
                    $strings[] = $ph;
                    $strings[] = (string)Phone::display($ph);
                }
            }
            $email = Crypto::decrypt($l['email_enc'] ?? null);
            if ($email !== null) {
                $strings[] = $email;
            }
        }
        foreach (Db::all("SELECT public_id FROM person WHERE lead_id IN ($in)") as $p) {
            $ids[] = (string)$p['public_id'];
        }
        return ['ids' => $ids, 'strings' => array_values(array_unique(array_filter($strings, static fn($s) => mb_strlen($s) >= 3 && $s !== self::TOMBSTONE)))];
    }

    /** Flags on other people that point at her (a duplicate pair): their text goes, the flag is closed. @param list<string> $ids */
    private static function otherFlags(array $ids): void
    {
        foreach ($ids as $pub) {
            foreach (Db::all('SELECT id FROM flag WHERE suggested_action_json LIKE :p', ['p' => '%' . $pub . '%']) as $f) {
                Db::exec('UPDATE flag SET text_enc = NULL, suggested_action_json = NULL, resolved_at = COALESCE(resolved_at, :t), resolved_by = COALESCE(resolved_by, :b) WHERE id = :id',
                    ['t' => Clock::db(), 'b' => Actor::current()->tag(), 'id' => (int)$f['id']]);
            }
        }
    }

    /**
     * Claude's stored replies (kept 7 days for retries) that name her: by the address, or by the reply itself (an
     * upsert result names the person by id). @param array{ids:list<string>, strings:list<string>} $v
     */
    private static function idempotencyRows(array $v): int
    {
        $n = 0;
        foreach (Db::all('SELECT id, path, response_enc FROM idempotency') as $r) {
            $hit = false;
            $body = $r['response_enc'] === null ? '' : (string)(self::tryDecrypt($r['response_enc']) ?? '');
            foreach (array_merge($v['ids'], $v['strings']) as $needle) {
                if (str_contains((string)$r['path'], $needle) || ($body !== '' && str_contains($body, $needle))) {
                    $hit = true;
                    break;
                }
            }
            if ($hit) {
                $n += Db::exec('DELETE FROM idempotency WHERE id = :id', ['id' => (int)$r['id']]);
            }
        }
        return $n;
    }

    /** Claude's run errors that mention her are dropped from the encrypted list. @param array{ids:list<string>, strings:list<string>} $v */
    private static function scrubRunErrors(array $v): void
    {
        if (!Schema::hasColumn('claude_run', 'errors_enc')) {
            return;
        }
        foreach (Db::all('SELECT id, errors_enc FROM claude_run WHERE errors_enc IS NOT NULL') as $r) {
            $list = Json::decode((string)(self::tryDecrypt($r['errors_enc']) ?? '')) ;
            if (!is_array($list)) {
                continue;
            }
            $keep = array_values(array_filter($list, static function ($e) use ($v): bool {
                $s = is_string($e) ? $e : Json::encode($e);
                foreach (array_merge($v['ids'], $v['strings']) as $needle) {
                    if (str_contains($s, $needle)) {
                        return false;
                    }
                }
                return true;
            }));
            if (count($keep) !== count($list)) {
                Db::exec('UPDATE claude_run SET errors_enc = :e WHERE id = :id', ['e' => $keep === [] ? null : Crypto::encrypt(Json::encode($keep)), 'id' => (int)$r['id']]);
            }
        }
    }

    private static function tryDecrypt(mixed $blob): ?string
    {
        try {
            return Crypto::decrypt(is_string($blob) ? $blob : null);
        } catch (\Throwable) {
            return null;
        }
    }

    // ------------------------------------------------------------------ the single-person export (B7, V32)

    /**
     * Everything Lead Desk holds about one sign-up and everyone on it, decrypted, for the owner to give to the person
     * who asked (a subject access request). Never cached (Cache-Control: no-store), owner only, after a re-auth.
     * @return array<string,mixed>
     */
    public static function export(array $l): array
    {
        $persons = Db::all('SELECT * FROM person WHERE lead_id = :l AND erased_at IS NULL ORDER BY role = \'member\', sort_order, id', ['l' => (int)$l['id']]);
        $acts = Db::all(
            'SELECT a.*, u.name AS user_name FROM activity a LEFT JOIN `user` u ON u.id = a.actor_user_id WHERE a.lead_id = :l AND a.undone_at IS NULL ORDER BY a.at, a.id',
            ['l' => (int)$l['id']]
        );
        $msgs = Db::all('SELECT * FROM outbox WHERE lead_id = :l ORDER BY created_at, id', ['l' => (int)$l['id']]);
        $tags = Leads::tags((int)$l['id']);
        $alt = Leads::altPhone($l);
        return [
            'what' => 'Everything Kirkcaldy Dental & Implant Clinic\'s Lead Desk holds about this sign-up and the people on it.',
            'exported_at' => Clock::isoOf(Clock::now()),
            'sign_up' => [
                'id' => $l['public_id'],
                'signed_up_at' => Clock::iso($l['signed_up_at']),
                'source' => $l['source'],
                'ad_name' => $l['ad_name'],
                'consent' => [
                    'how' => $l['consent_source'], 'at' => Clock::iso($l['consent_at']), 'wording_version' => $l['consent_text_version'],
                    'marketing_opt_in' => (int)$l['marketing_opt_in'] === 1, 'marketing_opt_in_at' => Clock::iso($l['marketing_opt_in_at']),
                ],
                'stage' => $l['stage'],
                'not_going_ahead' => $l['lost_reason'] === null ? null : ['reason' => $l['lost_reason'], 'note' => FreeText::get($l, 'lost_note'), 'at' => Clock::iso($l['lost_at'])],
                'stop' => Leads::anyStop($l) ? ['channels' => Leads::stopFlags($l), 'note' => FreeText::get($l, 'stop_reason'), 'how' => $l['stop_how'], 'at' => Clock::iso($l['stop_at'])] : null,
                'next_step' => ['type' => $l['next_step_type'], 'at' => Clock::iso($l['next_step_at']), 'note' => FreeText::get($l, 'next_step_note')],
                'call_back_note' => FreeText::get($l, 'callback_said'),
                'earlier_notes' => $l['background_notes_enc'] === null ? null : Crypto::decrypt($l['background_notes_enc']),
                'tags' => $tags,
            ],
            'contact' => [
                'name' => $l['name'],
                'phone' => Leads::phone($l),
                'phone_status' => $l['phone_status'],
                'email' => Leads::email($l),
                'email_status' => $l['email_status'],
                'postcode' => $l['postcode'],
                'other_contact' => $alt === null && FreeText::get($l, 'alt_contact_name') === null ? null : ['name' => FreeText::get($l, 'alt_contact_name'), 'phone' => $alt],
                'preferred_channel' => $l['preferred_channel'],
                'last_contact_at' => Clock::iso($l['last_contact_at']),
            ],
            'people' => array_map(static fn($p) => [
                'role' => $p['role'],
                'first_name' => $p['first_name'],
                'last_name' => $p['last_name'],
                'date_of_birth' => $p['dob_enc'] === null ? null : Crypto::decrypt($p['dob_enc']),
                'address_line1' => $p['address_line1_enc'] === null ? null : Crypto::decrypt($p['address_line1_enc']),
                'postcode' => $p['postcode'],
                'details_taken_at' => Clock::iso($p['details_taken_at']),
                'details_source' => $p['details_source'],
                'dentally' => ['status' => $p['dentally_status'], 'patient_id' => $p['dentally_patient_id']],
            ], $persons),
            'history' => array_map(static fn($a) => [
                'at' => Clock::iso($a['at']),
                'kind' => $a['kind'],
                'outcome' => $a['outcome'],
                'by' => match ($a['actor_type']) { 'user' => $a['user_name'] ?? 'Staff', 'claude' => 'Claude (assistant)', 'patient' => 'You (your link)', default => 'Lead Desk' },
                'text' => $a['text_enc'] === null ? null : Crypto::decrypt($a['text_enc']),
            ], $acts),
            'messages' => array_map(static fn($m) => [
                'at' => Clock::iso($m['created_at']),
                'kind' => $m['action'],
                'template' => $m['template_key'],
                'status' => $m['status'],
                'sent_at' => Clock::iso($m['completed_at']),
                'text' => $m['body_enc'] === null ? null : Crypto::decrypt($m['body_enc']),
            ], $msgs),
        ];
    }
}
