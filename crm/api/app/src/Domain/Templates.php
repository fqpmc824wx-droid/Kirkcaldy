<?php
declare(strict_types=1);

namespace KD\Domain;

use DateTimeImmutable;
use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Http\HttpError;

/**
 * Approved wording (§12) and its merge fields (§12.3, §12.5). Patient-facing text
 * only ever comes from an approved template; the server fills the merge fields.
 *
 * Until the self-serve link ships (setting self_serve_live = false):
 *  - {link_line} is empty;
 *  - in emails the sentence that carries {link} is replaced by "Just reply to this email."
 *    (and a following "Or simply reply to this email." is dropped);
 *  - T1 is not rendered: Claude sends its own approved leadText() wording (§12.7).
 */
final class Templates
{
    public const SIGNUP_WHERE = [
        'facebook' => 'on Facebook', 'instagram' => 'on Instagram', 'fbgroups' => 'on Facebook', 'website' => 'on our website',
        'leaflet' => 'from our leaflet', 'banner' => 'from our banner', 'phone' => 'over the phone', 'walk_in' => 'in person',
        'word_of_mouth' => '', 'other' => '',
    ];

    /** @return array<string,mixed> */
    public static function get(string $key): array
    {
        $t = Db::one("SELECT * FROM template WHERE template_key = :k AND status = 'approved'", ['k' => $key]);
        if ($t === null) {
            throw HttpError::rule('not_allowed_now', 'That message isn\'t an approved template.');
        }
        return $t;
    }

    public static function linkLive(): bool
    {
        return (bool)Settings::get('self_serve_live', false);
    }

    /**
     * Fill a template for a lead.
     * @param array{me?:?string, callback_at?:?DateTimeImmutable, answer_key?:?string, link?:?string, code?:?string} $ctx
     * @param list<array<string,mixed>>|null $persons
     * @return array{subject:?string, body:string}
     */
    public static function render(array $tpl, array $lead, ?array $persons = null, array $ctx = []): array
    {
        $persons ??= Household::personsOf((int)$lead['id']);
        $main = null;
        foreach ($persons as $p) {
            if ($p['role'] === 'main') {
                $main = $p;
            }
        }
        $live = self::linkLive();
        $body = (string)$tpl['body'];
        if (!$live) {
            $body = self::dropLink($body, (string)$tpl['channel']);
        }
        $answer = '';
        if (str_contains($body, '{approved_answer}')) {
            $ak = $ctx['answer_key'] ?? null;
            if (!is_string($ak) || !str_starts_with($ak, 'Q_')) {
                throw HttpError::validation(['answer_key' => 'Choose an approved answer.']);
            }
            $answer = self::render(self::get($ak), $lead, $persons, $ctx)['body'];
        }
        $cb = $ctx['callback_at'] ?? ($lead['next_step_type'] === 'callback' ? Clock::fromDb($lead['next_step_at']) : null);
        $family = Household::familyOwed($lead, $persons);
        $vars = [
            '{first}' => (string)$lead['first_name'],
            '{me}' => (string)($ctx['me'] ?? 'the team'),
            '{family_line}' => $family ? ", plus the name and date of birth of each family member you'd like added" : '',
            '{link_line}' => $live && isset($ctx['link']) ? ', or fill them in here: ' . $ctx['link'] : '',
            '{link}' => (string)($ctx['link'] ?? ''),
            '{code}' => (string)($ctx['code'] ?? ''),
            '{family_words}' => Household::familyWords($lead, $persons),
            '{family_names}' => Household::familyNames($persons),
            '{callback_when}' => $cb === null ? '{callback_when}' : Hours::callbackWhen($cb), // compose refuses W3/W3B without a call-back
            '{approved_answer}' => $answer,
            '{signup_where}' => self::SIGNUP_WHERE[$lead['source']] ?? '',
            '{missing}' => Household::missingWords($lead, $persons),
            '{last}' => (string)($main['last_name'] ?? ''),
            '{postcode}' => (string)($main['postcode'] ?? $lead['postcode'] ?? ''),
        ];
        $out = strtr($body, $vars);
        $out = preg_replace('/ {2,}/', ' ', $out) ?? $out;
        $out = preg_replace('/ ([.,!?])/', '$1', $out) ?? $out;
        $subject = $tpl['subject'] === null ? null : strtr((string)$tpl['subject'], $vars);
        return ['subject' => $subject, 'body' => $out];
    }

    /** Remove the sentence carrying {link} (and {link_line}) while the link isn't live. */
    public static function dropLink(string $body, string $channel): string
    {
        $body = str_replace('{link_line}', '', $body);
        if (!str_contains($body, '{link}')) {
            return $body;
        }
        $lines = explode("\n", $body);
        foreach ($lines as $i => $line) {
            if (!str_contains($line, '{link}')) {
                continue;
            }
            $sentences = preg_split('/(?<=[.!?])\s+/', $line) ?: [$line];
            $out = [];
            $replaced = false;
            foreach ($sentences as $s) {
                if (str_contains($s, '{link}')) {
                    if ($channel === 'email') {
                        $out[] = 'Just reply to this email.';
                    }
                    $replaced = true;
                    continue;
                }
                if ($replaced && preg_match('/^Or simply reply to this email\.?$/', trim($s))) {
                    continue;
                }
                $out[] = $s;
            }
            $lines[$i] = implode(' ', $out);
        }
        return implode("\n", $lines);
    }

    /** wa.me link for an E.164 number and a message. */
    public static function waUrl(string $e164, string $text): string
    {
        return 'https://wa.me/' . ltrim($e164, '+') . '?text=' . rawurlencode($text);
    }

    public static function mailtoUrl(string $to, ?string $subject, string $body): string
    {
        return 'mailto:' . rawurlencode($to) . '?subject=' . rawurlencode((string)$subject) . '&body=' . rawurlencode($body);
    }

    /** @return list<array<string,mixed>> approved templates (never blocked terms) */
    public static function approved(?string $channel = null): array
    {
        $p = [];
        $w = "status = 'approved'";
        if ($channel !== null && $channel !== '') {
            $w .= ' AND channel = :c';
            $p['c'] = $channel;
        }
        return Db::all("SELECT * FROM template WHERE $w ORDER BY sort_order, id", $p);
    }
}
