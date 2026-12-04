<?php
declare(strict_types=1);

/**
 * 0005 (review fixes, 14 Nov): "she already got the opener".
 *
 * - lead.fresh_until   the T2 window for a fresh sign-up (D24). It used to be text_hold_until, but the
 *                      tool no longer queues a text at all: the sign-up form's own script sends the opener
 *                      text and email the moment someone signs up, so R1 takes the one-text slot instead.
 * - lead_key           every Facebook lead id and sheet row folded into one tracker person on Sunday's
 *                      import, so Monday's upsert of a second row for her matches on a stable key and only
 *                      fills blanks, instead of creating a second lead.
 */
return [
    'ALTER TABLE `lead` ADD COLUMN fresh_until DATETIME(3) NULL AFTER text_hold_until',
    "CREATE TABLE lead_key (
        kind ENUM('meta_lead_id','sheet_row') NOT NULL,
        key_value VARCHAR(64) NOT NULL,
        lead_id BIGINT UNSIGNED NOT NULL,
        created_at DATETIME(3) NOT NULL,
        PRIMARY KEY (kind, key_value),
        KEY ix_lead_key_lead (lead_id),
        CONSTRAINT fk_lead_key_lead FOREIGN KEY (lead_id) REFERENCES `lead` (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
];
