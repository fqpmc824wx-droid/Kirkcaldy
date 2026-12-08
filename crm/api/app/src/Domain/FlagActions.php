<?php
declare(strict_types=1);

namespace KD\Domain;

/**
 * The one-tap resolutions each flag kind offers (Needs you, §4.2, §5.2, §5.5, §5.10).
 * Only the first item is `primary` (the screen's one gold button).
 */
final class FlagActions
{
    /** Kinds reception may resolve (flags.resolve_own); every other kind needs flags.resolve_any. */
    public const RECEPTION_KINDS = ['reply_to_check', 'missed_callback', 'dentally_error', 'details_differ'];

    /** @return list<array{key:string,label:string,primary?:bool}> */
    public static function forKind(string $kind, mixed $suggested = null): array
    {
        $list = match ($kind) {
            'missed_callback' => [['ring_now', 'Ring now'], ['rebook', 'Rebook'], ['give_to_me', 'Give to me']],
            // A delete request (Q_DELETE) opens the person page, where only the owner can erase.
            'ask_hamza' => ($suggested['kind'] ?? null) === 'erasure_request' ? [['open', 'Open to erase'], ['done', 'Reply and close']] : [['done', 'Reply and close']],
            'not_reached' => [['try_again_7d', 'Try once more in 7 days'], ['email_only', 'Email only'], ['not_going_ahead', "Not going ahead (Couldn't reach)"]],
            'cant_reach' => [['not_going_ahead', "Not going ahead (Couldn't reach)"], ['done', 'Done']],
            'details_differ' => [['use_new', 'Use new'], ['keep_dentally', 'Keep Dentally']],
            // Erase is on the person page (typed name, re-auth; the reason is preset to 'retention'): Open goes there.
            'retention_review' => [['keep', 'Keep'], ['open', 'Open to erase']],
            'reply_to_check' => self::replyActions(is_array($suggested) ? $suggested : null),
            'duplicate' => [['compare', 'Compare'], ['done', 'Not a duplicate']],
            'dentally_error' => [['open', 'Fix'], ['done', 'Done']],
            // suggested {kind:'devices', user_id, name}: the web app opens that person's Devices sheet (CONTRACT §2.2).
            'new_device' => [['devices', 'See devices'], ['done', 'Done']],
            default => [['done', 'Done']],
        };
        $out = [];
        foreach ($list as $i => [$key, $label]) {
            $a = ['key' => $key, 'label' => $label];
            if ($i === 0) {
                $a['primary'] = true;
            }
            $out[] = $a;
        }
        return $out;
    }

    /** @return list<array{0:string,1:string}> */
    private static function replyActions(?array $s): array
    {
        // book_callback and ask_hamza are done by POST /resolve; "open" sends staff to the person
        // page to WhatsApp the approved answer or add the details, then they close it with "done".
        $first = match ($s['kind'] ?? null) {
            'callback' => ['book_callback', isset($s['at']) && is_string($s['at']) ? 'Book call-back ' . self::hm($s['at']) : 'Book call-back'],
            'answer' => ['open', 'WhatsApp the answer'],
            'add_details' => ['open', 'Add details'],
            default => ['ask_hamza', 'Ask Hamza'],
        };
        return [$first, ['done', 'Done, nothing needed']];
    }

    private static function hm(string $iso): string
    {
        try {
            return Hours::hm(\KD\Core\Clock::parseIso($iso));
        } catch (\Throwable) {
            return '';
        }
    }
}
