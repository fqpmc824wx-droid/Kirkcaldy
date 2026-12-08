<?php
declare(strict_types=1);

/**
 * 0021 (6 Dec): two approved templates for the "Anyone else in the family?" call. Added only when missing: a
 * template the owner has already edited is never overwritten.
 *  - S1F: the Hello step for a household that already gave family members ({family_names} = their first names).
 *  - Q_DELETE: the "Delete my details" answer chip. Saying it opens Ask Hamza tagged as an erasure request for the
 *    owner; staff can't erase anyone (only the owner can, on the person page, as before).
 * tests/test_00_lint.php checks the wording like the 0002 seeds.
 */

use KD\Core\Clock;
use KD\Core\Db;

return static function (): void {
    $now = Clock::db();
    $templates = [
        // key, channel, name, use, subject, body
        ['S1F', 'script', 'Hello (anyone else?)', 'script', null,
            "Hi, is that {first}? It's {me} from Kirkcaldy Dental & Implant Clinic, a new dental practice, opening soon on Tolbooth Street. You joined our waiting list with {family_names} - thanks! I'm just ringing to check: is there anyone else at home who'd like to join too?"],
        ['Q_DELETE', 'answer', 'Delete my details', 'answer', null,
            "No problem at all. I'll pass that to our practice manager, who'll sort it for you."],
    ];
    $order = (int)Db::val('SELECT COALESCE(MAX(sort_order), 0) FROM template') + 1;
    foreach ($templates as [$key, $channel, $name, $use, $subject, $body]) {
        if (Db::val('SELECT id FROM template WHERE template_key = :k', ['k' => $key]) !== null) {
            continue;
        }
        Db::insert('template', [
            'template_key' => $key,
            'channel' => $channel,
            'name' => $name,
            'use_key' => $use,
            'type' => 'service',
            'subject' => $subject,
            'body' => $body,
            'status' => 'approved',
            'approved_at' => $now,
            'approval_note' => 'Family call wording and the delete answer (6 Dec)',
            'sort_order' => $order++,
            'created_at' => $now,
            'updated_at' => $now,
            'updated_by' => 'system',
        ]);
    }
};
