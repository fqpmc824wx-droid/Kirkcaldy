<?php
declare(strict_types=1);

namespace KD\Domain;

use DateTimeImmutable;
use KD\Core\Clock;
use KD\Core\Db;

/**
 * The fixed rules of §7 that run on the server ("Instant"). Locked rules always run;
 * switchable ones read rule.enabled. Each firing writes a rule_fire row.
 */
final class Rules
{
    /** @var array<string,array<string,mixed>>|null */
    private static ?array $cache = null;

    public static function enabled(string $key): bool
    {
        self::$cache ??= array_column(Db::all('SELECT rule_key, enabled, locked, params_json FROM rule'), null, 'rule_key');
        $r = self::$cache[$key] ?? null;
        return $r !== null && ((int)$r['locked'] === 1 || (int)$r['enabled'] === 1);
    }

    public static function param(string $key, string $name, int $default): int
    {
        self::enabled($key);
        $p = json_decode((string)(self::$cache[$key]['params_json'] ?? ''), true);
        return is_array($p) && isset($p[$name]) && is_int($p[$name]) ? $p[$name] : $default;
    }

    public static function reset(): void
    {
        self::$cache = null;
    }

    public static function fired(string $key, ?int $leadId): void
    {
        Db::insert('rule_fire', ['rule_key' => $key, 'lead_id' => $leadId, 'at' => Clock::db()]);
    }

    /** The sign-up sources whose form script sends its own opener text and email (leads/meta-leads.gs, leaflet/apps-script.gs). */
    public const FORM_SOURCES = ['facebook', 'instagram', 'website', 'banner', 'leaflet', 'fbgroups'];

    /**
     * R1 + R2 for a brand-new sign-up (Claude upsert, intake, or Add someone).
     *
     * "She already got the opener" (owner, 14 Nov). The sign-up forms' own scripts text and email
     * every new sign-up the moment she signs up, and no rule ever queues an opener text (L3). The only other
     * texts are the ones staff write on a person's page, which Claude sends through Dentally (Texts).
     * So R1 never queues a send_text: it takes the one-text slot at once (`done` when the opener text's
     * time is known, otherwise `cancelled`), and the database's unique key refuses any later text.
     * C1 is queued only when no opener email has gone to her, on this sign-up or on any earlier one with
     * the same mobile or email (merged ones included), nobody with that contact is stopped, and the
     * sign-up isn't a suspected duplicate (Hamza decides those first).
     *
     * @param list<array<string,mixed>> $persons
     * @param array{email_sent_at?:?DateTimeImmutable, text_sent_at?:?DateTimeImmutable, form_text?:bool, duplicate?:bool} $o
     *   email_sent_at / text_sent_at: when the opener went (null = not sent or not known); form_text: the sign-up
     *   form's script texted her (time not known); duplicate: a possible duplicate (R18), so no C1 until Hamza looks
     * @return array<string,mixed> the lead row
     */
    public static function firstContact(array $lead, array $persons, array $o = []): array
    {
        $now = Clock::now();
        if ((int)$lead['is_practice'] === 1) {
            return $lead;
        }
        $formText = ($o['form_text'] ?? false) === true;
        $emailAt = $o['email_sent_at'] ?? null;
        $textAt = $o['text_sent_at'] ?? null;
        $set = [];
        if ($emailAt !== null && $lead['email_enc'] !== null && $lead['first_email_sent_at'] === null) {
            $set['first_email_sent_at'] = Clock::db($emailAt); // D9: the confirmation doesn't start a cool-off
        }
        $mobile = $lead['phone_type'] === 'mobile' && $lead['phone_enc'] !== null;
        if ($textAt !== null && $mobile && $lead['text_sent_at'] === null) {
            $set['text_sent_at'] = Clock::db($textAt);
        }
        self::takeTextSlot($lead, $textAt !== null && $mobile ? $textAt : null, match (true) {
            !$mobile => 'landline',
            $formText => 'opener_sent_by_sheet',
            default => 'no_texts',
        });
        $complete = Household::complete($lead, $persons);
        if (!self::enabled('R1')) {
            $set += ['next_step_type' => 'ring', 'next_step_at' => Clock::db($now), 'next_step_source' => 'rule'];
            return Leads::update($lead, $set, 'next_step_rule', ['reason' => 'R1 off: ring them']);
        }
        $queued = false;
        $other = self::sameContact($lead);
        $emailBlocked = ($o['duplicate'] ?? false) === true || $other['email_used'] || $other['stopped_email'];
        if ($lead['email_enc'] !== null && $lead['email_status'] !== 'bounced' && !Leads::stopOn($lead, 'email')
            && $lead['first_email_sent_at'] === null && !isset($set['first_email_sent_at']) && !$emailBlocked) {
            $queued = Outbox::enqueue($lead, 'send_email', ['template_key' => 'C1', 'not_before' => $now, 'key' => 'r1', 'by' => 'system']) !== null;
        }
        $shiftStart = Shifts::shiftStartWithin($now, 60);
        $hold = self::enabled('R2') && (Shifts::staffedAt($now) || $shiftStart !== null) && !Leads::stopOn($lead, 'call');
        if (!$complete && !Leads::stopOn($lead, 'call')) {
            if ($hold) {
                // R2 / T2 (D24): ring them first, at once or when the shift starts. Nothing is held now that the
                // tool sends no text, so the fresh window has its own column.
                $base = $shiftStart !== null && !Shifts::staffedAt($now) ? $shiftStart : $now;
                $set += [
                    'fresh_until' => Clock::db($base->modify('+' . max(0, (int)Settings::get('hold_text_minutes', 60)) . ' minutes')),
                    'next_step_type' => 'ring', 'next_step_at' => Clock::db($base), 'next_step_source' => 'rule',
                ];
                self::fired('R2', (int)$lead['id']);
            } else {
                // Ring after the wait when Claude has a first email to send (R4 confirms it once it's sent).
                // If the form's opener already went, or nothing could be queued, the ring is due now (M10):
                // the opener text says the team will call.
                $hours = self::param('R4', 'hours', 48);
                $at = $queued ? Hours::offSunday($now->modify("+$hours hours")) : $now;
                $set += ['next_step_type' => 'ring', 'next_step_at' => Clock::db($at), 'next_step_source' => 'rule'];
            }
        }
        self::fired('R1', (int)$lead['id']);
        return $set === [] ? $lead : Leads::update($lead, $set, 'first_contact', ['reason' => 'R1' . ($hold ? '+R2' : ''), 'op' => 'first_contact']);
    }

    /**
     * L3: take this lead's one-text slot now, so the database refuses any later send_text for her.
     * `done` (with the time) when the opener text is known to have gone, otherwise `cancelled` with the reason.
     */
    public static function takeTextSlot(array $lead, ?DateTimeImmutable $sentAt, string $reason): void
    {
        try {
            Db::insert('outbox', [
                'public_id' => \KD\Core\Ulid::new(), 'lead_id' => (int)$lead['id'], 'action' => 'send_text', 'template_key' => 'T1',
                'idempotency_key' => 'send_text:' . $lead['public_id'] . ':slot', 'created_at' => Clock::db(), 'created_by' => 'system',
                'not_before' => Clock::db(), 'status' => $sentAt !== null ? 'done' : 'cancelled',
                'cancel_reason' => $sentAt !== null ? null : $reason,
                'completed_at' => $sentAt === null ? null : Clock::db($sentAt),
                'result_json' => \KD\Core\Json::encode(['slot' => $sentAt !== null ? 'opener_text_reported' : $reason]),
            ]);
        } catch (\PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) !== 1062) {
                throw $e; // 1062: the slot was already taken
            }
        }
    }

    /**
     * Other sign-ups of the same person: same mobile (main or other contact) or same email, merged ones
     * included (one opener and one text per person, not per lead).
     * @return array{email_used:bool, text_used:bool, stopped_all:bool, stopped_email:bool, stops:list<string>, stop_how:?string}
     */
    public static function sameContact(array $lead): array
    {
        $out = ['email_used' => false, 'text_used' => false, 'stopped_all' => false, 'stopped_email' => false, 'stops' => [], 'stop_how' => null];
        $id = (int)($lead['id'] ?? 0);
        $phone = $lead['phone_hmac'] ?? null;
        $email = $lead['email_hmac'] ?? null;
        $alt = $lead['alt_contact_phone_hmac'] ?? null;
        $where = [];
        $p = ['id' => $id];
        if ($phone !== null) {
            $where[] = 'l.phone_hmac = :ph OR l.alt_contact_phone_hmac = :ph2';
            $p['ph'] = $phone;
            $p['ph2'] = $phone;
        }
        if ($alt !== null) {
            $where[] = 'l.phone_hmac = :al';
            $p['al'] = $alt;
        }
        if ($email !== null) {
            $where[] = 'l.email_hmac = :em';
            $p['em'] = $email;
        }
        if ($where === []) {
            return $out;
        }
        $rows = Db::all(
            "SELECT l.id, l.phone_hmac, l.alt_contact_phone_hmac, l.email_hmac, l.first_email_sent_at, l.text_sent_at,
                    l.stop_all, l.stop_call, l.stop_whatsapp, l.stop_email, l.stop_how,
                    EXISTS (SELECT 1 FROM outbox o WHERE o.lead_id = l.id AND o.action = 'send_email' AND o.template_key = 'C1'
                             AND o.status IN ('queued','claimed','done')) AS c1,
                    EXISTS (SELECT 1 FROM outbox o WHERE o.lead_id = l.id AND o.action = 'send_text'
                             AND (o.status IN ('queued','claimed','done') OR o.cancel_reason = 'opener_sent_by_sheet')) AS t1
               FROM `lead` l
              WHERE l.id <> :id AND l.is_practice = 0 AND l.erased_at IS NULL AND (" . implode(' OR ', $where) . ')',
            $p
        );
        foreach ($rows as $r) {
            $samePhone = $phone !== null && ($r['phone_hmac'] === $phone || $r['alt_contact_phone_hmac'] === $phone)
                || $alt !== null && $r['phone_hmac'] === $alt;
            $sameEmail = $email !== null && $r['email_hmac'] === $email;
            if ($r['first_email_sent_at'] !== null || (int)$r['c1'] === 1) {
                $out['email_used'] = true; // matched on email or mobile: she has had the opener
            }
            if ($samePhone && ($r['text_sent_at'] !== null || (int)$r['t1'] === 1)) {
                $out['text_used'] = true;
            }
            if ((int)$r['stop_all'] === 1) {
                $out['stopped_all'] = true;
                $out['stopped_email'] = true;
            }
            if ($sameEmail && (int)$r['stop_email'] === 1) {
                $out['stopped_email'] = true;
            }
            if ($samePhone) {
                foreach (['call', 'whatsapp'] as $c) {
                    if ((int)$r['stop_' . $c] === 1) {
                        $out['stops'][] = $c;
                    }
                }
            }
            if ($sameEmail && (int)$r['stop_email'] === 1) {
                $out['stops'][] = 'email';
            }
            if ($out['stop_how'] === null && ((int)$r['stop_all'] === 1 || $samePhone && (int)$r['stop_call'] + (int)$r['stop_whatsapp'] > 0 || $sameEmail && (int)$r['stop_email'] === 1)) {
                $out['stop_how'] = $r['stop_how'];
            }
        }
        $out['stops'] = $out['stopped_all'] ? ['all'] : array_values(array_unique($out['stops']));
        return $out;
    }

    /**
     * R4: Claude reported the first email and text sent (or the text not applicable),
     * the lead is still New and nobody on the team has set a next step → Waiting for reply,
     * ring at +48 h (never on a Sunday). If staff already tried, nothing changes.
     */
    public static function afterFirstContact(array $lead, DateTimeImmutable $sentAt): array
    {
        if (!self::enabled('R4') || $lead['stage'] !== 'new' || $lead['next_step_source'] === 'staff') {
            return $lead;
        }
        $fresh = Clock::fromDb($lead['fresh_until'] ?? null);
        if ($fresh !== null && $fresh > Clock::now()) {
            return $lead; // R2: a fresh sign-up in staffed hours is rung first; the 48 h wait doesn't apply
        }
        $open = (int)Db::val(
            "SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND status IN ('queued','claimed')
               AND ((action = 'send_email' AND template_key = 'C1') OR action = 'send_text')",
            ['l' => (int)$lead['id']]
        );
        if ($open > 0) {
            return $lead;
        }
        $hours = self::param('R4', 'hours', 48);
        $at = Hours::offSunday(Clock::now()->modify("+$hours hours"));
        self::fired('R4', (int)$lead['id']);
        return Leads::update($lead, [
            'stage' => 'awaiting', 'stage_entered_at' => Clock::db(),
            'next_step_type' => 'ring', 'next_step_at' => Clock::db($at), 'next_step_band' => null, 'next_step_source' => 'rule',
        ], 'stage_change', ['reason' => 'R4: first email and text sent', 'op' => 'stage']);
    }

    /** R5: Waiting for reply whose ring next step is due → To call. */
    public static function dueToCall(array $lead, ?DateTimeImmutable $now = null): array
    {
        $now ??= Clock::now();
        if ($lead['stage'] !== 'awaiting' || !in_array($lead['next_step_type'], ['ring', 'check_reply'], true) || !self::enabled('R5')) {
            return $lead;
        }
        $at = Clock::fromDb($lead['next_step_at']);
        if ($at === null || $at > $now) {
            return $lead;
        }
        self::fired('R5', (int)$lead['id']);
        return Leads::update($lead, ['stage' => 'tocall', 'stage_entered_at' => Clock::db($now), 'next_step_type' => 'ring'], 'stage_change', ['reason' => 'R5: no reply in time', 'op' => 'stage']);
    }

    /**
     * R18: a duplicate key matches (same mobile, same email, or same name + postcode).
     * @return list<array{id:string, name:string, why:string, source:string, signed_up_at:?string, lead_id:int}>
     */
    public static function duplicateMatches(array $lead): array
    {
        $lead = Names::lead($lead);
        $out = [];
        $add = static function (array $rows, string $why) use (&$out, $lead): void {
            foreach ($rows as $r) {
                if ((int)$r['id'] === (int)$lead['id']) {
                    continue;
                }
                $r = Names::lead($r);
                $out[(int)$r['id']] ??= ['id' => $r['public_id'], 'name' => $r['name'], 'why' => $why, 'source' => $r['source'], 'signed_up_at' => Clock::iso($r['signed_up_at']), 'lead_id' => (int)$r['id']];
            }
        };
        $cols = Names::leadCols() . ', source, signed_up_at';
        $live = ' AND is_practice = 0 AND merged_into_id IS NULL AND erased_at IS NULL';
        if ($lead['phone_hmac'] !== null) {
            $add(Db::all("SELECT $cols FROM `lead` WHERE (phone_hmac = :h OR alt_contact_phone_hmac = :h)$live", ['h' => $lead['phone_hmac']]), 'same mobile');
        }
        if ($lead['email_hmac'] !== null) {
            $add(Db::all("SELECT $cols FROM `lead` WHERE email_hmac = :h$live", ['h' => $lead['email_hmac']]), 'same email');
        }
        // Exact name only, by its keyed hash (M40); an erased row has no hash left, so it never matches.
        $same = $lead['postcode_key'] !== null && $lead['erased_at'] === null ? Names::matchSql('', (string)$lead['name']) : null;
        if ($same !== null) {
            $add(Db::all("SELECT $cols FROM `lead` WHERE {$same[0]} AND postcode_key = :p$live", $same[1] + ['p' => $lead['postcode_key']]), 'same name and postcode');
        }
        return array_values($out);
    }

    /** R18: raise the Possible duplicate flag(s). Returns the matches. */
    public static function checkDuplicates(array $lead): array
    {
        if ((int)$lead['is_practice'] === 1 || !self::enabled('R18')) {
            return [];
        }
        $matches = self::duplicateMatches($lead);
        foreach ($matches as $m) {
            $pair = [(string)$lead['public_id'], (string)$m['id']];
            sort($pair);
            Flags::raise('duplicate', [
                'lead_id' => (int)$lead['id'],
                'text' => 'Possible duplicate · ' . Household::initials($lead['name']) . ' and ' . Household::initials($m['name']) . ' · ' . $m['why'],
                'dedupe_key' => implode(':', $pair),
                'assignee' => 'owner',
                'suggested' => ['kind' => 'compare', 'other_lead_id' => $m['id'], 'why' => $m['why']],
            ]);
            self::fired('R18', (int)$lead['id']);
        }
        return $matches;
    }
}
