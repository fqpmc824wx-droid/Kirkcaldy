<?php
declare(strict_types=1);

/**
 * 0008 (15 Nov): the direct Meta link, Phase 0 (foundations) and Phase A (instant lead-form sign-ups).
 * META_INTEGRATION.md §2.1 and §2.3; the contract is CONTRACT.md §17. The spec named this 0006_meta.php,
 * but 0006 and 0007 were taken by the staff texts, so it takes the next free number.
 *
 * - meta_secret        write-only secrets (app secret, system user token, the derived Page token, the verify
 *                      token, the Conversions API token), in their own 0x02 AEAD bound to the key name and the
 *                      instance (KD\Meta\Secrets). The API never returns a value, only a hint.
 * - meta_asset         the Meta things Lead Desk knows (the app, the Kirkcaldy Page, its forms, the ad account,
 *                      the Instagram account) and their status lights. Ids only, no personal data.
 * - meta_event         the webhook inbox: one row per item, dedupe keys are HMACs, payloads encrypted
 *                      (leadgen items are receipts only: meta_lead_intake is their work queue).
 * - meta_lead_intake   one row per Meta lead id, whichever path saw it first. Ids only: field_data is never stored.
 * - meta_job           job timers and last-seen values, written by cron with plain updates (never Settings::put).
 * - flag.kind gains meta_down; permission meta.manage (owner); rule R21; the Phase A settings (all off).
 *
 * Every CREATE TABLE ends with $T so a different server default can't cause "Illegal mix of collations"
 * on joins such as meta_lead_intake.leadgen_id = lead.meta_lead_id (test_05 checks every table).
 * Plain SQL only (DDL auto-commits); times come from Clock, never NOW().
 */

$T = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
$now = KD\Core\Clock::db();

$settings = [
    'meta_leads_live' => 'false',       // create people from webhook and poll sign-ups; while off only lead ids are kept (held)
    'meta_opener_by_sheet' => 'true',   // the sign-up sheet sends the welcome text and email; Lead Desk never does (§1.7)
    'meta_poll_minutes' => '5',         // the safety poll, 5–15 minutes
    'meta_inline_process' => 'false',   // process an event straight after answering Meta (untested on Hostinger: off)
    'meta_sheet_alerts' => 'false',     // H18(b): the sheet still texts staff "call now", so hold webhook people 20 minutes
];

$sql = [
    "CREATE TABLE meta_secret (
        secret_key VARCHAR(40) NOT NULL PRIMARY KEY,
        value_enc VARBINARY(4096) NOT NULL,
        instance_hash BINARY(32) NOT NULL,
        hint VARCHAR(12) NOT NULL,
        source ENUM('pasted','generated','derived','exchanged','refreshed') NOT NULL,
        check_status ENUM('unknown','ok','warn','invalid') NOT NULL DEFAULT 'unknown',
        check_detail VARCHAR(190) NULL,
        scopes VARCHAR(512) NULL,
        expires_at DATETIME(3) NULL,
        checked_at DATETIME(3) NULL,
        set_at DATETIME(3) NOT NULL,
        set_by VARCHAR(32) NOT NULL,
        version INT UNSIGNED NOT NULL DEFAULT 1
    )" . $T,

    "CREATE TABLE meta_asset (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        public_id CHAR(26) NOT NULL,
        app_key VARCHAR(16) NOT NULL DEFAULT 'main',
        kind ENUM('app','business','system_user','page','lead_form','ad_account','instagram','waba','wa_phone') NOT NULL,
        external_id VARCHAR(64) NOT NULL,
        name VARCHAR(190) NULL,
        mode ENUM('live','test','ignored') NOT NULL DEFAULT 'ignored',
        parent_id BIGINT UNSIGNED NULL,
        status ENUM('unknown','ok','warn','down','off') NOT NULL DEFAULT 'unknown',
        status_detail VARCHAR(190) NULL,
        subscribed_fields VARCHAR(512) NULL,
        form_map_json JSON NULL,
        poll_high_water DATETIME(3) NULL,
        last_event_at DATETIME(3) NULL,
        last_ok_at DATETIME(3) NULL,
        last_poll_at DATETIME(3) NULL,
        last_inbound_at DATETIME(3) NULL,
        last_echo_at DATETIME(3) NULL,
        extra_json JSON NULL,
        version INT UNSIGNED NOT NULL DEFAULT 1,
        created_at DATETIME(3) NOT NULL,
        updated_at DATETIME(3) NOT NULL,
        updated_by VARCHAR(32) NULL,
        UNIQUE KEY uq_meta_asset (kind, external_id),
        UNIQUE KEY uq_meta_asset_pub (public_id)
    )" . $T,

    "CREATE TABLE meta_event (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        received_at DATETIME(3) NOT NULL,
        app_key VARCHAR(16) NOT NULL,
        object ENUM('page','instagram','whatsapp_business_account','partner','poll','other') NOT NULL,
        field VARCHAR(40) NOT NULL,
        dedupe_key VARCHAR(190) NOT NULL,
        entry_id VARCHAR(64) NULL,
        event_at DATETIME(3) NULL,
        payload_enc MEDIUMBLOB NULL,
        payload_bytes INT UNSIGNED NOT NULL DEFAULT 0,
        status ENUM('new','processing','done','ignored','failed','dead') NOT NULL DEFAULT 'new',
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        next_try_at DATETIME(3) NOT NULL,
        lease_until DATETIME(3) NULL,
        processed_at DATETIME(3) NULL,
        error_code VARCHAR(64) NULL,
        UNIQUE KEY uq_meta_event (dedupe_key),
        KEY ix_meta_event_todo (status, next_try_at),
        KEY ix_meta_event_received (received_at)
    )" . $T,

    "CREATE TABLE meta_lead_intake (
        leadgen_id VARCHAR(32) NOT NULL PRIMARY KEY,
        form_id VARCHAR(32) NOT NULL,
        page_id VARCHAR(32) NULL,
        ad_id VARCHAR(32) NULL,
        adgroup_id VARCHAR(32) NULL,
        created_time DATETIME(3) NULL,
        via SET('webhook','poll') NOT NULL,
        status ENUM('queued','held','upserted','ignored_test','ignored_form','sample','gone','failed','erased') NOT NULL DEFAULT 'queued',
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        next_try_at DATETIME(3) NOT NULL,
        first_seen_at DATETIME(3) NOT NULL,
        upserted_at DATETIME(3) NULL,
        lead_id BIGINT UNSIGNED NULL,
        result ENUM('created','updated','unchanged','duplicate_suspected') NULL,
        opener_assumed TINYINT(1) NOT NULL DEFAULT 0,
        sheet_matched_at DATETIME(3) NULL,
        mapped_fields VARCHAR(255) NULL,
        last_error VARCHAR(64) NULL,
        KEY ix_intake_todo (status, next_try_at),
        KEY ix_intake_lead (lead_id),
        KEY ix_intake_sheet (sheet_matched_at, upserted_at)
    )" . $T,

    "CREATE TABLE meta_job (
        job_key VARCHAR(32) NOT NULL PRIMARY KEY,
        next_at DATETIME(3) NULL,
        last_at DATETIME(3) NULL,
        last_result VARCHAR(64) NULL
    )" . $T,

    "ALTER TABLE flag MODIFY kind ENUM('ask_hamza','reply_to_check','dentally_error','missed_callback','not_reached','cant_reach','duplicate','details_differ','stop_undo_request','claude_down','retention_review','login_lockout','outbox_failed','audit_broken','meta_down') NOT NULL",

    "INSERT INTO role_permission (role_key, permission) VALUES ('owner', 'meta.manage') ON DUPLICATE KEY UPDATE permission = permission",

    "INSERT INTO rule (rule_key, name, enabled, params_json, runs, locked, version, updated_at, updated_by)
     VALUES ('R21', 'Facebook/Instagram form sign-up → in the tracker, usually within 2 minutes', 1, NULL, 'instant', 0, 1, '$now', 'system')
     ON DUPLICATE KEY UPDATE rule_key = rule_key",
];
foreach ($settings as $k => $v) {
    $sql[] = "INSERT INTO setting (setting_key, value_json, version, updated_at, updated_by) VALUES ('$k', '$v', 1, '$now', 'system')
              ON DUPLICATE KEY UPDATE setting_key = setting_key";
}
return $sql;
