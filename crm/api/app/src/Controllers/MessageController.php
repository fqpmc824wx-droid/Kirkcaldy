<?php
declare(strict_types=1);

namespace KD\Controllers;

use KD\Auth\Ctx;
use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Request;
use KD\Core\Ulid;
use KD\Domain\Activity;
use KD\Domain\CallingWindow;
use KD\Domain\Household;
use KD\Domain\Hours;
use KD\Domain\Leads;
use KD\Domain\Outbox;
use KD\Domain\Phone;
use KD\Domain\Script;
use KD\Domain\Templates;
use KD\Domain\Texts;
use KD\Domain\Views;

/**
 * Messages (CONTRACT §11, §5.11, §9.22). This server sends nothing itself:
 * - WhatsApp opens wa.me on the device and email opens mailto: on the device; the server
 *   only fills approved templates and records the "Sent?" answer.
 * - A staff text (owner, 14 Nov) is checked here and put in the outbox; Claude sends it through
 *   Dentally at its next check, 08:00–21:00 only (KD\Domain\Texts). One person at a time:
 *   there is no bulk path.
 */
final class MessageController
{
    public const WA_TEMPLATES = ['W1', 'W2', 'W3', 'W3B', 'W4', 'W5', 'W6'];
    public const EMAIL_TEMPLATES = ['E1', 'E2', 'E3'];

    /** POST /api/leads/{id}/whatsapp {template_key, number, answer_key?} */
    public static function whatsapp(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $key = $b['template_key'] ?? null;
        if (!in_array($key, self::WA_TEMPLATES, true)) {
            throw HttpError::validation(['template_key' => 'W1 to W6 (approved templates only).']);
        }
        $number = $b['number'] ?? 'main';
        if (!in_array($number, ['main', 'alt'], true)) {
            throw HttpError::validation(['number' => 'main or alt.']);
        }
        $user = $ctx->user;
        $lead = Leads::find($req->param('id'));
        if (Leads::deleteAsked($lead)) {
            throw HttpError::rule('delete_asked', Leads::DELETE_ASKED);
        }
        if (Leads::stopOn($lead, 'whatsapp')) {
            throw HttpError::rule('stop_on', 'Stop is on.');
        }
        if (!CallingWindow::isOpen() && (int)$lead['is_practice'] === 0) {
            throw HttpError::rule('outside_window', 'Messages open at ' . CallingWindow::bounds()[0] . '.');
        }
        $e164 = $number === 'alt' ? Leads::altPhone($lead) : Leads::phone($lead);
        if ($e164 === null) {
            throw HttpError::rule('not_allowed_now', 'There is no number for WhatsApp.');
        }
        if ($number === 'main' && $lead['phone_status'] === 'wrong') {
            throw HttpError::rule('not_allowed_now', 'Wrong number: no WhatsApp.');
        }
        if (Phone::type($e164) === 'landline') {
            throw HttpError::rule('landline', 'Landline: no WhatsApp.');
        }
        if (Phone::type($e164) !== 'mobile') {
            throw HttpError::rule('not_allowed_now', 'Not a mobile number.');
        }
        if ($number === 'main' && (int)$lead['whatsapp_ok'] === 0) {
            throw HttpError::rule('not_allowed_now', 'Not on WhatsApp.');
        }
        if (in_array($key, ['W3', 'W3B'], true) && ($lead['next_step_type'] !== 'callback' || $lead['next_step_at'] === null)) {
            throw HttpError::rule('not_allowed_now', 'Book the call-back first, then send "Call-back set".');
        }
        $tpl = Templates::get($key);
        $msg = Templates::render($tpl, $lead, null, ['me' => $user['name'], 'answer_key' => $b['answer_key'] ?? null]);
        $warnings = self::warnings($lead, 'WhatsApp');
        if ((int)($ctx->session['is_clinic_device'] ?? 0) !== 1) {
            $warnings[] = ['code' => 'not_clinic_device', 'text' => 'This isn\'t marked as a clinic device.'];
        }
        $pub = self::record($lead, $user, (int)$ctx->session['id'], 'whatsapp', $key, $number, $b['answer_key'] ?? null);
        $out = ['message_id' => $pub, 'text' => $msg['body'], 'wa_url' => Templates::waUrl($e164, $msg['body']), 'warnings' => $warnings];
        if ((int)$lead['is_practice'] === 1) {
            $out['wa_url'] = null;
            $out['practice_text'] = 'Practice: this would open WhatsApp to ' . Phone::display($e164);
        }
        return $out;
    }

    /** The double-contact warnings (D9 cool-off, Claude about to email), shared by WhatsApp and email. */
    private static function warnings(array $lead, string $channel): array
    {
        $warnings = [];
        $soon = Db::one(
            "SELECT not_before FROM outbox WHERE lead_id = :l AND action = 'send_email' AND status = 'queued' AND not_before <= :t ORDER BY not_before LIMIT 1",
            ['l' => (int)$lead['id'], 't' => Clock::db(Clock::now()->modify('+60 minutes'))]
        );
        if ($soon !== null) {
            $at = Outbox::expectedRunAt(Clock::fromDb($soon['not_before']));
            $warnings[] = ['code' => 'claude_email_soon', 'text' => 'Claude is emailing ' . $lead['first_name'] . ($at === null ? ' soon' : ' at about ' . Hours::hm($at)) . ". Still send $channel?",
                'options' => ['send_anyway', 'cancel_claude_email', 'dont_send']];
        }
        $cool = Leads::cooloffUntil($lead);
        if ($cool !== null) {
            $warnings[] = ['code' => 'cooloff', 'text' => 'Contacted ' . Hours::ago(Clock::fromDb($lead['last_contact_at'])) . '. The cool-off runs until ' . Hours::hm($cool) . '.'];
        }
        return $warnings;
    }

    /** POST /api/leads/{id}/email {template_key} → mailto: from info@ on the device (Monday). */
    public static function email(Request $req, Ctx $ctx): array
    {
        $key = $req->str('template_key', true, 8);
        if (!in_array($key, self::EMAIL_TEMPLATES, true)) {
            throw HttpError::validation(['template_key' => 'E1, E2 or E3 (approved templates only).']);
        }
        $user = $ctx->user;
        $lead = Leads::find($req->param('id'));
        if (Leads::deleteAsked($lead)) {
            throw HttpError::rule('delete_asked', Leads::DELETE_ASKED);
        }
        if (Leads::stopOn($lead, 'email')) {
            throw HttpError::rule('stop_on', 'Stop is on.');
        }
        $to = Leads::email($lead);
        if ($to === null) {
            throw HttpError::rule('not_allowed_now', 'No email address.');
        }
        if ($lead['email_status'] === 'bounced') {
            throw HttpError::rule('not_allowed_now', 'Email bounced.');
        }
        // §12.2 rule 6 / L2: calls and messages only inside the window; a staff email counts toward the cool-off (D9).
        if (!CallingWindow::isOpen() && (int)$lead['is_practice'] === 0) {
            throw HttpError::rule('outside_window', 'Messages open at ' . CallingWindow::bounds()[0] . '.');
        }
        $msg = Templates::render(Templates::get((string)$key), $lead, null, ['me' => $user['name']]);
        $pub = self::record($lead, $user, (int)$ctx->session['id'], 'email', (string)$key, null, null);
        return ['message_id' => $pub, 'to' => $to, 'subject' => $msg['subject'], 'body' => $msg['body'],
            'mailto_url' => (int)$lead['is_practice'] === 1 ? null : Templates::mailtoUrl($to, $msg['subject'], $msg['body']),
            'warnings' => self::warnings($lead, 'the email')];
    }

    private static function record(array $lead, array $user, int $sessionId, string $channel, string $key, ?string $number, mixed $answer): string
    {
        $pub = Ulid::new();
        Db::insert('staff_message', [
            'public_id' => $pub, 'lead_id' => (int)$lead['id'], 'user_id' => (int)$user['id'], 'session_id' => $sessionId,
            'channel' => $channel, 'template_key' => $key, 'number_used' => $number,
            'answer_key' => is_string($answer) ? mb_substr($answer, 0, 32) : null, 'created_at' => Clock::db(),
        ]);
        Audit::record('message_compose', 'lead', (string)$lead['public_id'], null, ['channel' => $channel, 'template_key' => $key, 'message_id' => $pub], ['lead_id' => (int)$lead['id']]);
        return $pub;
    }

    /** POST /api/messages/{id}/confirm {result, cancel_claude_email?} — the "Sent?" answer (§5.11). */
    public static function confirm(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $result = $b['result'] ?? null;
        if (!in_array($result, ['sent', 'not_sent', 'not_on_whatsapp'], true)) {
            throw HttpError::validation(['result' => 'sent, not_sent or not_on_whatsapp.']);
        }
        $user = $ctx->user;
        return Db::tx(static function () use ($req, $b, $result, $user) {
            $m = Db::one('SELECT * FROM staff_message WHERE public_id = :p FOR UPDATE', ['p' => $req->param('id')]);
            if ($m === null || (int)$m['user_id'] !== (int)$user['id']) {
                throw HttpError::notFound('No such message.');
            }
            $lead = Leads::byId((int)$m['lead_id'], true);
            if ($m['result'] !== null) {
                return ['lead' => Views::leadRows([$lead], (int)$user['id'])[0]];
            }
            $activity = null;
            $now = Clock::now();
            if ($result === 'sent') {
                $set = Leads::contactSet($lead, (string)$m['channel'], $now);
                if ($lead['next_step_type'] === 'none' && in_array($lead['stage'], Leads::ACTIVE_STAGES, true)) {
                    $set += ['next_step_type' => 'check_reply', 'next_step_at' => Clock::db(Hours::plusWorkingDays($now, 1)), 'next_step_band' => null, 'next_step_source' => 'staff'];
                }
                if ($lead['next_step_type'] === 'whatsapp' && $m['channel'] === 'whatsapp') {
                    // The family WhatsApp round (W2): "Sent?" → check for a reply at +2 working days (§5.4).
                    $set += ['next_step_type' => 'check_reply', 'next_step_at' => Clock::db(Hours::plusWorkingDays($now, 2)), 'next_step_note' => null, 'next_step_source' => 'staff'];
                }
                $lead = Leads::update($lead, $set, 'message_sent', ['op' => 'contact']);
                $act = Activity::add((int)$lead['id'], (string)$m['channel'], ['template_key' => $m['template_key'], 'number_used' => $m['number_used'],
                    'meta' => $m['answer_key'] ? ['answer_key' => $m['answer_key']] : []]);
                Db::exec('UPDATE template SET used_count = used_count + 1 WHERE template_key = :k', ['k' => $m['template_key']]);
                if (($b['cancel_claude_email'] ?? false) === true) {
                    Outbox::cancelOpen($lead, ['send_email'], 'not_needed');
                }
                $activity = Views::activity(Db::one('SELECT * FROM activity WHERE id = :id', ['id' => $act['id']]), (int)$user['id']);
            } elseif ($result === 'not_on_whatsapp') {
                $lead = Leads::update($lead, ['whatsapp_ok' => 0], 'not_on_whatsapp', ['op' => 'contact']);
            }
            Db::update('staff_message', ['result' => $result, 'confirmed_at' => Clock::db($now)], 'id = :id', ['id' => (int)$m['id']]);
            Audit::record('message_confirm', 'lead', (string)$lead['public_id'], null, ['message_id' => $m['public_id'], 'result' => $result], ['lead_id' => (int)$lead['id']]);
            return ['lead' => Views::leadRows([Leads::byId((int)$lead['id'])], (int)$user['id'])[0]] + ($activity ? ['activity' => $activity] : []);
        });
    }

    /**
     * POST /api/leads/{id}/texts {template_key?: "X1".."X6", body, override?: bool} (CONTRACT §9.22).
     * Queues one staff text for Claude to send through Dentally. 400 for the words (160 plain
     * characters, house rules), 422 text_blocked / text_cap for the person, and a fresh password or
     * code check (SessionManager::requireReauth) for the owner's override of the 3-text limit.
     */
    public static function text(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $body = $b['body'] ?? null;
        if (!is_string($body)) {
            throw HttpError::validation(['body' => 'Write the message first.']);
        }
        $tk = $b['template_key'] ?? null;
        if ($tk !== null && !is_string($tk)) {
            throw HttpError::validation(['template_key' => 'X1 to X6.']);
        }
        $override = ($b['override'] ?? false) === true;
        $user = $ctx->user;
        $owner = $ctx->can('texts.override');
        $session = (array)$ctx->session;
        // Read before the transaction: inside it, the first statement must be the lock (a plain read first
        // would fix the REPEATABLE READ snapshot before another request's text is visible).
        $ph = Db::val('SELECT phone_hmac FROM `lead` WHERE public_id = :p AND is_practice = 0', ['p' => (string)$req->param('id')]);
        $out = Db::tx(static function () use ($req, $body, $tk, $override, $user, $owner, $session, $ph) {
            // Lock this sign-up and every other with the same mobile, in id order, so two people (or two tabs
            // on two sign-ups) can't both pass "one waiting at a time" and the 3-per-person cap (M25).
            Db::all(
                'SELECT id FROM `lead` WHERE public_id = :p' . ($ph !== null ? ' OR (phone_hmac = :ph AND is_practice = 0)' : '') . ' ORDER BY id FOR UPDATE',
                ['p' => (string)$req->param('id')] + ($ph !== null ? ['ph' => $ph] : [])
            );
            $lead = Leads::find($req->param('id'), true);
            $r = Texts::queue($lead, $body, $tk, $override, $user, $owner, $session);
            return $r + ['lead_id' => $lead['public_id']];
        });
        $lead = Leads::find($out['lead_id']);
        unset($out['lead_id']);
        return $out + ['texts' => Texts::panel($lead, (int)$user['id'], $owner)];
    }

    /** POST /api/texts/{id}/cancel — while it is still waiting (before Claude claims it). */
    public static function cancelText(Request $req, Ctx $ctx): array
    {
        $owner = $ctx->can('texts.override');
        $uid = $ctx->userId();
        $item = Db::tx(static fn() => Texts::cancelByStaff($req->param('id'), $uid, $owner));
        $leadId = Db::val('SELECT l.public_id FROM outbox o JOIN `lead` l ON l.id = o.lead_id WHERE o.public_id = :p', ['p' => $item['id']]);
        return ['text' => $item, 'texts' => Texts::panel(Leads::find((string)$leadId), $uid, $owner)];
    }

    /** GET /api/templates?channel=&lead_id= — approved templates only; blocked terms never leave the server. */
    public static function templates(Request $req, Ctx $ctx): array
    {
        $channel = is_string($req->query['channel'] ?? null) ? $req->query['channel'] : null;
        $lead = null;
        if (is_string($req->query['lead_id'] ?? null) && $req->query['lead_id'] !== '') {
            $lead = Leads::find($req->query['lead_id']);
        }
        $persons = $lead === null ? null : Household::personsOf((int)$lead['id']);
        $out = [];
        foreach (Templates::approved($channel) as $t) {
            $rendered = null;
            if ($lead !== null && !str_contains((string)$t['body'], '{approved_answer}')) {
                $rendered = Templates::render($t, $lead, $persons, ['me' => $ctx->user['name']]);
            }
            $out[] = [
                'key' => $t['template_key'], 'channel' => $t['channel'], 'name' => $t['name'], 'use' => $t['use_key'],
                'subject' => $t['subject'], 'body' => $t['body'], 'rendered' => $rendered, 'status' => $t['status'],
                'approved_at' => Clock::iso($t['approved_at']), 'version' => (int)$t['version'],
            ];
        }
        return ['templates' => $out];
    }

    /** GET /api/script?lead_id= */
    public static function script(Request $req, Ctx $ctx): array
    {
        $id = $req->query['lead_id'] ?? null;
        if (!is_string($id) || $id === '') {
            throw HttpError::validation(['lead_id' => 'Which person?']);
        }
        $lead = Leads::find($id);
        return Script::build($lead, Household::personsOf((int)$lead['id']), (string)$ctx->user['name']);
    }
}
