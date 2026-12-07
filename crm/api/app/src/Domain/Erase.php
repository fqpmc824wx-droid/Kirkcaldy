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
     * migration 0014 (the old free-text copies) or 0018 (the plain names) are skipped when the schema no longer has
     * them. The plain names become NULL once 0017 has made them NULL-able (plan()); before that they keep the old
     * tombstone. Screens show "(erased)" from erased_at, not from a stored value (Names::lead). The names' keyed
     * hash (name_hmac) goes too, so an erased name can never be matched again (M40).
     */
    public const PLAN = [
        'lead' => ['id', [
            'name' => self::TOMBSTONE, 'first_name' => self::TOMBSTONE, 'name_norm' => '',
            'name_enc' => null, 'first_name_enc' => null, 'name_hmac' => null,
            'phone_enc' => null, 'phone_hmac' => null, 'email_enc' => null, 'email_hmac' => null,
            'postcode' => null, 'postcode_key' => null,
            'alt_contact_name_enc' => null, 'alt_contact_phone_enc' => null, 'alt_contact_phone_hmac' => null,
            'next_step_note_enc' => null, 'callback_said_enc' => null, 'stop_reason_enc' => null, 'lost_note_enc' => null,
            'background_notes_enc' => null,
            'other_practice_enc' => null, // 0022 (skipped before it runs)
            'told_us_enc' => null, 'told_us_at' => null, 'told_us_by' => null, 'tracker_checks_enc' => null, // 0025 (skipped before it runs)
            'hold_reason_enc' => null, 'hold_at' => null, 'hold_by' => null, // 0026 (skipped before it runs)
            'form_answers_enc' => null, 'family_hints_enc' => null, // 0027 (skipped before it runs)
            // before 0014 only
            'alt_contact_name' => null, 'next_step_note' => null, 'callback_said' => null, 'stop_reason' => null, 'lost_note' => null,
        ]],
        'person' => ['lead_id', [
            'first_name' => null, 'last_name' => null, 'name_norm' => '', 'first_name_enc' => null, 'last_name_enc' => null, 'name_hmac' => null,
            'dob_enc' => null, 'dob_hmac' => null, 'birth_year' => null,
            'address_line1_enc' => null, 'postcode' => null, 'postcode_key' => null,
            'dentally_error' => null, 'dentally_error_enc' => null, 'proposed_enc' => null,
            'relationship' => null, 'phone_same' => null, 'phone_enc' => null, // 0020 (skipped before it runs)
            'phone_hmac' => null, // only where an earlier 0020 made it, until 0024 drops it (skipped otherwise)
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
        $out['audit_values'] += self::flagAuditValues('lead_id IN (' . implode(',', $ids) . ')');
        foreach ($ids as $id) {
            $row = Leads::byId($id, true);
            if ($row === null) {
                continue;
            }
            $row = self::dropNonMetaIds($row);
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
        $person = Names::person($person);
        $pid = (int)$person['id'];
        // Only what is hers alone: her id, and her full name as whole words. Never a first name on its own ("Tamsin"
        // would also remove a run error about another Tamsin, and a stored reply Claude still needs).
        $values = ['ids' => [(string)$person['public_id']], 'strings' => [], 'names' => self::fullNames([
            trim(($person['first_name'] ?? '') . ' ' . ($person['last_name'] ?? '')),
        ])];
        $n = self::flagAuditValues('person_id = ' . $pid);
        self::blank('person', 'id', $pid, self::PLAN['person'][1]);
        Db::exec('UPDATE person SET erased_at = :t, version = version + 1, updated_at = :t WHERE id = :id', ['t' => $now, 'id' => $pid]);
        self::blank('activity', 'person_id', $pid, self::PLAN['activity'][1]);
        // Undo snapshots hold the whole household: none of the lead's can be kept.
        Db::exec('UPDATE activity SET undo_enc = NULL WHERE lead_id = :l', ['l' => (int)$person['lead_id']]);
        self::blank('flag', 'person_id', $pid, self::PLAN['flag'][1]);
        Db::exec('UPDATE flag SET resolved_at = :t, resolved_by = :b WHERE person_id = :p AND resolved_at IS NULL', ['t' => $now, 'b' => Actor::current()->tag(), 'p' => $pid]);
        Db::exec("UPDATE outbox SET status = 'cancelled', cancel_reason = 'erased' WHERE person_id = :p AND status IN ('queued','claimed')", ['p' => $pid]);
        self::blank('outbox', 'person_id', $pid, self::PLAN['outbox'][1]);
        $n += Audit::eraseValues(null, [$pid]);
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
        $namesNullable = Schema::namesEncReady();
        foreach ($cols as $c => $to) {
            if (!Schema::hasColumn($table, $c)) {
                continue;
            }
            if ($namesNullable && in_array($table, ['lead', 'person'], true) && in_array($c, Names::PLAIN[$table], true)) {
                $to = null; // after 0017: no plain name, not even the tombstone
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
     * A value that no longer decrypts is skipped (it can't be matched anyway), so a damaged row never blocks an erase.
     * @param list<int> $leadIds
     * @return array{ids:list<string>, strings:list<string>, names:list<string>}
     */
    private static function valuesOf(array $leadIds): array
    {
        $in = implode(',', $leadIds);
        $ids = [];
        $strings = [];
        $names = [];
        foreach (Db::all("SELECT * FROM `lead` WHERE id IN ($in)") as $l) {
            $ids[] = (string)$l['public_id'];
            $names[] = (string)self::safe(static fn() => Names::lead($l)['name']);
            foreach ([self::tryOpen('lead', 'phone_enc', $l), self::tryOpen('lead', 'alt_contact_phone_enc', $l)] as $ph) {
                if ($ph !== null) {
                    $strings[] = $ph;
                    $strings[] = (string)Phone::display($ph);
                }
            }
            $email = self::tryOpen('lead', 'email_enc', $l);
            if ($email !== null) {
                $strings[] = $email;
            }
        }
        foreach (Db::all('SELECT ' . Names::personCols() . " FROM person WHERE lead_id IN ($in)") as $p) {
            $ids[] = (string)$p['public_id'];
            $p = Names::person($p);
            $names[] = trim(($p['first_name'] ?? '') . ' ' . ($p['last_name'] ?? ''));
        }
        return [
            'ids' => $ids,
            'strings' => array_values(array_unique(array_filter($strings, static fn($s) => mb_strlen($s) >= 6))),
            'names' => self::fullNames($names),
        ];
    }

    /** Names of two words or more (a first name alone is too common to match on), each once. @param list<string> $names @return list<string> */
    private static function fullNames(array $names): array
    {
        $out = [];
        foreach ($names as $n) {
            $n = trim((string)preg_replace('/\s+/u', ' ', $n));
            if ($n !== self::TOMBSTONE && mb_strlen($n) >= 5 && str_contains($n, ' ')) {
                $out[mb_strtolower($n)] = $n;
            }
        }
        return array_values($out);
    }

    /**
     * Does this stored text name her? Her ids, phones and email anywhere in it; her full name only as whole words,
     * case aside. @param array{ids:list<string>, strings:list<string>, names?:list<string>} $v
     */
    private static function mentions(string $s, array $v): bool
    {
        if ($s === '') {
            return false;
        }
        foreach (array_merge($v['ids'], $v['strings']) as $needle) {
            if ($needle !== '' && str_contains($s, $needle)) {
                return true;
            }
        }
        foreach ($v['names'] ?? [] as $name) {
            $re = '/(?<![\p{L}\p{N}])' . str_replace(' ', '\s+', preg_quote($name, '/')) . '(?![\p{L}\p{N}])/iu';
            if (preg_match($re, $s) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * The encrypted audit values of every flag on these people (raised with a text that names them, closed with a
     * typed note), whatever lead or person the audit row was tied to. Covers rows written before the flag's
     * lead_id/person_id went with its audit (B7). @return int rows deleted
     */
    private static function flagAuditValues(string $where): int
    {
        $n = 0;
        foreach (Db::all("SELECT public_id FROM flag WHERE $where") as $f) {
            $n += self::auditValuesOfEntity('flag', (string)$f['public_id']);
        }
        return $n;
    }

    private static function auditValuesOfEntity(string $entity, string $entityId): int
    {
        return Db::exec(
            "DELETE v FROM audit_value v JOIN audit a ON a.seq = v.seq WHERE a.entity = :e AND a.entity_id = :i AND v.field NOT LIKE '@%'",
            ['e' => $entity, 'i' => $entityId]
        );
    }

    /**
     * A "Meta lead id" that is not one (a phone number, a date of birth or a row number from a mis-mapped sheet
     * column) is not kept as a tombstone: it would be her personal value in plain text. Real ids stay.
     * @return array<string,mixed> the lead row as forLead() should see it
     */
    private static function dropNonMetaIds(array $row): array
    {
        $id = $row['meta_lead_id'] ?? null;
        if ($id !== null && !preg_match(\KD\Meta\Capi::LEAD_ID_RE, (string)$id)) {
            Db::exec('UPDATE `lead` SET meta_lead_id = NULL WHERE id = :id', ['id' => (int)$row['id']]);
            $row['meta_lead_id'] = null;
        }
        foreach (Db::all("SELECT key_value FROM lead_key WHERE lead_id = :l AND kind = 'meta_lead_id'", ['l' => (int)$row['id']]) as $k) {
            if (!preg_match(\KD\Meta\Capi::LEAD_ID_RE, (string)$k['key_value'])) {
                Db::exec("DELETE FROM lead_key WHERE kind = 'meta_lead_id' AND key_value = :v AND lead_id = :l", ['v' => (string)$k['key_value'], 'l' => (int)$row['id']]);
            }
        }
        return $row;
    }

    /** Flags on other people that point at her (a duplicate pair): their text goes, the flag is closed. @param list<string> $ids */
    private static function otherFlags(array $ids): void
    {
        foreach ($ids as $pub) {
            foreach (Db::all('SELECT id, public_id FROM flag WHERE suggested_action_json LIKE :p', ['p' => '%' . $pub . '%']) as $f) {
                self::auditValuesOfEntity('flag', (string)$f['public_id']);
                Db::exec('UPDATE flag SET text_enc = NULL, suggested_action_json = NULL, resolved_at = COALESCE(resolved_at, :t), resolved_by = COALESCE(resolved_by, :b) WHERE id = :id',
                    ['t' => Clock::db(), 'b' => Actor::current()->tag(), 'id' => (int)$f['id']]);
            }
        }
    }

    /**
     * Claude's stored replies (kept 7 days for retries) that name her: by the address, or by the reply itself (an
     * upsert result names the person by id). @param array{ids:list<string>, strings:list<string>, names?:list<string>} $v
     */
    private static function idempotencyRows(array $v): int
    {
        $n = 0;
        foreach (Db::all('SELECT id, path, response_enc FROM idempotency') as $r) {
            $body = $r['response_enc'] === null ? '' : (string)(self::tryDecrypt($r['response_enc']) ?? '');
            if (self::mentions((string)$r['path'], $v) || self::mentions($body, $v)) {
                $n += Db::exec('DELETE FROM idempotency WHERE id = :id', ['id' => (int)$r['id']]);
            }
        }
        return $n;
    }

    /** Claude's run errors that mention her are dropped from the encrypted list. @param array{ids:list<string>, strings:list<string>, names?:list<string>} $v */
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
            $keep = array_values(array_filter($list, static fn($e): bool => !self::mentions(is_string($e) ? $e : Json::encode($e), $v)));
            if (count($keep) !== count($list)) {
                Db::exec('UPDATE claude_run SET errors_enc = :e WHERE id = :id', ['e' => $keep === [] ? null : Crypto::encrypt(Json::encode($keep)), 'id' => (int)$r['id']]);
            }
        }
    }

    /** A bound value of a row (Crypto::BOUND), or null when there is none or it won't open. */
    private static function tryOpen(string $table, string $column, array $row): ?string
    {
        try {
            return Crypto::openRow($table, $column, $row);
        } catch (\Throwable) {
            return null;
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

    /** What the export shows for a stored value that no longer decrypts (the person page shows the same). */
    public const UNREADABLE = '(unreadable)';

    /**
     * Everything Lead Desk holds about one sign-up and everyone on it, decrypted, for the owner to give to the person
     * who asked (a subject access request): the sign-up and any older sign-up of hers merged into it (as erase()
     * covers), everyone on it, the history (undone entries too, marked), messages, flags with their notes, details
     * waiting to be confirmed, what Dentally said, and the earlier values the audit log still holds (an old phone or
     * email). A value that no longer decrypts reads "(unreadable)" instead of failing the export. Never cached
     * (Cache-Control: no-store), owner only, after a re-auth.
     * @return array<string,mixed>
     */
    public static function export(array $l): array
    {
        $ids = self::withMerged((int)$l['id']);
        $in = implode(',', $ids);
        $persons = Names::persons(Db::all("SELECT * FROM person WHERE lead_id = :l AND erased_at IS NULL ORDER BY role = 'member', sort_order, id", ['l' => (int)$l['id']]));
        $allPersons = array_map('intval', array_column(Db::all("SELECT id FROM person WHERE lead_id IN ($in)"), 'id'));
        $acts = Db::all(
            "SELECT a.*, u.name AS user_name FROM activity a LEFT JOIN `user` u ON u.id = a.actor_user_id WHERE a.lead_id IN ($in) ORDER BY a.at, a.id"
        );
        $msgs = Db::all("SELECT * FROM outbox WHERE lead_id IN ($in) ORDER BY created_at, id");
        $flags = Db::all("SELECT * FROM flag WHERE lead_id IN ($in) ORDER BY created_at, id");
        $earlier = [];
        foreach ($ids as $id) {
            if ($id === (int)$l['id']) {
                continue;
            }
            $o = Names::leadOrNull(Db::one('SELECT * FROM `lead` WHERE id = :id', ['id' => $id]));
            if ($o !== null && $o['erased_at'] === null) {
                $earlier[] = ['sign_up' => self::signUpPart($o), 'contact' => self::contactPart($o),
                    'people' => array_map([self::class, 'personPart'], Names::persons(Db::all('SELECT * FROM person WHERE lead_id = :l AND erased_at IS NULL ORDER BY sort_order, id', ['l' => $id])))];
            }
        }
        $personWhere = $allPersons === [] ? '' : ' OR v.person_id IN (' . implode(',', $allPersons) . ')';
        $values = Db::all(
            "SELECT v.field, v.before_enc, v.after_enc, a.at, a.action FROM audit_value v JOIN audit a ON a.seq = v.seq
              WHERE (v.lead_id IN ($in)$personWhere) AND v.field NOT LIKE '@%' AND v.field NOT IN ('lock_token', 'password', 'totp_secret')
              ORDER BY v.seq, v.field"
        );
        return [
            'what' => 'Everything Kirkcaldy Dental & Implant Clinic\'s Lead Desk holds about this sign-up and the people on it.',
            'exported_at' => Clock::isoOf(Clock::now()),
            'sign_up' => self::signUpPart($l),
            'contact' => self::contactPart($l),
            'people' => array_map([self::class, 'personPart'], $persons),
            'earlier_sign_ups' => $earlier,
            'history' => array_map(static fn($a) => [
                'at' => Clock::iso($a['at']),
                'kind' => $a['kind'],
                'outcome' => $a['outcome'],
                'by' => match ($a['actor_type']) { 'user' => $a['user_name'] ?? 'Staff', 'claude' => 'Claude (assistant)', 'patient' => 'You (your link)', default => 'Lead Desk' },
                'text' => self::open($a['text_enc']),
                'undone' => $a['undone_at'] !== null,
            ], $acts),
            'messages' => array_map(static fn($m) => [
                'at' => Clock::iso($m['created_at']),
                'kind' => $m['action'],
                'template' => $m['template_key'],
                'status' => $m['status'],
                'sent_at' => Clock::iso($m['completed_at']),
                'text' => self::open($m['body_enc']),
            ], $msgs),
            'notes_for_the_team' => array_map(static fn($f) => [
                'at' => Clock::iso($f['created_at']),
                'kind' => $f['kind'],
                'text' => self::open($f['text_enc']),
                'closed_at' => Clock::iso($f['resolved_at']),
                'closing_note' => self::safe(static fn() => FreeText::get($f, 'resolution_note')),
            ], $flags),
            'earlier_values' => array_map(static fn($v) => [
                'at' => Clock::iso($v['at']),
                'what' => $v['action'],
                'field' => $v['field'],
                'before' => self::auditValue($v['before_enc']),
                'after' => self::auditValue($v['after_enc']),
            ], $values),
        ];
    }

    /** @return array<string,mixed> */
    private static function signUpPart(array $l): array
    {
        return [
            'id' => $l['public_id'],
            'signed_up_at' => Clock::iso($l['signed_up_at']),
            'source' => $l['source'],
            'ad_name' => $l['ad_name'],
            'consent' => [
                'how' => $l['consent_source'], 'at' => Clock::iso($l['consent_at']), 'wording_version' => $l['consent_text_version'],
                'marketing_opt_in' => (int)$l['marketing_opt_in'] === 1, 'marketing_opt_in_at' => Clock::iso($l['marketing_opt_in_at']),
            ],
            'stage' => $l['stage'],
            'not_going_ahead' => $l['lost_reason'] === null ? null : ['reason' => $l['lost_reason'], 'note' => self::safe(static fn() => FreeText::get($l, 'lost_note')), 'at' => Clock::iso($l['lost_at'])],
            'stop' => Leads::anyStop($l) ? ['channels' => Leads::stopFlags($l), 'note' => self::safe(static fn() => FreeText::get($l, 'stop_reason')), 'how' => $l['stop_how'], 'at' => Clock::iso($l['stop_at'])] : null,
            'next_step' => ['type' => $l['next_step_type'], 'at' => Clock::iso($l['next_step_at']), 'note' => self::safe(static fn() => FreeText::get($l, 'next_step_note'))],
            'call_back_note' => self::safe(static fn() => FreeText::get($l, 'callback_said')),
            'earlier_notes' => $l['background_notes_enc'] === null ? null : (self::tryOpen('lead', 'background_notes_enc', $l) ?? self::UNREADABLE),
            'other_practice' => ($l['other_practice_enc'] ?? null) === null ? null : (self::tryOpen('lead', 'other_practice_enc', $l) ?? self::UNREADABLE),
            'what_they_told_us' => ($l['told_us_enc'] ?? null) === null ? null : (self::tryOpen('lead', 'told_us_enc', $l) ?? self::UNREADABLE),
            'on_hold' => ($l['hold_at'] ?? null) === null ? null : (($l['hold_reason_enc'] ?? null) === null ? '' : (self::tryOpen('lead', 'hold_reason_enc', $l) ?? self::UNREADABLE)),
            'old_tracker_checks' => ($l['tracker_checks_enc'] ?? null) === null ? null : (self::tryOpen('lead', 'tracker_checks_enc', $l) ?? self::UNREADABLE),
            'form_answers' => ($l['form_answers_enc'] ?? null) === null ? null : (self::tryOpen('lead', 'form_answers_enc', $l) ?? self::UNREADABLE),
            'family_hints' => ($l['family_hints_enc'] ?? null) === null ? null : (self::tryOpen('lead', 'family_hints_enc', $l) ?? self::UNREADABLE),
            'tags' => Leads::tags((int)$l['id']),
        ];
    }

    /** @return array<string,mixed> */
    private static function contactPart(array $l): array
    {
        $alt = self::safe(static fn() => Leads::altPhone($l));
        $altName = self::safe(static fn() => FreeText::get($l, 'alt_contact_name'));
        return [
            'name' => $l['name'],
            'phone' => self::safe(static fn() => Leads::phone($l)),
            'phone_status' => $l['phone_status'],
            'email' => self::safe(static fn() => Leads::email($l)),
            'email_status' => $l['email_status'],
            'postcode' => $l['postcode'],
            'other_contact' => $alt === null && $altName === null ? null : ['name' => $altName, 'phone' => $alt],
            'preferred_channel' => $l['preferred_channel'],
            'last_contact_at' => Clock::iso($l['last_contact_at']),
        ];
    }

    /** @return array<string,mixed> */
    private static function personPart(array $p): array
    {
        $proposed = ($p['proposed_enc'] ?? null) === null ? null : (self::tryOpen('person', 'proposed_enc', $p) ?? self::UNREADABLE);
        $dentallyError = ($p['dentally_error_enc'] ?? null) !== null ? (self::tryOpen('person', 'dentally_error_enc', $p) ?? self::UNREADABLE) : ($p['dentally_error'] ?? null);
        return [
            'role' => $p['role'],
            'first_name' => $p['first_name'],
            'last_name' => $p['last_name'],
            'date_of_birth' => $p['dob_enc'] === null ? null : (self::tryOpen('person', 'dob_enc', $p) ?? self::UNREADABLE),
            'address_line1' => $p['address_line1_enc'] === null ? null : (self::tryOpen('person', 'address_line1_enc', $p) ?? self::UNREADABLE),
            'postcode' => $p['postcode'],
            'relationship' => $p['relationship'] ?? null,
            'phone' => ($p['phone_enc'] ?? null) === null ? null : (self::tryOpen('person', 'phone_enc', $p) ?? self::UNREADABLE),
            'details_taken_at' => Clock::iso($p['details_taken_at']),
            'details_source' => $p['details_source'],
            'details_waiting_to_be_confirmed' => $proposed === null || $proposed === self::UNREADABLE ? $proposed : (self::safe(static fn() => Json::decode($proposed)) ?? $proposed),
            'dentally' => ['status' => $p['dentally_status'], 'patient_id' => $p['dentally_patient_id'], 'error' => $dentallyError],
        ];
    }

    /** A stored encrypted value, or "(unreadable)" when it no longer decrypts. */
    private static function open(mixed $blob): ?string
    {
        if ($blob === null) {
            return null;
        }
        $v = self::tryDecrypt($blob);
        return $v ?? self::UNREADABLE;
    }

    /** An audit value (stored as JSON): the plain value, or "(unreadable)". */
    private static function auditValue(mixed $blob): mixed
    {
        $v = self::open($blob);
        if ($v === null || $v === self::UNREADABLE) {
            return $v;
        }
        try {
            return Json::decode($v);
        } catch (\Throwable) {
            return $v;
        }
    }

    /** @template T @param callable():T $f @return T|string */
    private static function safe(callable $f): mixed
    {
        try {
            return $f();
        } catch (\Throwable) {
            return self::UNREADABLE;
        }
    }
}
