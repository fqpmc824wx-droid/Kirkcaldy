<?php
declare(strict_types=1);

namespace KD\Domain;

use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Schema;

/**
 * "What they've told us" (V1.2 F1, migration 0025) and the old tracker's checks (F3).
 *
 *   lead.told_us_enc        NOT the chat: one short line PER CHANNEL the person actually used (Hamza 10:00), as a
 *                           JSON object channel => {text, at, by}, e.g. whatsapp => "Sent DOB + address, will send
 *                           the kids' names later." Each line is overwritten when that channel is updated; a
 *                           blank line removes it. told_us_at / told_us_by say when and who last changed any line
 *                           ('claude' or a user id, read with Views::actorFromTag); the Calls card uses them for
 *                           "check the inboxes first" (F2) without opening the note.
 *   lead.tracker_checks_enc the old tracker's "needs" items the Lead Desk can't work out itself (for example
 *                           "CONFIRM NAME (could be Rachel Lindsay)"), as a JSON list, shown under Still needed.
 *
 * Both are bound encrypted values (Crypto::BOUND), personal fields in the audit, name-only in the change feed,
 * blanked on erasure (Erase::PLAN) and in the single-person export. No line holds NHS wording, a blocked name (the
 * owner's list: other practices, the group), the person's other practice or health details.
 */
final class ToldUs
{
    /** channel => label, in the order the lines are shown. */
    public const CHANNELS = ['whatsapp' => 'WhatsApp', 'messenger' => 'Messenger', 'text' => 'Text (Dentally)', 'email' => 'Email', 'call' => 'Calls'];
    public const MAX = 600; // 7 Dec: room for the card format (status · last | Gave: … | Asked: … | Said: …)
    public const MAX_CHECKS = 10;
    public const MAX_CHECK = 200;
    /** How old the note may be before the Calls card says "check the inboxes first" (F2). */
    public const STALE_DAYS = 2;

    public const MSG_BLOCKED = 'Leave out other practice and group names, and wording we never use.';
    public const MSG_HEALTH = 'No health details here.';
    public const MSG_LONG = 'Keep it under 600 characters.';
    public const MSG_SHAPE = 'An object of channel: line (whatsapp, messenger, text, email, call); null or "" removes a line.';

    /** The old tracker's needs the Lead Desk already works out from the household (Still needed): not copied. */
    private const COMPUTED = '/^(dob|d\.?o\.?b\.?|date of birth|dates of birth|birthday|address|addresses|first line( of address)?|postcode|'
        . 'family|family members?|family names?|family details|names? and dobs?|dob and address|address and dob|details|all details)s?$/i';

    public static function ready(): bool
    {
        return Schema::hasColumn('lead', 'told_us_enc');
    }

    /** One line: trimmed, every run of white space (line breaks too) squashed to one space. "" → null. */
    public static function clean(string $v): ?string
    {
        $v = trim(preg_replace('/\s+/u', ' ', $v) ?? $v);
        return $v === '' ? null : $v;
    }

    /** Why this line can't be saved for this lead, or null if it can. */
    public static function problem(string $text, array $lead): ?string
    {
        if (mb_strlen($text) > self::MAX) {
            return self::MSG_LONG;
        }
        if (preg_match('/\bN\.?\s?H\.?\s?S\b/i', $text) || HouseRules::mentionsBlocked($text) || Texts::mentionsOtherPractice($lead, $text)) {
            return self::MSG_BLOCKED;
        }
        if (\KD\Controllers\PeopleController::looksLikeHealth($text)) {
            return self::MSG_HEALTH;
        }
        return null;
    }

    /**
     * Parse an incoming {channel: line|null|""} object. Returns [changes, errors]: changes channel => ?string
     * (null removes the line), errors "told_us.<channel>" => message. A non-object is one error under "told_us".
     * @return array{0:array<string,?string>, 1:array<string,string>}
     */
    public static function parse(mixed $in, array $lead, string $k = 'told_us'): array
    {
        if (!is_array($in) || ($in !== [] && array_is_list($in))) {
            return [[], [$k => self::MSG_SHAPE]];
        }
        $changes = [];
        $errors = [];
        foreach ($in as $ch => $v) {
            $ch = (string)$ch;
            if (!isset(self::CHANNELS[$ch])) {
                $errors["$k.$ch"] = 'Unknown channel: whatsapp, messenger, text, email or call.';
                continue;
            }
            if ($v !== null && !is_string($v)) {
                $errors["$k.$ch"] = 'Text or null.';
                continue;
            }
            $v = $v === null ? null : self::clean($v);
            if ($v !== null && ($p = self::problem($v, $lead)) !== null) {
                $errors["$k.$ch"] = $p;
                continue;
            }
            $changes[$ch] = $v;
        }
        return [$changes, $errors];
    }

    /**
     * The stored lines: channel => {text, at (ISO), by (tag)}.
     * @return array<string,array{text:string, at:?string, by:?string}>
     */
    public static function lines(array $lead): array
    {
        if (($lead['told_us_enc'] ?? null) === null) {
            return [];
        }
        $json = Views::safely(static fn() => Crypto::openRow('lead', 'told_us_enc', $lead), 'what they\'ve told us', isset($lead['id']) ? (int)$lead['id'] : null, null);
        $data = $json === null ? null : json_decode($json, true);
        $out = [];
        foreach (self::CHANNELS as $ch => $_) {
            $l = is_array($data) ? ($data[$ch] ?? null) : null;
            if (is_array($l) && is_string($l['text'] ?? null) && $l['text'] !== '') {
                $out[$ch] = ['text' => $l['text'], 'at' => is_string($l['at'] ?? null) ? $l['at'] : null, 'by' => is_string($l['by'] ?? null) ? $l['by'] : null];
            }
        }
        return $out;
    }

    /**
     * Apply changes (channel => ?string) for $by ('claude' or a user id). Returns [columns to set, before, after]
     * (before/after: the plain lines as "Channel: text" strings, for the audit), or [] columns when nothing changes.
     * @param array<string,?string> $changes
     * @return array{0:array<string,mixed>, 1:?string, 2:?string}
     */
    public static function apply(array $lead, array $changes, string $by): array
    {
        $lines = self::lines($lead);
        $old = self::flat($lines);
        $now = Clock::now();
        $changed = false;
        foreach ($changes as $ch => $text) {
            $cur = $lines[$ch]['text'] ?? null;
            if ($cur === $text) {
                continue;
            }
            $changed = true;
            if ($text === null) {
                unset($lines[$ch]);
            } else {
                $lines[$ch] = ['text' => $text, 'at' => Clock::isoOf($now), 'by' => $by];
            }
        }
        if (!$changed) {
            return [[], $old, $old];
        }
        $ordered = array_intersect_key(array_replace(array_fill_keys(array_keys(self::CHANNELS), null), $lines), $lines);
        return [[
            'told_us_enc' => Crypto::field($ordered === [] ? null : (string)json_encode($ordered, JSON_UNESCAPED_UNICODE)),
            'told_us_at' => Clock::db($now),
            'told_us_by' => $by,
        ], $old, self::flat($ordered)];
    }

    /** @param array<string,array{text:string}> $lines */
    private static function flat(array $lines): ?string
    {
        $s = [];
        foreach ($lines as $ch => $l) {
            $s[] = self::CHANNELS[$ch] . ': ' . $l['text'];
        }
        return $s === [] ? null : implode("\n", $s);
    }

    /**
     * The note as screens show it (LeadDetailLead.told_us): {lines:[{channel, label, text, updated_at, updated_by}],
     * updated_at, updated_by, stale}. stale: no line, or nothing changed for STALE_DAYS (F2).
     * @return array<string,mixed>
     */
    public static function view(array $lead): array
    {
        $lines = self::lines($lead);
        $at = Clock::fromDb($lead['told_us_at'] ?? null);
        $out = [];
        foreach ($lines as $ch => $l) {
            $out[] = ['channel' => $ch, 'label' => self::CHANNELS[$ch], 'text' => $l['text'], 'updated_at' => $l['at'],
                'updated_by' => Views::actorFromTag($l['by'])];
        }
        return [
            'lines' => $out,
            'updated_at' => $out === [] ? null : Clock::isoOf($at),
            'updated_by' => $out === [] ? null : Views::actorFromTag(isset($lead['told_us_by']) ? (string)$lead['told_us_by'] : null),
            'stale' => $out === [] || $at === null || $at < Clock::now()->modify('-' . self::STALE_DAYS . ' days'),
        ];
    }

    /** @return list<string> */
    public static function checks(array $lead): array
    {
        if (($lead['tracker_checks_enc'] ?? null) === null) {
            return [];
        }
        $json = Views::safely(static fn() => Crypto::openRow('lead', 'tracker_checks_enc', $lead), 'old tracker checks', isset($lead['id']) ? (int)$lead['id'] : null, null);
        $list = $json === null ? null : json_decode($json, true);
        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /**
     * The old tracker's needs worth keeping: strings, trimmed, de-duplicated, without the ones the Lead Desk works
     * out itself (DOB, address, family), at most MAX_CHECKS of MAX_CHECK characters.
     * @return list<string>
     */
    public static function trackerChecks(mixed $needs): array
    {
        $out = [];
        foreach (is_array($needs) ? $needs : [] as $n) {
            if (!is_string($n)) {
                continue;
            }
            $n = trim(preg_replace('/\s+/u', ' ', $n) ?? '');
            if ($n === '' || preg_match(self::COMPUTED, rtrim($n, '.!?')) || preg_match('/\bN\.?\s?H\.?\s?S\b/i', $n) || HouseRules::mentionsBlocked($n)) {
                continue; // NHS wording or a blocked name (other practices, the group) is never shown to reception (E1)
            }
            $n = mb_substr($n, 0, self::MAX_CHECK);
            if (!in_array(mb_strtolower($n), array_map('mb_strtolower', $out), true)) {
                $out[] = $n;
            }
            if (count($out) >= self::MAX_CHECKS) {
                break;
            }
        }
        return $out;
    }

    /** @param list<string> $checks @return array<string,mixed> */
    public static function checkColumns(array $checks): array
    {
        return ['tracker_checks_enc' => Crypto::field($checks === [] ? null : (string)json_encode(array_values($checks), JSON_UNESCAPED_UNICODE))];
    }
}
