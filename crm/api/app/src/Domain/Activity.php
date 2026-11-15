<?php
declare(strict_types=1);

namespace KD\Domain;

use DateTimeImmutable;
use KD\Core\Actor;
use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Json;
use KD\Core\Ulid;

/**
 * The timeline (§6.6). Notes and replies are stored encrypted (text_enc); the undo
 * snapshot (which can hold a DOB) is encrypted too (undo_enc). meta_json holds only
 * non-personal values (keys, counts, codes).
 */
final class Activity
{
    /**
     * @param array{outcome?:?string, band?:?string, template_key?:?string, number_used?:?string, text?:?string,
     *              meta?:?array, dial_id?:?int, person_id?:?int, at?:?DateTimeImmutable, undo?:?array,
     *              external_ref?:?string, actor?:?Actor, undo_of?:?int} $o
     * @return array{id:int, public_id:string, at:string}
     */
    public static function add(int $leadId, string $kind, array $o = []): array
    {
        $actor = $o['actor'] ?? Actor::current();
        $type = in_array($actor->type, ['user', 'claude', 'system', 'patient'], true) ? $actor->type : 'system';
        $pub = Ulid::new();
        $at = Clock::db($o['at'] ?? null);
        $id = Db::insert('activity', [
            'public_id' => $pub,
            'lead_id' => $leadId,
            'person_id' => $o['person_id'] ?? null,
            'at' => $at,
            'actor_type' => $type,
            'actor_user_id' => $type === 'user' ? $actor->userId : null,
            'kind' => $kind,
            'outcome' => $o['outcome'] ?? null,
            'band' => $o['band'] ?? null,
            'template_key' => $o['template_key'] ?? null,
            'number_used' => $o['number_used'] ?? null,
            'text_enc' => isset($o['text']) && $o['text'] !== '' ? Crypto::encrypt((string)$o['text']) : null,
            'meta_json' => isset($o['meta']) && $o['meta'] !== [] ? Json::encode($o['meta']) : null,
            'dial_id' => $o['dial_id'] ?? null,
            'undo_of_activity_id' => $o['undo_of'] ?? null,
            'undo_enc' => isset($o['undo']) ? Crypto::encrypt(Json::encode($o['undo'])) : null,
            'external_ref' => $o['external_ref'] ?? null,
        ]);
        return ['id' => $id, 'public_id' => $pub, 'at' => $at];
    }

    /** Bands of the last three unanswered tries since the last reach (the ladder's "last three attempts"). @return list<string> */
    public static function recentBands(array $lead): array
    {
        $p = ['l' => (int)$lead['id']];
        $since = '';
        if ($lead['reached_at'] !== null) {
            $since = ' AND at > :r';
            $p['r'] = $lead['reached_at'];
        }
        $rows = Db::all(
            "SELECT band FROM activity WHERE lead_id = :l AND kind = 'call_out' AND outcome IN ('no_answer','voicemail')
                AND undone_at IS NULL AND band IS NOT NULL$since ORDER BY at DESC, id DESC LIMIT 3",
            $p
        );
        return array_values(array_unique(array_map('strval', array_column($rows, 'band'))));
    }
}
