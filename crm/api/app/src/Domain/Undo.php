<?php
declare(strict_types=1);

namespace KD\Domain;

use KD\Core\Actor;
use KD\Core\Audit;
use KD\Core\ChangeFeed;
use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Json;

/**
 * The 10-second undo (§5.13, CONTRACT §10.11). An undoable action takes a snapshot
 * before it runs (begin) and stores the difference after (finish) in activity.undo_enc
 * (encrypted: it can hold a DOB). apply() reverses exactly what changed, in one
 * transaction, writes a reversing timeline entry and keeps both.
 *
 * Refused when: more than 10 s have passed (2 s grace for the network), it isn't the
 * actor's own change, Claude has already claimed or sent something the action queued
 * (undo_claude_acted), or the action set a Stop (only the owner undoes a Stop).
 */
final class Undo
{
    public const WINDOW_SECONDS = 10;
    public const GRACE_SECONDS = 2;
    private const LEAD_SKIP = ['id', 'public_id', 'version', 'updated_at', 'updated_by', 'created_at', 'created_by'];
    private const PERSON_SKIP = ['id', 'public_id', 'lead_id', 'version', 'updated_at', 'updated_by', 'created_at'];

    /** @return array<string,mixed> */
    public static function begin(array $lead): array
    {
        $id = (int)$lead['id'];
        return [
            'lead' => self::enc(Db::one('SELECT * FROM `lead` WHERE id = :id', ['id' => $id])),
            'persons' => array_map([self::class, 'enc'], Db::all('SELECT * FROM person WHERE lead_id = :id', ['id' => $id])),
            'tags' => Leads::tags($id),
            'outbox' => array_column(Db::all('SELECT id, status FROM outbox WHERE lead_id = :id', ['id' => $id]), 'status', 'id'),
            'flags' => array_map('intval', array_column(Db::all('SELECT id FROM flag WHERE lead_id = :id', ['id' => $id]), 'id')),
        ];
    }

    /** @return array<string,mixed> the stored undo record */
    public static function finish(array $before, int $leadId, ?int $dialId = null, ?string $dialStatusBefore = null): array
    {
        $after = self::begin(['id' => $leadId]);
        $leadDiff = [];
        foreach ($before['lead'] as $k => $v) {
            if (in_array($k, self::LEAD_SKIP, true)) {
                continue;
            }
            if (($after['lead'][$k] ?? null) !== $v) {
                $leadDiff[$k] = ['b' => $v, 'a' => $after['lead'][$k] ?? null];
            }
        }
        $pBefore = array_column($before['persons'], null, 'id');
        $personDiff = [];
        $created = [];
        foreach ($after['persons'] as $p) {
            $pid = (int)$p['id'];
            if (!isset($pBefore[$pid])) {
                $created[] = $pid;
                continue;
            }
            foreach ($pBefore[$pid] as $k => $v) {
                if (!in_array($k, self::PERSON_SKIP, true) && ($p[$k] ?? null) !== $v) {
                    $personDiff[$pid][$k] = ['b' => $v, 'a' => $p[$k] ?? null];
                }
            }
        }
        $outCreated = [];
        $outCancelled = [];
        foreach ($after['outbox'] as $id => $st) {
            if (!isset($before['outbox'][$id])) {
                $outCreated[] = (int)$id;
            } elseif ($st === 'cancelled' && $before['outbox'][$id] !== 'cancelled') {
                $outCancelled[] = (int)$id;
            }
        }
        return [
            'lead' => $leadDiff,
            'persons' => $personDiff,
            'persons_created' => $created,
            'tags_before' => $before['tags'],
            'tags_after' => $after['tags'],
            'outbox_created' => $outCreated,
            'outbox_cancelled' => $outCancelled,
            'flags_created' => array_values(array_diff($after['flags'], $before['flags'])),
            'dial' => $dialId === null ? null : ['id' => $dialId, 'status' => $dialStatusBefore],
        ];
    }

    /** POST /api/activity/{id}/undo. Call inside Db::tx. Returns the fresh lead row. */
    public static function apply(string $activityPublicId, int $userId): array
    {
        $a = Db::one('SELECT * FROM activity WHERE public_id = :p FOR UPDATE', ['p' => $activityPublicId]);
        if ($a === null) {
            throw HttpError::notFound('Nothing to undo.');
        }
        if ((int)$a['actor_user_id'] !== $userId || $a['actor_type'] !== 'user') {
            throw HttpError::rule('not_allowed_now', 'You can only undo your own change.');
        }
        if ($a['undone_at'] !== null) {
            throw HttpError::rule('undo_expired', 'That has already been undone.');
        }
        $meta = Json::decode($a['meta_json']) ?? [];
        if (!empty($meta['no_undo'])) {
            throw HttpError::rule('not_allowed_now', (string)$meta['no_undo']);
        }
        if ($a['undo_enc'] === null) {
            throw HttpError::rule('undo_expired', 'That can\'t be undone.');
        }
        $age = Clock::now()->getTimestamp() - Clock::fromDb($a['at'])->getTimestamp();
        if ($age > self::WINDOW_SECONDS + self::GRACE_SECONDS) {
            throw HttpError::rule('undo_expired', 'Too late to undo: it has been more than 10 seconds.');
        }
        $u = Json::decode(Crypto::decrypt($a['undo_enc']));
        foreach ($u['outbox_created'] as $oid) {
            $o = Db::one('SELECT action, status FROM outbox WHERE id = :id FOR UPDATE', ['id' => (int)$oid]);
            if ($o !== null && in_array($o['status'], ['claimed', 'done', 'failed'], true)) {
                $what = ['send_email' => 'emailed', 'send_text' => 'sent the text', 'push_dentally' => 'started on Dentally', 'dentally_note' => 'added the Dentally note'][$o['action']] ?? 'acted';
                throw HttpError::rule('undo_claude_acted', "Too late to undo: Claude has already $what.");
            }
        }
        // The stored columns as they are (the encrypted names too), for "still as the action left it".
        $raw = Db::one('SELECT * FROM `lead` WHERE id = :id FOR UPDATE', ['id' => (int)$a['lead_id']]) ?? [];
        $lead = Leads::byId((int)$a['lead_id'], true);
        // Only reverse what is still as the action left it.
        foreach ($u['lead'] as $k => $ba) {
            if (self::encVal($k, $raw[$k] ?? null) !== $ba['a'] && !str_starts_with($k, 'lock_')) {
                throw HttpError::rule('undo_expired', 'Too late to undo: this has changed since.');
            }
        }
        $set = [];
        foreach ($u['lead'] as $k => $ba) {
            $set[$k] = self::decVal($ba['b']);
        }
        if (isset($set['lock_user_id']) && (int)$set['lock_user_id'] === $userId) {
            $set['lock_expires_at'] = Clock::db(Clock::now()->modify('+' . (int)Settings::get('lock_minutes', 3) . ' minutes'));
        } elseif (array_key_exists('lock_user_id', $set)) {
            unset($set['lock_user_id'], $set['lock_session_id'], $set['lock_token'], $set['lock_expires_at'], $set['lock_since']);
        }
        $lead = Leads::update($lead, $set, 'undo', ['reason' => 'Undo within 10 seconds', 'op' => 'undo']);

        foreach ($u['persons'] as $pid => $cols) {
            $pset = [];
            foreach ($cols as $k => $ba) {
                $pset[$k] = self::decVal($ba['b']);
            }
            $pset['version'] = (int)Db::val('SELECT version FROM person WHERE id = :id', ['id' => (int)$pid]) + 1;
            $pset['updated_at'] = Clock::db();
            $pset['updated_by'] = Actor::current()->tag();
            Db::update('person', $pset, 'id = :id', ['id' => (int)$pid]);
            $pub = (string)Db::val('SELECT public_id FROM person WHERE id = :id', ['id' => (int)$pid]);
            Audit::record('undo', 'person', $pub, null, ['fields' => array_keys($cols)], ['lead_id' => (int)$lead['id'], 'person_id' => (int)$pid]);
            if (Leads::isLive($lead)) {
                // Field names, never the stored column ("first_name", not "first_name_enc"; no name_hmac).
                $changed = array_values(array_unique(array_map(static fn($k) => ['first_name_enc' => 'first_name', 'last_name_enc' => 'last_name'][$k] ?? (string)$k,
                    array_filter(array_keys($cols), static fn($k) => $k !== 'name_hmac'))));
                ChangeFeed::record('person', $pub, 'undo', ['lead_id' => $lead['public_id'], 'changed' => $changed]);
            }
        }
        foreach ($u['outbox_created'] as $oid) {
            $o = Db::one('SELECT * FROM outbox WHERE id = :id', ['id' => (int)$oid]);
            if ($o !== null && $o['status'] === 'queued') {
                Outbox::cancel($o, 'undone');
            }
        }
        foreach ($u['persons_created'] as $pid) {
            $pub = (string)Db::val('SELECT public_id FROM person WHERE id = :id', ['id' => (int)$pid]);
            Db::exec('UPDATE activity SET person_id = NULL WHERE person_id = :p', ['p' => (int)$pid]);
            Db::exec('UPDATE outbox SET person_id = NULL WHERE person_id = :p', ['p' => (int)$pid]);
            Db::exec('UPDATE flag SET person_id = NULL WHERE person_id = :p', ['p' => (int)$pid]);
            Db::exec('DELETE FROM person WHERE id = :p', ['p' => (int)$pid]);
            Audit::record('person_remove', 'person', $pub, null, ['reason' => 'undo'], ['lead_id' => (int)$lead['id']]);
            if (Leads::isLive($lead)) {
                ChangeFeed::record('person', $pub, 'removed', ['lead_id' => $lead['public_id']]);
            }
        }
        Outbox::restore($u['outbox_cancelled'], 'stop_on');
        Outbox::restore($u['outbox_cancelled'], 'text_skip');
        Outbox::restore($u['outbox_cancelled'], 'not_needed');
        foreach (array_diff($u['tags_after'], $u['tags_before']) as $t) {
            Leads::removeTag($lead, $t);
        }
        foreach (array_diff($u['tags_before'], $u['tags_after']) as $t) {
            Leads::addTag($lead, $t);
        }
        foreach ($u['flags_created'] as $fid) {
            $f = Db::one('SELECT id, public_id, resolved_at FROM flag WHERE id = :id', ['id' => (int)$fid]);
            if ($f !== null && $f['resolved_at'] === null) {
                Flags::resolve((int)$f['id'], (string)$f['public_id'], 'Undone');
            }
        }
        if ($u['dial'] !== null) {
            // An "other phone" dial is made by the outcome itself (the simple desk logs every call that way): undoing the
            // outcome retires it, so it is not counted as a call or a try and leaves nothing open (2 Dec review, contract-2).
            $src = (string)Db::val('SELECT source FROM dial WHERE id = :id', ['id' => (int)$u['dial']['id']]);
            $back = $src === 'other_phone' ? 'abandoned' : ($u['dial']['status'] === 'logged' ? 'open' : (string)$u['dial']['status']);
            Db::update('dial', ['status' => $back, 'outcome_activity_id' => null], 'id = :id', ['id' => (int)$u['dial']['id']]);
        }
        Db::update('activity', ['undone_at' => Clock::db(), 'undone_by' => $userId], 'id = :id', ['id' => (int)$a['id']]);
        $label = Views::activityLabel($a, $meta);
        Activity::add((int)$lead['id'], 'system', ['undo_of' => (int)$a['id'], 'meta' => ['label' => 'Undone: ' . $label]]);
        Audit::record('activity_undo', 'activity', (string)$a['public_id'], null, ['kind' => $a['kind'], 'outcome' => $a['outcome']], ['lead_id' => (int)$lead['id']]);
        return Leads::byId((int)$lead['id']);
    }

    /** Store binary values as base64 so the snapshot is JSON. */
    private static function enc(?array $row): array
    {
        $out = [];
        foreach ($row ?? [] as $k => $v) {
            $out[$k] = self::encVal((string)$k, $v);
        }
        return $out;
    }

    private static function encVal(string $col, mixed $v): mixed
    {
        if (is_string($v) && (str_ends_with($col, '_enc') || str_ends_with($col, '_hmac') || $col === 'gram')) {
            return ['b64' => base64_encode($v)];
        }
        if (is_int($v) || is_float($v)) {
            return (string)$v;
        }
        return $v;
    }

    private static function decVal(mixed $v): mixed
    {
        if (is_array($v) && isset($v['b64'])) {
            return base64_decode((string)$v['b64'], true);
        }
        return $v;
    }
}
