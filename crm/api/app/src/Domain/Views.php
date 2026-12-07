<?php
declare(strict_types=1);

namespace KD\Domain;

use DateTimeImmutable;
use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\CryptoError;
use KD\Core\Db;
use KD\Core\Json;

/**
 * JSON shapes of CONTRACT.md §5 (LeadRow, LeadDetail, Person, Activity, Flag,
 * NextStep, UserRef, Actor, ClaudeInfo). Lists never carry a DOB, only the age.
 * When Stop covers calls the phone is masked and phone_e164 is left out.
 */
final class Views
{
    /** Shown instead of a stored value that no longer decrypts (V17): the rest of the screen still works. */
    public const UNREADABLE = '(unreadable)';

    /**
     * Decrypt one stored value for a screen. A value that won't decrypt (wrong key, damaged row) shows as
     * "(unreadable)" and raises one owner flag per lead and field, instead of a 500 for the whole page.
     */
    public static function open(?string $blob, string $what, ?int $leadId, ?string $fallback = self::UNREADABLE, bool $flag = true): ?string
    {
        if ($blob === null) {
            return null;
        }
        return self::safely(static fn() => Crypto::decrypt($blob), $what, $leadId, $fallback, $flag);
    }

    /** @param callable():?string $read */
    public static function safely(callable $read, string $what, ?int $leadId, ?string $fallback = self::UNREADABLE, bool $flag = true): ?string
    {
        try {
            return $read();
        } catch (CryptoError) {
            \KD\Core\Log::write('error', 'unreadable_value', ['field' => $what, 'lead_id' => $leadId]);
            if ($flag) {
                try {
                    Flags::raise('unreadable', [
                        'lead_id' => $leadId, 'assignee' => 'owner',
                        'dedupe_key' => mb_substr(($leadId === null ? 'none' : 'lead:' . $leadId) . ':' . $what, 0, 64),
                        'text' => "A saved $what can't be read. The keys in config/secret.php may not match this database, or the row was changed outside Lead Desk. Tell Claude.",
                    ]);
                } catch (\Throwable) {
                    // Best effort (e.g. before migration 0012 adds the flag kind): the screen still answers.
                }
            }
            return $fallback;
        }
    }

    /** What Dentally said when the push failed (encrypted since 0012; older rows from the plain column). */
    public static function dentallyError(array $p): ?string
    {
        if (($p['dentally_error_enc'] ?? null) !== null) {
            // Bound to this person (Crypto::BOUND); needs the row's public_id.
            return self::safely(static fn() => Crypto::openRow('person', 'dentally_error_enc', $p), 'Dentally error', isset($p['lead_id']) ? (int)$p['lead_id'] : null);
        }
        return $p['dentally_error'] ?? null;
    }

    public const STAGE_LABEL = ['new' => 'New', 'awaiting' => 'Waiting for reply', 'tocall' => 'To call', 'callback' => 'Call back',
        'complete' => 'On the list', 'booked' => 'Booked in', 'lost' => 'Not going ahead'];
    public const LOST_LABEL = ['has_dentist' => 'Already has a dentist', 'moved_away' => 'Moved away', 'too_far' => 'Too far',
        'by_mistake' => 'Signed up by mistake', 'doesnt_want_to_wait' => "Doesn't want to wait", 'other' => 'Other',
        'couldnt_reach' => "Couldn't reach", 'duplicate' => 'Duplicate'];
    public const OUTCOME_WORD = ['no_answer' => 'no answer', 'voicemail' => 'left voicemail', 'callback' => 'call-back booked',
        'got_details' => 'got details', 'wrong_number' => 'wrong number', 'not_interested' => 'not interested',
        'prefers_messages' => 'prefers messages', 'skip' => 'skipped', 'ask_hamza' => 'asked Hamza', 'stop' => 'they said stop',
        'question' => 'just a question'];
    public const SKIP_LABEL = ['not_now' => 'Not now', 'line_busy' => 'Line busy', 'needs_hamza' => 'Needs Hamza',
        'language_hearing' => 'Language or hearing: someone else', 'other' => 'Other'];

    /** @var array<int,array<string,mixed>> */
    private static array $users = [];

    public static function reset(): void
    {
        self::$users = [];
    }

    /** @return array{id:string,name:string,initials:string}|null */
    public static function userRef(?array $u): ?array
    {
        if ($u === null || !isset($u['public_id'])) {
            return null;
        }
        return ['id' => $u['public_id'], 'name' => $u['name'], 'initials' => mb_strtoupper(mb_substr((string)$u['name'], 0, 1))];
    }

    public static function user(?int $id): ?array
    {
        if ($id === null) {
            return null;
        }
        if (!array_key_exists($id, self::$users)) {
            self::$users[$id] = Db::one('SELECT id, public_id, name, role FROM `user` WHERE id = :id', ['id' => $id]);
        }
        return self::$users[$id];
    }

    public static function userRefById(mixed $id): ?array
    {
        return $id === null ? null : self::userRef(self::user((int)$id));
    }

    /** Actor from a *_by tag ("12", "claude", "system", "patient"). */
    public static function actorFromTag(?string $tag): array
    {
        if ($tag !== null && ctype_digit($tag)) {
            $u = self::user((int)$tag);
            return ['type' => 'user', 'name' => $u['name'] ?? 'Someone', 'user_id' => $u['public_id'] ?? null];
        }
        return match ($tag) {
            'claude' => ['type' => 'claude', 'name' => 'Claude', 'user_id' => null],
            'patient' => ['type' => 'patient', 'name' => 'Patient (link)', 'user_id' => null],
            default => ['type' => 'system', 'name' => 'System', 'user_id' => null],
        };
    }

    /**
     * @param list<array<string,mixed>> $leads lead rows
     * @return list<array<string,mixed>>
     */
    public static function leadRows(array $leads, ?int $viewerId, ?array $personsByLead = null): array
    {
        if ($leads === []) {
            return [];
        }
        $ids = array_map(static fn($l) => (int)$l['id'], $leads);
        $personsByLead ??= Household::persons($ids);
        $queued = Outbox::nextQueued($ids);
        $now = Clock::now();
        $out = [];
        foreach ($leads as $l) {
            $out[] = self::leadRow($l, $personsByLead[(int)$l['id']] ?? [], $viewerId, $queued[(int)$l['id']] ?? null, $now);
        }
        return $out;
    }

    /** @param list<array<string,mixed>> $persons */
    public static function leadRow(array $l, array $persons, ?int $viewerId, ?array $queued, DateTimeImmutable $now): array
    {
        $phone = self::safely(static fn() => Leads::phone($l), 'phone', (int)$l['id'], null);
        $stop = Leads::stopFlags($l);
        $main = null;
        foreach ($persons as $p) {
            if ($p['role'] === 'main') {
                $main = $p;
                break;
            }
        }
        $size = Household::size($l, $persons);
        $lock = null;
        $exp = Clock::fromDb($l['lock_expires_at']);
        if ($l['lock_user_id'] !== null && $exp !== null && $exp > $now) {
            $lock = ['user' => self::userRefById($l['lock_user_id']), 'since' => Clock::iso($l['lock_since']), 'mine' => $viewerId !== null && (int)$l['lock_user_id'] === $viewerId];
        }
        $row = [
            'id' => $l['public_id'],
            'name' => $l['name'],
            'first_name' => $l['first_name'],
            'initials' => Household::initials($l['name']),
            'age' => $main === null ? null : Household::age($main['dob'], $now),
            'household_size' => $size,
            'family_badge' => max(0, $size - 1),
            'phone' => $stop['call'] ? Phone::masked($phone) : Phone::display($phone),
            'phone_type' => $l['phone_type'],
            'phone_status' => $l['phone_status'],
            'postcode' => $l['postcode'],
            'stage' => $l['stage'],
            'stage_days' => intdiv(max(0, $now->getTimestamp() - Clock::fromDb($l['stage_entered_at'])->getTimestamp()), 86400),
            'needs' => Household::needs($l, $persons),
            'dentally' => array_map(static fn($p) => $p['dentally_status'], $persons),
            'next_step' => self::nextStep($l, $now),
            'owner' => self::userRefById($l['owner_user_id']),
            'lock' => $lock,
            'stop' => ['all' => $stop['all'], 'call' => (int)$l['stop_call'] === 1, 'whatsapp' => (int)$l['stop_whatsapp'] === 1, 'email' => (int)$l['stop_email'] === 1],
            'source' => $l['source'],
            'ad_name' => $l['ad_name'],
            'signed_up_at' => Clock::iso($l['signed_up_at']),
            'claude_will' => self::claudeWill($l, $queued, $persons),
            'tries' => [
                'today' => Leads::attemptsToday($l, $now),
                'since_reached' => (int)$l['attempts_since_reached'],
                'bands_tried' => $l['bands_tried'] === '' ? [] : explode(',', (string)$l['bands_tried']),
            ],
            'is_practice' => (int)$l['is_practice'] === 1,
            'best_time' => self::bestTime($l, $now),
            // 0026 (V1.2 B9): on hold, don't call (the reason is on the person page only).
            'hold' => Hold::on($l),
            'version' => (int)$l['version'],
        ];
        if (!$stop['call'] && $phone !== null) {
            $row['phone_e164'] = $phone; // omitted when Stop covers calls
        }
        return $row;
    }

    public static function nextStep(array $l, ?DateTimeImmutable $now = null): ?array
    {
        $now ??= Clock::now();
        if ($l['next_step_type'] === 'none' || $l['next_step_type'] === null) {
            return null;
        }
        $at = Clock::fromDb($l['next_step_at']);
        $type = (string)$l['next_step_type'];
        $status = $at === null ? 'later' : ($type === 'callback' ? Callbacks::status($at, $now) : ($at <= $now ? 'due' : 'later'));
        $when = $at === null ? '' : ($l['next_step_band'] !== null ? Hours::dayLabel($at, $now) . ' ' . Hours::BAND_WORD[$l['next_step_band']] : Hours::dayTime($at, $now));
        $label = match ($type) {
            'callback' => 'Call-back ' . $when,
            'ring' => $at !== null && $at <= $now ? 'Ring now' : 'Ring ' . $when,
            'whatsapp' => 'WhatsApp ' . $when,
            'email' => 'Email ' . $when,
            'check_reply' => 'Check for a reply ' . $when,
            default => ucfirst($type),
        };
        return [
            'type' => $type,
            'at' => Clock::iso($l['next_step_at']),
            'band' => $l['next_step_band'],
            'note' => FreeText::get($l, 'next_step_note'),
            'said' => FreeText::get($l, 'callback_said'),
            'assigned_to' => self::userRefById($l['next_step_user_id']),
            'booked_by' => self::userRefById($l['callback_booked_by']),
            'status' => $status,
            'label' => trim($label),
        ];
    }

    /** "Claude will email Morag at about 15:05" for the first queued item. */
    public static function claudeWill(array $l, ?array $q, array $persons): ?array
    {
        if ($q === null) {
            return null;
        }
        $nb = Clock::fromDb($q['not_before']);
        $at = Outbox::expectedRunAt($nb ?? Clock::now());
        $about = $at === null ? '' : ' at about ' . Hours::hm($at);
        $first = (string)$l['first_name'];
        // A text waits for the text window (Sunday from 11:00, M41; never in the last 15 minutes): say when it opens,
        // with the day when it is not today (a Saturday night text goes on Sunday at 11:00, not "after 08:00").
        $now = Clock::now();
        $wait = null;
        if (in_array($q['action'], ['send_text', 'staff_text'], true)) {
            $notNow = CallingWindow::nextTextAt($now, Outbox::LEASE_MINUTES);
            if ($notNow === null) {
                $wait = $nb !== null && $nb > $now ? CallingWindow::nextTextAt($nb, Outbox::LEASE_MINUTES) : null;
            } else {
                $base = $nb !== null && $nb > $notNow ? $nb : $notNow;
                $wait = CallingWindow::nextTextAt($base, Outbox::LEASE_MINUTES) ?? $base;
            }
        }
        $textWhen = $wait === null ? $about : ' after ' . CallingWindow::whenWords($wait, $now);
        $text = match ($q['action']) {
            'send_email' => "Claude will email $first$about",
            'send_text' => "Claude will send the one text$textWhen",
            'staff_text' => "Claude will send the text through Dentally$textWhen",
            'push_dentally' => 'Claude will put ' . self::personName($q['person_id'], $persons, $first) . " into Dentally$about",
            'dentally_note' => "Claude will add a note in Dentally$about",
            default => "Claude has something queued$about",
        };
        if ($q['action'] === 'send_email' && $q['template_key'] !== null) {
            $name = Db::val('SELECT name FROM template WHERE template_key = :k', ['k' => $q['template_key']]);
            if ($name !== null) {
                $text .= ' ("' . $name . '")';
            }
        }
        return ['text' => $text, 'at' => Clock::isoOf($at)];
    }

    private static function personName(mixed $personId, array $persons, string $fallback): string
    {
        foreach ($persons as $p) {
            if ($personId !== null && (int)$p['id'] === (int)$personId && $p['first_name']) {
                return (string)$p['first_name'];
            }
        }
        return $fallback;
    }

    /** Person (§5.7). */
    public static function person(array $p, array $lead, ?DateTimeImmutable $now = null): array
    {
        $now ??= Clock::now();
        $age = Household::age($p['dob'], $now);
        $address = $p['address_line1_enc'] === null ? null : self::safely(static fn() => Crypto::openRow('person', 'address_line1_enc', $p), 'address', (int)$lead['id']);
        $expected = null;
        if ($p['dentally_status'] === 'pending') {
            $expected = Clock::isoOf(Outbox::expectedRunAt($now));
        }
        return [
            'id' => $p['public_id'],
            'role' => $p['role'],
            'first_name' => $p['first_name'],
            'last_name' => $p['last_name'],
            'age' => $age,
            'is_child' => $age !== null && $age < 16,
            'birth_year' => $p['birth_year'] === null ? null : (int)$p['birth_year'],
            'dob_masked' => $p['dob'] === null ? null : '••/••/' . substr((string)$p['dob'], 0, 4),
            'has_dob' => $p['dob'] !== null,
            'dob_unreadable' => !empty($p['dob_unreadable']),
            'address_masked' => $address === null ? null : self::maskAddress($address),
            'has_address' => $address !== null,
            'postcode' => $p['postcode'] ?? $lead['postcode'],
            'needs' => Household::personNeeds($lead, $p),
            // 0020: relationship to the main person and the family member's own phone (null = same as the main person or none).
            'relationship' => $p['relationship'] ?? null,
            'phone_same' => ($p['phone_same'] ?? null) === null ? null : (int)$p['phone_same'] === 1,
            'phone' => Phone::display(($p['phone_enc'] ?? null) === null ? null : self::safely(static fn() => Crypto::openRow('person', 'phone_enc', $p), 'phone', (int)$lead['id'], null)),
            'dentally' => [
                'status' => $p['dentally_status'],
                'patient_id' => $p['dentally_patient_id'],
                'error' => self::dentallyError($p),
                'synced_at' => Clock::iso($p['dentally_synced_at']),
                'expected_at' => $expected,
                // V1.2 E7: the patient's page in Dentally (opened in a new tab), when we have their Dentally ID.
                'url' => PatientFile::dentallyUrl($p['dentally_patient_id']),
            ],
            'details_source' => $p['details_source'],
            'confirmed_read_back' => (int)$p['confirmed_read_back'] === 1,
            'details_taken' => $p['details_taken_at'] === null ? null : ['by' => self::userRefById($p['details_taken_by']), 'at' => Clock::iso($p['details_taken_at'])],
            'version' => (int)$p['version'],
        ];
    }

    /** "14 Example Road" → "•• Example Road"; "Rose Cottage" → "•• Cottage". */
    public static function maskAddress(string $a): string
    {
        $parts = preg_split('/\s+/', trim($a)) ?: [];
        if (count($parts) <= 1) {
            return '••';
        }
        $parts[0] = '••';
        return implode(' ', $parts);
    }

    /** Activity (§5.8). */
    public static function activity(array $a, ?int $viewerId, ?DateTimeImmutable $now = null): array
    {
        $now ??= Clock::now();
        $meta = Json::decode($a['meta_json']) ?? [];
        $actor = match ($a['actor_type']) {
            'user' => ['type' => 'user', 'name' => self::user($a['actor_user_id'] === null ? null : (int)$a['actor_user_id'])['name'] ?? 'Someone', 'user_id' => self::user($a['actor_user_id'] === null ? null : (int)$a['actor_user_id'])['public_id'] ?? null],
            'claude' => ['type' => 'claude', 'name' => 'Claude', 'user_id' => null],
            'patient' => ['type' => 'patient', 'name' => 'Patient (link)', 'user_id' => null],
            default => ['type' => 'system', 'name' => 'System', 'user_id' => null],
        };
        $undoUntil = null;
        if ($a['undo_enc'] !== null && $a['undone_at'] === null && $viewerId !== null && (int)$a['actor_user_id'] === $viewerId) {
            $until = Clock::fromDb($a['at'])->modify('+' . Undo::WINDOW_SECONDS . ' seconds');
            if ($until > $now) {
                $undoUntil = Clock::isoOf($until);
            }
        }
        unset($meta['internal']);
        return [
            'id' => $a['public_id'],
            'at' => Clock::iso($a['at']),
            'actor' => $actor,
            'kind' => $a['kind'],
            'outcome' => $a['outcome'],
            'band' => $a['band'],
            'template_key' => $a['template_key'],
            'number_used' => $a['number_used'],
            'text' => self::open($a['text_enc'], 'history note', $a['lead_id'] === null ? null : (int)$a['lead_id']),
            'label' => self::activityLabel($a, $meta),
            'claude' => $a['actor_type'] === 'claude',
            'undone' => $a['undone_at'] !== null,
            'undo_until' => $undoUntil,
            'meta' => (object)$meta,
        ];
    }

    public static function activityLabel(array $a, array $meta): string
    {
        if (isset($meta['label']) && is_string($meta['label'])) {
            return $meta['label'];
        }
        $out = self::OUTCOME_WORD[$a['outcome'] ?? ''] ?? ($a['outcome'] ?? '');
        $band = $a['band'] !== null ? ' (' . Hours::BAND_SHORT[$a['band']] . ')' : '';
        $tpl = $a['template_key'] === null ? '' : (string)(Db::val('SELECT name FROM template WHERE template_key = :k', ['k' => $a['template_key']]) ?? $a['template_key']);
        // A timed call (V1.2 A10, meta.seconds): under a minute reads "45 s", else whole minutes rounded.
        $mins = isset($meta['seconds']) && (int)$meta['seconds'] < 60 ? ' · ' . (int)$meta['seconds'] . ' s'
            : (isset($meta['seconds']) ? ' · ' . (int)round((int)$meta['seconds'] / 60) . ' min'
            : (isset($meta['minutes']) ? ' · ' . (int)$meta['minutes'] . ' min' : ''));
        return match ($a['kind']) {
            'call_out' => ($a['outcome'] === 'skip' ? 'Skipped' . (isset($meta['reason']) ? ' · ' . (self::SKIP_LABEL[$meta['reason']] ?? $meta['reason']) : '')
                : ($a['outcome'] === 'ask_hamza' ? 'Asked Hamza' : 'Call · ' . $out . $band . $mins)),
            'call_in' => 'They rang us · ' . $out,
            'whatsapp' => 'WhatsApp sent' . ($tpl !== '' ? ' · "' . $tpl . '"' : ''),
            'email' => 'Email sent' . ($tpl !== '' ? ' · "' . $tpl . '"' : ''),
            'text' => 'Text sent (the opener)',
            'note' => 'Note',
            'details' => 'Details taken · ' . (int)($meta['people'] ?? 1) . ' ' . ((int)($meta['people'] ?? 1) === 1 ? 'person' : 'people'),
            'stage' => 'Moved to ' . (self::STAGE_LABEL[$meta['to'] ?? ''] ?? 'a new stage'),
            'next_step' => 'Next step: ' . (string)($meta['next'] ?? 'changed'),
            'stop' => ($meta['undo'] ?? false) ? 'Stop undone' : 'They said stop · ' . implode(', ', (array)($meta['channels'] ?? ['all'])),
            'reply' => 'Reply by ' . (($meta['channel'] ?? 'email') === 'sms' ? 'text' : 'email'),
            'question' => 'They asked: ' . (string)($meta['chip'] ?? 'a question'),
            'claude' => 'Claude',
            default => 'System',
        };
    }

    /** Flag (§5.9). */
    public static function flag(array $f): array
    {
        $lead = null;
        if ($f['lead_id'] !== null) {
            $l = Names::leadOrNull(Db::one('SELECT ' . Names::leadCols() . ' FROM `lead` WHERE id = :id', ['id' => (int)$f['lead_id']]));
            if ($l !== null) {
                $lead = ['id' => $l['public_id'], 'name' => $l['name'], 'initials' => Household::initials($l['name'])];
            }
        }
        $person = $f['person_id'] === null ? null : Db::val('SELECT public_id FROM person WHERE id = :id', ['id' => (int)$f['person_id']]);
        return [
            'id' => $f['public_id'],
            'kind' => $f['kind'],
            'lead' => $lead,
            'person_id' => $person,
            'created_at' => Clock::iso($f['created_at']),
            'created_by' => self::actorFromTag($f['created_by']),
            'text' => self::open($f['text_enc'], 'flag text', $f['lead_id'] === null ? null : (int)$f['lead_id'], self::UNREADABLE, $f['kind'] !== 'unreadable'),
            'suggested' => Json::decode($f['suggested_action_json']),
            'assignee' => $f['assignee'],
            'actions' => FlagActions::forKind((string)$f['kind'], Json::decode($f['suggested_action_json'])),
            'resolved_at' => Clock::iso($f['resolved_at']),
            'version' => (int)$f['version'],
        ];
    }

    /** ClaudeInfo (§5.11). */
    public static function claudeInfo(array $l, array $persons): array
    {
        $now = Clock::now();
        $textSent = Clock::fromDb($l['text_sent_at']);
        $textItem = Db::one("SELECT status, not_before, cancel_reason FROM outbox WHERE lead_id = :l AND action = 'send_text'", ['l' => (int)$l['id']]);
        $na = (int)$l['stop_all'] === 1 || $l['phone_type'] !== 'mobile';
        $byForm = $textItem !== null && $textItem['status'] === 'cancelled' && $textItem['cancel_reason'] === 'opener_sent_by_sheet';
        $state = match (true) {
            $textSent !== null => 'used',
            $byForm => 'used', // the sign-up form's own opener text (no rule ever queues an opener)
            (int)$l['text_skip'] === 1 => 'skipped',
            $textItem !== null && in_array($textItem['status'], ['queued', 'claimed'], true) && Clock::fromDb($l['text_hold_until']) !== null && Clock::fromDb($l['text_hold_until']) > $now => 'held',
            $textItem !== null && in_array($textItem['status'], ['queued', 'claimed'], true) => 'queued',
            $na => 'not_applicable',
            $textItem !== null && $textItem['status'] === 'cancelled' => 'skipped',
            default => 'not_applicable',
        };
        $label = match ($state) {
            'used' => $textSent === null ? 'Text: sent by the sign-up form' : 'Text: used ' . Hours::dayTime($textSent, $now),
            'skipped' => 'Text: not needed',
            'held' => 'Text: held until ' . Hours::hm(Clock::fromDb($l['text_hold_until'])),
            'queued' => 'Text: Claude will send it',
            default => (int)$l['stop_all'] === 1 ? 'Text: never (Stop)' : 'Text: not for this number',
        };
        $will = [];
        foreach (Db::all("SELECT action, template_key, not_before, person_id FROM outbox WHERE lead_id = :l AND status IN ('queued','claimed') ORDER BY not_before, id", ['l' => (int)$l['id']]) as $q) {
            $cw = self::claudeWill($l, $q, $persons);
            $will[] = ['action' => $q['action'], 'template_key' => $q['template_key'], 'at' => $cw['at'] ?? null, 'label' => $cw['text'] ?? ''];
        }
        return [
            'first_email_sent_at' => Clock::iso($l['first_email_sent_at']),
            'text_sent_at' => Clock::iso($l['text_sent_at']),
            'text_skip' => (int)$l['text_skip'] === 1,
            'text_hold_until' => Clock::iso($l['text_hold_until']),
            'text_state' => $state,
            'text_label' => $label,
            'will' => $will,
        ];
    }

    /**
     * "Call-back 17:30" / "Call-back tomorrow 17:30" / "Call-back Tue 8 Dec, 17:30" for a booked call-back, else the band the next try is aimed at
     * ("Evening"), else null. Shown as the best-time chip on the Calls queue and card (redesign, Dec 2026).
     */
    public static function bestTime(array $l, DateTimeImmutable $now): ?string
    {
        $at = Clock::fromDb($l['next_step_at'] ?? null);
        if (($l['next_step_type'] ?? null) === 'callback' && $at !== null) {
            // V1.2 B6: never a bare weekday ("Call-back tomorrow 10:00", "Call-back Wed 2 Dec, 10:00").
            return 'Call-back ' . (Hours::date($at) === Hours::date($now) ? Hours::hm($at) : Hours::dayTimeInline($at, $now));
        }
        $band = $l['next_step_band'] ?? null;
        return $band !== null && isset(Hours::BAND_WORD[$band]) ? ucfirst(Hours::BAND_WORD[$band]) : null;
    }

    /**
     * LeadDetail (CONTRACT §9.4).
     * @return array<string,mixed>
     */
    public static function leadDetail(array $l, int $viewerId, ?string $before = null): array
    {
        $now = Clock::now();
        $persons = Household::personsOf((int)$l['id']);
        $row = self::leadRows([$l], $viewerId, [(int)$l['id'] => $persons])[0];
        $email = self::safely(static fn() => Leads::email($l), 'email', (int)$l['id'], null);
        $alt = self::safely(static fn() => Leads::altPhone($l), 'other phone', (int)$l['id'], null);
        $stopCall = Leads::stopOn($l, 'call');
        $allowed = Leads::allowed($l);
        $tags = Leads::tags((int)$l['id']);
        $tagLabels = array_column(Db::all('SELECT tag_key, label FROM tag'), 'label', 'tag_key');
        $dups = Rules::duplicateMatches($l);
        $stopDetail = null;
        if (Leads::anyStop($l)) {
            $ch = (int)$l['stop_all'] === 1 ? ['all'] : array_values(array_filter(['call', 'whatsapp', 'email'], static fn($c) => (int)$l['stop_' . $c] === 1));
            $stopDetail = ['channels' => $ch, 'reason' => FreeText::get($l, 'stop_reason'), 'how' => $l['stop_how'], 'by' => self::actorFromTag($l['stop_by']), 'at' => Clock::iso($l['stop_at'])];
        }
        $cool = Leads::cooloffUntil($l, $now);
        $last = Clock::fromDb($l['last_contact_at']);
        $altName = FreeText::get($l, 'alt_contact_name');
        PatientFile::reset();
        $owner = (self::user($viewerId)['role'] ?? null) === 'owner';
        [$bg, $bgOld] = PatientFile::splitBackground($l['background_notes_enc'] === null ? null : self::safely(static fn() => Crypto::openRow('lead', 'background_notes_enc', $l), 'background notes', (int)$l['id']), $l);
        $row += [
            'email' => $email,
            'email_status' => $l['email_status'],
            'whatsapp_ok' => (int)$l['whatsapp_ok'] === 1,
            'preferred_channel' => $l['preferred_channel'],
            'alt_contact' => $alt === null && $altName === null ? null : array_merge(
                ['name' => $altName, 'phone' => $alt === null ? null : ($stopCall ? Phone::masked($alt) : Phone::display($alt))],
                $stopCall || $alt === null ? [] : ['phone_e164' => $alt]
            ),
            'allowed' => $allowed,
            'form' => ['people' => $l['form_people'] === null ? null : (int)$l['form_people'], 'who_for' => $l['form_who_for'], 'registered_elsewhere' => $l['form_registered_elsewhere']],
            'family_closed' => (int)$l['family_closed'] === 1,
            // 0020: has anyone asked "anyone else at home?" (null before the migration runs).
            'family_asked' => array_key_exists('family_more_asked_at', $l) ? $l['family_more_asked_at'] !== null : null,
            'placeholders' => Household::placeholders($l, $persons),
            'household_complete' => Household::complete($l, $persons),
            'consent' => ['source' => $l['consent_source'], 'at' => Clock::iso($l['consent_at']), 'text_version' => $l['consent_text_version'], 'marketing_opt_in' => (int)$l['marketing_opt_in'] === 1],
            'attempts' => [
                'total' => (int)$l['attempts_total'],
                'today' => Leads::attemptsToday($l, $now),
                'since_reached' => (int)$l['attempts_since_reached'],
                'bands_tried' => $row['tries']['bands_tried'],
                'voicemail_left_at' => Clock::iso($l['voicemail_left_at']),
                'reached_at' => Clock::iso($l['reached_at']),
                'try_next' => $l['next_step_band'] !== null ? Hours::BAND_WORD[$l['next_step_band']] : null,
            ],
            'contact' => [
                'last_at' => Clock::iso($l['last_contact_at']),
                'last_channel' => $l['last_contact_channel'],
                'last_by' => $l['last_contact_by'] === null ? null : self::actorFromTag($l['last_contact_by']),
                'cooloff_until' => Clock::isoOf($cool),
            ],
            'claude' => self::claudeInfo($l, $persons),
            'stop_detail' => $stopDetail,
            'lost' => $l['stage'] === 'lost' ? ['reason' => $l['lost_reason'], 'note' => FreeText::get($l, 'lost_note'), 'at' => Clock::iso($l['lost_at'])] : null,
            'tags' => array_map(static fn($t) => ['key' => $t, 'label' => $tagLabels[$t] ?? $t], $tags),
            // V1.2 E1: lines of the earlier notes with other-practice / group / NHS wording never reach reception; the
            // owner gets them apart (background_notes_old) for the "Old tracker notes" toggle.
            'background_notes' => $bg,
            'background_notes_old' => $owner ? $bgOld : null,
            // 0022: staff-only line ("Also a patient at …"), shown on the Calls card only when set; never in texts or to Claude.
            'other_practice' => ($l['other_practice_enc'] ?? null) === null ? null : self::safely(static fn() => Crypto::openRow('lead', 'other_practice_enc', $l), 'other practice', (int)$l['id']),
            // 0025 (V1.2 F1, F3): what they've told us, one line per channel used, and the old tracker's checks.
            'told_us' => ToldUs::view($l),
            'tracker_checks' => ToldUs::checks($l),
            // 0026 (V1.2 B9): {reason, at, by} while on hold, else null.
            'hold_detail' => Hold::view($l),
            // V1.2 E2, E3, E5 (0027): open questions, what they typed on the form, a hint per empty family slot.
            'open_questions' => PatientFile::openQuestions($l, $owner),
            'form_answers' => PatientFile::answersView($l),
            'family_slots' => PatientFile::slots($l, $persons, Household::placeholders($l, $persons), $now),
            'duplicates' => array_map(static fn($d) => array_diff_key($d, ['lead_id' => 1]), $dups),
            'sign_up' => ['at' => Clock::iso($l['signed_up_at']), 'source' => $l['source'], 'ad_name' => $l['ad_name']],
            'texts' => Texts::panel($l, $viewerId, in_array('texts.override', \KD\Auth\Permissions::forRole((string)(self::user($viewerId)['role'] ?? '')), true)),
        ];

        // Banners (§4.6): Stop replaces every other; at most two otherwise.
        $banners = [];
        if ($stopDetail !== null && (int)$l['stop_all'] === 1) {
            $how = ['phone' => 'by phone', 'whatsapp' => 'by WhatsApp', 'email' => 'by email', 'sms' => 'by text', 'in_person' => 'in person', 'claude' => 'in a reply'][$l['stop_how']] ?? '';
            $banners[] = ['kind' => 'stop', 'text' => 'Stop · do not contact. Asked ' . $how . ' · ' . Hours::dayTime(Clock::fromDb($l['stop_at']), $now) . ' · ' . $stopDetail['by']['name']
                . '. Calls, WhatsApp and email are off. Claude won\'t message them. Only Hamza can undo this.', 'actions' => []];
        } else {
            if ($row['lock'] !== null && !$row['lock']['mine']) {
                $mins = intdiv(max(0, $now->getTimestamp() - (Clock::fromDb($l['lock_since']) ?? $now)->getTimestamp()), 60);
                $banners[] = ['kind' => 'lock', 'text' => $row['lock']['user']['name'] . ' is on a call with ' . $l['first_name'] . " ($mins min). Wait, or ask " . $row['lock']['user']['name'] . ' first.', 'actions' => [['key' => 'break_lock', 'label' => 'Break lock: owner']]];
            }
            if ($stopDetail !== null) {
                $banners[] = ['kind' => 'stop', 'text' => 'Stop is on for ' . implode(', ', $stopDetail['channels']) . '.', 'actions' => []];
            }
            if ($l['phone_status'] === 'wrong') {
                $banners[] = ['kind' => 'wrong_number', 'text' => 'Wrong number. Call and WhatsApp are off for ' . Phone::display(self::safely(static fn() => Leads::phone($l), 'phone', (int)$l['id'], null)) . '.', 'actions' => []];
            }
            if ($cool !== null && $last !== null) {
                $by = self::actorFromTag($l['last_contact_by'])['name'];
                $ch = ['call' => 'call', 'whatsapp' => 'WhatsApp', 'email' => 'email', 'text' => 'text', 'in_person' => 'in person'][$l['last_contact_channel']] ?? 'contact';
                $banners[] = ['kind' => 'cooloff', 'text' => 'Contacted ' . Hours::ago($last, $now) . " ($by, $ch). Give them until " . Hours::hm($cool) . '.', 'actions' => []];
            }
            if ($row['claude_will'] !== null) {
                $banners[] = ['kind' => 'claude_will', 'text' => $row['claude_will']['text'] . '.', 'actions' => []];
            }
            if ($dups !== []) {
                $d = $dups[0];
                $banners[] = ['kind' => 'duplicate', 'text' => 'Might be the same person as ' . Household::initials($d['name']) . ' (' . $d['source'] . '): ' . $d['why'] . '.', 'actions' => [['key' => 'compare', 'label' => 'Compare'], ['key' => 'ask_merge', 'label' => 'Ask Hamza to merge']]];
            }
            if (!CallingWindow::isOpen($now)) {
                $banners[] = ['kind' => 'quiet_hours', 'text' => 'Quiet hours until ' . CallingWindow::bounds()[0] . '. You can read and add notes.', 'actions' => []];
            }
            $banners = array_slice($banners, 0, 2);
        }
        $flags = array_map([self::class, 'flag'], Db::all('SELECT * FROM flag WHERE lead_id = :l AND resolved_at IS NULL ORDER BY created_at', ['l' => (int)$l['id']]));
        [$history, $next] = self::history((int)$l['id'], $viewerId, $before);
        return [
            'lead' => $row,
            'persons' => array_map(static fn($p) => self::person($p, $l, $now), $persons),
            'flags' => $flags,
            'banners' => $banners,
            'history' => $history,
            'history_next' => $next,
        ];
    }

    /** @return array{0:list<array>, 1:?string} */
    public static function history(int $leadId, ?int $viewerId, ?string $before = null, int $limit = 50): array
    {
        $p = ['l' => $leadId];
        $w = '';
        if ($before !== null && $before !== '') {
            $id = Db::val('SELECT id FROM activity WHERE public_id = :p', ['p' => $before]);
            if ($id !== null) {
                $w = ' AND id < :b';
                $p['b'] = (int)$id;
            }
        }
        $rows = Db::all("SELECT * FROM activity WHERE lead_id = :l$w ORDER BY at DESC, id DESC LIMIT " . ($limit + 1), $p);
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $now = Clock::now();
        // V1.2 E1: an imported note with other-practice / group / NHS wording is left out for everyone but the owner,
        // who gets it marked old_tracker (kept behind a toggle). The cursor still walks every row.
        PatientFile::reset();
        $owner = (self::user($viewerId)['role'] ?? null) === 'owner';
        $lead = null;
        $out = [];
        foreach ($rows as $a) {
            $v = self::activity($a, $viewerId, $now);
            $meta = Json::decode($a['meta_json']) ?? [];
            if (($meta['imported'] ?? false) === true) {
                $lead ??= Leads::byId($leadId);
                if (PatientFile::oldTracker($a, $meta, $v['text'], $lead)) {
                    if (!$owner) {
                        continue;
                    }
                    $v['old_tracker'] = true;
                }
            }
            $out[] = $v;
        }
        return [$out, $more ? (string)end($rows)['public_id'] : null];
    }
}
