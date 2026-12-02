<?php
declare(strict_types=1);

/**
 * 0002: reference data. Roles and permissions (§10.1), fixed tags (§4.14),
 * rules (§7), default settings (§6.10) and the approved Monday wording (§12).
 *
 * Template texts are copied word for word from DESIGN.md §12.3–§12.7, which
 * already follow the owner's 14 Nov wording rule. Do not edit them here: the
 * owner's editor (week 2) versions them.
 */

use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Json;

return static function (): void {
    $now = Clock::db();

    // ------------------------------------------------------------ roles + permissions
    Db::insert('role', ['role_key' => 'owner', 'label' => 'Owner', 'is_human' => 1]);
    Db::insert('role', ['role_key' => 'reception', 'label' => 'Reception', 'is_human' => 1]);

    $reception = [
        'account.self', 'leads.read', 'leads.write', 'queue.claim', 'outcomes.log',
        'sensitive.reveal', 'details.write', 'stop.set', 'flags.resolve_own',
        'templates.read', 'team.view_own', 'settings.read',
    ];
    $ownerOnly = [
        'stop.undo', 'lock.break', 'flags.resolve_any', 'merge', 'bulk', 'lists.save',
        'templates.edit', 'blocked_terms.manage', 'rules.manage', 'claude.pause',
        'practice_mode.switch', 'money.view', 'team.view_all', 'audit.view', 'export',
        'erase', 'users.manage', 'shifts.manage', 'settings.manage', 'api_tokens.manage',
        'practice.reset', 'text.log_external',
    ];
    foreach (array_merge($reception, $ownerOnly) as $p) {
        Db::insert('role_permission', ['role_key' => 'owner', 'permission' => $p]);
    }
    foreach ($reception as $p) {
        Db::insert('role_permission', ['role_key' => 'reception', 'permission' => $p]);
    }

    // ------------------------------------------------------------ fixed tags
    foreach ([
        'wrong_number' => 'Wrong number',
        'asked_private' => 'Asked about private',
        'moved_away' => 'Moved away',
        'duplicate' => 'Duplicate',
        'phone_not_working' => 'Phone not working: use email',
    ] as $k => $label) {
        Db::insert('tag', ['tag_key' => $k, 'label' => $label, 'fixed' => 1, 'created_at' => $now]);
    }

    // ------------------------------------------------------------ rules (§7.1, §7.2)
    $rules = [
        ['L1', 'Stop silences everything: calls, WhatsApp, email and texts, Claude included', 'none', 1, null],
        ['L2', 'Calls, WhatsApp and texts only 08:00–21:00 UK time', 'none', 1, null],
        ['L3', 'One opener text per person (from the sign-up form). Staff texts only through Claude and Dentally: 08:00–21:00, 160 plain characters, 3 per person', 'none', 1, null],
        ['L4', 'At most 2 call tries a day · one voicemail · no follow-ups on Sundays', 'none', 1, null],
        ['L5', 'A 3-hour cool-off across all channels', 'none', 1, ['hours' => 3]],
        ['L6', 'No bulk messaging of any kind', 'none', 1, null],
        ['L7', 'Nothing about any other practice or group is ever shown to staff', 'none', 1, null],
        ['R1', 'New sign-up → Claude sends one email now and one text, then waits 2 days', 'claude', 0, null],
        ['R2', 'During staffed hours, hold the text and ring them first', 'instant', 0, ['hold_minutes' => 60]],
        ['R3', 'Details taken before the text goes → the text is not sent', 'instant', 1, null],
        ['R4', 'First email and text sent → Waiting for reply, ring after the wait', 'instant', 0, ['hours' => 48]],
        ['R5', 'No reply in time → To call', 'instant', 0, null],
        ['R6', '3 no answers → Claude sends one email with the details link (never a text)', 'claude', 0, null],
        ['R7', '5 no answers → stop ringing; Hamza decides', 'instant', 0, null],
        ['R8', 'Got details → Claude puts each person into Dentally and ticks them', 'claude', 1, null],
        ['R9', 'Dentally error → Dentally errors list', 'instant', 1, null],
        ['R10', 'Wrong number → Claude emails for the right number; no email → Can\'t reach', 'claude', 0, null],
        ['R11', 'Call-back late 15 min → red; missed 30 min → Needs you', 'cron', 0, ['remind_min' => 10, 'late_min' => 15, 'missed_min' => 30]],
        ['R12', 'Claude posts a reply → details, Stop or Replies to check', 'instant', 1, null],
        ['R13', 'Self-serve link submitted → details pending, stage updated', 'instant', 1, null],
        ['R14', 'Already texted without a link → one email with the link', 'claude', 0, null],
        ['R15', 'Not going ahead for 6 months → ask Hamza: erase or keep', 'daily', 0, ['months' => 6]],
        ['R16', '12 months after the booking switch → erase anyone not booked', 'daily', 0, ['months' => 12]],
        ['R17', 'No Claude run for 75 min (07:00–22:00) → Claude down', 'cron', 1, ['minutes' => 75]],
        ['R18', 'Lead created or contact changed and a duplicate key matches → Possible duplicate', 'instant', 0, null],
        ['R19', '18:00 every day → the summary email to Hamza', 'claude', 0, null],
        ['R20', 'Got details leaves family owed → WhatsApp for family names', 'instant', 0, ['working_days' => 2]],
        ['P1', 'Pause all Claude messages', 'none', 0, null],
    ];
    foreach ($rules as [$key, $name, $runs, $locked, $params]) {
        Db::insert('rule', [
            'rule_key' => $key,
            'name' => $name,
            'enabled' => $key === 'P1' ? 0 : 1,
            'params_json' => $params === null ? null : Json::encode($params),
            'runs' => $runs,
            'locked' => $locked,
            'updated_at' => $now,
            'updated_by' => 'system',
        ]);
    }

    // ------------------------------------------------------------ settings (§6.10)
    // No opening date is stored anywhere (§1 rule 3, §5.14).
    $settings = [
        'calling_window_start' => '08:00',   // may be narrowed, never widened
        'calling_window_end' => '21:00',
        'last_callback_time' => '20:45',
        'practice_mode' => 'waiting_list',   // waiting_list | booking
        'booking_mode_started_at' => null,
        'release_size' => null,
        'claude_paused' => false,
        'hold_text_minutes' => 60,
        'cooloff_hours' => 3,                // may be raised, never lowered below 3
        'lock_minutes' => 3,
        'dial_lock_minutes' => 10,
        'text_cost_pence' => null,
        'import_scope_expires_at' => '2026-11-16T12:00:00Z', // moved to Mon 23 Nov 12:00 UTC by 0007; owner-editable (Settings, M26)
        'installed_at' => null,
    ];
    foreach ($settings as $k => $v) {
        Db::insert('setting', ['setting_key' => $k, 'value_json' => Json::encode($v), 'updated_at' => $now, 'updated_by' => 'system']);
    }

    // ------------------------------------------------------------ approved wording (§12)
    $addr = "Kirkcaldy Dental & Implant Clinic\n23–25 Tolbooth Street, Kirkcaldy KY1 1RW · 01592 214225 (calls)";
    $t = [
        // key, channel, name, use, subject, body
        ['W1', 'whatsapp', 'Missed you', 'after_no_answer', null,
            "Hi {first}, it's {me} from Kirkcaldy Dental & Implant Clinic. I just tried to ring about the waiting list you joined. To finish your place I only need your date of birth and the first line of your address{family_line}. Just reply here whenever suits{link_line}. Thank you!"],
        ['W2', 'whatsapp', 'Family names', 'family', null,
            "Hi {first}, it's {me} from Kirkcaldy Dental & Implant Clinic. Thanks for joining our waiting list. You mentioned {family_words} too. Could you send me each person's full name and date of birth? Then they're on the list with you."],
        ['W3', 'whatsapp', 'Call-back set', 'callback', null,
            "Hi {first}, it's {me} from Kirkcaldy Dental & Implant Clinic. As we said, I'll ring you {callback_when}. Speak then!"],
        ['W3B', 'whatsapp', 'Call-back moved', 'callback', null,
            "Hi {first}, it's {me} from Kirkcaldy Dental & Implant Clinic. Sorry, I need to move our call to {callback_when}. If that doesn't suit, just reply here."],
        ['W4', 'whatsapp', 'All done', 'all_done', null,
            "Thanks {first}, that's everything we need. You're on our waiting list and we'll be in touch as soon as we open."],
        ['W5', 'whatsapp', 'Details by message', 'details_request', null,
            "Hi {first}, it's {me} from Kirkcaldy Dental & Implant Clinic, as we just said on the phone. Could you reply with your date of birth and the first line of your address{family_line}? Thank you!"],
        ['W6', 'whatsapp', 'Your question', 'answer', null,
            "Hi {first}, it's {me} from Kirkcaldy Dental & Implant Clinic. Thanks for your message. {approved_answer} Any other questions, just reply here."],
        ['E1', 'email', 'We tried to ring', 'after_no_answer', 'Your place on our waiting list',
            "Hi {first},\n\nWe've tried to give you a ring about your place on the waiting list at Kirkcaldy Dental & Implant Clinic, a new dental practice, opening soon on Tolbooth Street.\n\nTo finish your place, we just need your date of birth and the first line of your address{family_line}. The quickest way is this secure link: {link}. Or simply reply to this email.\n\nKind regards,\n$addr"],
        ['E2', 'email', 'Wrong number', 'wrong_number', 'Your waiting list sign-up: best number to reach you',
            "Hi {first},\n\nWe tried to ring the number on your waiting list form for Kirkcaldy Dental & Implant Clinic, but it doesn't seem to connect. Could you reply with the best number to reach you, plus your date of birth and the first line of your address{family_line}? You can also use this secure link: {link}.\n\nKind regards,\n$addr"],
        ['E3', 'email', 'Family names', 'family', 'Adding your family to our waiting list',
            "Hi {first},\n\nThanks for joining the waiting list at Kirkcaldy Dental & Implant Clinic. You mentioned {family_words} too. Could you reply with each person's full name and date of birth? Then they're on the list with you.\n\nKind regards,\n{me}, Kirkcaldy Dental & Implant Clinic"],
        ['E4', 'email', 'Your details link', 'details_request', 'One quick step to finish your waiting list place',
            "Hi {first},\n\nThanks for joining the waiting list at Kirkcaldy Dental & Implant Clinic. To finish your place, please add your date of birth and the first line of your address{family_line} using this secure link: {link}. It takes about a minute. Or simply reply to this email.\n\nWe'll be in touch as soon as appointments are available.\n\nKind regards,\n$addr"],
        ['C1', 'email', 'First email (Claude)', 'details_request', "You're on our waiting list: Kirkcaldy Dental & Implant Clinic",
            "Hi {first},\n\nThanks for joining the waiting list at Kirkcaldy Dental & Implant Clinic, a new dental practice, opening soon at 23–25 Tolbooth Street, Kirkcaldy KY1 1RW.\n\nTo finish your place, we just need your date of birth and the first line of your address{family_line}. The quickest way is this secure link: {link}. Or simply reply to this email. We may also give you a ring between 8am and 9pm.\n\nWe'll be in touch as soon as appointments are available.\n\nKind regards,\nKirkcaldy Dental & Implant Clinic · 01592 214225 (calls)"],
        ['T1', 'text_record', 'The one text (Claude)', 'details_request', null,
            "Kirkcaldy Dental: thanks for joining our waiting list! To finish your place, please add your date of birth and address here: kirkcaldydental.co.uk/d/{code}"],
        ['S1', 'script', 'Hello', 'script', null,
            "Hi, is that {first}? It's {me} from Kirkcaldy Dental & Implant Clinic, a new dental practice, opening soon on Tolbooth Street. You joined our waiting list, so I'm just ringing to take a couple of details. Is now a good time?"],
        ['S2', 'script', 'What we need', 'script', null,
            "Could I take your date of birth, and the first line of your address?"],
        ['S3', 'script', 'Family', 'script', null,
            "And you mentioned {family_words} too. Who else would you like added? I just need each person's full name and date of birth."],
        ['S4', 'script', 'Read back', 'script', null,
            "So that's {first} {last}, born the {dob_words}, at {line1}, {postcode}… Is that all right?"],
        ['S5', 'script', 'Closing', 'script', null,
            "Lovely, that's you all set. You're on our waiting list and we'll be in touch as soon as we open. Thanks, {first}!"],
        ['V1', 'voicemail', 'Voicemail (mobile)', 'voicemail', null,
            "Hi {first}, it's {me} from Kirkcaldy Dental & Implant Clinic, a new dental practice, opening soon on Tolbooth Street. Nothing to worry about, it's about the waiting list you joined. I'll send you a quick WhatsApp, or you can ring us back on 01592 214225. Thanks!"],
        ['V2', 'voicemail', 'Voicemail (landline or no WhatsApp)', 'voicemail', null,
            "Hi {first}, it's {me} from Kirkcaldy Dental & Implant Clinic, a new dental practice, opening soon on Tolbooth Street. Nothing to worry about, it's about the waiting list you joined. We'll try you again, or you can ring us back on 01592 214225. Thanks!"],
        ['Q_NHS', 'answer', 'Is it NHS?', 'answer', null,
            "We'll share all the details about that before we open, and everyone on the waiting list will be the first to know."],
        ['Q_PRIVATE', 'answer', 'Private?', 'answer_if_asked', null,
            "Yes, we'll offer private treatment as well. I'll make a note that you're interested."],
        ['Q_OPEN', 'answer', 'When do you open?', 'answer', null,
            "We're opening soon. Everyone on the waiting list hears from us as soon as appointments are available."],
        ['Q_WHERE', 'answer', 'Where are you?', 'answer', null,
            "We're at 23–25 Tolbooth Street in Kirkcaldy, KY1 1RW."],
        ['Q_REGISTER', 'answer', 'Does this register me?', 'answer', null,
            "It puts you on our waiting list. When we open, we'll be in touch to book you in."],
        ['Q_FAMILY', 'answer', 'Can my family join?', 'answer', null,
            "Yes, adults, children and families can all join. I just need each person's name and date of birth."],
        ['Q_LEAVE', 'answer', 'Do I need to leave my dentist?', 'answer', null,
            "No, you don't need to do anything just now. Joining our waiting list doesn't change anything with your current dentist."],
        ['Q_NUMBER', 'answer', 'How did you get my number?', 'answer', null,
            "You filled in our waiting list form {signup_where} and asked us to get in touch about it. If you'd rather we didn't, that's absolutely fine."],
        ['Q_OTHER', 'answer', 'Something else', 'answer', null,
            "That's a good question. I'll check and get back to you, so you get the right answer."],
    ];
    foreach ($t as $i => [$key, $channel, $name, $use, $subject, $body]) {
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
            'approval_note' => 'Approved wording, DESIGN.md §12 (14 Nov)',
            'sort_order' => $i,
            'created_at' => $now,
            'updated_at' => $now,
            'updated_by' => 'system',
        ]);
    }

    Db::insert('audit_head', ['id' => 1, 'seq' => 0, 'hash' => str_repeat('0', 64)]);
};
