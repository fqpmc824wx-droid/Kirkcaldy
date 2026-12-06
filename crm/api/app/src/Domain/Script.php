<?php
declare(strict_types=1);

namespace KD\Domain;

use KD\Core\Clock;
use KD\Core\Db;

/**
 * "What to say" (§12.3) merged for one person, the voicemail line (once only, D6),
 * the "They asked…" approved answers (§12.4) and the never-say strip.
 *
 * S4 (read back) keeps {dob_words} and {line1}: the Got details sheet fills them from
 * what is being typed, so the script endpoint never reveals a stored DOB or address.
 */
final class Script
{
    public const NEVER_SAY = "No opening date or month · No other practice or group · Private only if they ask · Never 'text us' · No prices · Never say how care is paid for · Never 'first come, first served', 'limited places', 'taking on / accepting / registering patients' · Never 'get you registered'";

    /** @return array<string,mixed> */
    public static function build(array $lead, array $persons, string $me, string $category = 'all'): array
    {
        $ctx = ['me' => $me];
        $sections = [];
        // Once That's everyone is pressed there is no family left to ask about.
        $showFamily = ($lead['form_who_for'] === 'family' || (int)$lead['form_people'] > 1) && (int)($lead['family_closed'] ?? 0) !== 1;
        $approved = static fn(string $k): bool => Db::val('SELECT id FROM template WHERE template_key = :k AND status = \'approved\'', ['k' => $k]) !== null;
        // "Anyone else in the family?" (Calls tab, Dec 2026): one quick question for a household that already gave
        // family members. Used on that tab, or when that question is all they still need. Needs template S1F (0021).
        // Only when nothing else is owed is it two steps (family Hello, close); otherwise the family Hello replaces
        // the plain one and What we need and Read back stay, so a missing date of birth or address is still asked for.
        $variant = null;
        $keys = ['S1', 'S2', 'S3', 'S4', 'S5'];
        if (($category === 'anyone_else' || Lists::anyoneElse($lead, $persons)) && Lists::namedMembers($persons) > 0 && $approved('S1F')) {
            if (Household::complete($lead, $persons)) {
                $variant = 'anyone_else';
                $keys = ['S1F', 'S5'];
                $showFamily = false;
            } elseif ($category === 'anyone_else') {
                $keys = ['S1F', 'S2', 'S4', 'S5'];
                $showFamily = false;
            }
        }
        // "Never asked about family" (said just them, or didn't say, and nobody asked): the family question S3N
        // after What we need (0023), pointing to Add family member / That's everyone.
        if ($variant === null && ($category === 'never_asked' || Lists::neverAskedFamily($lead, $persons)) && !Lists::familyAsked($lead)
            && (int)($lead['family_closed'] ?? 0) !== 1 && $approved('S3N')) {
            $keys = array_values(array_filter($keys, static fn($k) => $k !== 'S3'));
            array_splice($keys, array_search('S2', $keys, true) + 1, 0, ['S3N']);
        }
        foreach ($keys as $k) {
            if ($k === 'S3' && !$showFamily) {
                continue;
            }
            $t = Templates::get($k);
            $sections[] = ['key' => $k, 'title' => $t['name'], 'text' => Templates::render($t, $lead, $persons, $ctx)['body']];
        }
        $vmKey = $lead['phone_type'] === 'mobile' && (int)$lead['whatsapp_ok'] === 1 && !Leads::stopOn($lead, 'whatsapp') ? 'V1' : 'V2';
        $vm = Templates::get($vmKey);
        $left = Clock::fromDb($lead['voicemail_left_at']);
        $voicemail = [
            'key' => $vmKey,
            'text' => Templates::render($vm, $lead, $persons, $ctx)['body'],
            'allowed' => $left === null,
            'left_at' => Clock::isoOf($left),
        ];
        if ($left !== null) {
            $voicemail['struck_text'] = 'already left ' . Clock::london($left)->format('D');
        }
        $answers = [];
        foreach (Templates::approved('answer') as $a) {
            $row = ['key' => $a['template_key'], 'chip' => $a['name'], 'text' => Templates::render($a, $lead, $persons, $ctx)['body']];
            $also = match ($a['template_key']) {
                'Q_PRIVATE' => 'Adds the tag Asked about private',
                'Q_FAMILY' => 'Opens the family rows',
                'Q_NUMBER' => 'If they want no contact: They said stop',
                'Q_OTHER' => 'Opens Ask Hamza',
                'Q_DELETE' => 'Opens Ask Hamza: a delete request for Hamza',
                default => null,
            };
            if ($also !== null) {
                $row['also'] = $also;
            }
            $answers[] = $row;
        }
        return ['sections' => $sections, 'variant' => $variant, 'show_family' => $showFamily, 'voicemail' => $voicemail, 'answers' => $answers, 'never_say' => self::NEVER_SAY];
    }
}
