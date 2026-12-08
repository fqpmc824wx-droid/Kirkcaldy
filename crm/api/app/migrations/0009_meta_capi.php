<?php
declare(strict_types=1);

/**
 * 0009 (15 Nov): "Share lead quality with Meta" (the owner, 15 Nov: Meta's "24% lower cost per quality lead if
 * you connect your CRM with Meta's Conversions API"). META_INTEGRATION §11, CONTRACT §17.6.
 *
 * - meta_capi_event   the outbox for Conversions API events: one row per (Meta lead id, funnel stage), with a
 *                     deterministic event_id so a stage is only ever sent once (Meta also dedupes on it).
 *                     It holds ids and the stage only: no names, numbers, emails, dates of birth, addresses
 *                     or notes. The minute cron sends it in small batches with backoff and dead-lettering.
 * - settings          meta_capi_enabled (OFF) and meta_capi_dataset_id (the clinic's only dataset,
 *                     1640383664300956 "Kirkcaldy Dental – website"). The token is a write-only meta_secret.
 */

$T = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
$now = KD\Core\Clock::db();

return [
    "CREATE TABLE meta_capi_event (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        event_id CHAR(32) NOT NULL,
        lead_id BIGINT UNSIGNED NOT NULL,
        meta_lead_id VARCHAR(32) NOT NULL,
        stage ENUM('signed_up','details_complete','not_interested','wrong_number','booked') NOT NULL,
        event_time DATETIME(3) NOT NULL,
        origin ENUM('live','backfill') NOT NULL DEFAULT 'live',
        status ENUM('queued','sending','sent','failed','dead','cancelled') NOT NULL DEFAULT 'queued',
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        next_try_at DATETIME(3) NOT NULL,
        lease_until DATETIME(3) NULL,
        sent_at DATETIME(3) NULL,
        cancel_reason VARCHAR(32) NULL,
        last_error VARCHAR(64) NULL,
        created_at DATETIME(3) NOT NULL,
        updated_at DATETIME(3) NOT NULL,
        UNIQUE KEY uq_capi_event (event_id),
        KEY ix_capi_todo (status, next_try_at),
        KEY ix_capi_lead (lead_id)
    )" . $T,
    "INSERT INTO setting (setting_key, value_json, version, updated_at, updated_by) VALUES ('meta_capi_enabled', 'false', 1, '$now', 'system')
     ON DUPLICATE KEY UPDATE setting_key = setting_key",
    "INSERT INTO setting (setting_key, value_json, version, updated_at, updated_by) VALUES ('meta_capi_dataset_id', '\"1640383664300956\"', 1, '$now', 'system')
     ON DUPLICATE KEY UPDATE setting_key = setting_key",
];
