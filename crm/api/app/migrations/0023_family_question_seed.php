<?php
declare(strict_types=1);

/**
 * 0023 (6 Dec): one approved script line for the "Never asked about family" call (S3N), so the caller has words for
 * the one thing that list is for. Added only when missing: a template the owner has already edited is never
 * overwritten. tests/test_00_lint.php checks the wording like the 0002 seeds.
 */

use KD\Core\Clock;
use KD\Core\Db;

return static function (): void {
    if (Db::val("SELECT id FROM template WHERE template_key = 'S3N'") !== null) {
        return;
    }
    $now = Clock::db();
    Db::insert('template', [
        'template_key' => 'S3N',
        'channel' => 'script',
        'name' => 'Family (anyone else?)',
        'use_key' => 'script',
        'type' => 'service',
        'subject' => null,
        'body' => "And is there anyone else at home who'd like to join the waiting list too? If so, I just need each person's full name and date of birth.",
        'status' => 'approved',
        'approved_at' => $now,
        'approval_note' => 'Family question for people never asked (6 Dec)',
        'sort_order' => (int)Db::val('SELECT COALESCE(MAX(sort_order), 0) FROM template') + 1,
        'created_at' => $now,
        'updated_at' => $now,
        'updated_by' => 'system',
    ]);
};
