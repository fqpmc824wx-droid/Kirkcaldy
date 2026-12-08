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
use KD\Core\Ulid;

/**
 * Staff texts through the Dentally outbox (owner, 14 Nov ~10:05: "Let's interlink it with
 * dentally so it can send a text"; DESIGN.md decision update, CONTRACT.md §9.22, §12.2.7–9).
 *
 * The tool never holds Dentally credentials and never sends anything itself. A staff member
 * queues a text (outbox action `staff_text`, the body encrypted in body_enc); Claude claims it
 * at its next check, 08:00–21:00 only, sends it with Dentally's SMS API and reports back with
 * Dentally's SMS id (complete) or a reason (fail). The one opener text (`send_text`, one per
 * person, ever) is a different action and keeps its database key.
 *
 * Checked here when the text is queued, and again by Outbox::recheck() when Claude claims it:
 *  - the text: at most 160 plain characters (ASCII and £, no emoji) and the house wording rule;
 *  - the person: Stop (on this or another sign-up with the same mobile), wrong number, landline
 *    or no mobile, "Phone not working", Not going ahead, not in Dentally yet;
 *  - one text waiting at a time, and at most 3 per person (sent or waiting, across sign-ups with
 *    the same mobile). Only the owner can send another, after re-entering a password or code.
 * The Practice Patient runs every check but queues nothing (M16).
 */
final class Texts
{
    public const MAX_CHARS = 160;
    public const TEMPLATES = ['X1', 'X2', 'X3', 'X4', 'X5', 'X6'];
    public const CAP_DEFAULT = 3;
    public const PER_HOUR_DEFAULT = 20;

    /** Plain-English reasons (blocked before queuing, or "Not sent" afterwards). */
    public const REASON = [
        'stop_on' => 'They said stop, so no texts.',
        'no_mobile' => 'No mobile number, so no texts.',
        'wrong_number' => 'Wrong number, so no texts. Add the right number first.',
        'landline' => "That's a landline: it can't get texts.",
        'not_mobile' => 'Not a UK mobile number, so no texts.',
        'phone_not_working' => 'Phone not working, so no texts. Use email.',
        'not_going_ahead' => 'Not going ahead, so no texts.',
        'not_in_dentally' => 'Text opens once their details are in Dentally (✓ Complete).',
        'outside_hours' => 'Texts only go 08:00–21:00 (Sundays from 11:00).',
        'already_waiting' => 'A text is already waiting to go to them. Cancel it first if you want to change it.',
        'cap_reached' => 'texts already sent. Texts cost money: only Hamza can send another.',
        'over_cap' => 'They already had the most texts allowed. Texts cost money: only Hamza can send another.',
        'wording' => 'The wording broke a house rule, so it was not sent.',
        'cancelled_by_staff' => 'Cancelled before it went.',
        'dentally_refused' => "Dentally didn't accept it.",
        'no_mobile_in_dentally' => 'Dentally has no mobile number for them, so no texts.',
        'opted_out' => "They've turned texts off in Dentally, so no texts.",
        'not_needed' => 'Not needed any more.',
        'delete_asked' => 'They asked us to delete their details, so no texts. Hamza will deal with it.',
        'other' => "Claude couldn't send it.",
    ];
    /** Reasons Claude may give when it can't send (POST /api/v1/outbox/{id}/fail {reason}). */
    public const FAIL_REASONS = ['dentally_refused', 'no_mobile_in_dentally', 'opted_out', 'stop_on', 'wrong_number', 'landline', 'wording', 'other'];

    /**
     * Accented Latin letters (U+00C0–U+017F, Romanian Ș/Ț) → plain letters, so Łukasz, Zoë, Siobhán
     * and Seán can be texted: one text is plain ASCII plus £ (house rule). The web client does the
     * same (texts.tsx plain(): NFD for the same range plus these special letters), so the counter
     * and the server agree. × and ÷ stay, and are refused like any other special character.
     */
    private const LATIN = [
        'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A', 'Å' => 'A', 'Æ' => 'AE', 'Ç' => 'C',
        'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'Ì' => 'I', 'Í' => 'I', 'Î' => 'I', 'Ï' => 'I',
        'Ð' => 'D', 'Ñ' => 'N', 'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ö' => 'O', 'Ø' => 'O',
        'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'Ü' => 'U', 'Ý' => 'Y', 'Þ' => 'Th', 'ß' => 'ss', 'à' => 'a',
        'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'æ' => 'ae', 'ç' => 'c', 'è' => 'e',
        'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ð' => 'd',
        'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'ù' => 'u',
        'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'þ' => 'th', 'ÿ' => 'y', 'Ā' => 'A', 'ā' => 'a',
        'Ă' => 'A', 'ă' => 'a', 'Ą' => 'A', 'ą' => 'a', 'Ć' => 'C', 'ć' => 'c', 'Ĉ' => 'C', 'ĉ' => 'c',
        'Ċ' => 'C', 'ċ' => 'c', 'Č' => 'C', 'č' => 'c', 'Ď' => 'D', 'ď' => 'd', 'Đ' => 'D', 'đ' => 'd',
        'Ē' => 'E', 'ē' => 'e', 'Ĕ' => 'E', 'ĕ' => 'e', 'Ė' => 'E', 'ė' => 'e', 'Ę' => 'E', 'ę' => 'e',
        'Ě' => 'E', 'ě' => 'e', 'Ĝ' => 'G', 'ĝ' => 'g', 'Ğ' => 'G', 'ğ' => 'g', 'Ġ' => 'G', 'ġ' => 'g',
        'Ģ' => 'G', 'ģ' => 'g', 'Ĥ' => 'H', 'ĥ' => 'h', 'Ħ' => 'H', 'ħ' => 'h', 'Ĩ' => 'I', 'ĩ' => 'i',
        'Ī' => 'I', 'ī' => 'i', 'Ĭ' => 'I', 'ĭ' => 'i', 'Į' => 'I', 'į' => 'i', 'İ' => 'I', 'ı' => 'i',
        'Ĳ' => 'IJ', 'ĳ' => 'ij', 'Ĵ' => 'J', 'ĵ' => 'j', 'Ķ' => 'K', 'ķ' => 'k', 'ĸ' => 'k', 'Ĺ' => 'L',
        'ĺ' => 'l', 'Ļ' => 'L', 'ļ' => 'l', 'Ľ' => 'L', 'ľ' => 'l', 'Ŀ' => 'L', 'ŀ' => 'l', 'Ł' => 'L',
        'ł' => 'l', 'Ń' => 'N', 'ń' => 'n', 'Ņ' => 'N', 'ņ' => 'n', 'Ň' => 'N', 'ň' => 'n', 'ŉ' => "'n",
        'Ŋ' => 'N', 'ŋ' => 'n', 'Ō' => 'O', 'ō' => 'o', 'Ŏ' => 'O', 'ŏ' => 'o', 'Ő' => 'O', 'ő' => 'o',
        'Œ' => 'OE', 'œ' => 'oe', 'Ŕ' => 'R', 'ŕ' => 'r', 'Ŗ' => 'R', 'ŗ' => 'r', 'Ř' => 'R', 'ř' => 'r',
        'Ś' => 'S', 'ś' => 's', 'Ŝ' => 'S', 'ŝ' => 's', 'Ş' => 'S', 'ş' => 's', 'Š' => 'S', 'š' => 's',
        'Ţ' => 'T', 'ţ' => 't', 'Ť' => 'T', 'ť' => 't', 'Ŧ' => 'T', 'ŧ' => 't', 'Ũ' => 'U', 'ũ' => 'u',
        'Ū' => 'U', 'ū' => 'u', 'Ŭ' => 'U', 'ŭ' => 'u', 'Ů' => 'U', 'ů' => 'u', 'Ű' => 'U', 'ű' => 'u',
        'Ų' => 'U', 'ų' => 'u', 'Ŵ' => 'W', 'ŵ' => 'w', 'Ŷ' => 'Y', 'ŷ' => 'y', 'Ÿ' => 'Y', 'Ź' => 'Z',
        'ź' => 'z', 'Ż' => 'Z', 'ż' => 'z', 'Ž' => 'Z', 'ž' => 'z', 'ſ' => 's', 'Ș' => 'S', 'ș' => 's',
        'Ț' => 'T', 'ț' => 't',
    ];

    /** Curly quotes, dashes, ellipses, odd spaces and accented letters from phones and Word → plain characters (one text, not two). */
    public static function normalise(string $s): string
    {
        $s = strtr($s, self::LATIN);
        $s = strtr($s, [
            "\u{2018}" => "'", "\u{2019}" => "'", "\u{201A}" => "'", "\u{2032}" => "'",
            "\u{201C}" => '"', "\u{201D}" => '"', "\u{201E}" => '"', "\u{2033}" => '"',
            "\u{2013}" => '-', "\u{2014}" => '-', "\u{2212}" => '-', "\u{2026}" => '...',
            "\u{00A0}" => ' ', "\u{2009}" => ' ', "\u{202F}" => ' ', "\r\n" => "\n", "\r" => "\n", "\t" => ' ',
        ]);
        return trim($s);
    }

    /**
     * The words the wording rule checks: the person's own first name in the greeting is a merge value,
     * so it is exempt (June, April, August, Jan, Mae...). Length and characters are still checked on the
     * real words.
     */
    /**
     * True if the text names the person's other practice (the staff-only strip, lead.other_practice_enc).
     * Case and punctuation are ignored ("quarrybank-smiles!" matches "Quarrybank Smiles").
     */
    public static function mentionsOtherPractice(array $lead, string $body): bool
    {
        $enc = $lead['other_practice_enc'] ?? null;
        if ($enc === null || $enc === '') {
            return false;
        }
        try {
            $name = Crypto::openRow('lead', 'other_practice_enc', $lead); // bound to this lead (R3)
        } catch (\Throwable) {
            return false;
        }
        $flat = static fn(string $s): string => ' ' . trim(mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? $s)) . ' ';
        $needle = $flat($name);
        return trim($needle) !== '' && mb_strlen(trim($needle)) >= 3 && mb_strpos($flat($body), $needle) !== false;
    }

    public static function wordingOf(string $body, array $lead): string
    {
        $first = self::normalise(trim((string)($lead['first_name'] ?? '')));
        if ($first === '') {
            return $body;
        }
        return preg_replace('/^((?:Hi|Hello|Dear)\s+)' . preg_quote($first, '/') . '\b/iu', '$1Sam', $body, 1) ?? $body;
    }

    public static function cap(): int
    {
        return max(1, (int)Settings::get('staff_text_cap', self::CAP_DEFAULT));
    }

    /** The main person's Dentally patient id, or null. */
    public static function dentallyId(array $lead): ?string
    {
        $id = Db::val("SELECT dentally_patient_id FROM person WHERE lead_id = :l AND role = 'main' AND erased_at IS NULL", ['l' => (int)$lead['id']]);
        return $id === null || $id === '' ? null : (string)$id;
    }

    /**
     * Why this person can't be texted at all right now (null = they can). Not the cap and not
     * "already waiting": those depend on the outbox (see panel()).
     * @return array{code:string, text:string}|null
     */
    public static function block(array $lead): ?array
    {
        $r = static fn(string $c) => ['code' => $c, 'text' => self::REASON[$c]];
        if ((int)$lead['stop_all'] === 1) {
            return $r('stop_on');
        }
        if ($lead['merged_into_id'] !== null || $lead['erased_at'] !== null) {
            return $r('not_needed');
        }
        if (Leads::deleteAsked($lead)) {
            return $r('delete_asked');
        }
        if ((int)$lead['is_practice'] === 0 && Rules::sameContact($lead)['stopped_all']) {
            return $r('stop_on');
        }
        if ($lead['phone_enc'] === null) {
            return $r('no_mobile');
        }
        if ($lead['phone_status'] === 'wrong') {
            return $r('wrong_number');
        }
        if ($lead['phone_type'] === 'landline') {
            return $r('landline');
        }
        if ($lead['phone_type'] !== 'mobile') {
            return $r('not_mobile');
        }
        if (in_array('phone_not_working', Leads::tags((int)$lead['id']), true)) {
            return $r('phone_not_working');
        }
        if ($lead['stage'] === 'lost') {
            return $r('not_going_ahead');
        }
        if ((int)$lead['is_practice'] === 0 && ($why = self::refusedByDentally($lead)) !== null) {
            return $r($why);
        }
        if ((int)$lead['is_practice'] === 0 && self::dentallyId($lead) === null) {
            return $r('not_in_dentally');
        }
        return null;
    }

    /**
     * Dentally refused the last text to this person (this sign-up or another with the same mobile)
     * because they turned texts off (opted_out) or it has no mobile for them (no_mobile_in_dentally):
     * no more texts, so staff don't keep paying for texts Dentally won't send, against an opt-out.
     * "No mobile" lifts once Claude has updated their Dentally record since (a push_dentally done
     * after the failure). "Turned texts off" stays: use a call, WhatsApp or email.
     */
    public static function refusedByDentally(array $lead): ?string
    {
        [$same, $p] = self::samePerson($lead);
        $last = Db::one(
            "SELECT o.status, o.result_json, o.claimed_at FROM outbox o JOIN `lead` l ON l.id = o.lead_id
              WHERE o.action = 'staff_text' AND o.status IN ('done','failed') AND (o.lead_id = :l$same)
              ORDER BY o.id DESC LIMIT 1",
            $p
        );
        if ($last === null || $last['status'] !== 'failed') {
            return null;
        }
        $why = (string)((Json::decode($last['result_json']) ?? [])['reason'] ?? '');
        if ($why === 'opted_out') {
            return $why;
        }
        if ($why === 'no_mobile_in_dentally') {
            $since = $last['claimed_at'] ?? '1970-01-01 00:00:00';
            $pushed = (int)Db::val("SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND action = 'push_dentally' AND status = 'done' AND completed_at > :t", ['l' => (int)$lead['id'], 't' => $since]);
            return $pushed > 0 ? null : $why;
        }
        return null;
    }

    /** SQL for "this sign-up or another with the same mobile" (outbox o JOIN `lead` l). @return array{0:string, 1:array<string,mixed>} */
    private static function samePerson(array $lead): array
    {
        $p = ['l' => (int)$lead['id']];
        $same = '';
        if ($lead['phone_hmac'] !== null && (int)$lead['is_practice'] === 0) {
            $same = ' OR (l.phone_hmac = :ph AND l.is_practice = 0 AND l.erased_at IS NULL)';
            $p['ph'] = $lead['phone_hmac'];
        }
        return [$same, $p];
    }

    /**
     * Staff texts for this person: this sign-up and any other with the same mobile.
     * @return array{sent:int, waiting:int}
     */
    public static function counts(array $lead): array
    {
        [$same, $p] = self::samePerson($lead);
        $rows = Db::all(
            "SELECT o.status, COUNT(*) AS n FROM outbox o JOIN `lead` l ON l.id = o.lead_id
              WHERE o.action = 'staff_text' AND o.status IN ('queued','claimed','done') AND (o.lead_id = :l$same)
              GROUP BY o.status",
            $p
        );
        $out = ['sent' => 0, 'waiting' => 0];
        foreach ($rows as $row) {
            $out[$row['status'] === 'done' ? 'sent' : 'waiting'] += (int)$row['n'];
        }
        return $out;
    }

    /**
     * Texts that went before the Lead Desk (V1.2 B5): the old tracker's opener (the one-text slot the import took as
     * sent) and the texts its history kept as notes ("Text in the old tracker (sent): …"), not the ones it says never
     * went. Imported staff texts that were sent are already in counts()['sent'] (as Sent rows), so they are not here.
     * Shown in the counter only: the 3-per-person limit stays on texts from here, as before.
     */
    public static function earlier(array $lead): int
    {
        $n = (int)Db::val(
            "SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND action = 'send_text' AND status = 'done' AND result_json LIKE :imp",
            ['l' => (int)$lead['id'], 'imp' => '%"imported":true%']
        );
        $notes = Db::all(
            "SELECT text_enc FROM activity WHERE lead_id = :l AND kind = 'note' AND text_enc IS NOT NULL AND meta_json LIKE :imp LIMIT 200",
            ['l' => (int)$lead['id'], 'imp' => '%"imported":true%']
        );
        foreach ($notes as $a) {
            $t = Views::open((string)$a['text_enc'], 'note', (int)$lead['id'], null, false);
            if ($t !== null && preg_match('/^Text in the old tracker\b/i', $t)
                && !preg_match('/^Text in the old tracker \([^)]*\b(fail|failed|queued|waiting|cancel|cancelled|blocked|not sent|never|draft|pending|error)\b/i', $t)) {
                $n++;
            }
        }
        return $n;
    }

    /** The approved text templates, filled for this person. @return list<array{key:string, name:string, body:string}> */
    public static function templates(array $lead): array
    {
        $out = [];
        foreach (Templates::approved('sms') as $t) {
            if (in_array($t['template_key'], self::TEMPLATES, true)) {
                $out[] = ['key' => (string)$t['template_key'], 'name' => (string)$t['name'], 'body' => Templates::render($t, $lead)['body']];
            }
        }
        return $out;
    }

    /**
     * The person page's "Send a text" panel (LeadDetail.lead.texts, CONTRACT §9.4).
     * @return array<string,mixed>
     */
    public static function panel(array $lead, int $viewerId, bool $viewerIsOwner): array
    {
        $practice = (int)$lead['is_practice'] === 1;
        $rows = Db::all("SELECT * FROM outbox WHERE lead_id = :l AND action = 'staff_text' ORDER BY id DESC LIMIT 20", ['l' => (int)$lead['id']]);
        $c = self::counts($lead);
        $cap = self::cap();
        $block = self::block($lead);
        $waiting = $c['waiting'] > 0; // per person (this sign-up or another with the same mobile), like queue()
        if ($block === null && $waiting) {
            $block = ['code' => 'already_waiting', 'text' => self::REASON['already_waiting']];
        }
        $capped = !$practice && $c['sent'] + $c['waiting'] >= $cap;
        if ($block === null && $capped) {
            $block = ['code' => 'cap_reached', 'text' => ($c['sent'] + $c['waiting']) . ' ' . self::REASON['cap_reached']];
        }
        $canOverride = $block !== null && $block['code'] === 'cap_reached' && $viewerIsOwner;
        if ($canOverride) {
            // Hamza reads this above his own "Send anyway (owner)".
            $block['text'] = ($c['sent'] + $c['waiting']) . ' texts already sent. Texts cost money: send another only if it is really needed.';
        }
        $win = CallingWindow::textStatus(); // texts: from 11:00 on a Sunday
        // V1.2 D6: one rule on every card: blocked, with the reason, until the details are in Dentally and inside
        // texting hours. Outside the hours the button says when it opens (the owner's cap override waits too).
        if (($block === null || $canOverride) && !$win['open'] && !$practice) {
            $at = $win['opens_at'] === null ? null : Clock::parseIso((string)$win['opens_at']);
            $block = ['code' => 'outside_hours', 'text' => 'Texts only go ' . $win['start'] . '–' . $win['end'] . ' (Sundays from 11:00).'
                . ($at === null ? '' : ' Text opens at ' . CallingWindow::whenWords($at) . '.')];
            $canOverride = false;
        }
        return [
            'allowed' => $block === null || $canOverride,
            'blocked' => $block,
            'can_override' => $canOverride,
            'practice' => $practice,
            'cap' => $cap,
            'sent' => $c['sent'],
            'waiting' => $c['waiting'],
            // V1.2 B5: texts that went before the Lead Desk (the old tracker), shown in the counter, not in the limit.
            'earlier' => $practice ? 0 : self::earlier($lead),
            'window' => ['open' => $win['open'], 'start' => $win['start'], 'end' => $win['end']],
            'paused' => (bool)Settings::get('claude_paused', false),
            'templates' => $block === null || $canOverride ? self::templates($lead) : [],
            'items' => array_map(static fn($r) => self::item($r, $viewerId, $viewerIsOwner), $rows),
        ];
    }

    /** One text on the person page: Waiting to send → Sent, or Not sent + reason. */
    public static function item(array $r, int $viewerId, bool $viewerIsOwner): array
    {
        $result = Json::decode($r['result_json']) ?? [];
        $status = match ($r['status']) {
            'done' => 'sent',
            'claimed' => 'sending',
            'queued' => 'waiting',
            default => 'not_sent',
        };
        $reason = null;
        if ($status === 'not_sent') {
            $code = $r['status'] === 'failed' ? (string)($result['reason'] ?? 'other') : (string)($r['cancel_reason'] ?? 'not_needed');
            $reason = self::REASON[$code] ?? self::REASON['not_needed'];
        }
        $nb = Clock::fromDb($r['not_before']);
        $label = match ($status) {
            'sent' => 'Sent ' . Hours::dayTime(Clock::fromDb($r['completed_at']) ?? Clock::now()),
            'sending' => 'Sending now (Claude has it)',
            'waiting' => 'Waiting to send' . ((int)$r['attempts'] > 0 ? ' (Claude will try again)' : ($nb !== null && $nb > Clock::now()->modify('+1 minute') ? ' · goes after ' . Hours::dayTime($nb) : '')),
            default => 'Not sent',
        };
        $by = Views::actorFromTag($r['created_by']);
        $mine = $r['created_by'] === (string)$viewerId;
        return [
            'id' => $r['public_id'],
            'status' => $status,
            'label' => $label,
            'reason' => $reason,
            'body' => $r['body_enc'] === null ? null : Crypto::decrypt($r['body_enc']),
            'template_key' => $r['template_key'],
            'by' => $by,
            'at' => Clock::iso($r['created_at']),
            'sent_at' => $status === 'sent' ? ($result['sent_at'] ?? Clock::iso($r['completed_at'])) : null,
            'override' => $r['override_by'] !== null,
            'can_cancel' => $r['status'] === 'queued' && $r['claimed_at'] === null && ($mine || $viewerIsOwner),
        ];
    }

    /**
     * POST /api/leads/{id}/texts. Runs inside the caller's transaction with this sign-up and every
     * other with the same mobile locked (MessageController::text), so "one waiting at a time" and the
     * cap hold per person even when two people click at once.
     * @param array{id:int|string, name:string} $user
     * @return array<string,mixed> {text, practice_text?}
     */
    public static function queue(array $lead, string $rawBody, ?string $templateKey, bool $override, array $user, bool $isOwner, array $session): array
    {
        if ($templateKey !== null && !in_array($templateKey, self::TEMPLATES, true)) {
            throw HttpError::validation(['template_key' => 'X1 to X6 (approved text templates only).']);
        }
        $body = self::normalise($rawBody);
        if (mb_strlen($rawBody) > 1000) {
            throw HttpError::validation(['body' => 'Too long: ' . self::MAX_CHARS . ' characters at most.']);
        }
        $block = self::block($lead);
        if ($block !== null) {
            throw HttpError::rule('text_blocked', $block['text'], ['reason' => $block['code']]);
        }
        $practice = (int)$lead['is_practice'] === 1;
        if (self::counts($lead)['waiting'] > 0) { // per person: this sign-up or another with the same mobile
            throw HttpError::rule('text_blocked', self::REASON['already_waiting'], ['reason' => 'already_waiting']);
        }
        foreach (self::templates($lead) as $t) {
            // "Write my own" sent untouched would be a paid text that only says hello.
            if ($t['key'] === 'X6' && $body !== '' && self::normalise($t['body']) === $body) {
                throw HttpError::validation(['body' => 'Write your message after the greeting.']);
            }
        }
        $problems = HouseRules::smsProblems($body, self::wordingOf($body, $lead));
        if ($problems === [] && self::mentionsOtherPractice($lead, $body)) {
            // The staff-only "also a patient at" name: never in a message. Never say which name.
            $problems = [['code' => 'blocked_name', 'message' => HouseRules::MSG_BLOCKED]];
        }
        if ($problems !== []) {
            throw new HttpError(400, 'validation_failed', $problems[0]['message'], ['fields' => ['body' => $problems[0]['message']], 'problems' => $problems]);
        }
        $c = self::counts($lead);
        $used = $c['sent'] + $c['waiting'];
        $overrideBy = null;
        if (!$practice && $used >= self::cap()) {
            if (!$override) {
                throw HttpError::rule('text_cap', $used . ' ' . self::REASON['cap_reached'], ['reason' => 'cap_reached', 'can_override' => $isOwner, 'sent' => $c['sent']]);
            }
            if (!$isOwner) {
                throw HttpError::forbidden('Only Hamza can send another text.');
            }
            \KD\Auth\SessionManager::requireReauth($session, 'Enter your password or code to send another text.');
            $overrideBy = (string)$user['id'];
        }
        $chars = HouseRules::gsm7Length($body);
        if ($practice) {
            // M16: every check runs, nothing reaches Claude or Dentally.
            Activity::add((int)$lead['id'], 'text', ['template_key' => $templateKey, 'text' => $body, 'meta' => ['label' => 'Practice text: nothing was sent', 'chars' => $chars]]);
            return ['text' => null, 'practice_text' => 'Practice: nothing is sent. For a real person this text waits for Claude, who sends it through Dentally between 08:00 and 21:00.'];
        }
        // L6, no bulk messaging: at most texts.per_hour (default 20) queued per staff member per clock hour.
        // Counted inside this transaction, so a refused one is not counted and two at once can't both pass.
        $perHour = max(1, (int)\KD\Core\Config::get('texts.per_hour', self::PER_HOUR_DEFAULT));
        [$ok, , $retry] = \KD\Core\RateLimiter::hit('texts:' . $user['id'], $perHour, 3600);
        if (!$ok) {
            throw new HttpError(429, 'rate_limited', 'That is a lot of texts in an hour. Texts cost money: ' . ($isOwner ? 'try again later.' : 'ask Hamza.'), ['retry_after' => $retry], ['Retry-After' => (string)$retry]);
        }
        $id = self::insert($lead, $body, $templateKey, Actor::current()->tag(), $overrideBy);
        $pub = (string)Db::val('SELECT public_id FROM outbox WHERE id = :id', ['id' => $id]);
        Activity::add((int)$lead['id'], 'text', ['template_key' => $templateKey, 'text' => $body, 'meta' => [
            'label' => 'Text queued for Claude to send through Dentally' . ($overrideBy !== null ? ' (over the limit, Hamza allowed it)' : ''),
            'outbox' => $pub, 'chars' => $chars,
        ]]);
        $row = Db::one('SELECT * FROM outbox WHERE id = :id', ['id' => $id]);
        return ['text' => self::item($row, (int)$user['id'], $isOwner)];
    }

    /**
     * Write one staff_text row (queued, or done for a text the prototype already sent), audited with
     * the words hidden, and change-fed without them. Callers have run the checks.
     * @param array{sent_at?:?\DateTimeImmutable, queued_at?:?\DateTimeImmutable, imported?:bool} $o
     */
    public static function insert(array $lead, string $body, ?string $templateKey, ?string $createdBy, ?string $overrideBy, array $o = []): int
    {
        $pub = Ulid::new();
        $chars = HouseRules::gsm7Length($body);
        $sent = $o['sent_at'] ?? null;
        $id = Db::insert('outbox', [
            'public_id' => $pub,
            'lead_id' => (int)$lead['id'],
            'person_id' => null,
            'action' => 'staff_text',
            'template_key' => $templateKey,
            'payload_json' => Json::encode(['chars' => $chars, 'override' => $overrideBy !== null] + (($o['imported'] ?? false) ? ['imported' => true] : [])),
            'body_enc' => Crypto::encrypt($body),
            'idempotency_key' => substr('staff_text:' . $lead['public_id'] . ':' . $pub, 0, 80),
            'created_at' => Clock::db($o['queued_at'] ?? null),
            'created_by' => $createdBy,
            'override_by' => $overrideBy,
            'not_before' => Clock::db(),
            'status' => $sent === null ? 'queued' : 'done',
            'completed_at' => $sent === null ? null : Clock::db($sent),
            'result_json' => $sent === null ? null : Json::encode(['result' => 'sent', 'sent_at' => Clock::isoOf($sent), 'provider_ref' => null, 'imported' => true]),
        ]);
        Audit::record($sent === null ? 'text_queue' : 'text_import_sent', 'outbox', $pub, null, [
            'action' => 'staff_text', 'template_key' => $templateKey, 'chars' => $chars, 'override' => $overrideBy !== null, 'body' => $body,
        ], ['lead_id' => (int)$lead['id'], 'reason' => $overrideBy !== null ? 'Owner sent a text over the ' . self::cap() . '-text limit' : (($o['imported'] ?? false) ? 'Claude (import)' : null)]);
        if ($sent === null && (int)$lead['is_practice'] === 0) {
            ChangeFeed::record('outbox', $pub, 'queued', ['action' => 'staff_text', 'template_key' => $templateKey, 'lead_id' => $lead['public_id']]);
        }
        return $id;
    }

    /** POST /api/texts/{id}/cancel: only while still waiting (Claude hasn't claimed it), by its author or the owner. */
    public static function cancelByStaff(string $publicId, int $userId, bool $isOwner): array
    {
        $r = Db::one("SELECT * FROM outbox WHERE public_id = :p AND action = 'staff_text' FOR UPDATE", ['p' => $publicId]);
        if ($r === null) {
            throw HttpError::notFound('No such text.');
        }
        if ($r['created_by'] !== (string)$userId && !$isOwner) {
            throw HttpError::forbidden('Only the person who wrote it, or Hamza, can cancel it.');
        }
        if ($r['status'] !== 'queued') {
            throw HttpError::rule('not_allowed_now', $r['status'] === 'claimed' ? 'Too late: Claude is sending it now.' : 'This text is no longer waiting.');
        }
        if ($r['claimed_at'] !== null) {
            // Claude was handed it once already (and may have sent it before its lease ran out).
            throw HttpError::rule('not_allowed_now', 'Too late: Claude already had it, so it may have gone. Claude checks Dentally before sending it again.');
        }
        Outbox::cancel($r, 'cancelled_by_staff');
        Activity::add((int)$r['lead_id'], 'text', ['template_key' => $r['template_key'], 'meta' => ['label' => 'Text cancelled before it went', 'outbox' => $r['public_id']]]);
        return self::item(Db::one('SELECT * FROM outbox WHERE id = :id', ['id' => (int)$r['id']]), $userId, $isOwner);
    }

    /** The timeline line when Claude or a rule stops a text. */
    public static function notSentActivity(array $item, string $code): void
    {
        if ($item['lead_id'] === null) {
            return;
        }
        Activity::add((int)$item['lead_id'], 'text', ['template_key' => $item['template_key'], 'actor' => Actor::current(), 'meta' => [
            'label' => 'Text not sent: ' . rtrim(self::REASON[$code] ?? self::REASON['other'], '.'),
            'outbox' => $item['public_id'],
        ]]);
    }
}
