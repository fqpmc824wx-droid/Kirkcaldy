<?php
declare(strict_types=1);

namespace KD\Domain;

use DateTimeImmutable;
use KD\Core\Actor;
use KD\Core\Audit;
use KD\Core\ChangeFeed;
use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Ulid;

/**
 * The `lead` row: loading, optimistic concurrency, audited + change-fed updates,
 * contact details, Stop, cool-off and which channels are allowed.
 *
 * Every write goes through update() (or create()), which bumps version, writes
 * the audit row and, unless the lead is the Practice Patient, the change feed row,
 * all inside the caller's transaction.
 */
final class Leads
{
    public const ACTIVE_STAGES = ['new', 'awaiting', 'tocall', 'callback'];

    /** Columns that never reach the change feed with their values (personal or internal). */
    private const FEED_NAME_ONLY = ['name', 'first_name', 'name_norm', 'postcode', 'postcode_key', 'alt_contact_name',
        'callback_said', 'next_step_note', 'stop_reason', 'lost_note', 'phone_enc', 'phone_hmac', 'email_enc', 'email_hmac',
        'alt_contact_phone_enc', 'alt_contact_phone_hmac', 'background_notes_enc',
        'alt_contact_name_enc', 'callback_said_enc', 'next_step_note_enc', 'stop_reason_enc', 'lost_note_enc',
        'name_enc', 'first_name_enc', 'name_hmac',
        // 0025: what they've told us and the old tracker's checks (the feed says they changed, never what they say)
        'told_us_enc', 'tracker_checks_enc',
        // 0026: why they are on hold (the feed says it changed, never what it says)
        'hold_reason_enc',
        // 0027: the form answers and family hints (V1.2 E3, E5)
        'form_answers_enc', 'family_hints_enc'];
    private const NOT_FED = ['lock_user_id', 'lock_session_id', 'lock_token', 'lock_expires_at', 'lock_since', 'version',
        'updated_at', 'updated_by', 'skip_until', 'skip_count', 'attempts_today_date',
        // 0022: the staff-only "also a patient at" line never reaches Claude, not even its name.
        'other_practice_enc'];
    private const BINARY = ['phone_enc', 'phone_hmac', 'email_enc', 'email_hmac', 'alt_contact_phone_enc', 'alt_contact_phone_hmac', 'background_notes_enc',
        'alt_contact_name_enc', 'callback_said_enc', 'next_step_note_enc', 'stop_reason_enc', 'lost_note_enc', 'other_practice_enc',
        'name_enc', 'first_name_enc', 'name_hmac', 'told_us_enc', 'tracker_checks_enc', 'hold_reason_enc', 'form_answers_enc', 'family_hints_enc'];

    /** @return array<string,mixed> */
    public static function find(string $publicId, bool $forUpdate = false): array
    {
        if (!preg_match('/^[0-9A-Z]{26}$/', $publicId)) {
            throw HttpError::notFound('No such person.');
        }
        $row = Db::one('SELECT * FROM `lead` WHERE public_id = :p' . ($forUpdate ? ' FOR UPDATE' : ''), ['p' => $publicId]);
        if ($row === null || $row['erased_at'] !== null) {
            throw HttpError::notFound('No such person.');
        }
        return Names::lead($row);
    }

    /** @return array<string,mixed>|null */
    public static function byId(int $id, bool $forUpdate = false): ?array
    {
        return Names::leadOrNull(Db::one('SELECT * FROM `lead` WHERE id = :id' . ($forUpdate ? ' FOR UPDATE' : ''), ['id' => $id]));
    }

    /** 409 version_conflict with the fresh LeadRow as `current`. */
    public static function checkVersion(array $lead, mixed $version, ?int $viewerId = null): void
    {
        if (!is_int($version)) {
            throw HttpError::validation(['version' => 'Send the version you loaded.']);
        }
        if ($version !== (int)$lead['version']) {
            $current = Views::leadRows([$lead], $viewerId)[0];
            throw HttpError::conflict($current, self::conflictText($lead));
        }
    }

    public static function conflictText(array $lead): string
    {
        $by = (string)($lead['updated_by'] ?? '');
        $who = match (true) {
            $by === 'claude' => 'Claude',
            ctype_digit($by) => (string)(Db::val('SELECT name FROM `user` WHERE id = :id', ['id' => (int)$by]) ?? 'Someone'),
            default => 'Someone',
        };
        return "$who just updated this. Reload.";
    }

    public static function isLive(array $lead): bool
    {
        return (int)$lead['is_practice'] === 0 && $lead['merged_into_id'] === null && $lead['erased_at'] === null;
    }

    /**
     * Update columns of one lead, audited and change-fed in the same transaction.
     *
     * @param array<string,mixed> $set column => value
     * @param array{reason?:?string, before?:array, after?:array, feed?:bool, op?:string, bump?:bool, audit?:bool} $o
     *   before/after: extra plain values for the audit (e.g. ['phone' => '+44…']); personal ones are split out
     *   The free-text notes (FreeText::LEAD: next_step_note, callback_said, …) are set and compared by their plain
     *   names and stored encrypted (B2). The name (name, and first_name / name_norm, worked out from it when not
     *   given) is set by its plain keys too and stored encrypted (Names, M40).
     * @return array<string,mixed> the fresh row
     */
    public static function update(array $lead, array $set, string $action, array $o = []): array
    {
        if (array_key_exists('name', $set)) {
            // first_name and name_norm always follow the name (a caller may still pass them, as before).
            $set['first_name'] = (string)($set['first_name'] ?? Leads::splitName((string)$set['name'])[0]);
            unset($set['name_norm']);
        }
        $changed = [];
        foreach ($set as $k => $v) {
            $cur = FreeText::isLeadField($k) ? FreeText::get($lead, $k) : ($lead[$k] ?? null);
            // A new encrypted value (Crypto::field) always counts as a change, as a fresh ciphertext always did.
            $same = !$v instanceof \KD\Core\FieldSeal
                && (($cur === null && $v === null) || ($cur !== null && $v !== null && (string)$cur === (string)(is_bool($v) ? (int)$v : $v)));
            if (!$same) {
                $changed[$k] = $v;
            }
        }
        $extraBefore = $o['before'] ?? [];
        $extraAfter = $o['after'] ?? [];
        if ($changed === [] && $extraAfter === []) {
            return $lead;
        }
        $bump = $o['bump'] ?? true;
        $write = [];
        $text = [];
        $names = false;
        foreach ($changed as $k => $v) {
            if (FreeText::isLeadField($k)) {
                $text[$k] = $v;
            } elseif (Names::isLeadField($k)) {
                $names = true;
            } else {
                $write[$k] = $v;
            }
        }
        $write += FreeText::columns($text);
        if ($names) {
            if (!isset($set['name']) && $lead['name'] === Views::UNREADABLE) {
                // The saved name won't decrypt: never encrypt the "(unreadable)" placeholder as the name.
                throw new \KD\Core\Http\HttpError(409, 'name_unreadable', "This sign-up's saved name can't be read. Enter the full name to replace it.");
            }
            $nm = (string)($set['name'] ?? $lead['name']);
            $write += Names::leadColumns($nm, (string)$lead['public_id'], (string)($set['first_name'] ?? Leads::splitName($nm)[0]));
            if (isset($changed['name'])) {
                $changed['name_norm'] = Text::nameNorm($nm); // the audit and the feed say the search copy changed too, as before
            }
        }
        $write = \KD\Core\Crypto::resolveSeals('lead', $write, (string)$lead['public_id']); // bound to this lead (R3)
        $write['updated_at'] = Clock::db();
        $write['updated_by'] = Actor::current()->tag();
        $parts = [];
        $params = ['id' => (int)$lead['id']];
        foreach ($write as $k => $v) {
            $parts[] = Db::ident($k) . ' = :s_' . $k;
            $params['s_' . $k] = is_bool($v) ? (int)$v : $v;
        }
        if ($bump) {
            $parts[] = 'version = version + 1';
        }
        Db::exec('UPDATE `lead` SET ' . implode(', ', $parts) . ' WHERE id = :id', $params);

        if ($o['audit'] ?? true) {
            $before = $extraBefore;
            $after = $extraAfter;
            foreach ($changed as $k => $v) {
                if (in_array($k, self::BINARY, true)) {
                    continue; // encrypted columns: callers pass plain values through before/after
                }
                $before[$k] = FreeText::isLeadField($k) ? FreeText::get($lead, $k) : ($lead[$k] ?? null);
                $after[$k] = $v;
            }
            Audit::record($action, 'lead', (string)$lead['public_id'], $before ?: null, $after ?: null, [
                'lead_id' => (int)$lead['id'],
                'reason' => $o['reason'] ?? null,
            ]);
        }
        if (($o['feed'] ?? true) && self::isLive($lead)) {
            $fields = [];
            foreach ($changed as $k => $v) {
                if (in_array($k, self::NOT_FED, true)) {
                    continue;
                }
                if (in_array($k, self::FEED_NAME_ONLY, true)) {
                    $fields['changed'][] = preg_replace('/_(enc|hmac|key|norm)$/', '', $k);
                } else {
                    $fields[$k] = $v;
                }
            }
            foreach (array_keys($extraAfter) as $k) {
                if (in_array($k, Audit::PERSONAL_FIELDS, true) && !in_array($k . '_enc', self::NOT_FED, true)) {
                    $fields['changed'][] = $k;
                }
            }
            if (isset($fields['changed'])) {
                $fields['changed'] = array_values(array_unique($fields['changed']));
            }
            if ($fields !== []) {
                ChangeFeed::record('lead', (string)$lead['public_id'], $o['op'] ?? $action, $fields);
            }
        }
        return self::byId((int)$lead['id']) ?? $lead;
    }

    /**
     * Insert a lead and its main person (in the caller's transaction).
     * Free-text notes in $row (FreeText::LEAD, by their plain names) are stored encrypted, and so are the names
     * (`name` in $row, $mainFirst/$mainLast; Names, M40). $phoneE164/$altE164 are
     * kept for the callers; nothing is indexed from them any more (the phone_gram index went in 0013, B3).
     * @param array<string,mixed> $row lead columns (public_id/created_* filled in)
     * @return array<string,mixed> the lead row
     */
    public static function create(array $row, ?string $mainFirst, ?string $mainLast, ?string $phoneE164, ?string $altE164 = null): array
    {
        $now = Clock::db();
        $row += [
            'public_id' => Ulid::new(),
            'created_at' => $now,
            'updated_at' => $now,
            'created_by' => Actor::current()->tag(),
            'updated_by' => Actor::current()->tag(),
            'stage_entered_at' => $now,
        ];
        $id = Db::insert('lead', FreeText::row('lead', Names::leadRow($row)));
        $personPub = Ulid::new();
        Db::insert('person', Names::personColumns($mainFirst, $mainLast, $personPub) + [
            'public_id' => $personPub,
            'lead_id' => $id,
            'role' => 'main',
            'sort_order' => 0,
            'postcode' => $row['postcode'] ?? null,
            'postcode_key' => $row['postcode_key'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
            'updated_by' => Actor::current()->tag(),
        ]);
        return self::byId($id);
    }

    /** "Morag Baird" → ["Morag", "Baird"] */
    public static function splitName(string $full): array
    {
        $parts = preg_split('/\s+/', trim($full)) ?: [];
        $first = array_shift($parts) ?? '';
        // first_name / last_name are VARCHAR(80): a 90-letter first word must not turn a sign-up into an error.
        return [mb_substr($first, 0, 80), $parts === [] ? null : mb_substr(implode(' ', $parts), 0, 80)];
    }

    public static function phone(array $lead): ?string
    {
        return $lead['phone_enc'] === null ? null : Crypto::openRow('lead', 'phone_enc', $lead);
    }

    public static function altPhone(array $lead): ?string
    {
        return $lead['alt_contact_phone_enc'] === null ? null : Crypto::openRow('lead', 'alt_contact_phone_enc', $lead);
    }

    public static function email(array $lead): ?string
    {
        return $lead['email_enc'] === null ? null : Crypto::openRow('lead', 'email_enc', $lead);
    }

    /** Stop for a channel: call | whatsapp | email | text (a text is silenced only by a full Stop, L1). */
    public static function stopOn(array $lead, string $channel): bool
    {
        if ((int)$lead['stop_all'] === 1) {
            return true;
        }
        // "Delete my details" (Q_DELETE) waiting for Hamza: no messages of any kind until he has dealt with it.
        if ($channel !== 'call' && self::deleteAsked($lead)) {
            return true;
        }
        return match ($channel) {
            'call' => (int)$lead['stop_call'] === 1,
            'whatsapp' => (int)$lead['stop_whatsapp'] === 1,
            'email' => (int)$lead['stop_email'] === 1,
            default => false,
        };
    }

    public const DELETE_ASKED = 'They asked us to delete their details. No messages until Hamza has dealt with it.';

    /** True while a "Delete my details" request (an open Ask Hamza flag tagged erase:) waits for the owner. */
    public static function deleteAsked(array $lead): bool
    {
        if (!isset($lead['public_id'])) {
            return false;
        }
        return Db::val(
            "SELECT 1 FROM flag WHERE kind = 'ask_hamza' AND dedupe_key = :d AND resolved_at IS NULL LIMIT 1",
            ['d' => 'erase:' . $lead['public_id']]
        ) !== null;
    }

    public static function anyStop(array $lead): bool
    {
        return (int)$lead['stop_all'] + (int)$lead['stop_call'] + (int)$lead['stop_whatsapp'] + (int)$lead['stop_email'] > 0;
    }

    /** @return array{all:bool, call:bool, whatsapp:bool, email:bool} */
    public static function stopFlags(array $lead): array
    {
        return [
            'all' => (int)$lead['stop_all'] === 1,
            'call' => (int)$lead['stop_call'] === 1 || (int)$lead['stop_all'] === 1,
            'whatsapp' => (int)$lead['stop_whatsapp'] === 1 || (int)$lead['stop_all'] === 1,
            'email' => (int)$lead['stop_email'] === 1 || (int)$lead['stop_all'] === 1,
        ];
    }

    /** When the 3-hour cool-off ends (D9), or null if there is none now. */
    public static function cooloffUntil(array $lead, ?DateTimeImmutable $now = null): ?DateTimeImmutable
    {
        $now ??= Clock::now();
        $last = Clock::fromDb($lead['last_contact_at']);
        if ($last === null) {
            return null;
        }
        $h = max(3, (int)Settings::get('cooloff_hours', 3));
        $until = $last->modify("+$h hours");
        return $until > $now ? $until : null;
    }

    /** Is the main number callable (not wrong, mobile or landline)? */
    public static function mainCallable(array $lead): bool
    {
        return $lead['phone_enc'] !== null && $lead['phone_status'] !== 'wrong'
            && in_array($lead['phone_type'], ['mobile', 'landline'], true);
    }

    public static function altCallable(array $lead): bool
    {
        return $lead['alt_contact_phone_enc'] !== null;
    }

    /**
     * Which contact buttons the person page draws, with the reason when one is off (§4.6).
     * @return array{call:bool, whatsapp:bool, email:bool, reasons:array<string,?string>}
     */
    public static function allowed(array $lead): array
    {
        $r = ['call' => null, 'whatsapp' => null, 'email' => null];
        // M16: the Practice Patient rings, WhatsApps and emails nobody, so the calling window never switches it off.
        $open = (int)$lead['is_practice'] === 1 || CallingWindow::isOpen();
        if ((int)$lead['stop_all'] === 1) {
            return ['call' => false, 'whatsapp' => false, 'email' => false, 'reasons' => ['call' => 'Stop is on', 'whatsapp' => 'Stop is on', 'email' => 'Stop is on']];
        }
        $call = true;
        if ((int)$lead['stop_call'] === 1) {
            $call = false;
            $r['call'] = 'Stop is on';
        } elseif (!self::mainCallable($lead) && !self::altCallable($lead)) {
            $call = false;
            $r['call'] = $lead['phone_status'] === 'wrong' ? 'Wrong number' : ($lead['phone_enc'] === null ? 'No phone number' : 'Not a working number');
        } elseif (!$open) {
            $call = false;
            $r['call'] = 'Calls open at ' . CallingWindow::bounds()[0];
        }
        $wa = true;
        $deleteAsked = self::deleteAsked($lead);
        if ($deleteAsked) {
            $wa = false;
            $r['whatsapp'] = 'Delete request with Hamza';
        } elseif ((int)$lead['stop_whatsapp'] === 1) {
            $wa = false;
            $r['whatsapp'] = 'Stop is on';
        } elseif ($lead['phone_status'] === 'wrong' && !self::altCallable($lead)) {
            $wa = false;
            $r['whatsapp'] = 'Wrong number';
        } elseif ($lead['phone_type'] === 'landline' && !self::altCallable($lead)) {
            $wa = false;
            $r['whatsapp'] = 'Landline: no WhatsApp';
        } elseif ($lead['phone_type'] !== 'mobile' && !self::altCallable($lead)) {
            $wa = false;
            $r['whatsapp'] = 'Not a mobile number';
        } elseif ((int)$lead['whatsapp_ok'] === 0) {
            $wa = false;
            $r['whatsapp'] = 'Not on WhatsApp';
        } elseif (!$open) {
            $wa = false;
            $r['whatsapp'] = 'Messages open at ' . CallingWindow::bounds()[0];
        }
        $email = true;
        if ($deleteAsked) {
            $email = false;
            $r['email'] = 'Delete request with Hamza';
        } elseif ((int)$lead['stop_email'] === 1) {
            $email = false;
            $r['email'] = 'Stop is on';
        } elseif ($lead['email_enc'] === null) {
            $email = false;
            $r['email'] = 'No email address';
        } elseif ($lead['email_status'] === 'bounced') {
            $email = false;
            $r['email'] = 'Email bounced';
        } elseif (!$open) {
            $email = false;
            $r['email'] = 'Messages open at ' . CallingWindow::bounds()[0];
        }
        return ['call' => $call, 'whatsapp' => $wa, 'email' => $email, 'reasons' => $r];
    }

    /**
     * Dials today (London) that have no outcome yet: still open, or left for "Finish these". They count
     * toward the 2-tries-a-day cap (L4) even before anyone logs what happened.
     */
    public static function dialsToday(array $lead, ?DateTimeImmutable $now = null): int
    {
        $now ??= Clock::now();
        return (int)Db::val(
            "SELECT COUNT(*) FROM dial WHERE lead_id = :l AND status IN ('open','no_outcome') AND started_at >= :f AND started_at < :t",
            ['l' => (int)$lead['id'], 'f' => Clock::db(Hours::startOfDay($now)), 't' => Clock::db(Hours::endOfDay($now))]
        );
    }

    /** attempts_today, reset when the London date has moved on. */
    public static function attemptsToday(array $lead, ?DateTimeImmutable $now = null): int
    {
        return $lead['attempts_today_date'] === Hours::date($now ?? Clock::now()) ? (int)$lead['attempts_today'] : 0;
    }

    /**
     * Columns for "a contact just happened" (the cool-off clock, §5.1.3).
     * @return array<string,mixed>
     */
    public static function contactSet(array $lead, string $channel, ?DateTimeImmutable $at = null, bool $human = true): array
    {
        $at ??= Clock::now();
        $set = [
            'last_contact_at' => Clock::db($at),
            'last_contact_channel' => $channel,
            'last_contact_by' => Actor::current()->tag(),
        ];
        if ($human && $lead['first_human_contact_at'] === null && Actor::current()->type === 'user') {
            $set['first_human_contact_at'] = Clock::db($at);
        }
        return $set;
    }

    /** The next-step columns cleared ("All cleared"). */
    public static function clearedNextStep(): array
    {
        return [
            'next_step_type' => 'none', 'next_step_at' => null, 'next_step_band' => null, 'next_step_note' => null,
            'next_step_user_id' => null, 'next_step_source' => null, 'callback_said' => null, 'callback_booked_by' => null,
        ];
    }

    /** The lock columns cleared. */
    public static function clearedLock(): array
    {
        return ['lock_user_id' => null, 'lock_session_id' => null, 'lock_token' => null, 'lock_expires_at' => null, 'lock_since' => null];
    }

    public static function lockedByOther(array $lead, int $userId, ?DateTimeImmutable $now = null): bool
    {
        $now ??= Clock::now();
        $exp = Clock::fromDb($lead['lock_expires_at']);
        return $lead['lock_user_id'] !== null && (int)$lead['lock_user_id'] !== $userId && $exp !== null && $exp > $now;
    }

    public static function lockHeldError(array $lead): HttpError
    {
        $u = Db::one('SELECT id, public_id, name FROM `user` WHERE id = :id', ['id' => (int)$lead['lock_user_id']]);
        $name = $u['name'] ?? 'Someone';
        return new HttpError(409, 'lock_held', "$name is on this call.", [
            'held_by' => Views::userRef($u),
            'since' => Clock::iso($lead['lock_since']),
        ]);
    }

    /** Tags on a lead. @return list<string> */
    public static function tags(int $leadId): array
    {
        return array_map('strval', array_column(Db::all('SELECT tag_key FROM lead_tag WHERE lead_id = :l ORDER BY tag_key', ['l' => $leadId]), 'tag_key'));
    }

    public static function addTag(array $lead, string $tag): bool
    {
        $n = Db::exec('INSERT IGNORE INTO lead_tag (lead_id, tag_key, created_at, created_by) VALUES (:l, :t, :at, :b)', [
            'l' => (int)$lead['id'], 't' => $tag, 'at' => Clock::db(), 'b' => Actor::current()->tag(),
        ]);
        if ($n > 0) {
            Audit::record('tag_add', 'lead', (string)$lead['public_id'], null, ['tag' => $tag], ['lead_id' => (int)$lead['id']]);
        }
        return $n > 0;
    }

    public static function removeTag(array $lead, string $tag): bool
    {
        $n = Db::exec('DELETE FROM lead_tag WHERE lead_id = :l AND tag_key = :t', ['l' => (int)$lead['id'], 't' => $tag]);
        if ($n > 0) {
            Audit::record('tag_remove', 'lead', (string)$lead['public_id'], ['tag' => $tag], null, ['lead_id' => (int)$lead['id']]);
        }
        return $n > 0;
    }
}
