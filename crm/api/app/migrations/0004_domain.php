<?php
declare(strict_types=1);

/**
 * 0004: what the domain layer needs on top of the §6 schema (CONTRACT.md §13 D-series).
 *
 * - lead.lock_since              when the current lock was taken ("Amy is on this call (2 min)")
 * - lead.import_ref              the prototype's id, so a re-run of the Sunday import is a no-op
 * - activity.undo_enc            encrypted before-values for the 10-second undo (may hold DOBs)
 * - activity.external_ref        Claude's reply id (Gmail message id), de-duplicates replies
 * - staff_message                WhatsApps and emails composed in the tool, waiting for "Sent?"
 * - setting self_serve_live      false until the /d/{code} page ships (week 1): templates drop
 *                                the link sentence, and T1 is sent with Claude's own approved wording
 */
return [
    'ALTER TABLE `lead` ADD COLUMN lock_since DATETIME(3) NULL AFTER lock_expires_at',
    'ALTER TABLE `lead` ADD COLUMN import_ref VARCHAR(64) NULL AFTER sheet_row',
    'ALTER TABLE `lead` ADD UNIQUE KEY uq_lead_import (import_ref)',
    'ALTER TABLE activity ADD COLUMN undo_enc BLOB NULL',
    'ALTER TABLE activity ADD COLUMN external_ref VARCHAR(190) NULL',
    'ALTER TABLE activity ADD UNIQUE KEY uq_activity_ext (lead_id, external_ref)',
    "CREATE TABLE staff_message (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        public_id CHAR(26) NOT NULL,
        lead_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL,
        session_id BIGINT UNSIGNED NULL,
        channel ENUM('whatsapp','email') NOT NULL,
        template_key VARCHAR(32) NOT NULL,
        number_used ENUM('main','alt') NULL,
        answer_key VARCHAR(32) NULL,
        created_at DATETIME(3) NOT NULL,
        result ENUM('sent','not_sent','not_on_whatsapp') NULL,
        confirmed_at DATETIME(3) NULL,
        activity_id BIGINT UNSIGNED NULL,
        UNIQUE KEY uq_msg_public (public_id),
        KEY ix_msg_open (user_id, result),
        CONSTRAINT fk_msg_lead FOREIGN KEY (lead_id) REFERENCES `lead` (id),
        CONSTRAINT fk_msg_user FOREIGN KEY (user_id) REFERENCES `user` (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "INSERT INTO setting (setting_key, value_json, version, updated_at, updated_by)
     SELECT 'self_serve_live', 'false', 1, updated_at, 'system' FROM setting WHERE setting_key = 'practice_mode'",
];
