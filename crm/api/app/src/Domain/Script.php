<?php
declare(strict_types=1);

namespace KD\Domain;

use KD\Core\Clock;

/**
 * "What to say" (§12.3) merged for one person, the voicemail line (once only, D6),
 * the "They asked…" approved answers (§12.4) and the never-say strip.
 *
 * S4 (read back) keeps {dob_words} and {line1}: the Got details sheet fills them from
 * what is being typed, so the script endpoint never reveals a stored DOB or address.
 */
final class Script
{
    public const NEVER_SAY = "No opening date or month · No other practice or group · Private only if they ask · Never 'text us' · No prices · Never 'first come, first served', 'limited places', 'taking on / accepting / registering NHS patients' · Never 'NHS patients welcome', 'get you registered', 'find an NHS dentist', 'NHS waiting list'";

    /** @return array<string,mixed> */
    public static function build(array $lead, array $persons, string $me): array
    {
        $ctx = ['me' => $me];
        $sections = [];
        $showFamily = $lead['form_who_for'] === 'family' || (int)$lead['form_people'] > 1;
        foreach (['S1', 'S2', 'S3', 'S4', 'S5'] as $k) {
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
                default => null,
            };
            if ($also !== null) {
                $row['also'] = $also;
            }
            $answers[] = $row;
        }
        return ['sections' => $sections, 'show_family' => $showFamily, 'voicemail' => $voicemail, 'answers' => $answers, 'never_say' => self::NEVER_SAY];
    }
}
