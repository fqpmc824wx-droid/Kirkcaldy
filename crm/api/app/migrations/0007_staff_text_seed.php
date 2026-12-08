<?php
declare(strict_types=1);

/**
 * 0007 (15 Nov): the seed rows for staff texts (0006 holds the DDL), plus the
 * import-permission default for the Thursday 19 Nov switch.
 *
 * - Templates X1–X6: the prototype's "Send a text" templates (lead-desk.html SMS_TPL),
 *   word for word apart from {f} → {first}. Each passes the house rules (§12.2) and fits
 *   one text (160 plain characters) with a first name of up to 12 letters; the server
 *   still checks the final text, so a longer name just shows "Too long" on the counter.
 *   tests/test_00_lint.php checks them like the 0002 seeds.
 * - Setting staff_text_cap = 3 (texts per person; only the owner can send a 4th, after re-auth).
 * - Permissions texts.send (owner, reception) and texts.override (owner).
 * - L3 now reads as the rule really is: one opener per person, plus staff texts through Claude.
 * - import_scope_expires_at moves from Mon 16 Nov 12:00 to Mon 23 Nov 12:00 UTC, so the
 *   prototype import works for the Thu 19 Nov switch and the Mon 23 Nov fallback. The owner
 *   can change it (Settings › Claude & API, re-auth); see ApiTokens::claudeScopes(). Claude's
 *   live tokens move with it (their import:write end time is their own copy).
 */

use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Json;

return static function (): void {
    $now = Clock::db();
    $templates = [
        // key, channel, name, use, subject, body
        ['X1', 'sms', 'Ask for date of birth and address', 'staff_text', null,
            "Hi {first}, thanks for joining the Kirkcaldy Dental & Implant Clinic waiting list! Please reply with your date of birth and the first line of your address."],
        ['X2', 'sms', 'Reminder', 'staff_text', null,
            "Hi {first}, reminder from Kirkcaldy Dental & Implant Clinic: please reply with your date of birth and first line of address for our waiting list."],
        ['X3', 'sms', 'Address only', 'staff_text', null,
            "Hi {first}, it's Kirkcaldy Dental & Implant Clinic. To finish your waiting list details, please reply with the first line of your address."],
        ['X4', 'sms', 'House or street number', 'staff_text', null,
            "Hi {first}, it's Kirkcaldy Dental & Implant Clinic. Thanks for your details! Please reply with your house number and street name."],
        ['X5', 'sms', 'Family names', 'staff_text', null,
            "Hi {first}, it's Kirkcaldy Dental & Implant Clinic. Please reply with the name and date of birth of each family member you'd like on our waiting list."],
        ['X6', 'sms', 'Write my own', 'staff_text', null,
            "Hi {first}, it's Kirkcaldy Dental & Implant Clinic. "],
    ];
    $order = 100;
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
            'approval_note' => 'Prototype text templates, checked against the house rules (15 Nov)',
            'sort_order' => $order++,
            'created_at' => $now,
            'updated_at' => $now,
            'updated_by' => 'system',
        ]);
    }

    if (Db::val("SELECT setting_key FROM setting WHERE setting_key = 'staff_text_cap'") === null) {
        Db::insert('setting', ['setting_key' => 'staff_text_cap', 'value_json' => Json::encode(3), 'updated_at' => $now, 'updated_by' => 'system']);
    }
    // Only the old seeded value moves (compared in PHP: JSON-vs-string comparison differs between MariaDB and MySQL 8).
    $exp = Db::val("SELECT value_json FROM setting WHERE setting_key = 'import_scope_expires_at'");
    if ($exp !== null && Json::decode((string)$exp) === '2026-11-16T12:00:00Z') {
        Db::exec(
            "UPDATE setting SET value_json = :v, version = version + 1, updated_at = :t, updated_by = 'system' WHERE setting_key = 'import_scope_expires_at'",
            ['v' => Json::encode(\KD\Auth\ApiTokens::IMPORT_EXPIRY_DEFAULT), 't' => $now]
        );
        // Claude's live token carries its own end time (ApiTokens::hasScope reads the token), so a site
        // installed with an earlier zip moves too, or the import would stop on Mon 16 Nov 12:00 anyway.
        \KD\Auth\ApiTokens::moveImportExpiry(\KD\Auth\ApiTokens::IMPORT_EXPIRY_DEFAULT); // Mon 14 Dec since 2 Dec (go-live moved)
    }

    foreach ([['owner', 'texts.send'], ['owner', 'texts.override'], ['reception', 'texts.send']] as [$role, $perm]) {
        Db::exec('INSERT IGNORE INTO role_permission (role_key, permission) VALUES (:r, :p)', ['r' => $role, 'p' => $perm]);
    }

    Db::exec(
        "UPDATE rule SET name = :n, version = version + 1, updated_at = :t WHERE rule_key = 'L3'",
        ['n' => 'One opener text per person (from the sign-up form). Staff texts only through Claude and Dentally: 08:00–21:00, 160 plain characters, 3 per person', 't' => $now]
    );
};
