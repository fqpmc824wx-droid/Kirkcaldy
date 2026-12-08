<?php
declare(strict_types=1);

namespace KD\Domain;

use KD\Core\Actor;
use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Json;
use KD\Core\Ulid;

/**
 * Flags feed Needs you, Replies to check and the exception lists (§6.9, D2).
 * The foundation raises login_lockout, claude_down and audit_broken itself;
 * the domain engineer raises the rest through raise().
 *
 * A dedupe_key keeps one OPEN flag per (kind, key): raising again returns the
 * existing open flag instead of a second one.
 */
final class Flags
{
    /**
     * @param array{lead_id?:?int, person_id?:?int, user_id?:?int, text?:?string, suggested?:?array, assignee?:string, dedupe_key?:?string} $o
     * @return array{id:int, public_id:string, created:bool}
     */
    public static function raise(string $kind, array $o = []): array
    {
        $dedupe = $o['dedupe_key'] ?? null;
        if ($dedupe !== null) {
            $existing = Db::one(
                'SELECT id, public_id FROM flag WHERE kind = :k AND dedupe_key = :d AND resolved_at IS NULL',
                ['k' => $kind, 'd' => $dedupe]
            );
            if ($existing !== null) {
                return ['id' => (int)$existing['id'], 'public_id' => (string)$existing['public_id'], 'created' => false];
            }
        }
        $publicId = Ulid::new();
        $row = [
            'public_id' => $publicId,
            'lead_id' => $o['lead_id'] ?? null,
            'person_id' => $o['person_id'] ?? null,
            'user_id' => $o['user_id'] ?? null,
            'kind' => $kind,
            'created_at' => Clock::db(),
            'created_by' => Actor::current()->tag(),
            'text_enc' => isset($o['text']) ? Crypto::encrypt((string)$o['text']) : null,
            'suggested_action_json' => isset($o['suggested']) ? Json::encode($o['suggested']) : null,
            'assignee' => $o['assignee'] ?? 'owner',
            'dedupe_key' => $dedupe,
        ];
        try {
            $id = Db::insert('flag', $row);
        } catch (\PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1062 && $dedupe !== null) {
                $existing = Db::one('SELECT id, public_id FROM flag WHERE kind = :k AND dedupe_key = :d AND resolved_at IS NULL', ['k' => $kind, 'd' => $dedupe]);
                if ($existing !== null) {
                    return ['id' => (int)$existing['id'], 'public_id' => (string)$existing['public_id'], 'created' => false];
                }
            }
            throw $e;
        }
        // The text can name the person (a Dentally error, details that differ): its audit value is tied to the lead
        // and the person, so erasing either removes it (B7).
        Audit::record('flag_raise', 'flag', $publicId, null, ['kind' => $kind, 'text' => $o['text'] ?? null], ['lead_id' => $o['lead_id'] ?? null, 'person_id' => $o['person_id'] ?? null]);
        return ['id' => $id, 'public_id' => $publicId, 'created' => true];
    }

    /**
     * The Ask Hamza flag for a lead (Calls, the person page). A delete request (Q_DELETE, Dec 2026) is its own flag,
     * tagged suggested {kind: erasure_request}, so it never merges into an open question and the owner gets
     * "Open to erase".
     * @return array<string,mixed> raise() options without lead_id
     */
    public static function askHamzaOptions(array $user, array $lead, string $note, bool $erasure): array
    {
        $who = Household::initials($lead['name']);
        if ($erasure) {
            return ['assignee' => 'owner', 'dedupe_key' => 'erase:' . $lead['public_id'], 'suggested' => ['kind' => 'erasure_request'],
                'text' => 'Delete request · ' . $user['name'] . ': "' . mb_substr($note, 0, 200) . '" · ' . $who];
        }
        return ['assignee' => 'owner', 'dedupe_key' => 'lead:' . $lead['public_id'], 'text' => $user['name'] . ' asks: "' . mb_substr($note, 0, 200) . '" · ' . $who];
    }

    /**
     * An owner alert of kind 'security' or 'bulk_access' (B6, B8; CONTRACT M36, M38). Both kinds arrive with migration
     * 0015: in the minute between unpacking an update and migrate.php the alert is logged instead of raised.
     * @param array<string,mixed> $o as raise(); assignee is always the owner
     * @return array{id:int, public_id:string, created:bool}|null
     */
    public static function alert(string $kind, string $dedupe, string $text, array $o = []): ?array
    {
        if (!\KD\Core\Schema::accessReady()) {
            \KD\Core\Log::write('warn', 'owner_alert_waiting', ['kind' => $kind]);
            return null;
        }
        return self::raise($kind, ['dedupe_key' => mb_substr($dedupe, 0, 64), 'text' => $text, 'assignee' => 'owner'] + $o);
    }

    /** Resolve every open flag of a kind with this dedupe key (e.g. claude_down when Claude checks in). */
    public static function resolveByKey(string $kind, string $dedupe, string $note): int
    {
        $rows = Db::all('SELECT id, public_id FROM flag WHERE kind = :k AND dedupe_key = :d AND resolved_at IS NULL', ['k' => $kind, 'd' => $dedupe]);
        foreach ($rows as $r) {
            self::resolve((int)$r['id'], (string)$r['public_id'], $note);
        }
        return count($rows);
    }

    public static function resolve(int $id, string $publicId, ?string $note): void
    {
        Db::update('flag', [
            'resolved_at' => Clock::db(),
            'resolved_by' => Actor::current()->tag(),
        ] + FreeText::columns(['resolution_note' => $note]), 'id = :id AND resolved_at IS NULL', ['id' => $id]); // the note is stored encrypted (B2)
        Db::exec('UPDATE flag SET version = version + 1 WHERE id = :id', ['id' => $id]);
        // The note is typed free text ("Told Morag on 07700 900311 to come Tues"): tied to the flag's lead and person,
        // so Audit::eraseValues removes it with them (B7).
        $f = Db::one('SELECT lead_id, person_id FROM flag WHERE id = :id', ['id' => $id]);
        Audit::record('flag_resolve', 'flag', $publicId, null, ['resolution_note' => $note], [
            'lead_id' => isset($f['lead_id']) ? (int)$f['lead_id'] : null, 'person_id' => isset($f['person_id']) ? (int)$f['person_id'] : null,
        ]);
    }
}
