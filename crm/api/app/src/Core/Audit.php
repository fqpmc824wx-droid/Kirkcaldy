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
 * - Personal values never go into before_json/after_json. A field listed in
 *   PERSONAL_FIELDS (or opts['personal']) is replaced there by {"$v": <value_hash>}
 *   and its values are stored encrypted in audit_value(seq, field). Pass the
 *   plain values in; this class does the split.
 * - hash = HMAC-SHA-256, keyed with the 'audit:chain' subkey of the hmac key (config/secret.php,
 *   never in the database), over the length-prefixed parts:
 *     "kd-audit-v2", prev_hash, seq, at, actor_type:actor_id, session_id, ip,
 *     user_agent, action, entity, entity_id, canonical(before_json),
 *     canonical(after_json), reason
 *   Someone with only database access (phpMyAdmin, a restored dump) can't recompute it.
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

    /** Fields whose values are personal: stored only encrypted in audit_value. */
    public const PERSONAL_FIELDS = [
        'name', 'first_name', 'last_name', 'name_norm', 'phone', 'phone_e164', 'alt_contact_name',
        'alt_contact_phone', 'email', 'dob', 'address_line1', 'postcode', 'text', 'note', 'body',
        'callback_said', 'next_step_note', 'stop_reason', 'lost_note', 'background_notes',
        'resolution_note', 'question_text', 'user_agent_full', 'totp_secret', 'password',
        // Not personal, but a live capability: kept out of the owner's audit viewer the same way.
        'lock_token',
    ];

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
        $personal = array_merge(self::PERSONAL_FIELDS, $opts['personal'] ?? []);
        $reason = isset($opts['reason']) ? mb_substr((string)$opts['reason'], 0, 500) : null;

        return Db::tx(static function () use ($action, $entity, $entityId, $before, $after, $actor, $personal, $reason, $opts): int {
            $head = Db::one('SELECT seq, hash FROM audit_head WHERE id = 1 FOR UPDATE');
            if ($head === null) {
                throw new \RuntimeException('audit_head missing (migrations not run?)');
            }
            $seq = (int)$head['seq'] + 1;
            $prev = (string)$head['hash'];
            $at = Clock::db();

            [$b, $a, $values] = self::split($seq, $before, $after, $personal);
            // Round-trip once so the hash is computed on exactly what verify() will decode.
            $bJson = $b === null ? null : Json::canonical($b);
            $aJson = $a === null ? null : Json::canonical($a);

            $row = [
                'seq' => $seq,
                'at' => $at,
                'actor_type' => $actor->type,
                'actor_id' => $actor->auditId(),
                'session_id' => $actor->sessionId,
                'ip' => $actor->ip,
                'user_agent' => $actor->userAgent === null ? null : mb_substr($actor->userAgent, 0, 255),
                'action' => $action,
                'entity' => $entity,
                'entity_id' => $entityId,
                'before_json' => $bJson,
                'after_json' => $aJson,
                'reason' => $reason,
                'prev_hash' => $prev,
            ];
            $row['hash'] = self::hashRow($row);
            Db::insert('audit', $row);

            foreach ($values as $field => [$bv, $av, $vh]) {
                Db::insert('audit_value', [
                    'seq' => $seq,
                    'field' => $field,
                    'before_enc' => $bv === null ? null : Crypto::encrypt(Json::encode($bv)),
                    'after_enc' => $av === null ? null : Crypto::encrypt(Json::encode($av)),
                    'value_hash' => $vh,
                    'lead_id' => $opts['lead_id'] ?? null,
                    'person_id' => $opts['person_id'] ?? null,
                ]);
            }
            Db::exec('UPDATE audit_head SET seq = :s, hash = :h WHERE id = 1', ['s' => $seq, 'h' => $row['hash']]);
            return $seq;
        });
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
        $material = '';
        foreach ($parts as $p) {
            $material .= strlen($p) . ':' . $p . ';';
        }
        return Crypto::chainMac($material);
    }

    /**
     * @param array<string,mixed>|null $before
     * @param array<string,mixed>|null $after
     * @param list<string> $personal
     * @return array{0:?array<string,mixed>,1:?array<string,mixed>,2:array<string,array{0:mixed,1:mixed,2:string}>}
     */
    private static function split(int $seq, ?array $before, ?array $after, array $personal): array
    {
        $values = [];
        $fields = array_unique(array_merge(array_keys($before ?? []), array_keys($after ?? [])));
        foreach ($fields as $f) {
            if (!in_array((string)$f, $personal, true)) {
                continue;
            }
            $bv = $before[$f] ?? null;
            $av = $after[$f] ?? null;
            $vh = self::valueHash($seq, (string)$f, $bv, $av);
            $values[(string)$f] = [$bv, $av, $vh];
            if ($before !== null && array_key_exists($f, $before)) {
                $before[$f] = ['$v' => $vh];
            }
            if ($after !== null && array_key_exists($f, $after)) {
                $after[$f] = ['$v' => $vh];
            }
        }
        return [$before, $after, $values];
    }

    public static function valueHash(int $seq, string $field, mixed $before, mixed $after): string
    {
        return Crypto::valueHash($seq . "\x1f" . $field . "\x1f" . Json::encode($before) . "\x1f" . Json::encode($after));
    }

    /**
     * Recompute the whole chain. Detects edited rows, deleted or inserted rows,
     * a rewritten head, and (deep) edited audit_value contents.
     *
     * @return array{ok:bool, checked:int, head_seq:int, head_hash:string, broken_at:?int, problem:?string}
     */
    public static function verify(bool $deep = true): array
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
        // The last anchor handed to Claude (and written to the sheet) must still be in the chain, unchanged.
        $anchor = self::anchor();
        if ($anchor !== null) {
            if ($headSeq < $anchor['seq']) {
                return $fail($headSeq + 1, 'the log is shorter than when it was last anchored');
            }
            $at = Db::val('SELECT hash FROM audit WHERE seq = :s', ['s' => $anchor['seq']]);
            if ($at === null || !hash_equals($anchor['hash'], (string)$at)) {
                return $fail($anchor['seq'], 'the anchored row changed');
            }
        }
        return ['ok' => true, 'checked' => $checked, 'head_seq' => $headSeq, 'head_hash' => $headHash, 'broken_at' => null, 'problem' => null];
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
            Db::exec(
                "INSERT INTO setting (setting_key, value_json, version, updated_at, updated_by) VALUES ('audit_anchor', :v, 1, :t, 'system')
                 ON DUPLICATE KEY UPDATE value_json = VALUES(value_json), version = version + 1, updated_at = VALUES(updated_at)",
                ['v' => Json::encode(['seq' => $h['seq'], 'hash' => $h['hash'], 'at' => Clock::isoOf(Clock::now())]), 't' => Clock::db()]
            );
        }
        return $h;
    }

    /** @return array{seq:int,hash:string}|null */
    public static function anchor(): ?array
    {
        $v = Json::decode((string)(Db::val("SELECT value_json FROM setting WHERE setting_key = 'audit_anchor'") ?? 'null'));
        return is_array($v) && is_int($v['seq'] ?? null) && is_string($v['hash'] ?? null) ? ['seq' => $v['seq'], 'hash' => $v['hash']] : null;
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
            foreach ((array)$j as $f => $v) {
                if (is_array($v) && isset($v['$v'])) {
                    $refs[(string)$f] = (string)$v['$v'];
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
