<?php
declare(strict_types=1);

namespace KD\Domain;

use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Schema;

/**
 * "Hold – don't call" (V1.2 B9, migration 0026): a per-person switch with a required reason, e.g. "Hamza to decide"
 * or "hearing impaired – text/email only".
 *
 *   lead.hold_at / hold_by  when and by whom it was switched on (NULL = not on hold).
 *   lead.hold_reason_enc    the reason, bound encrypted (Crypto::BOUND), a personal field in the audit, name-only in the
 *                           change feed, blanked on erasure (Erase::PLAN) and in the single-person export.
 *
 * Held people never appear in Calls (Queue::evaluate, so nor in claim-next or the counts), Ring today or Call-backs
 * today (Lists, HomeController); they are shown with an "On hold" pill on the person page and in People, and in the
 * People list "On hold". Staff switch it with PATCH /api/leads/{id} {hold: "reason"} and {hold: null}.
 */
final class Hold
{
    public const MAX = 120;
    public const MSG_REQUIRED = 'Say why they are on hold (for example "Hamza to decide").';
    public const MSG_LONG = 'Keep the reason short (under 120 characters).';
    public const MSG_HEALTH = 'No health details here: say how to contact them instead (for example "text or email only").';
    public const MSG_BLOCKED = 'Leave out other practice and group names, and wording we never use.';

    public static function ready(): bool
    {
        return Schema::hasColumn('lead', 'hold_at');
    }

    public static function on(array $lead): bool
    {
        return ($lead['hold_at'] ?? null) !== null;
    }

    /** " AND hold_at IS NULL" (with an optional table alias) once 0026 has run, else "". */
    public static function notHeldSql(string $alias = ''): string
    {
        return self::ready() ? ' AND ' . ($alias === '' ? '' : $alias . '.') . 'hold_at IS NULL' : '';
    }

    /**
     * Check an incoming {hold} value: a reason (switch on / change the reason) or null (switch off).
     * Returns [reason|null, error|null].
     * @return array{0:?string, 1:?string}
     */
    public static function parse(mixed $v, array $lead): array
    {
        if ($v === null || $v === false) {
            return [null, null];
        }
        if (!is_string($v)) {
            return [null, 'A reason (text) to put them on hold, or null to take it off.'];
        }
        $v = trim(preg_replace('/\s+/u', ' ', $v) ?? $v);
        if ($v === '') {
            return [null, self::MSG_REQUIRED];
        }
        if (mb_strlen($v) > self::MAX) {
            return [null, self::MSG_LONG];
        }
        if (preg_match('/\bN\.?\s?H\.?\s?S\b/i', $v) || HouseRules::mentionsBlocked($v) || Texts::mentionsOtherPractice($lead, $v)) {
            return [null, self::MSG_BLOCKED];
        }
        // "hearing impaired" is how to contact them (the spec's own example), not a health detail to refuse.
        $probe = preg_replace('/\bhearing[\s-]*(impaired|impairment|loss)\b|\bdeaf\b/i', '', $v) ?? $v;
        if (\KD\Controllers\PeopleController::looksLikeHealth($probe)) {
            return [null, self::MSG_HEALTH];
        }
        return [$v, null];
    }

    public static function reason(array $lead): ?string
    {
        if (($lead['hold_reason_enc'] ?? null) === null) {
            return null;
        }
        return Views::safely(static fn() => Crypto::openRow('lead', 'hold_reason_enc', $lead), 'hold reason', isset($lead['id']) ? (int)$lead['id'] : null);
    }

    /**
     * The columns to write for a new state, or [] when nothing changes. $reason null = off.
     * @return array<string,mixed>
     */
    public static function columns(array $lead, ?string $reason, string $by): array
    {
        if ($reason === null) {
            return self::on($lead) ? ['hold_at' => null, 'hold_by' => null, 'hold_reason_enc' => null] : [];
        }
        if (self::on($lead) && self::reason($lead) === $reason) {
            return [];
        }
        return [
            'hold_reason_enc' => Crypto::field($reason), // sealed for this lead (R3) by Leads::update
            'hold_at' => self::on($lead) ? $lead['hold_at'] : Clock::db(),
            'hold_by' => $by,
        ];
    }

    /** LeadDetailLead.hold: {reason, at, by} or null. */
    public static function view(array $lead): ?array
    {
        if (!self::on($lead)) {
            return null;
        }
        return ['reason' => self::reason($lead), 'at' => Clock::iso($lead['hold_at']), 'by' => Views::actorFromTag(isset($lead['hold_by']) ? (string)$lead['hold_by'] : null)];
    }
}
