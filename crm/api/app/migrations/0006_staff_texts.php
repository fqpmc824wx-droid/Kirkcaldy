<?php
declare(strict_types=1);

/**
 * 0006 (15 Nov): staff texts through the Dentally outbox (owner, 14 Nov ~10:05:
 * "Let's interlink it with dentally so it can send a text").
 *
 * - outbox.action gains 'staff_text'. The one-opener rule is untouched: the generated
 *   column text_once_lead_id only covers action = 'send_text', so its unique key still
 *   refuses a second opener, while staff texts can be queued more than once per person
 *   (the 3-per-person cap and every other rule live in KD\Domain\Texts).
 * - outbox.body_enc   the exact text a staff member wrote (max 160 plain characters),
 *                     encrypted like every other personal value; payload_json stays non-personal.
 * - outbox.override_by  the owner who allowed a text over the 3-per-person cap (re-auth).
 * - template.channel gains 'sms' for the staff text templates (seeded in 0007).
 *
 * DDL auto-commits in MySQL, so the seed rows are a separate PHP migration (0007).
 */
return [
    "ALTER TABLE outbox MODIFY action ENUM('send_email','send_text','push_dentally','dentally_note','erase','summary_email','fetch_availability','staff_text') NOT NULL",
    'ALTER TABLE outbox ADD COLUMN body_enc BLOB NULL AFTER payload_json',
    'ALTER TABLE outbox ADD COLUMN override_by VARCHAR(32) NULL AFTER created_by',
    'ALTER TABLE outbox ADD KEY ix_outbox_lead_action (lead_id, action, status)',
    "ALTER TABLE template MODIFY channel ENUM('whatsapp','email','script','voicemail','text_record','answer','sms') NOT NULL",
];
