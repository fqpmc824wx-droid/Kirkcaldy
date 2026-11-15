<?php
declare(strict_types=1);

/**
 * 0003: make `audit` append-only inside the database as well as in code (§10.4).
 *
 * Optional: on shared hosting with binary logging the app user may not be
 * allowed to create triggers (needs TRIGGER, sometimes SUPER). If it fails the
 * migration is recorded as "skipped" and the code-level guarantee remains
 * (no update/delete path exists) plus the daily chain check.
 * audit_value is NOT guarded: erasure deletes those rows by design.
 */
return [
    'optional' => true,
    'up' => [
        "CREATE TRIGGER audit_no_update BEFORE UPDATE ON audit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit is append-only'",
        "CREATE TRIGGER audit_no_delete BEFORE DELETE ON audit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit is append-only'",
    ],
];
