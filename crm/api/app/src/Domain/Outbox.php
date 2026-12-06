<?php
declare(strict_types=1);

namespace KD\Domain;

use DateTimeImmutable;
use KD\Core\Audit;
use KD\Core\ChangeFeed;
use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Json;
use KD\Core\Log;
use KD\Core\Ulid;

/**
 * Everything Claude must do (§6.8). The tool decides, Claude delivers (§8.1).
 *
 *  - payload_json holds only non-personal values (mode, note codes). The personal,
 *    fully rendered payload is built at claim time and returned, never stored. A staff
 *    text's own words are the one exception: they are kept encrypted in body_enc.
 *  - Two kinds of text, both delivered by Claude through Dentally, never by this server:
 *    - send_text, the one opener per lead, ever: the generated column text_once_lead_id has a
 *      unique key, so a second opener can't even be queued; text_sent_at is write-once. Nothing
 *      queues one any more (14 Nov, "she already got the opener"): the sign-up form's own script
 *      sends the opener, so R1 only takes the slot (done or cancelled).
 *    - staff_text, written by staff on the person page (owner, 14 Nov ~10:05): max 160 plain
 *      characters, 3 per person unless the owner overrides, 08:00–21:00 only (KD\Domain\Texts).
 *  - claim() re-checks every house rule (Stop, window, Pause, the one-text rule, landline,
 *    text_skip, R3; for staff texts also wrong number, Not going ahead, Dentally id and the
 *    wording) and cancels or defers what may not go. Per person (the same mobile on another
 *    sign-up), not per lead.
 */
final class Outbox
{
    public const SEND = ['send_email', 'send_text', 'staff_text'];
    public const LEASE_MINUTES = 15;
    public const FROM = 'info@kirkcaldydental.co.uk';
    public const SENDER = 'KirkDental';

    /**
     * Queue an item. Returns the outbox id, or null if the rules say it must not be queued
     * (Practice Patient, Stop, a text already used or skipped).
     * @param array{template_key?:?string, person_id?:?int, not_before?:?DateTimeImmutable, key?:?string, payload?:?array, by?:?string} $o
     */
    public static function enqueue(array $lead, string $action, array $o = []): ?int
    {
        if ((int)$lead['is_practice'] === 1 || $lead['erased_at'] !== null) {
            return null; // the Practice Patient never reaches Claude
        }
        if ($action === 'send_text' || $action === 'staff_text') {
            // The opener (L3; owner, 14 Nov): the sign-up form's own script sends it, and R1 only takes the
            // one-text slot (Rules::takeTextSlot), so nothing queues one. Staff texts are queued only by
            // Texts::queue(), with their checks and their encrypted words.
            return null;
        }
        if ($action === 'send_email' && Leads::stopOn($lead, 'email')) {
            return null;
        }
        $tk = $o['template_key'] ?? null;
        $key = substr($action . ':' . $lead['public_id'] . ':' . ($tk ?? ($o['person_id'] ?? '')) . ':' . ($o['key'] ?? Ulid::new()), 0, 80);
        $pub = Ulid::new();
        try {
            $id = Db::insert('outbox', [
                'public_id' => $pub,
                'lead_id' => (int)$lead['id'],
                'person_id' => $o['person_id'] ?? null,
                'action' => $action,
                'template_key' => $tk,
                'payload_json' => isset($o['payload']) ? Json::encode($o['payload']) : null,
                'idempotency_key' => $key,
                'created_at' => Clock::db(),
                'created_by' => $o['by'] ?? \KD\Core\Actor::current()->tag(),
                'not_before' => Clock::db($o['not_before'] ?? null),
                'status' => 'queued',
            ]);
        } catch (\PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                return null; // one text per lead ever (L3), or this exact item already exists
            }
            throw $e;
        }
        Audit::record('outbox_queue', 'outbox', $pub, null, ['action' => $action, 'template_key' => $tk, 'not_before' => Clock::db($o['not_before'] ?? null)], ['lead_id' => (int)$lead['id']]);
        ChangeFeed::record('outbox', $pub, 'queued', ['action' => $action, 'template_key' => $tk, 'lead_id' => $lead['public_id']]);
        return $id;
    }

    /**
     * Cancel open items of a lead. $actions null = every send_*.
     * @param list<string>|null $actions
     * @param list<string>|null $templates
     * @return list<int> ids cancelled
     */
    public static function cancelOpen(array $lead, ?array $actions, string $reason, ?array $templates = null): array
    {
        $actions ??= self::SEND;
        $rows = Db::all(
            "SELECT * FROM outbox WHERE lead_id = :l AND status IN ('queued','claimed') ORDER BY id FOR UPDATE",
            ['l' => (int)$lead['id']]
        );
        $ids = [];
        foreach ($rows as $r) {
            if (!in_array($r['action'], $actions, true)) {
                continue;
            }
            if ($templates !== null && !in_array($r['template_key'], $templates, true)) {
                continue;
            }
            self::cancel($r, $reason);
            $ids[] = (int)$r['id'];
        }
        return $ids;
    }

    public static function cancel(array $item, string $reason): void
    {
        Db::update('outbox', ['status' => 'cancelled', 'cancel_reason' => $reason, 'lease_until' => null], 'id = :id', ['id' => (int)$item['id']]);
        Audit::record('outbox_cancel', 'outbox', (string)$item['public_id'], ['status' => $item['status']], ['status' => 'cancelled', 'cancel_reason' => $reason], ['lead_id' => $item['lead_id'] === null ? null : (int)$item['lead_id']]);
        ChangeFeed::record('outbox', (string)$item['public_id'], 'cancelled', ['action' => $item['action'], 'cancel_reason' => $reason]);
    }

    /** Re-open items an undo has reversed (only those still cancelled for that reason). @param list<int> $ids */
    public static function restore(array $ids, string $reason): void
    {
        foreach ($ids as $id) {
            $r = Db::one('SELECT * FROM outbox WHERE id = :id', ['id' => $id]);
            if ($r !== null && $r['status'] === 'cancelled' && $r['cancel_reason'] === $reason) {
                Db::update('outbox', ['status' => 'queued', 'cancel_reason' => null], 'id = :id', ['id' => $id]);
                Audit::record('outbox_restore', 'outbox', (string)$r['public_id'], ['status' => 'cancelled'], ['status' => 'queued'], ['lead_id' => (int)$r['lead_id']]);
                ChangeFeed::record('outbox', (string)$r['public_id'], 'queued', ['action' => $r['action'], 'template_key' => $r['template_key']]);
            }
        }
    }

    /**
     * POST /api/v1/outbox/claim. 15-minute lease, re-checks at claim time.
     * @param list<string> $actions
     * @return array{items:list<array>, cancelled:list<array>, deferred:int}
     */
    public static function claim(int $limit, array $actions): array
    {
        $now = Clock::now();
        $paused = (bool)Settings::get('claude_paused', false);
        $win = CallingWindow::windowStatus($now);
        $textOpen = CallingWindow::textOpen($now); // texts: also never before 11:00 on a Sunday
        $items = [];
        $cancelled = [];
        $deferred = 0;
        Db::tx(static function () use ($limit, $actions, $now, $paused, $win, $textOpen, &$items, &$cancelled, &$deferred): void {
            $textPeople = []; // people (by mobile) handed a staff text in this run: one at a time each
            $ph = [];
            $p = ['now' => Clock::db($now)];
            foreach (array_values($actions) as $i => $a) {
                $ph[] = ':a' . $i;
                $p['a' . $i] = $a;
            }
            $rows = Db::all(
                'SELECT * FROM outbox WHERE action IN (' . implode(',', $ph) . ")
                   AND ((status = 'queued' AND not_before <= :now) OR (status = 'claimed' AND lease_until < :now))
                 ORDER BY not_before, id LIMIT 500 FOR UPDATE",
                $p
            );
            foreach ($rows as $r) {
                if (count($items) >= $limit) {
                    break;
                }
                $lead = $r['lead_id'] === null ? null : Leads::byId((int)$r['lead_id'], true);
                $verdict = self::recheck($r, $lead, $now, $paused, $win['open'], $textOpen);
                if ($r['action'] === 'staff_text' && $lead !== null && $verdict['cancel'] === null && $verdict['defer'] === null) {
                    // Backstop for the per-person rules (M25), whatever queued the text (staff, the import):
                    // never past the cap without the owner's override, and one text at a time per mobile.
                    $pk = (string)($lead['phone_hmac'] ?? ('lead:' . $lead['id']));
                    if ($r['override_by'] === null && Texts::counts($lead)['sent'] >= Texts::cap()) {
                        $verdict = ['cancel' => 'over_cap', 'defer' => null];
                    } elseif (isset($textPeople[$pk]) || self::textInFlight($r, $lead, $now)) {
                        $verdict = ['cancel' => null, 'defer' => $now->modify('+15 minutes')];
                    } else {
                        $textPeople[$pk] = true;
                    }
                }
                if ($verdict['cancel'] !== null) {
                    if ($verdict['cancel'] === 'text_skip' && $lead !== null && (int)$lead['text_skip'] === 0) {
                        $lead = Leads::update($lead, ['text_skip' => 1], 'text_skip', ['reason' => 'R3: details complete before the text went', 'op' => 'text_skip']);
                        Rules::fired('R3', (int)$lead['id']);
                    }
                    self::cancel($r, $verdict['cancel']);
                    if ($r['action'] === 'staff_text') {
                        Texts::notSentActivity($r, $verdict['cancel']);
                    }
                    $cancelled[] = ['id' => $r['public_id'], 'action' => $r['action'], 'cancel_reason' => $verdict['cancel']];
                    continue;
                }
                if ($verdict['defer'] !== null) {
                    Db::update('outbox', ['status' => 'queued', 'not_before' => Clock::db($verdict['defer']), 'lease_until' => null], 'id = :id', ['id' => (int)$r['id']]);
                    $deferred++;
                    continue;
                }
                // Handed out before (a lease ran out, or a claim run deferred it after one did): Claude may
                // already have sent it, so it must check Dentally before sending again (§12.2.7).
                $prevClaim = $r['claimed_at'];
                $lease = $now->modify('+' . self::LEASE_MINUTES . ' minutes');
                Db::update('outbox', ['status' => 'claimed', 'claimed_at' => Clock::db($now), 'lease_until' => Clock::db($lease)], 'id = :id', ['id' => (int)$r['id']]);
                $r['status'] = 'claimed';
                $r['lease_until'] = Clock::db($lease);
                Audit::record('outbox_claim', 'outbox', (string)$r['public_id'], null, ['action' => $r['action'], 'lease_until' => $r['lease_until']] + ($prevClaim !== null ? ['previously_claimed_at' => $prevClaim] : []), ['lead_id' => $lead === null ? null : (int)$lead['id']]);
                $items[] = self::view($r, self::payload($r, $lead)) + ($prevClaim !== null ? ['previously_claimed_at' => Clock::iso($prevClaim)] : []);
            }
        });
        return ['items' => $items, 'cancelled' => $cancelled, 'deferred' => $deferred];
    }

    /** Another staff text to this person (this sign-up or one with the same mobile) is with Claude right now (a live lease). */
    private static function textInFlight(array $item, array $lead, DateTimeImmutable $now): bool
    {
        $p = ['now' => Clock::db($now), 'id' => (int)$item['id'], 'l' => (int)$lead['id']];
        $same = '';
        if ($lead['phone_hmac'] !== null) {
            $same = ' OR (l.phone_hmac = :ph AND l.is_practice = 0)';
            $p['ph'] = $lead['phone_hmac'];
        }
        return (int)Db::val(
            "SELECT COUNT(*) FROM outbox o JOIN `lead` l ON l.id = o.lead_id
              WHERE o.action = 'staff_text' AND o.status = 'claimed' AND o.lease_until >= :now AND o.id <> :id AND (o.lead_id = :l$same)",
            $p
        ) > 0;
    }

    /**
     * The claim-time re-check (§8.3, L1–L3, P1, R3).
     * @return array{cancel:?string, defer:?DateTimeImmutable}
     */
    public static function recheck(array $item, ?array $lead, DateTimeImmutable $now, bool $paused, bool $windowOpen, ?bool $textOpen = null): array
    {
        $out = ['cancel' => null, 'defer' => null];
        $a = $item['action'];
        $isText = in_array($a, ['send_text', 'staff_text'], true);
        if ($lead !== null && ((int)$lead['is_practice'] === 1 || $lead['erased_at'] !== null)) {
            return ['cancel' => 'not_needed', 'defer' => null];
        }
        if ($a === 'send_text') {
            if ((int)$lead['stop_all'] === 1) {
                return ['cancel' => 'stop_on', 'defer' => null];
            }
            if ($lead['text_sent_at'] !== null) {
                return ['cancel' => 'text_already_used', 'defer' => null];
            }
            if ($lead['phone_type'] !== 'mobile' || $lead['phone_status'] === 'wrong' || $lead['phone_enc'] === null) {
                return ['cancel' => 'landline', 'defer' => null];
            }
            if ((int)$lead['text_skip'] === 1) {
                return ['cancel' => 'text_skip', 'defer' => null];
            }
            if (Household::complete($lead, Household::personsOf((int)$lead['id']))) {
                return ['cancel' => 'text_skip', 'defer' => null]; // R3
            }
            if ((int)Db::val("SELECT COUNT(*) FROM person WHERE lead_id = :l AND erased_at IS NULL AND details_source IN ('call','whatsapp','email','staff_form')", ['l' => (int)$lead['id']]) > 0) {
                return ['cancel' => 'text_skip', 'defer' => null]; // details already taken by the team (§4.5)
            }
            if ($lead['stage'] === 'lost') {
                return ['cancel' => 'not_needed', 'defer' => null];
            }
            // One text per person, not per lead (L3): another sign-up with this mobile already had it, or is stopped.
            $other = Rules::sameContact($lead);
            if ($other['stopped_all']) {
                return ['cancel' => 'stop_on', 'defer' => null];
            }
            if ($other['text_used']) {
                return ['cancel' => 'text_already_used', 'defer' => null];
            }
        }
        if ($a === 'staff_text') {
            // The same checks as when it was queued (Texts::block), because things change while it waits:
            // Stop, a wrong number, Not going ahead. The words are checked again too (the blocked-names list can change).
            if ($lead === null) {
                return ['cancel' => 'not_needed', 'defer' => null];
            }
            $block = Texts::block($lead);
            if ($block !== null) {
                return ['cancel' => $block['code'], 'defer' => null];
            }
            $body = $item['body_enc'] === null ? '' : \KD\Core\Crypto::decrypt($item['body_enc']);
            if (HouseRules::smsProblems($body, Texts::wordingOf($body, $lead)) !== [] || Texts::mentionsOtherPractice($lead, $body)) {
                return ['cancel' => 'wording', 'defer' => null];
            }
        }
        if ($a === 'send_email') {
            if (Leads::stopOn($lead, 'email')) {
                return ['cancel' => 'stop_on', 'defer' => null];
            }
            if ($lead['email_enc'] === null || $lead['email_status'] === 'bounced') {
                return ['cancel' => 'not_needed', 'defer' => null];
            }
            if ($lead['stage'] === 'lost') {
                return ['cancel' => 'not_needed', 'defer' => null];
            }
            if (in_array($item['template_key'], ['E1', 'E4'], true) && Household::complete($lead, Household::personsOf((int)$lead['id']))) {
                return ['cancel' => 'not_needed', 'defer' => null];
            }
            // The same person on another sign-up: her Stop holds, and she gets one opener, not two.
            $other = Rules::sameContact($lead);
            if ($other['stopped_email']) {
                return ['cancel' => 'stop_on', 'defer' => null];
            }
            if ($item['template_key'] === 'C1' && ($other['email_used'] || $lead['first_email_sent_at'] !== null)) {
                return ['cancel' => 'not_needed', 'defer' => null];
            }
        }
        if (in_array($a, self::SEND, true)) {
            if ($paused) {
                return ['cancel' => null, 'defer' => $now->modify('+15 minutes')];
            }
            $windowed = $a === 'send_text' || $item['template_key'] !== 'C1';
            $open = $isText ? ($textOpen ?? CallingWindow::textOpen($now)) : $windowOpen;
            if ($windowed && !$open) {
                // A text on a Sunday morning waits for 11:00 (CallingWindow::textStatus), everything else for the window.
                $opens = ($isText ? CallingWindow::textStatus($now) : CallingWindow::windowStatus($now))['opens_at'];
                return ['cancel' => null, 'defer' => $opens === null ? $now->modify('+15 minutes') : Clock::parseIso($opens)];
            }
            if ($windowed && in_array($a, ['send_text', 'staff_text'], true)) {
                // L2: the lease must end before 21:00, so a text is never handed out in the last
                // 15 minutes; it waits for the next morning instead.
                $st = CallingWindow::textStatus($now);
                if ($st['open'] && $st['minutes_left'] !== null && $st['minutes_left'] < self::LEASE_MINUTES) {
                    $close = Clock::parseIso((string)$st['closes_at']);
                    $opens = CallingWindow::textStatus($close)['opens_at'];
                    return ['cancel' => null, 'defer' => $opens === null ? $close : Clock::parseIso($opens)];
                }
            }
        }
        if ($a === 'push_dentally' && $item['person_id'] !== null) {
            $p = Names::personOrNull(Db::one('SELECT ' . Names::personCols() . ' FROM person WHERE id = :id', ['id' => (int)$item['person_id']]));
            if ($p === null || $p['erased_at'] !== null) {
                return ['cancel' => 'not_needed', 'defer' => null];
            }
            if ($p['first_name'] === Views::UNREADABLE || $p['last_name'] === Views::UNREADABLE) {
                // Never send the "(unreadable)" placeholder to Dentally as the name: it waits (the owner flag of V17
                // is raised) until the name is put right.
                return ['cancel' => null, 'defer' => $now->modify('+60 minutes')];
            }
            $dobBlob = Db::one('SELECT public_id, dob_enc FROM person WHERE id = :id', ['id' => (int)$item['person_id']]);
            if ($dobBlob !== null && $dobBlob['dob_enc'] !== null) {
                try {
                    \KD\Core\Crypto::openRow('person', 'dob_enc', $dobBlob);
                } catch (\KD\Core\CryptoError) {
                    // The same for a DOB that won't open (Household::hydrate flags the owner): it waits until re-taken.
                    return ['cancel' => null, 'defer' => $now->modify('+60 minutes')];
                }
            }
        }
        return $out;
    }

    /** The fully rendered payload for Claude (built at claim time, never stored). */
    public static function payload(array $item, ?array $lead): array
    {
        $stored = Json::decode($item['payload_json']) ?? [];
        switch ($item['action']) {
            case 'send_email':
                $tpl = Templates::get((string)$item['template_key']);
                $msg = Templates::render($tpl, $lead, null, ['me' => 'Kirkcaldy Dental & Implant Clinic']);
                return [
                    'from' => self::FROM,
                    'to' => Leads::email($lead),
                    'subject' => $msg['subject'],
                    'body' => $msg['body'],
                    'headers' => ['X-KD-Outbox' => $item['idempotency_key']],
                ];
            case 'send_text':
                $body = null;
                if (Templates::linkLive()) {
                    $body = Templates::render(Templates::get('T1'), $lead, null, ['code' => $stored['code'] ?? ''])['body'];
                }
                return [
                    'to' => Leads::phone($lead),
                    'sender' => self::SENDER,
                    'body' => $body,
                    'wording' => $body === null ? 'lead_text' : 'T1',
                    'client_ref' => $item['idempotency_key'],
                ];
            case 'staff_text':
                // Claude sends exactly this through Dentally's SMS API, to this Dentally patient, then
                // completes the item with Dentally's SMS id as provider_ref (or fails it with a reason).
                $body = \KD\Core\Crypto::decrypt((string)$item['body_enc']);
                return [
                    'to' => Leads::phone($lead),
                    'dentally_patient_id' => Texts::dentallyId($lead),
                    'sender' => self::SENDER,
                    'body' => $body,
                    'chars' => HouseRules::gsm7Length($body),
                    'queued_by' => Views::actorFromTag($item['created_by'])['name'],
                    'client_ref' => $item['idempotency_key'],
                    'send_between' => ['start' => CallingWindow::bounds()[0], 'end' => CallingWindow::bounds()[1], 'sunday_start' => max(CallingWindow::bounds()[0], CallingWindow::TEXT_SUNDAY_START), 'timezone' => 'Europe/London'],
                ];
            case 'push_dentally':
                return self::dentallyPayload($item, $lead);
            case 'dentally_note':
                $ids = array_values(array_filter(array_map('strval', array_column(
                    Db::all('SELECT dentally_patient_id FROM person WHERE lead_id = :l AND dentally_patient_id IS NOT NULL AND erased_at IS NULL', ['l' => (int)$lead['id']]),
                    'dentally_patient_id'
                ))));
                return ['patient_ids' => $ids, 'note' => (string)($stored['note'] ?? 'Do not contact')];
            default:
                return $stored;
        }
    }

    private static function dentallyPayload(array $item, array $lead): array
    {
        $persons = Household::personsOf((int)$lead['id']);
        $p = null;
        $main = null;
        foreach ($persons as $x) {
            if ((int)$x['id'] === (int)$item['person_id']) {
                $p = $x;
            }
            if ($x['role'] === 'main') {
                $main = $x;
            }
        }
        if ($p === null) {
            return ['mode' => 'create', 'person' => null];
        }
        if (!empty($p['dob_unreadable'])) {
            // Never push a person whose saved DOB can't be read (Dentally would get no DOB, or the old one wiped).
            throw new \KD\Core\CryptoError('Unreadable date of birth');
        }
        $person = [
            'first_name' => $p['first_name'],
            'last_name' => $p['last_name'],
            'dob' => $p['dob'],
            'address_line1' => $p['address_line1_enc'] === null ? null : \KD\Core\Crypto::openRow('person', 'address_line1_enc', $p),
            'postcode' => $p['postcode'] ?? $lead['postcode'],
        ];
        if ($p['role'] === 'main') {
            $person['phone'] = Leads::phone($lead);
            $person['email'] = Leads::email($lead);
        } elseif ($person['address_line1'] === null && $main !== null && $main['address_line1_enc'] !== null) {
            $person['address_line1'] = \KD\Core\Crypto::openRow('person', 'address_line1_enc', $main); // members live with the main person
        }
        $taker = $p['details_taken_by'] === null ? null : Db::val('SELECT name FROM `user` WHERE id = :id', ['id' => (int)$p['details_taken_by']]);
        $when = $p['details_taken_at'] === null ? '' : ' ' . Clock::london(Clock::fromDb($p['details_taken_at']))->format('j M H:i');
        $note = match ($p['details_source']) {
            'call' => 'Details confirmed by phone' . ((int)$p['confirmed_read_back'] === 1 ? ', read back' : '') . ',' . $when . ($taker ? " ($taker)" : ''),
            'self_serve' => "Details from the patient's own form," . $when,
            'claude_reply' => 'Details from the patient\'s reply,' . $when,
            'whatsapp' => 'Details by WhatsApp,' . $when . ($taker ? " ($taker)" : ''),
            'email' => 'Details by email,' . $when . ($taker ? " ($taker)" : ''),
            'import' => 'Details from the waiting list tracker (import)',
            default => 'Details taken by the team,' . $when . ($taker ? " ($taker)" : ''),
        };
        return [
            'mode' => $p['dentally_patient_id'] === null ? 'create' : 'update',
            'person' => $person,
            'household' => [
                'lead_id' => $lead['public_id'],
                'main_person_id' => $main['public_id'] ?? null,
                'dentally_patient_ids' => array_values(array_filter(array_map(static fn($x) => $x['dentally_patient_id'], $persons))),
            ],
            'note' => rtrim($note, ', '),
        ];
    }

    public static function view(array $r, array $payload): array
    {
        $lead = $r['lead_id'] === null ? null : Db::val('SELECT public_id FROM `lead` WHERE id = :id', ['id' => (int)$r['lead_id']]);
        $person = $r['person_id'] === null ? null : Db::val('SELECT public_id FROM person WHERE id = :id', ['id' => (int)$r['person_id']]);
        return [
            'id' => $r['public_id'],
            'action' => $r['action'],
            'lead_id' => $lead,
            'person_id' => $person,
            'template_key' => $r['template_key'],
            'idempotency_key' => $r['idempotency_key'],
            'lease_until' => Clock::iso($r['lease_until']),
            'attempts' => (int)$r['attempts'],
            'payload' => $payload,
        ];
    }

    /** @return array<string,mixed> */
    public static function find(string $publicId): array
    {
        $r = Db::one('SELECT * FROM outbox WHERE public_id = :p FOR UPDATE', ['p' => $publicId]);
        if ($r === null) {
            throw HttpError::notFound('No such outbox item.');
        }
        return $r;
    }

    /** POST /api/v1/outbox/{id}/complete {result, sent_at, provider_ref?} */
    public static function complete(string $publicId, array $body): array
    {
        return Db::tx(static function () use ($publicId, $body): array {
            $r = self::find($publicId);
            if ($r['status'] === 'done') {
                return ['id' => $r['public_id'], 'status' => 'done'];
            }
            if (in_array($r['status'], ['queued', 'cancelled'], true) && $r['claimed_at'] === null) {
                // Only what Claude was handed can be completed. An item claimed once and then deferred or
                // cancelled (its lease ran out, a Stop landed) can be: it may have gone before that, and
                // refusing the report would hand the same text out again the next morning (§12.2.8).
                // The one-text slot R1 takes is never claimed, so it can never be "completed" into a text.
                throw HttpError::rule('not_allowed_now', 'Claim this item before completing it: Claude sends nothing that wasn\'t claimed.');
            }
            if ($r['status'] === 'failed') {
                throw HttpError::rule('not_allowed_now', 'This item has already failed for good.');
            }
            $result = $body['result'] ?? null;
            if (!in_array($result, ['sent', 'done'], true)) {
                throw HttpError::validation(['result' => 'sent or done.']);
            }
            try {
                $sentAt = isset($body['sent_at']) ? Clock::parseIso((string)$body['sent_at']) : Clock::now();
            } catch (\Throwable) {
                throw HttpError::validation(['sent_at' => 'ISO-8601 with an offset.']);
            }
            if ($sentAt > Clock::now()->modify('+5 minutes')) {
                throw HttpError::validation(['sent_at' => 'That time is in the future.']);
            }
            $lead = $r['lead_id'] === null ? null : Leads::byId((int)$r['lead_id'], true);
            $wasCancelled = $r['status'] === 'cancelled';
            $ref = $body['provider_ref'] ?? $body['dentally_sms_id'] ?? null;
            $ref = is_string($ref) || is_int($ref) ? mb_substr(trim((string)$ref), 0, 120) : null;
            if ($r['action'] === 'staff_text') {
                if ($result !== 'sent') {
                    throw HttpError::validation(['result' => 'sent (a staff text is either sent or failed).']);
                }
                if ($ref === null || $ref === '') {
                    throw HttpError::validation(['provider_ref' => "Dentally's SMS id for this text."]);
                }
            }
            if ($r['action'] === 'staff_text' && $lead !== null) {
                // A staff text is a contact: it starts the cool-off, credited to whoever wrote it (M5).
                $set = Leads::contactSet($lead, 'text', $sentAt, false);
                $set['last_contact_by'] = $r['created_by'] ?? 'claude';
                $lead = Leads::update($lead, $set, 'staff_text_sent', ['op' => 'staff_text_sent', 'after' => ['outbox' => $r['public_id']]]);
                Activity::add((int)$lead['id'], 'text', ['template_key' => $r['template_key'], 'at' => $sentAt, 'external_ref' => 'dentally-sms:' . mb_substr($ref, 0, 150), 'meta' => [
                    'label' => 'Text sent through Dentally', 'outbox' => $r['public_id'], 'by' => $r['created_by'],
                ]]);
            } elseif ($r['action'] === 'send_text' && $lead !== null) {
                $n = Db::exec('UPDATE `lead` SET text_sent_at = :t, version = version + 1, updated_at = :u, updated_by = \'claude\' WHERE id = :id AND text_sent_at IS NULL', [
                    't' => Clock::db($sentAt), 'u' => Clock::db(), 'id' => (int)$lead['id'],
                ]);
                if ($n === 0) {
                    throw HttpError::rule('text_already_used', 'The one text for this person has already been used.');
                }
                Audit::record('text_sent', 'lead', (string)$lead['public_id'], ['text_sent_at' => null], ['text_sent_at' => Clock::db($sentAt)], ['lead_id' => (int)$lead['id']]);
                ChangeFeed::record('lead', (string)$lead['public_id'], 'text_sent', ['text_sent_at' => Clock::isoOf($sentAt)]);
                Activity::add((int)$lead['id'], 'text', ['template_key' => 'T1', 'at' => $sentAt, 'meta' => ['label' => 'Text sent (the one text)']]);
                $lead = Leads::byId((int)$lead['id']);
            } elseif ($r['action'] === 'send_email' && $lead !== null) {
                $set = [];
                if ($r['template_key'] === 'C1') {
                    if ($lead['first_email_sent_at'] === null) {
                        $set['first_email_sent_at'] = Clock::db($sentAt); // D9: the confirmation email doesn't start a cool-off
                    }
                } else {
                    $set += Leads::contactSet($lead, 'email', $sentAt, false);
                }
                $lead = Leads::update($lead, $set, 'email_sent', ['op' => 'email_sent']);
                Activity::add((int)$lead['id'], 'email', ['template_key' => $r['template_key'], 'at' => $sentAt]);
            }
            Db::update('outbox', [
                'status' => 'done',
                'completed_at' => Clock::db(),
                'lease_until' => null,
                'result_json' => Json::encode(['result' => $result, 'sent_at' => Clock::isoOf($sentAt), 'provider_ref' => $ref, 'after_cancel' => $wasCancelled]),
            ], 'id = :id', ['id' => (int)$r['id']]);
            Audit::record('outbox_complete', 'outbox', (string)$r['public_id'], ['status' => $r['status']], ['status' => 'done', 'result' => $result], ['lead_id' => $lead === null ? null : (int)$lead['id']]);
            ChangeFeed::record('outbox', (string)$r['public_id'], 'done', ['action' => $r['action'], 'template_key' => $r['template_key']]);
            if ($lead !== null && ($r['template_key'] === 'C1' || $r['action'] === 'send_text')) {
                Rules::afterFirstContact($lead, $sentAt);
            }
            return ['id' => $r['public_id'], 'status' => 'done'];
        });
    }

    /** POST /api/v1/outbox/{id}/fail {error, retryable} — the 3rd failure raises outbox_failed. */
    public static function fail(string $publicId, array $body): array
    {
        return Db::tx(static function () use ($publicId, $body): array {
            $r = self::find($publicId);
            if (in_array($r['status'], ['done', 'cancelled', 'failed'], true)) {
                return ['id' => $r['public_id'], 'status' => $r['status'], 'attempts' => (int)$r['attempts']];
            }
            $retryable = $body['retryable'] ?? null;
            if (!is_bool($retryable)) {
                throw HttpError::validation(['retryable' => 'true or false.']);
            }
            // Claude's own words: scrubbed, kept out of the hash-chained audit row (encrypted in audit_value,
            // so erasure can remove it) and never stored on the outbox row (V14: nothing reads it there; staff
            // only see the reason of a staff text).
            $error = mb_substr(Log::scrub((string)($body['error'] ?? 'unknown')), 0, 500);
            $reason = $body['reason'] ?? null;
            if ($r['action'] === 'staff_text') {
                // Staff see "Not sent" with this reason in plain English (Texts::REASON), never Claude's own words.
                if ($reason === null) {
                    $reason = 'other';
                }
                if (!is_string($reason) || !in_array($reason, Texts::FAIL_REASONS, true)) {
                    throw HttpError::validation(['reason' => 'One of ' . implode(', ', Texts::FAIL_REASONS) . '.']);
                }
            } else {
                $reason = null;
            }
            $attempts = (int)$r['attempts'] + 1;
            $final = !$retryable || $attempts >= 3;
            Db::update('outbox', [
                'status' => $final ? 'failed' : 'queued',
                'attempts' => $attempts,
                'lease_until' => null,
                'not_before' => $final ? $r['not_before'] : Clock::db(Clock::now()->modify('+15 minutes')),
                'result_json' => Json::encode(['retryable' => $retryable] + ($reason !== null ? ['reason' => $reason] : [])),
            ], 'id = :id', ['id' => (int)$r['id']]);
            Audit::record('outbox_fail', 'outbox', (string)$r['public_id'], null, ['attempts' => $attempts, 'final' => $final, 'error' => $error, 'reason' => $reason], [
                'lead_id' => $r['lead_id'] === null ? null : (int)$r['lead_id'],
                'personal' => ['error'],
            ]);
            ChangeFeed::record('outbox', (string)$r['public_id'], $final ? 'failed' : 'retry', ['action' => $r['action'], 'attempts' => $attempts]);
            if ($final && $r['action'] === 'staff_text') {
                Texts::notSentActivity($r, (string)$reason);
            }
            if ($final) {
                $lead = $r['lead_id'] === null ? null : Leads::byId((int)$r['lead_id']);
                $what = ['send_email' => 'an email', 'send_text' => 'the text', 'staff_text' => 'a text', 'push_dentally' => 'a Dentally update', 'dentally_note' => 'a Dentally note'][$r['action']] ?? 'a job';
                Flags::raise('outbox_failed', [
                    'lead_id' => $lead === null ? null : (int)$lead['id'],
                    'text' => "Claude couldn't send $what" . ($lead === null ? '' : ' · ' . Household::initials($lead['name'])) . " after $attempts " . ($attempts === 1 ? 'try' : 'tries') . '.',
                    'dedupe_key' => 'outbox:' . $r['public_id'],
                    'assignee' => 'owner',
                ]);
            }
            return ['id' => $r['public_id'], 'status' => $final ? 'failed' : 'queued', 'attempts' => $attempts];
        });
    }

    /** The first queued send/push for "Claude will…" lines. @return array<int, array<string,mixed>> lead_id => item */
    public static function nextQueued(array $leadIds): array
    {
        if ($leadIds === []) {
            return [];
        }
        $ph = [];
        $p = [];
        foreach (array_values(array_unique($leadIds)) as $i => $id) {
            $ph[] = ':l' . $i;
            $p['l' . $i] = (int)$id;
        }
        $out = [];
        foreach (Db::all("SELECT lead_id, action, template_key, not_before, person_id FROM outbox WHERE status IN ('queued','claimed')
                            AND action IN ('send_email','send_text','staff_text','push_dentally','dentally_note') AND lead_id IN (" . implode(',', $ph) . ')
                          ORDER BY not_before, id', $p) as $r) {
            $out[(int)$r['lead_id']] ??= $r;
        }
        return $out;
    }

    /** When Claude's next run at or after $t is expected (runs are hourly). */
    public static function expectedRunAt(DateTimeImmutable $t): ?DateTimeImmutable
    {
        $next = Db::val('SELECT next_expected_at FROM claude_run ORDER BY started_at DESC LIMIT 1');
        if ($next === null) {
            return null;
        }
        $n = Clock::fromDb((string)$next);
        $guard = 0;
        while ($n < $t && $guard++ < 24 * 14) {
            $n = $n->modify('+60 minutes');
        }
        return $n;
    }
}
