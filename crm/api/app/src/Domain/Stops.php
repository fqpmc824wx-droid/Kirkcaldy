<?php
declare(strict_types=1);

namespace KD\Domain;

use KD\Core\Actor;
use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Http\HttpError;

/**
 * Stop (§5.8, L1). Anyone can set it (staff, or Claude from a STOP reply); only the
 * owner can clear it. Immediate, in the caller's transaction: flags set, open outbox
 * items for those channels cancelled, change feed stop/set, audit, timeline entry,
 * and a Dentally "Do not contact" note for a full Stop.
 */
final class Stops
{
    public const CHANNELS = ['all', 'call', 'whatsapp', 'email'];
    /** Every value of lead.stop_how (the full ENUM), so a Stop carried over to a new sign-up keeps how it was given. */
    public const HOWS = ['phone', 'whatsapp', 'email', 'sms', 'in_person', 'claude'];

    /** @param mixed $channels @return list<string> */
    public static function channels(mixed $channels): array
    {
        if (!is_array($channels) || $channels === [] || !array_is_list($channels)) {
            throw HttpError::validation(['channels' => 'Choose ["all"] or some of call, whatsapp, email.']);
        }
        foreach ($channels as $c) {
            if (!is_string($c) || !in_array($c, self::CHANNELS, true)) {
                throw HttpError::validation(['channels' => 'Choose ["all"] or some of call, whatsapp, email.']);
            }
        }
        return in_array('all', $channels, true) ? ['all'] : array_values(array_unique($channels));
    }

    /**
     * @param list<string> $channels
     * @param bool $dentallyNote false: no Dentally "Do not contact" note is queued (the import's refresh queues nothing)
     * @return array{lead:array<string,mixed>, cancelled:int}
     */
    public static function set(array $lead, array $channels, string $how, ?string $note, bool $dentallyNote = true): array
    {
        $now = Clock::now();
        $set = [
            'stop_how' => $how,
            'stop_by' => Actor::current()->tag(),
            'stop_at' => Clock::db($now),
        ];
        if ($note !== null && $note !== '') {
            $set['stop_reason'] = mb_substr($note, 0, 255); // stored encrypted (FreeText, B2); a Stop without a note keeps the earlier one
        }
        $cancelActions = [];
        if ($channels === ['all']) {
            $set['stop_all'] = 1;
            $set += Leads::clearedNextStep() + Leads::clearedLock();
            $cancelActions = Outbox::SEND;
        } else {
            foreach ($channels as $c) {
                $set['stop_' . $c] = 1;
            }
            if (in_array('email', $channels, true)) {
                $cancelActions[] = 'send_email';
            }
            if (in_array('call', $channels, true) && in_array($lead['next_step_type'], ['ring', 'callback'], true)) {
                $set += Leads::clearedNextStep();
            }
        }
        $lead = Leads::update($lead, $set, 'stop_set', ['reason' => 'They said stop (' . implode(', ', $channels) . ')', 'op' => 'stop_set', 'feed' => false]);
        $cancelled = $cancelActions === [] ? [] : Outbox::cancelOpen($lead, $cancelActions, 'stop_on');
        if (Leads::isLive($lead)) {
            \KD\Core\ChangeFeed::record('stop', (string)$lead['public_id'], 'set', ['channels' => $channels, 'how' => $how]);
        }
        if ($channels === ['all'] && $dentallyNote) {
            $inDentally = (int)Db::val("SELECT COUNT(*) FROM person WHERE lead_id = :l AND (dentally_patient_id IS NOT NULL OR dentally_status = 'in_dentally') AND erased_at IS NULL", ['l' => (int)$lead['id']]);
            if ($inDentally > 0) {
                Outbox::enqueue($lead, 'dentally_note', ['payload' => ['note' => 'Do not contact'], 'key' => 'stop:' . substr((string)$set['stop_at'], 0, 19)]);
            }
        }
        Activity::add((int)$lead['id'], 'stop', ['text' => $note, 'meta' => ['channels' => $channels, 'how' => $how]]);
        return ['lead' => $lead, 'cancelled' => count($cancelled)];
    }

    /** Owner only (the route checks stop.undo + re-auth). @param list<string> $channels */
    public static function unset(array $lead, array $channels, string $reason): array
    {
        $set = [];
        if ($channels === ['all']) {
            $set = ['stop_all' => 0, 'stop_call' => 0, 'stop_whatsapp' => 0, 'stop_email' => 0];
        } else {
            foreach ($channels as $c) {
                $set['stop_' . $c] = 0;
            }
            if ((int)$lead['stop_all'] === 1) {
                // Lifting one channel of a full Stop keeps the others stopped.
                $set['stop_all'] = 0;
                foreach (['call', 'whatsapp', 'email'] as $c) {
                    $set['stop_' . $c] = in_array($c, $channels, true) ? 0 : 1;
                }
            }
        }
        $after = array_merge($lead, $set);
        if (!Leads::anyStop($after)) {
            $set += ['stop_reason' => null, 'stop_how' => null, 'stop_by' => null, 'stop_at' => null];
            if (in_array($lead['stage'], Leads::ACTIVE_STAGES, true) && $lead['next_step_type'] === 'none') {
                $set += ['next_step_type' => 'ring', 'next_step_at' => Clock::db(), 'next_step_source' => 'staff'];
            }
        }
        $lead = Leads::update($lead, $set, 'stop_undo', ['reason' => $reason, 'feed' => false]);
        if (Leads::isLive($lead)) {
            \KD\Core\ChangeFeed::record('stop', (string)$lead['public_id'], 'unset', ['channels' => $channels]);
        }
        Activity::add((int)$lead['id'], 'stop', ['text' => $reason, 'meta' => ['channels' => $channels, 'undo' => true]]);
        return $lead;
    }
}
