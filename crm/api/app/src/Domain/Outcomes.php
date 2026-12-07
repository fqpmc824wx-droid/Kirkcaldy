<?php
declare(strict_types=1);

namespace KD\Domain;

use DateTimeImmutable;
use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Json;
use KD\Core\Ulid;

/**
 * POST /api/leads/{id}/outcome and /inbound-call (§5.1.4). One transaction:
 * activity, stage, next step, attempts and bands, flags, outbox items, change feed,
 * audit, dial status and lock release. Returns OutcomeResult (CONTRACT §10).
 */
final class Outcomes
{
    public const CALL = ['no_answer', 'voicemail', 'callback', 'got_details', 'wrong_number', 'not_interested', 'prefers_messages', 'skip', 'ask_hamza', 'stop'];
    public const INBOUND = ['got_details', 'callback', 'prefers_messages', 'not_interested', 'stop', 'question'];
    public const REACHED = ['callback', 'got_details', 'prefers_messages', 'not_interested', 'stop', 'question'];
    public const NO_DIAL_NEEDED = ['skip', 'ask_hamza'];
    public const LOST_REASONS = ['has_dentist', 'moved_away', 'too_far', 'by_mistake', 'doesnt_want_to_wait', 'other'];
    public const LOST_REASONS_OWNER = ['couldnt_reach', 'duplicate'];

    /**
     * @param array<string,mixed> $user the `user` row
     * @param 'call'|'inbound' $mode
     */
    public static function log(string $leadPublicId, array $body, array $user, int $sessionId, string $mode = 'call'): array
    {
        $outcome = $body['outcome'] ?? null;
        $allowed = $mode === 'call' ? self::CALL : self::INBOUND;
        if (!is_string($outcome) || !in_array($outcome, $allowed, true)) {
            throw HttpError::validation(['outcome' => 'One of ' . implode(', ', $allowed) . '.']);
        }
        $extra = $body['extra'] ?? [];
        if (!is_array($extra)) {
            throw HttpError::validation(['extra' => 'An object.']);
        }
        return Db::tx(static function () use ($leadPublicId, $body, $user, $sessionId, $mode, $outcome, $extra): array {
            $now = Clock::now();
            $lead = Leads::find($leadPublicId, true);
            Leads::checkVersion($lead, $body['version'] ?? null, (int)$user['id']);
            if (!in_array($lead['stage'], Leads::ACTIVE_STAGES, true) && !in_array($outcome, ['stop', 'question', 'got_details'], true) && $lead['stage'] !== 'complete') {
                throw HttpError::rule('not_allowed_now', 'This person is ' . strtolower(Views::STAGE_LABEL[$lead['stage']]) . '. Move the stage first.');
            }
            Queue::assertNotLockedByOther($lead, (int)$user['id']);
            // L1: Stop silences every call, from anyone. What they said (stop, not interested, a question) can still
            // be logged, and so can details they ring in with; nothing that is or books a call from us.
            $recordOnly = in_array($outcome, ['stop', 'question', 'not_interested', 'skip', 'ask_hamza'], true) || ($mode === 'inbound' && $outcome === 'got_details');
            if (!$recordOnly && Leads::stopOn($lead, 'call')) {
                throw HttpError::rule('stop_on', 'Stop is on.');
            }

            // The dial this outcome belongs to (§6.7): a tool dial, or "Rang from another phone?".
            $dial = null;
            $dialStatusBefore = null;
            if ($mode === 'call' && !in_array($outcome, self::NO_DIAL_NEEDED, true)) {
                $dial = self::resolveDial($lead, $body, $user, $sessionId, $now);
                $dialStatusBefore = $dial['status_before'];
            }
            $bandAt = $dial !== null ? Clock::fromDb($dial['started_at']) : $now;
            $band = Hours::band($bandAt) ?? Hours::band($now);
            $snapshot = Undo::begin($lead);
            $kind = $mode === 'call' ? 'call_out' : 'call_in';
            $ctx = new OutcomeCtx($lead, $user, $now, $band, $mode);
            $ctx->dialId = $dial['id'] ?? null;
            $ctx->numberUsed = $dial['number_used'] ?? null;

            match ($outcome) {
                'no_answer', 'voicemail' => self::noAnswer($ctx, $outcome),
                'callback' => self::callback($ctx, $extra),
                'got_details' => self::gotDetails($ctx, $extra),
                'wrong_number' => self::wrongNumber($ctx, $extra),
                'not_interested' => self::notInterested($ctx, $extra),
                'prefers_messages' => self::prefersMessages($ctx, $extra),
                'skip' => self::skip($ctx, $extra),
                'ask_hamza' => self::askHamza($ctx, $extra),
                'stop' => self::stop($ctx, $extra),
                'question' => self::question($ctx, $body),
            };

            // A reach resets the ladder; every call outcome is a contact (cool-off clock).
            $lead = $ctx->lead;
            $set = $ctx->set;
            if (in_array($outcome, self::REACHED, true)) {
                $set += ['attempts_since_reached' => 0, 'reached_at' => Clock::db($now), 'bands_tried' => ''];
            }
            if (!in_array($outcome, self::NO_DIAL_NEEDED, true)) {
                $set += Leads::contactSet($lead, 'call', $now);
            }
            if ($mode === 'call') {
                $set += Leads::clearedLock();
            }
            if ($set !== []) {
                $lead = Leads::update($lead, $set, 'outcome', ['reason' => Views::OUTCOME_WORD[$outcome] ?? $outcome, 'op' => 'outcome']);
            }
            foreach ($ctx->after as $fn) {
                $lead = $fn($lead) ?? $lead;
            }

            $meta = $ctx->meta;
            if ($dial !== null) {
                $meta['minutes'] = max(1, intdiv($now->getTimestamp() - Clock::fromDb($dial['started_at'])->getTimestamp() + 59, 60));
                $meta['dial_source'] = $dial['source'];
                if ($dial['source'] === 'other_phone' && is_int($body['call_seconds'] ?? null) && $body['call_seconds'] >= 0 && $body['call_seconds'] <= 14400) {
                    $meta['seconds'] = $body['call_seconds'];
                }
            }
            $act = Activity::add((int)$lead['id'], $kind, [
                'outcome' => $outcome,
                'band' => $mode === 'call' && !in_array($outcome, self::NO_DIAL_NEEDED, true) ? $band : null,
                'number_used' => $ctx->numberUsed,
                'text' => $ctx->note,
                'meta' => $meta,
                'dial_id' => $dial['id'] ?? null,
            ]);
            if ($dial !== null) {
                Db::update('dial', ['status' => 'logged', 'outcome_activity_id' => $act['id'], 'returned_at' => $dial['returned_at'] ?? Clock::db($now)], 'id = :id', ['id' => (int)$dial['id']]);
            }
            $undo = Undo::finish($snapshot, (int)$lead['id'], $dial['id'] ?? null, $dialStatusBefore);
            Db::update('activity', ['undo_enc' => \KD\Core\Crypto::encrypt(Json::encode($undo))], 'id = :id', ['id' => $act['id']]);

            $lead = Leads::byId((int)$lead['id']);
            $flags = $undo['flags_created'] === [] ? [] : array_map([Views::class, 'flag'], Db::all(
                'SELECT * FROM flag WHERE id IN (' . implode(',', array_map('intval', $undo['flags_created'])) . ')'
            ));
            return [
                'lead' => Views::leadRows([$lead], (int)$user['id'])[0],
                'activity_id' => $act['public_id'],
                'toast' => $ctx->toast,
                'undo_until' => isset($ctx->meta['no_undo']) ? null : Clock::isoOf(Clock::fromDb($act['at'])->modify('+' . Undo::WINDOW_SECONDS . ' seconds')),
                'offer' => $ctx->offer,
                'next_try' => $ctx->nextTry,
                'flags' => $flags,
            ] + ($ctx->details !== null ? ['details' => $ctx->details] : []);
        });
    }

    /** @return array<string,mixed>|null the dial row (+status_before) */
    private static function resolveDial(array $lead, array $body, array $user, int $sessionId, DateTimeImmutable $now): array
    {
        $dialId = $body['dial_id'] ?? null;
        if (is_string($dialId) && $dialId !== '') {
            $d = Db::one('SELECT * FROM dial WHERE public_id = :p FOR UPDATE', ['p' => $dialId]);
            if ($d === null || (int)$d['lead_id'] !== (int)$lead['id'] || (int)$d['user_id'] !== (int)$user['id']) {
                throw HttpError::validation(['dial_id' => 'That call isn\'t yours for this person.']);
            }
            if (!in_array($d['status'], ['open', 'no_outcome'], true)) {
                throw HttpError::rule('not_allowed_now', 'That call already has an outcome.');
            }
            $d['status_before'] = $d['status'];
            return $d;
        }
        if (($body['dial_source'] ?? null) !== 'other_phone') {
            throw HttpError::validation(['dial_id' => 'Rang from another phone? Send dial_source "other_phone".'], 'Rang from another phone?');
        }
        // A call from another phone is still a call: the same house rules as POST /api/dials (L2, L4).
        // What they said (stop, not interested) is always logged.
        if (!in_array($body['outcome'] ?? null, ['stop', 'not_interested'], true) && (int)$lead['is_practice'] === 0) {
            if (!CallingWindow::isOpen($now)) {
                throw HttpError::rule('outside_window', 'Calls open at ' . CallingWindow::bounds()[0] . '.');
            }
            $isCallback = $lead['next_step_type'] === 'callback' && $lead['next_step_at'] !== null && Callbacks::inQueueWindow(Clock::fromDb($lead['next_step_at']), $now);
            if (!$isCallback && Leads::attemptsToday($lead, $now) + Leads::dialsToday($lead, $now) >= 2) {
                throw HttpError::rule('tries_exhausted', 'Already tried twice today. Next try ' . Hours::dayInline(Hours::at(Hours::nextWorkingDay(Hours::date($now)), CallingWindow::bounds()[0]), $now) . '.');
            }
        }
        // V1.2 A10: the Calls card times the call from the moment Call was pressed and sends call_seconds, so the
        // history shows the real length (not a fixed "1 min"). Optional and capped at 4 hours; older clients send none.
        $secs = $body['call_seconds'] ?? null;
        $started = is_int($secs) && $secs >= 0 && $secs <= 14400 ? $now->modify('-' . $secs . ' seconds') : $now;
        $pub = Ulid::new();
        $id = Db::insert('dial', [
            'public_id' => $pub, 'lead_id' => (int)$lead['id'], 'user_id' => (int)$user['id'], 'session_id' => $sessionId,
            'number_used' => 'main', 'started_at' => Clock::db($started), 'returned_at' => Clock::db($now), 'source' => 'other_phone', 'status' => 'open',
        ]);
        return Db::one('SELECT * FROM dial WHERE id = :id', ['id' => $id]) + ['status_before' => 'open'];
    }

    private static function noAnswer(OutcomeCtx $c, string $outcome): void
    {
        $l = $c->lead;
        if ($outcome === 'voicemail') {
            if ($l['voicemail_left_at'] !== null) {
                throw HttpError::rule('not_allowed_now', 'Voicemail already left ' . Clock::london(Clock::fromDb($l['voicemail_left_at']))->format('D') . ". Don't leave another: log it as No answer.");
            }
            $c->set['voicemail_left_at'] = Clock::db($c->now);
        }
        $today = Hours::date($c->now);
        $attemptsToday = Leads::attemptsToday($l, $c->now) + 1;
        $n = (int)$l['attempts_since_reached'] + 1;
        $bands = Activity::recentBands($l);
        if ($c->band !== null) {
            array_unshift($bands, $c->band);
        }
        $bands = array_values(array_unique(array_slice($bands, 0, 3)));
        sort($bands);
        $c->set += [
            'attempts_total' => (int)$l['attempts_total'] + 1,
            'attempts_today' => $attemptsToday,
            'attempts_today_date' => $today,
            'attempts_since_reached' => $n,
            'bands_tried' => implode(',', $bands),
        ];
        $word = $outcome === 'voicemail' ? 'Voicemail logged' : 'No answer logged';
        if ($l['next_step_type'] === 'callback' && $l['next_step_at'] !== null) {
            // A call-back is moved to the next working day at the same time (§5.1.4): the first one after now,
            // so a call-back missed by a day or more (staff off, the Thursday switch) doesn't land in the past
            // and come straight back in Ring next.
            $at = Hours::plusWorkingDays(Clock::fromDb($l['next_step_at']), 1);
            for ($guard = 0; $at <= $c->now && $guard < 60; $guard++) {
                $at = Hours::plusWorkingDays($at, 1);
            }
            [$assignee] = Callbacks::assign($at, Views::user($l['callback_booked_by'] === null ? null : (int)$l['callback_booked_by']));
            $c->set += ['next_step_at' => Clock::db($at), 'next_step_user_id' => $assignee['id'] ?? null];
            $c->toast = "$word · call-back moved to " . Hours::dayTime($at, $c->now);
            $c->nextTry = ['at' => Clock::isoOf($at), 'band' => Hours::band($at)];
        } elseif ($n >= 5 && Rules::enabled('R7')) {
            $c->set += ['stage' => 'awaiting', 'stage_entered_at' => Clock::db($c->now)] + Leads::clearedNextStep();
            $leadId = (int)$l['id'];
            $initials = Household::initials($l['name']);
            $c->after[] = static function (array $lead) use ($leadId, $initials): ?array {
                Flags::raise('not_reached', [
                    'lead_id' => $leadId, 'assignee' => 'owner', 'dedupe_key' => 'lead:' . $lead['public_id'],
                    'text' => "Not reached · $initials · 5 tries, no answer",
                    'suggested' => ['kind' => 'choose', 'options' => ['try_again_7d', 'email_only', 'not_going_ahead']],
                ]);
                Rules::fired('R7', $leadId);
                return null;
            };
            $c->toast = "$word · 5 tries: Hamza decides what's next";
        } else {
            $next = Ladder::next($c->now, $n, $bands, $c->band);
            if (in_array($l['stage'], ['new', 'awaiting'], true)) {
                $c->set += ['stage' => 'tocall', 'stage_entered_at' => Clock::db($c->now)];
            }
            if ($next !== null) {
                $c->set += ['next_step_type' => 'ring', 'next_step_at' => Clock::db($next['at']), 'next_step_band' => $next['band'],
                    'next_step_note' => null, 'next_step_user_id' => null, 'next_step_source' => 'rule'];
                $c->nextTry = ['at' => Clock::isoOf($next['at']), 'band' => $next['band']];
                $c->toast = "$word · next try " . Hours::whenWords($next['at'], $next['band'], $c->now);
            }
        }
        // R6: the 3rd no answer → Claude emails E1 once (with the link from week 1). Never a text.
        if ($n === 3 && Rules::enabled('R6') && $l['email_enc'] !== null && $l['email_status'] === 'ok' && !Leads::stopOn($l, 'email')) {
            $had = (int)Db::val("SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND action = 'send_email' AND template_key = 'E1' AND status <> 'cancelled'", ['l' => (int)$l['id']]);
            if ($had === 0) {
                $c->after[] = static function (array $lead): ?array {
                    if (Outbox::enqueue($lead, 'send_email', ['template_key' => 'E1', 'key' => 'r6']) !== null) {
                        Rules::fired('R6', (int)$lead['id']);
                    }
                    return null;
                };
                $c->toast .= ' · Claude will email them';
            }
        }
        $c->offer = self::waOffer($l, 'W1');
    }

    private static function callback(OutcomeCtx $c, array $extra): void
    {
        $at = self::parseAt($extra['at'] ?? null, 'extra.at');
        $check = Callbacks::check($at, $c->user, $c->now);
        if (!$check['ok']) {
            throw HttpError::rule((string)$check['code'], (string)$check['reason']);
        }
        $said = isset($extra['said']) && is_string($extra['said']) ? mb_substr(trim($extra['said']), 0, 140) : null;
        $c->set += [
            'stage' => 'callback', 'stage_entered_at' => Clock::db($c->now),
            'next_step_type' => 'callback', 'next_step_at' => Clock::db($at), 'next_step_band' => null, 'next_step_note' => null,
            'next_step_user_id' => $check['assignee']['id'] ?? null, 'next_step_source' => 'staff',
            'callback_said' => $said ?: null, 'callback_booked_by' => (int)$c->user['id'],
        ];
        if ($c->lead['stage'] === 'callback') {
            unset($c->set['stage'], $c->set['stage_entered_at']);
        }
        $c->meta['callback_at'] = Clock::isoOf($at);
        $c->meta['assignee'] = isset($check['assignee']['id']) ? (int)$check['assignee']['id'] : null;
        $c->toast = 'Call-back booked ' . Hours::dayTime($at, $c->now) . ($check['message'] ? ' · ' . $check['message'] : '');
        $c->nextTry = ['at' => Clock::isoOf($at), 'band' => null];
        $c->offer = self::waOffer($c->lead, 'W3');
    }

    private static function gotDetails(OutcomeCtx $c, array $extra): void
    {
        $d = $extra['details'] ?? null;
        if (!is_array($d)) {
            throw HttpError::validation(['extra.details' => 'Send the details.']);
        }
        $persons = $d['persons'] ?? [];
        if (!is_array($persons)) {
            throw HttpError::validation(['extra.details.persons' => 'A list.']);
        }
        $res = Details::save($c->lead, $persons, [
            'family_closed' => $d['family_closed'] ?? null,
            'confirmed_read_back' => (bool)($d['confirmed_read_back'] ?? false),
            'source' => $c->mode === 'call' ? 'call' : (string)($d['source'] ?? 'call'),
            'user' => $c->user,
            'require_read_back' => true,
        ]);
        $c->lead = $res['lead'];
        $c->details = self::detailsResult($res, (int)$c->user['id']);
        $c->meta['people'] = count($res['saved']) + count($res['details_differ']);
        $c->meta['members_added'] = $res['members_added'];
        $c->toast = $res['household_complete'] ? 'Saved: details sent' : 'Saved: some details still to get';
        if (!$res['household_complete'] && Household::familyOwed($res['lead'], $res['persons'])) {
            $c->offer = self::waOffer($res['lead'], 'W2');
        }
    }

    /** DetailsResult (CONTRACT §9.10). */
    public static function detailsResult(array $res, int $viewerId): array
    {
        $lead = Leads::byId((int)$res['lead']['id']);
        $detail = Views::leadDetail($lead, $viewerId);
        return [
            'lead' => $detail['lead'],
            'persons' => $detail['persons'],
            'household_complete' => $res['household_complete'],
            'stage' => $lead['stage'],
            'text_skipped' => $res['text_skipped'],
            'details_differ' => $res['details_differ'],
            'warnings' => $res['warnings'],
            'next_step' => Views::nextStep($lead),
        ];
    }

    private static function wrongNumber(OutcomeCtx $c, array $extra): void
    {
        $l = $c->lead;
        $c->note = isset($extra['who_answered']) && is_string($extra['who_answered']) ? mb_substr($extra['who_answered'], 0, 500) : null;
        $at = Hours::plusWorkingDays($c->now, 3);
        $c->set += ['phone_status' => 'wrong', 'stage' => 'awaiting', 'stage_entered_at' => Clock::db($c->now),
            'next_step_type' => 'check_reply', 'next_step_at' => Clock::db($at), 'next_step_band' => null, 'next_step_note' => null,
            'next_step_user_id' => null, 'next_step_source' => 'rule', 'callback_said' => null, 'callback_booked_by' => null];
        $c->toast = 'Wrong number logged';
        $hasEmail = $l['email_enc'] !== null && $l['email_status'] === 'ok' && !Leads::stopOn($l, 'email');
        $alt = Leads::altPhone($l);
        $c->after[] = static function (array $lead) use ($hasEmail, $alt): ?array {
            Leads::addTag($lead, 'wrong_number');
            if ($hasEmail && Rules::enabled('R10')) {
                Outbox::enqueue($lead, 'send_email', ['template_key' => 'E2', 'key' => 'r10:' . substr(Ulid::new(), -6)]);
                Rules::fired('R10', (int)$lead['id']);
            } elseif (!$hasEmail && $alt === null) {
                Flags::raise('cant_reach', [
                    'lead_id' => (int)$lead['id'], 'assignee' => 'owner', 'dedupe_key' => 'lead:' . $lead['public_id'],
                    'text' => "Can't reach · " . Household::initials($lead['name']) . ' · wrong number, no email or other contact',
                ]);
            }
            return null;
        };
        if ($alt !== null) {
            $c->toast .= ' · Try ' . (FreeText::get($l, 'alt_contact_name') ?: 'the other contact') . ' on ' . Phone::display($alt) . '?';
        } elseif ($hasEmail) {
            $c->toast .= ' · Claude will email for the right number';
        } else {
            $c->toast .= " · Can't reach: Hamza will decide";
        }
    }

    private static function notInterested(OutcomeCtx $c, array $extra): void
    {
        $reason = $extra['reason'] ?? null;
        $okReasons = self::LOST_REASONS;
        if (($c->user['role'] ?? '') === 'owner') {
            $okReasons = array_merge($okReasons, self::LOST_REASONS_OWNER);
        }
        if (!is_string($reason) || !in_array($reason, $okReasons, true)) {
            throw HttpError::validation(['extra.reason' => 'Choose a reason.'], 'Choose a reason.');
        }
        $noMore = $extra['no_more_contact'] ?? null;
        if (!is_bool($noMore)) {
            throw HttpError::validation(['extra.no_more_contact' => 'Do they want no more contact? Yes or no.']);
        }
        $note = isset($extra['note']) && is_string($extra['note']) ? mb_substr(trim($extra['note']), 0, 255) : null;
        if ($reason === 'other' && ($note === null || $note === '')) {
            throw HttpError::validation(['extra.note' => 'Add a short note for "Other".']);
        }
        $c->set += ['stage' => 'lost', 'stage_entered_at' => Clock::db($c->now), 'lost_reason' => $reason, 'lost_note' => $note,
            'lost_at' => Clock::db($c->now), 'retention_review_at' => Clock::db($c->now->modify('+' . Rules::param('R15', 'months', 6) . ' months'))]
            + Leads::clearedNextStep();
        $c->note = $note;
        $c->meta['reason'] = $reason;
        $label = Views::LOST_LABEL[$reason];
        $c->after[] = static function (array $lead) use ($label, $noMore, $note): ?array {
            Outbox::cancelOpen($lead, null, 'not_needed');
            $inDentally = (int)Db::val("SELECT COUNT(*) FROM person WHERE lead_id = :l AND (dentally_patient_id IS NOT NULL OR dentally_status = 'in_dentally')", ['l' => (int)$lead['id']]);
            if ($inDentally > 0) {
                Outbox::enqueue($lead, 'dentally_note', ['payload' => ['note' => "Not going ahead: $label"], 'key' => 'lost:' . substr(Ulid::new(), -8)]);
            }
            if ($noMore) {
                return Stops::set($lead, ['all'], 'phone', $note)['lead'];
            }
            return null;
        };
        if ($noMore) {
            $c->meta['no_undo'] = 'They asked for no more contact (Stop). Only Hamza can undo a Stop.';
        }
        $c->toast = 'Not going ahead · ' . $label . ($noMore ? ' · Stop is on' : '');
    }

    private static function prefersMessages(OutcomeCtx $c, array $extra): void
    {
        $ch = $extra['channel'] ?? null;
        if (!in_array($ch, ['whatsapp', 'email'], true)) {
            throw HttpError::validation(['extra.channel' => 'whatsapp or email.']);
        }
        $at = Hours::plusWorkingDays($c->now, 2);
        $c->set += ['preferred_channel' => $ch, 'stage' => 'awaiting', 'stage_entered_at' => Clock::db($c->now),
            'next_step_type' => 'check_reply', 'next_step_at' => Clock::db($at), 'next_step_band' => null, 'next_step_note' => null,
            'next_step_user_id' => null, 'next_step_source' => 'staff', 'callback_said' => null, 'callback_booked_by' => null];
        $c->meta['channel'] = $ch;
        $c->toast = 'Prefers ' . ($ch === 'whatsapp' ? 'WhatsApp' : 'email') . ' · check for a reply ' . Hours::dayInline($at, $c->now);
        $c->offer = $ch === 'whatsapp' ? self::waOffer($c->lead, 'W5') : ($c->lead['email_enc'] !== null && !Leads::stopOn($c->lead, 'email') ? ['kind' => 'email', 'template_key' => 'E3'] : null);
    }

    private static function skip(OutcomeCtx $c, array $extra): void
    {
        $reason = $extra['reason'] ?? null;
        if (!is_string($reason) || !array_key_exists($reason, Views::SKIP_LABEL)) {
            throw HttpError::validation(['extra.reason' => 'Choose a reason.'], 'Choose a reason.');
        }
        $note = isset($extra['note']) && is_string($extra['note']) ? mb_substr(trim($extra['note']), 0, 500) : null;
        $until = $c->now->modify('+2 hours');
        $c->set += ['skip_until' => Clock::db($until), 'skip_count' => (int)$c->lead['skip_count'] + 1] + Leads::clearedLock();
        $c->note = $note;
        $c->meta['reason'] = $reason;
        $c->toast = 'Skipped · back at ' . Hours::hm($until);
        if ($reason === 'needs_hamza') {
            $text = $c->user['name'] . ' skipped: needs Hamza · ' . Household::initials($c->lead['name']) . ($note ? ' · "' . $note . '"' : '');
            $c->after[] = static function (array $lead) use ($text): ?array {
                Flags::raise('ask_hamza', ['lead_id' => (int)$lead['id'], 'assignee' => 'owner', 'text' => $text, 'dedupe_key' => 'lead:' . $lead['public_id']]);
                return null;
            };
            $c->toast .= ' · sent to Hamza';
        }
    }

    private static function askHamza(OutcomeCtx $c, array $extra): void
    {
        $note = isset($extra['note']) && is_string($extra['note']) ? trim($extra['note']) : '';
        if ($note === '') {
            throw HttpError::validation(['extra.note' => 'Write a one-line note for Hamza.']);
        }
        $c->note = mb_substr($note, 0, 500);
        $c->set += Leads::clearedLock();
        // "Delete my details" (Q_DELETE): the same Ask Hamza, tagged as a delete request for the owner. Staff can't
        // erase anyone; the owner does it on the person page (typed name, re-auth), as before.
        $erasure = ($extra['erasure'] ?? false) === true;
        if ($erasure) {
            $c->meta['erasure_request'] = true;
        }
        $o = Flags::askHamzaOptions($c->user, $c->lead, $note, $erasure);
        $c->after[] = static function (array $lead) use ($o, $erasure): ?array {
            Flags::raise('ask_hamza', $o + ['lead_id' => (int)$lead['id']]);
            if ($erasure) {
                Outbox::cancelOpen($lead, null, 'delete_asked'); // nothing more goes to them while Hamza deals with it
            }
            return null;
        };
        $c->toast = $erasure ? 'Sent to Hamza: delete request' : 'Sent to Hamza';
    }

    private static function stop(OutcomeCtx $c, array $extra): void
    {
        $channels = Stops::channels($extra['channels'] ?? null);
        $how = $extra['how'] ?? 'phone';
        if (!in_array($how, ['phone', 'whatsapp', 'email', 'in_person'], true)) {
            throw HttpError::validation(['extra.how' => 'phone, whatsapp, email or in_person.']);
        }
        $note = isset($extra['note']) && is_string($extra['note']) ? mb_substr(trim($extra['note']), 0, 255) : null;
        $c->note = $note;
        $c->meta['channels'] = $channels;
        $c->meta['no_undo'] = 'Only Hamza can undo a Stop.';
        $c->after[] = static fn(array $lead): array => Stops::set($lead, $channels, $how, $note)['lead'];
        $c->toast = 'Stop is on · ' . ($channels === ['all'] ? 'no more contact' : implode(', ', $channels));
    }

    private static function question(OutcomeCtx $c, array $body): void
    {
        $note = isset($body['note']) && is_string($body['note']) ? mb_substr(trim($body['note']), 0, 2000) : null;
        $c->note = $note;
        $c->toast = 'Call logged';
    }

    /** The follow-on WhatsApp offer, only where WhatsApp is allowed (mobile, no Stop, not "Not on WhatsApp"). */
    private static function waOffer(array $lead, string $tpl): ?array
    {
        $a = Leads::allowed($lead);
        if (!$a['whatsapp'] || $lead['phone_type'] !== 'mobile') {
            return null;
        }
        return ['kind' => 'whatsapp', 'template_key' => $tpl];
    }

    public static function parseAt(mixed $v, string $field): DateTimeImmutable
    {
        if (!is_string($v)) {
            throw HttpError::validation([$field => 'A time, ISO-8601 with an offset.']);
        }
        try {
            return Clock::parseIso($v);
        } catch (\Throwable) {
            throw HttpError::validation([$field => 'A time, ISO-8601 with an offset.']);
        }
    }
}

/** Working state while one outcome is applied. */
final class OutcomeCtx
{
    /** @var array<string,mixed> */
    public array $set = [];
    /** @var list<callable(array):?array> run after the lead update, inside the transaction */
    public array $after = [];
    /** @var array<string,mixed> */
    public array $meta = [];
    public ?string $note = null;
    public string $toast = 'Logged';
    public ?array $offer = null;
    public ?array $nextTry = null;
    public ?array $details = null;
    public ?int $dialId = null;
    public ?string $numberUsed = null;

    public function __construct(public array $lead, public array $user, public DateTimeImmutable $now, public ?string $band, public string $mode)
    {
    }
}
