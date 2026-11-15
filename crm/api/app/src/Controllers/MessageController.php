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
use KD\Domain\Views;

/**
 * Messages (CONTRACT §11, §5.11). NO endpoint can send a text, and none sends anything:
 * WhatsApp opens wa.me on the device and email opens mailto: on the device. The server
 * only fills approved templates and records the "Sent?" answer. There is no bulk path.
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
