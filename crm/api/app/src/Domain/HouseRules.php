<?php
declare(strict_types=1);

namespace KD\Domain;

use KD\Core\Db;

/**
 * The house-rules checker (§12.6, plus the owner's 14 Nov wording rule). It checks the
 * literal template text: merge-field values are exempt. Blocked names come from the
 * owner's server-side list and are never echoed back (only "This mentions a name we
 * don't use.").
 */
final class HouseRules
{
    public const MSG_DATES = "No dates or months. Say 'as soon as we open'.";
    public const MSG_BANNED = 'We never say this (house rules).';
    public const MSG_TEXT = 'Texts cost money and our numbers can\'t receive texts. Use WhatsApp or email.';
    public const MSG_PRICE = 'No prices in messages.';
    public const MSG_PRIVATE = 'Private only if they ask.';
    public const MSG_BLOCKED = 'This mentions a name we don\'t use.';
    public const MSG_NHS = "Say only 'a new NHS dental practice, opening soon'.";
    public const MSG_WA_LONG = 'Too long for one WhatsApp screen.';
    public const MSG_SMS_LONG = 'Over one text: costs double.';
    public const MSG_SMS_CHARS = 'Plain characters only in the text (no emoji): one text.';

    public const FIRST_CONTACT_USES = ['after_no_answer', 'details_request', 'family', 'callback', 'all_done'];

    private const GSM7 = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà^{}\\[~]|€";

    /**
     * @return list<array{code:string, message:string}>
     */
    public static function check(string $text, ?string $useKey = null, ?string $channel = null, bool $withBlocked = true): array
    {
        $problems = [];
        $add = static function (string $code, string $msg) use (&$problems): void {
            foreach ($problems as $p) {
                if ($p['code'] === $code) {
                    return;
                }
            }
            $problems[] = ['code' => $code, 'message' => $msg];
        };
        $t = $text;

        // Dates and months.
        $months = '/\b(January|February|April|June|July|August|September|October|November|December)\b/i';
        $months3 = '/\b(Jan|Feb|Mar|Apr|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)\b/';
        $mayMarch = '/\b(in|of|from|until|by)\s+(May|March)\b|\b(May|March)\s+\d|\d\s*(May|March)\b/i';
        $weekdays = '/\b(Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday)\b/i';
        $weekdays3 = '/\b(Mon|Tue|Tues|Wed|Thu|Thur|Thurs|Fri|Sat|Sun)\b/';
        // "the 1st line of your address" and "Flat 2/1" (Scottish flat numbers) are not dates.
        $ordinal = '/\b([1-9]|[12]\d|3[01])(st|nd|rd|th)\b(?!\s+(line|floor|flat|door))/i';
        $numDate = '/(?<!flat )\b\d{1,2}[\/.\-]\d{1,2}\b/i';
        $year = '/\b20\d\d\b/';
        foreach ([$months, $months3, $mayMarch, $weekdays, $weekdays3, $ordinal, $numDate, $year] as $re) {
            if (preg_match($re, $t)) {
                $add('dates', self::MSG_DATES);
            }
        }
        if (preg_match('/\bopening (on|in|at)\b|\bopen (on|from)\b|\bopens on\b|\bwe open in\b|\blaunch date\b|\bcountdown\b/i', $t)) {
            $add('dates', self::MSG_DATES);
        }

        // Banned NHS and registration wording (owner, 14 Nov).
        $banned = '/\btaking on\b|\baccepting\b[^.!?]*\bpatients\b|\bregistering\b|\bget you registered\b|\bregister you\b|'
            . '\blimited (places|spaces)\b|\bfirst come\b|\bfirst served\b|\bguaranteed\b|\bNHS patients welcome\b|'
            . '\bfind an NHS dentist\b|\bNHS waiting list\b/i';
        if (preg_match($banned, $t)) {
            $add('banned', self::MSG_BANNED);
        }
        // "NHS" only as "a new NHS dental practice, opening soon".
        $rest = preg_replace('/new NHS dental practice,? opening soon/i', '', $t) ?? $t;
        if (preg_match('/\bNHS\b/i', $rest)) {
            $add('nhs_wording', self::MSG_NHS);
        }

        if (preg_match('/\btext us\b|\btext me\b|\bsend us a text\b|\breply to our text\b|\breply to this text\b/i', $t)) {
            $add('texting', self::MSG_TEXT);
        }
        if (preg_match('/£\s?\d|\bprices?\b|\bcost of treatment\b/i', $t)) {
            $add('price', self::MSG_PRICE);
        }
        if ($useKey !== null && in_array($useKey, self::FIRST_CONTACT_USES, true) && preg_match('/private/i', $t)) {
            $add('private', self::MSG_PRIVATE);
        }
        if ($withBlocked && self::mentionsBlocked($t)) {
            $add('blocked_name', self::MSG_BLOCKED);
        }
        if ($channel === 'whatsapp' && mb_strlen($t) > 600) {
            $add('too_long', self::MSG_WA_LONG);
        }
        if ($channel === 'text_record') {
            $sample = str_replace('{code}', 'ABCDEFGHJK', $t);
            if (!self::isGsm7($sample)) {
                $add('sms_chars', self::MSG_SMS_CHARS);
            } elseif (self::gsm7Length($sample) > 160) {
                $add('too_long', self::MSG_SMS_LONG);
            }
        }
        return $problems;
    }

    /**
     * A staff text (§12.2 plus the 14 Nov decision): one paid text = at most 160 plain characters
     * (printable ASCII except the backtick, plus £ and line breaks: all GSM-7, so one text), no emoji,
     * the whole wording rule above, and the prototype's stricter text rules (no "register", "limited",
     * "guarantee", "accepting", "first come", "private" or a month in a text at all). $text is already
     * normalised (Texts::normalise). $wording is the same text with the person's own first name in the
     * greeting exempted (Texts::wordingOf: June, April, Jan); length and characters are checked on $text.
     * The wording is also checked flattened, so spacing tricks don't get past it: runs of spaces and line
     * breaks become one space, a hyphen or dot between words becomes a space ("first-come, first-served"),
     * and spaced or dotted single letters join up ("N.H.S.", "N H S").
     * @return list<array{code:string, message:string}>
     */
    public static function smsProblems(string $text, ?string $wording = null): array
    {
        $wording ??= $text;
        if (trim($text) === '') {
            return [['code' => 'empty', 'message' => 'Write the message first.']];
        }
        $out = [];
        if (!preg_match('/^[\x20-\x5F\x61-\x7E\n£]*$/u', $text)) {
            preg_match_all('/[^\x20-\x5F\x61-\x7E\n£]/u', $text, $m);
            $bad = implode(' ', array_slice(array_values(array_unique($m[0])), 0, 5));
            $out[] = ['code' => 'sms_chars', 'message' => "Plain letters only: take out $bad (special characters double the cost)."];
        } elseif (($n = self::gsm7Length($text)) > Texts::MAX_CHARS) {
            $out[] = ['code' => 'too_long', 'message' => "Too long: $n of " . Texts::MAX_CHARS . ' characters (it would cost two texts).'];
        }
        $flat = preg_replace('/\s+/', ' ', $wording) ?? $wording;
        $flat = preg_replace('/(?<=[A-Za-z])[-.](?=[A-Za-z]{2})/', ' ', $flat) ?? $flat;
        $flat = preg_replace('/(?<=\b[A-Za-z])[.\s](?=[A-Za-z]\b)/', '', $flat) ?? $flat;
        foreach ([$wording, $flat] as $w) {
            foreach (self::check($w, 'staff_text') as $p) {
                if (!in_array($p['code'], array_column($out, 'code'), true)) {
                    $out[] = $p;
                }
            }
        }
        $codes = array_column($out, 'code');
        // The prototype's SMS_BANNED words (lead-desk.html), in a text at all.
        if (!in_array('banned', $codes, true) && preg_match('/\bregist|\blimited\b|\bguarantee|\baccepting\b|\bfirst come\b|\bfirst served\b/i', $flat)) {
            $out[] = ['code' => 'banned', 'message' => self::MSG_BANNED];
        }
        if (!in_array('dates', $codes, true) && preg_match('/\bopening (on|in|date)\b|\b(january|february|march)\b|\b(jan|feb|mar|apr|jun|jul|aug|sept?|oct|nov|dec)\b/i', $flat)) {
            $out[] = ['code' => 'dates', 'message' => self::MSG_DATES];
        }
        if (preg_match('/\bprivate(ly)?\b/i', $flat)) {
            $out[] = ['code' => 'private', 'message' => 'Private only if they ask, and never in a text: say it on a call or WhatsApp.'];
        }
        return $out;
    }

    /** True if the text mentions a blocked name or phrase (owner's list). Never say which. */
    public static function mentionsBlocked(string $text): bool
    {
        $terms = array_map('strval', array_column(Db::all('SELECT term FROM blocked_term'), 'term'));
        foreach ($terms as $term) {
            if ($term !== '' && mb_stripos($text, $term) !== false) {
                return true;
            }
        }
        return false;
    }

    public static function isGsm7(string $s): bool
    {
        foreach (mb_str_split($s) as $ch) {
            if (mb_strpos(self::GSM7, $ch) === false) {
                return false;
            }
        }
        return true;
    }

    /** Characters counted the GSM-7 way (the extension table costs two). */
    public static function gsm7Length(string $s): int
    {
        $n = 0;
        foreach (mb_str_split($s) as $ch) {
            $n += mb_strpos('^{}\\[~]|€', $ch) !== false ? 2 : 1;
        }
        return $n;
    }
}
