<?php
declare(strict_types=1);

/**
 * 0001: the full DESIGN.md §6 schema (plus the tables §8 and §10 need).
 *
 * Engine InnoDB, utf8mb4_unicode_ci (works on MySQL 8 and MariaDB 10.6+).
 * Times are DATETIME(3) UTC, always set by the app from Clock (no DEFAULT NOW()).
 * Encrypted columns end in _enc (VARBINARY/BLOB, libsodium secretbox).
 * Blind indexes end in _hmac (BINARY(32)); phone 4-digit windows live in phone_gram.
 *
 * Deviations from the §6 field lists are marked "DECISION" and listed in CONTRACT.md §13.
 */

$T = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

return [
    // ---------------------------------------------------------------- roles
    'CREATE TABLE role (
        role_key VARCHAR(32) NOT NULL PRIMARY KEY,
        label VARCHAR(64) NOT NULL,
        is_human TINYINT(1) NOT NULL DEFAULT 1
    )' . $T,

    'CREATE TABLE role_permission (
        role_key VARCHAR(32) NOT NULL,
        permission VARCHAR(64) NOT NULL,
        PRIMARY KEY (role_key, permission),
        CONSTRAINT fk_rp_role FOREIGN KEY (role_key) REFERENCES role (role_key)
    )' . $T,

    // ---------------------------------------------------------------- §6.1 user
    // DECISION: role is VARCHAR referencing role(role_key) instead of an ENUM, so a
    // "Senior reception" role is data, not a migration (D28).
    'CREATE TABLE `user` (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        public_id CHAR(26) NOT NULL,
        name VARCHAR(80) NOT NULL,
        email VARCHAR(190) NOT NULL,
        role VARCHAR(32) NOT NULL,
        password_hash VARCHAR(255) NULL,
        password_changed_at DATETIME(3) NULL,
        totp_secret_enc VARBINARY(255) NULL,
        totp_pending_enc VARBINARY(255) NULL COMMENT \'new secret until its first code is confirmed\',
        totp_enabled TINYINT(1) NOT NULL DEFAULT 0,
        totp_last_step BIGINT NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        rules_ack_at DATETIME(3) NULL,
        practice_card_dismissed_at DATETIME(3) NULL,
        failed_logins INT UNSIGNED NOT NULL DEFAULT 0,
        locked_until DATETIME(3) NULL,
        last_login_at DATETIME(3) NULL,
        last_seen_at DATETIME(3) NULL,
        version INT UNSIGNED NOT NULL DEFAULT 1,
        created_at DATETIME(3) NOT NULL,
        updated_at DATETIME(3) NOT NULL,
        updated_by VARCHAR(32) NULL,
        UNIQUE KEY uq_user_public (public_id),
        UNIQUE KEY uq_user_email (email),
        CONSTRAINT fk_user_role FOREIGN KEY (role) REFERENCES role (role_key)
    )' . $T,

    // ---------------------------------------------------------------- §6.2 session
    // DECISION: state (mfa_pending | totp_setup | active) for the two-step sign-in;
    // last_active_at drives the 30-minute idle lock (background polls don't touch it).
    'CREATE TABLE session (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        id_hash CHAR(64) NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL,
        state ENUM(\'mfa_pending\',\'totp_setup\',\'active\') NOT NULL,
        created_at DATETIME(3) NOT NULL,
        last_seen_at DATETIME(3) NOT NULL,
        last_active_at DATETIME(3) NOT NULL,
        expires_at DATETIME(3) NOT NULL,
        reauth_at DATETIME(3) NULL,
        revoked_at DATETIME(3) NULL,
        revoked_reason VARCHAR(40) NULL,
        ip VARCHAR(45) NULL,
        user_agent VARCHAR(255) NULL,
        device_label VARCHAR(80) NULL,
        is_clinic_device TINYINT(1) NULL,
        is_handset TINYINT(1) NOT NULL DEFAULT 0,
        paired_with_session_id BIGINT UNSIGNED NULL,
        csrf_token CHAR(64) NOT NULL,
        mfa_failures INT UNSIGNED NOT NULL DEFAULT 0,
        UNIQUE KEY uq_session_hash (id_hash),
        KEY ix_session_user (user_id, revoked_at),
        CONSTRAINT fk_session_user FOREIGN KEY (user_id) REFERENCES `user` (id)
    )' . $T,

    // Owner-made one-time links (D15): invites and password resets. 24 h, single use.
    'CREATE TABLE invite_link (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        purpose ENUM(\'invite\',\'reset\') NOT NULL,
        token_hash CHAR(64) NOT NULL,
        created_by BIGINT UNSIGNED NOT NULL,
        created_at DATETIME(3) NOT NULL,
        expires_at DATETIME(3) NOT NULL,
        used_at DATETIME(3) NULL,
        revoked_at DATETIME(3) NULL,
        UNIQUE KEY uq_invite_hash (token_hash),
        CONSTRAINT fk_invite_user FOREIGN KEY (user_id) REFERENCES `user` (id)
    )' . $T,

    // §6.10 login_attempt
    'CREATE TABLE login_attempt (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        email_hmac BINARY(32) NULL,
        ip VARCHAR(45) NOT NULL,
        at DATETIME(3) NOT NULL,
        ok TINYINT(1) NOT NULL,
        kind ENUM(\'password\',\'totp\',\'unlock\',\'reauth\') NOT NULL DEFAULT \'password\',
        user_id BIGINT UNSIGNED NULL,
        KEY ix_la_email (email_hmac, at),
        KEY ix_la_ip (ip, at)
    )' . $T,

    // Generic fixed-window counters (API token rate limit, self-serve link tries).
    'CREATE TABLE rate_limit (
        rl_key VARCHAR(190) NOT NULL,
        window_start DATETIME NOT NULL,
        hits INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (rl_key, window_start)
    )' . $T,

    // ---------------------------------------------------------------- §6.3 shift_pattern
    'CREATE TABLE shift_pattern (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        weekday TINYINT UNSIGNED NOT NULL COMMENT \'ISO: 1=Mon .. 7=Sun\',
        start_time TIME NOT NULL,
        end_time TIME NOT NULL,
        valid_from DATE NOT NULL,
        valid_to DATE NULL,
        version INT UNSIGNED NOT NULL DEFAULT 1,
        created_at DATETIME(3) NOT NULL,
        updated_at DATETIME(3) NOT NULL,
        updated_by VARCHAR(32) NULL,
        KEY ix_shift_day (weekday, valid_from),
        CONSTRAINT fk_shift_user FOREIGN KEY (user_id) REFERENCES `user` (id)
    )' . $T,

    'CREATE TABLE release_batch (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        released_at DATETIME(3) NOT NULL,
        size INT UNSIGNED NOT NULL,
        created_by BIGINT UNSIGNED NULL
    )' . $T,

    // ---------------------------------------------------------------- §6.4 lead
    // DECISION: phone_e164 is not stored in plain; phone_enc holds the E.164 form,
    // phone_hmac is its exact-match blind index (upsert match), and phone_gram holds
    // the 4-digit-window index (phone_digits_idx in §6).
    'CREATE TABLE `lead` (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        public_id CHAR(26) NOT NULL,
        source ENUM(\'facebook\',\'instagram\',\'website\',\'banner\',\'leaflet\',\'fbgroups\',\'phone\',\'walk_in\',\'word_of_mouth\',\'other\') NOT NULL DEFAULT \'other\',
        ad_id VARCHAR(64) NULL,
        ad_name VARCHAR(190) NULL,
        meta_lead_id VARCHAR(64) NULL,
        sheet_row INT UNSIGNED NULL,
        signed_up_at DATETIME(3) NOT NULL,
        manual TINYINT(1) NOT NULL DEFAULT 0,
        created_by VARCHAR(32) NULL,

        name VARCHAR(160) NOT NULL,
        first_name VARCHAR(80) NOT NULL,
        name_norm VARCHAR(160) NOT NULL,
        phone_enc VARBINARY(255) NULL,
        phone_hmac BINARY(32) NULL,
        phone_type ENUM(\'mobile\',\'landline\',\'invalid\',\'unknown\') NOT NULL DEFAULT \'unknown\',
        phone_status ENUM(\'ok\',\'wrong\',\'unknown\') NOT NULL DEFAULT \'ok\',
        whatsapp_ok TINYINT(1) NOT NULL DEFAULT 1,
        email_enc VARBINARY(512) NULL,
        email_hmac BINARY(32) NULL,
        email_status ENUM(\'ok\',\'bounced\',\'none\') NOT NULL DEFAULT \'none\',
        postcode VARCHAR(10) NULL,
        postcode_key VARCHAR(8) NULL,
        alt_contact_name VARCHAR(80) NULL,
        alt_contact_phone_enc VARBINARY(255) NULL,
        alt_contact_phone_hmac BINARY(32) NULL,
        preferred_channel ENUM(\'call\',\'whatsapp\',\'email\') NULL,

        form_people TINYINT UNSIGNED NULL COMMENT \'4 means 4+\',
        form_who_for ENUM(\'adult\',\'child\',\'family\') NULL,
        form_registered_elsewhere ENUM(\'yes\',\'no\',\'not_sure\') NULL,
        family_closed TINYINT(1) NOT NULL DEFAULT 0,

        consent_source ENUM(\'meta_form\',\'website_form\',\'staff_phone\',\'staff_in_person\',\'import\') NULL,
        consent_at DATETIME(3) NULL,
        consent_by_user_id BIGINT UNSIGNED NULL,
        consent_text_version VARCHAR(32) NULL,
        marketing_opt_in TINYINT(1) NOT NULL DEFAULT 0,
        marketing_opt_in_at DATETIME(3) NULL,

        stage ENUM(\'new\',\'awaiting\',\'tocall\',\'callback\',\'complete\',\'booked\',\'lost\') NOT NULL DEFAULT \'new\',
        stage_entered_at DATETIME(3) NOT NULL,

        next_step_type ENUM(\'ring\',\'callback\',\'whatsapp\',\'email\',\'check_reply\',\'none\') NOT NULL DEFAULT \'none\',
        next_step_at DATETIME(3) NULL,
        next_step_band ENUM(\'A\',\'B\',\'C\') NULL,
        next_step_note VARCHAR(255) NULL,
        next_step_user_id BIGINT UNSIGNED NULL COMMENT \'null = anyone on shift\',
        next_step_source ENUM(\'staff\',\'rule\',\'import\') NULL COMMENT \'DECISION: lets R4 see a staff-set next step\',
        callback_said VARCHAR(140) NULL,
        callback_booked_by BIGINT UNSIGNED NULL,

        attempts_total SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        attempts_today TINYINT UNSIGNED NOT NULL DEFAULT 0,
        attempts_today_date DATE NULL,
        attempts_since_reached SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        bands_tried SET(\'A\',\'B\',\'C\') NOT NULL DEFAULT \'\',
        voicemail_left_at DATETIME(3) NULL,
        reached_at DATETIME(3) NULL,
        skip_until DATETIME(3) NULL,
        skip_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,

        last_contact_at DATETIME(3) NULL,
        last_contact_channel ENUM(\'call\',\'whatsapp\',\'email\',\'text\',\'in_person\') NULL,
        last_contact_by VARCHAR(32) NULL,
        first_human_contact_at DATETIME(3) NULL,

        first_email_sent_at DATETIME(3) NULL,
        text_hold_until DATETIME(3) NULL,
        text_sent_at DATETIME(3) NULL COMMENT \'the one-text meter: write-once\',
        text_skip TINYINT(1) NOT NULL DEFAULT 0,

        stop_all TINYINT(1) NOT NULL DEFAULT 0,
        stop_call TINYINT(1) NOT NULL DEFAULT 0,
        stop_whatsapp TINYINT(1) NOT NULL DEFAULT 0,
        stop_email TINYINT(1) NOT NULL DEFAULT 0,
        stop_reason VARCHAR(255) NULL,
        stop_how ENUM(\'phone\',\'whatsapp\',\'email\',\'sms\',\'in_person\',\'claude\') NULL,
        stop_by VARCHAR(32) NULL,
        stop_at DATETIME(3) NULL,

        lost_reason ENUM(\'has_dentist\',\'moved_away\',\'too_far\',\'by_mistake\',\'doesnt_want_to_wait\',\'couldnt_reach\',\'duplicate\',\'other\') NULL,
        lost_note VARCHAR(255) NULL,
        lost_at DATETIME(3) NULL,
        retention_review_at DATETIME(3) NULL,
        erased_at DATETIME(3) NULL,

        owner_user_id BIGINT UNSIGNED NULL,
        lock_user_id BIGINT UNSIGNED NULL,
        lock_session_id BIGINT UNSIGNED NULL,
        lock_token CHAR(32) NULL,
        lock_expires_at DATETIME(3) NULL,

        booking_stage ENUM(\'to_book\',\'offered\',\'booked\',\'attended\',\'no_show\',\'rebook\') NULL,
        released_at DATETIME(3) NULL,
        release_batch_id BIGINT UNSIGNED NULL,

        background_notes_enc BLOB NULL COMMENT \'the prototype "Earlier notes"\',
        is_practice TINYINT(1) NOT NULL DEFAULT 0,
        merged_into_id BIGINT UNSIGNED NULL,

        version INT UNSIGNED NOT NULL DEFAULT 1,
        created_at DATETIME(3) NOT NULL,
        updated_at DATETIME(3) NOT NULL,
        updated_by VARCHAR(32) NULL,

        UNIQUE KEY uq_lead_public (public_id),
        UNIQUE KEY uq_lead_meta (meta_lead_id),
        UNIQUE KEY uq_lead_sheet (sheet_row),
        KEY ix_lead_phone (phone_hmac),
        KEY ix_lead_alt_phone (alt_contact_phone_hmac),
        KEY ix_lead_email (email_hmac),
        KEY ix_lead_postcode (postcode_key),
        KEY ix_lead_name (name_norm),
        KEY ix_lead_queue (stage, next_step_at),
        KEY ix_lead_lock (lock_user_id, lock_expires_at),
        KEY ix_lead_signed (signed_up_at),
        KEY ix_lead_live (is_practice, merged_into_id, erased_at),
        CONSTRAINT fk_lead_owner FOREIGN KEY (owner_user_id) REFERENCES `user` (id),
        CONSTRAINT fk_lead_lock FOREIGN KEY (lock_user_id) REFERENCES `user` (id),
        CONSTRAINT fk_lead_next FOREIGN KEY (next_step_user_id) REFERENCES `user` (id),
        CONSTRAINT fk_lead_merged FOREIGN KEY (merged_into_id) REFERENCES `lead` (id),
        CONSTRAINT fk_lead_batch FOREIGN KEY (release_batch_id) REFERENCES release_batch (id)
    )' . $T,

    // phone_digits_idx (§6): one row per distinct 4-digit window of each number.
    'CREATE TABLE phone_gram (
        lead_id BIGINT UNSIGNED NOT NULL,
        kind ENUM(\'main\',\'alt\') NOT NULL,
        gram BINARY(8) NOT NULL,
        PRIMARY KEY (lead_id, kind, gram),
        KEY ix_gram (gram),
        CONSTRAINT fk_gram_lead FOREIGN KEY (lead_id) REFERENCES `lead` (id) ON DELETE CASCADE
    )' . $T,

    // ---------------------------------------------------------------- §6.5 person
    // DECISION: dob_hmac (exact-match blind index for the name+DOB duplicate check) and
    // proposed_enc (encrypted JSON of new details that differ from Dentally, §5.3) added.
    'CREATE TABLE person (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        public_id CHAR(26) NOT NULL,
        lead_id BIGINT UNSIGNED NOT NULL,
        role ENUM(\'main\',\'member\') NOT NULL,
        sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
        first_name VARCHAR(80) NULL,
        last_name VARCHAR(80) NULL,
        name_norm VARCHAR(160) NOT NULL DEFAULT \'\',
        dob_enc VARBINARY(128) NULL,
        dob_hmac BINARY(32) NULL,
        birth_year SMALLINT UNSIGNED NULL,
        address_line1_enc VARBINARY(512) NULL,
        postcode VARCHAR(10) NULL,
        postcode_key VARCHAR(8) NULL,
        dentally_patient_id VARCHAR(32) NULL,
        dentally_status ENUM(\'not_yet\',\'pending\',\'in_dentally\',\'error\') NOT NULL DEFAULT \'not_yet\',
        dentally_error VARCHAR(255) NULL,
        dentally_synced_at DATETIME(3) NULL,
        details_source ENUM(\'call\',\'whatsapp\',\'email\',\'self_serve\',\'claude_reply\',\'staff_form\',\'import\') NULL,
        confirmed_read_back TINYINT(1) NOT NULL DEFAULT 0,
        details_taken_by BIGINT UNSIGNED NULL,
        details_taken_at DATETIME(3) NULL,
        proposed_enc BLOB NULL,
        booking_appointment_ref VARCHAR(64) NULL,
        booking_at DATETIME(3) NULL,
        erased_at DATETIME(3) NULL,
        version INT UNSIGNED NOT NULL DEFAULT 1,
        created_at DATETIME(3) NOT NULL,
        updated_at DATETIME(3) NOT NULL,
        updated_by VARCHAR(32) NULL,
        UNIQUE KEY uq_person_public (public_id),
        KEY ix_person_lead (lead_id, role),
        KEY ix_person_name (name_norm),
        KEY ix_person_dob (dob_hmac),
        KEY ix_person_dentally (dentally_status),
        CONSTRAINT fk_person_lead FOREIGN KEY (lead_id) REFERENCES `lead` (id),
        CONSTRAINT fk_person_taker FOREIGN KEY (details_taken_by) REFERENCES `user` (id)
    )' . $T,

    // ---------------------------------------------------------------- §6.6 activity
    'CREATE TABLE activity (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        public_id CHAR(26) NOT NULL,
        lead_id BIGINT UNSIGNED NOT NULL,
        person_id BIGINT UNSIGNED NULL,
        at DATETIME(3) NOT NULL,
        actor_type ENUM(\'user\',\'claude\',\'system\',\'patient\') NOT NULL,
        actor_user_id BIGINT UNSIGNED NULL,
        kind ENUM(\'call_out\',\'call_in\',\'whatsapp\',\'email\',\'text\',\'note\',\'details\',\'stage\',\'next_step\',\'stop\',\'reply\',\'claude\',\'system\',\'question\') NOT NULL,
        outcome VARCHAR(40) NULL,
        band ENUM(\'A\',\'B\',\'C\') NULL,
        template_key VARCHAR(32) NULL,
        number_used ENUM(\'main\',\'alt\') NULL,
        text_enc BLOB NULL COMMENT \'notes and replies, encrypted\',
        meta_json JSON NULL,
        dial_id BIGINT UNSIGNED NULL,
        undo_of_activity_id BIGINT UNSIGNED NULL,
        undone_at DATETIME(3) NULL,
        undone_by BIGINT UNSIGNED NULL,
        UNIQUE KEY uq_activity_public (public_id),
        KEY ix_activity_lead (lead_id, at),
        KEY ix_activity_user (actor_user_id, at),
        KEY ix_activity_kind (kind, at),
        CONSTRAINT fk_act_lead FOREIGN KEY (lead_id) REFERENCES `lead` (id),
        CONSTRAINT fk_act_person FOREIGN KEY (person_id) REFERENCES person (id),
        CONSTRAINT fk_act_user FOREIGN KEY (actor_user_id) REFERENCES `user` (id)
    )' . $T,

    // ---------------------------------------------------------------- §6.7 dial
    'CREATE TABLE dial (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        public_id CHAR(26) NOT NULL,
        lead_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL,
        session_id BIGINT UNSIGNED NULL,
        number_used ENUM(\'main\',\'alt\') NOT NULL DEFAULT \'main\',
        started_at DATETIME(3) NOT NULL,
        returned_at DATETIME(3) NULL,
        outcome_activity_id BIGINT UNSIGNED NULL,
        source ENUM(\'tool_phone\',\'tool_laptop\',\'handset\',\'other_phone\') NOT NULL,
        status ENUM(\'open\',\'logged\',\'no_outcome\',\'abandoned\') NOT NULL DEFAULT \'open\',
        UNIQUE KEY uq_dial_public (public_id),
        KEY ix_dial_user (user_id, started_at),
        KEY ix_dial_open (status, started_at),
        CONSTRAINT fk_dial_lead FOREIGN KEY (lead_id) REFERENCES `lead` (id),
        CONSTRAINT fk_dial_user FOREIGN KEY (user_id) REFERENCES `user` (id)
    )' . $T,

    // ---------------------------------------------------------------- §6.8 outbox
    // L3 in the database: one send_text per lead, ever (generated column + unique key;
    // a cancelled text keeps its slot, so a text can never be queued twice).
    'CREATE TABLE outbox (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        public_id CHAR(26) NOT NULL,
        lead_id BIGINT UNSIGNED NULL,
        person_id BIGINT UNSIGNED NULL,
        action ENUM(\'send_email\',\'send_text\',\'push_dentally\',\'dentally_note\',\'erase\',\'summary_email\',\'fetch_availability\') NOT NULL,
        template_key VARCHAR(32) NULL,
        payload_json JSON NULL,
        idempotency_key VARCHAR(80) NOT NULL,
        created_at DATETIME(3) NOT NULL,
        created_by VARCHAR(32) NULL,
        not_before DATETIME(3) NOT NULL,
        status ENUM(\'queued\',\'claimed\',\'done\',\'failed\',\'cancelled\') NOT NULL DEFAULT \'queued\',
        claimed_at DATETIME(3) NULL,
        lease_until DATETIME(3) NULL,
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        result_json JSON NULL,
        cancel_reason VARCHAR(64) NULL,
        completed_at DATETIME(3) NULL,
        text_once_lead_id BIGINT UNSIGNED AS (IF(action = \'send_text\', lead_id, NULL)) STORED,
        UNIQUE KEY uq_outbox_public (public_id),
        UNIQUE KEY uq_outbox_idem (idempotency_key),
        UNIQUE KEY uq_outbox_one_text (text_once_lead_id),
        KEY ix_outbox_claim (status, not_before),
        KEY ix_outbox_lead (lead_id, status),
        CONSTRAINT fk_outbox_lead FOREIGN KEY (lead_id) REFERENCES `lead` (id),
        CONSTRAINT fk_outbox_person FOREIGN KEY (person_id) REFERENCES person (id)
    )' . $T,

    // ---------------------------------------------------------------- §6.9 flag
    // DECISION: kinds outbox_failed (§8.3 "after 3 failures") and audit_broken (§10.4
    // daily verify) added; open_key stops the same open flag being raised twice.
    'CREATE TABLE flag (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        public_id CHAR(26) NOT NULL,
        lead_id BIGINT UNSIGNED NULL,
        person_id BIGINT UNSIGNED NULL,
        user_id BIGINT UNSIGNED NULL COMMENT \'subject user, e.g. login_lockout\',
        kind ENUM(\'ask_hamza\',\'reply_to_check\',\'dentally_error\',\'missed_callback\',\'not_reached\',\'cant_reach\',\'duplicate\',\'details_differ\',\'stop_undo_request\',\'claude_down\',\'retention_review\',\'login_lockout\',\'outbox_failed\',\'audit_broken\') NOT NULL,
        created_at DATETIME(3) NOT NULL,
        created_by VARCHAR(32) NULL,
        text_enc BLOB NULL,
        suggested_action_json JSON NULL,
        assignee ENUM(\'owner\',\'anyone\') NOT NULL DEFAULT \'owner\',
        dedupe_key VARCHAR(64) NULL,
        resolved_at DATETIME(3) NULL,
        resolved_by VARCHAR(32) NULL,
        resolution_note VARCHAR(500) NULL,
        version INT UNSIGNED NOT NULL DEFAULT 1,
        open_key VARCHAR(100) AS (IF(resolved_at IS NULL AND dedupe_key IS NOT NULL, CONCAT(kind, \':\', dedupe_key), NULL)) STORED,
        UNIQUE KEY uq_flag_public (public_id),
        UNIQUE KEY uq_flag_open (open_key),
        KEY ix_flag_open (resolved_at, kind),
        KEY ix_flag_lead (lead_id, resolved_at),
        CONSTRAINT fk_flag_lead FOREIGN KEY (lead_id) REFERENCES `lead` (id)
    )' . $T,

    // ---------------------------------------------------------------- §6.10 change_log (the feed Claude reads)
    'CREATE TABLE change_log (
        seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        at DATETIME(3) NOT NULL,
        entity ENUM(\'lead\',\'person\',\'stop\',\'outbox\',\'erase\') NOT NULL,
        entity_id CHAR(26) NOT NULL,
        op VARCHAR(32) NOT NULL,
        fields_json JSON NULL,
        KEY ix_change_at (at)
    )' . $T,

    // ---------------------------------------------------------------- §10.4 audit
    // seq is assigned by the app under a lock on audit_head (no gaps, strict order).
    'CREATE TABLE audit (
        seq BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        at DATETIME(3) NOT NULL,
        actor_type ENUM(\'user\',\'claude\',\'system\',\'patient\',\'installer\') NOT NULL,
        actor_id VARCHAR(32) NULL,
        session_id BIGINT UNSIGNED NULL,
        ip VARCHAR(45) NULL,
        user_agent VARCHAR(255) NULL,
        action VARCHAR(64) NOT NULL,
        entity VARCHAR(32) NULL,
        entity_id VARCHAR(32) NULL,
        before_json JSON NULL,
        after_json JSON NULL,
        reason VARCHAR(500) NULL,
        prev_hash CHAR(64) NOT NULL,
        hash CHAR(64) NOT NULL,
        KEY ix_audit_at (at),
        KEY ix_audit_entity (entity, entity_id),
        KEY ix_audit_actor (actor_type, actor_id)
    )' . $T,

    'CREATE TABLE audit_value (
        seq BIGINT UNSIGNED NOT NULL,
        field VARCHAR(64) NOT NULL,
        before_enc BLOB NULL,
        after_enc BLOB NULL,
        value_hash CHAR(64) NOT NULL,
        lead_id BIGINT UNSIGNED NULL,
        person_id BIGINT UNSIGNED NULL,
        PRIMARY KEY (seq, field),
        KEY ix_av_lead (lead_id),
        KEY ix_av_person (person_id)
    )' . $T,

    'CREATE TABLE audit_head (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
        seq BIGINT UNSIGNED NOT NULL,
        hash CHAR(64) NOT NULL
    )' . $T,

    // ---------------------------------------------------------------- §6.10 templates & wording
    // DECISION: channel adds "answer" for the approved "They asked..." answers (§12.4).
    'CREATE TABLE template (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        template_key VARCHAR(32) NOT NULL,
        channel ENUM(\'whatsapp\',\'email\',\'script\',\'voicemail\',\'text_record\',\'answer\') NOT NULL,
        name VARCHAR(80) NOT NULL,
        use_key VARCHAR(40) NULL,
        type ENUM(\'service\',\'marketing\') NOT NULL DEFAULT \'service\',
        subject VARCHAR(190) NULL,
        body TEXT NOT NULL,
        status ENUM(\'draft\',\'approved\') NOT NULL DEFAULT \'draft\',
        approved_by BIGINT UNSIGNED NULL,
        approved_at DATETIME(3) NULL,
        approval_note VARCHAR(190) NULL,
        sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        version INT UNSIGNED NOT NULL DEFAULT 1,
        used_count INT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME(3) NOT NULL,
        updated_at DATETIME(3) NOT NULL,
        updated_by VARCHAR(32) NULL,
        UNIQUE KEY uq_template_key (template_key)
    )' . $T,

    // Never serialised to a non-owner client (§6.10, §12.6).
    'CREATE TABLE blocked_term (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        term VARCHAR(120) NOT NULL,
        kind ENUM(\'name\',\'phrase\') NOT NULL DEFAULT \'name\',
        added_by BIGINT UNSIGNED NULL,
        added_at DATETIME(3) NOT NULL
    )' . $T,

    // ---------------------------------------------------------------- §7 rules
    'CREATE TABLE rule (
        rule_key VARCHAR(8) NOT NULL PRIMARY KEY,
        name VARCHAR(190) NOT NULL,
        enabled TINYINT(1) NOT NULL DEFAULT 1,
        params_json JSON NULL,
        runs ENUM(\'instant\',\'claude\',\'daily\',\'cron\',\'none\') NOT NULL,
        locked TINYINT(1) NOT NULL DEFAULT 0,
        version INT UNSIGNED NOT NULL DEFAULT 1,
        updated_at DATETIME(3) NOT NULL,
        updated_by VARCHAR(32) NULL
    )' . $T,

    'CREATE TABLE rule_fire (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        rule_key VARCHAR(8) NOT NULL,
        lead_id BIGINT UNSIGNED NULL,
        at DATETIME(3) NOT NULL,
        KEY ix_rf (rule_key, at)
    )' . $T,

    // ---------------------------------------------------------------- §5.12 link_token
    'CREATE TABLE link_token (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        lead_id BIGINT UNSIGNED NOT NULL,
        token_hash CHAR(64) NOT NULL,
        created_at DATETIME(3) NOT NULL,
        expires_at DATETIME(3) NOT NULL,
        opened_at DATETIME(3) NULL,
        used_at DATETIME(3) NULL,
        revoked_at DATETIME(3) NULL,
        sent_via VARCHAR(16) NULL,
        UNIQUE KEY uq_link_hash (token_hash),
        KEY ix_link_lead (lead_id),
        CONSTRAINT fk_link_lead FOREIGN KEY (lead_id) REFERENCES `lead` (id)
    )' . $T,

    // ---------------------------------------------------------------- money (owner only)
    'CREATE TABLE ad_metric (
        date DATE NOT NULL,
        ad_id VARCHAR(64) NOT NULL,
        ad_name VARCHAR(190) NULL,
        spend_pence INT UNSIGNED NOT NULL DEFAULT 0,
        impressions INT UNSIGNED NULL,
        clicks INT UNSIGNED NULL,
        meta_leads INT UNSIGNED NULL,
        pushed_at DATETIME(3) NOT NULL,
        PRIMARY KEY (date, ad_id)
    )' . $T,

    'CREATE TABLE offline_cost (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        source VARCHAR(32) NOT NULL,
        date DATE NOT NULL,
        amount_pence INT UNSIGNED NOT NULL,
        note VARCHAR(190) NULL,
        entered_by BIGINT UNSIGNED NULL,
        created_at DATETIME(3) NOT NULL
    )' . $T,

    // ---------------------------------------------------------------- Claude
    'CREATE TABLE api_token (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        public_id CHAR(26) NOT NULL,
        name VARCHAR(80) NOT NULL,
        kind ENUM(\'claude\',\'intake\') NOT NULL DEFAULT \'claude\',
        token_hash CHAR(64) NOT NULL,
        token_hint VARCHAR(16) NOT NULL COMMENT \'first chars, for display\',
        scopes JSON NOT NULL COMMENT \'{"scope": null | "expires ISO"}\',
        created_at DATETIME(3) NOT NULL,
        created_by VARCHAR(32) NULL,
        last_used_at DATETIME(3) NULL,
        last_used_ip VARCHAR(45) NULL,
        revoked_at DATETIME(3) NULL,
        UNIQUE KEY uq_token_public (public_id),
        UNIQUE KEY uq_token_hash (token_hash)
    )' . $T,

    'CREATE TABLE claude_run (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        public_id CHAR(26) NOT NULL,
        token_id BIGINT UNSIGNED NULL,
        started_at DATETIME(3) NOT NULL,
        finished_at DATETIME(3) NULL,
        next_expected_at DATETIME(3) NULL,
        counts_json JSON NULL,
        errors_json JSON NULL,
        status ENUM(\'running\',\'ok\',\'errors\',\'failed\') NOT NULL DEFAULT \'running\',
        UNIQUE KEY uq_run_public (public_id),
        KEY ix_run_started (started_at)
    )' . $T,

    // Settings > Claude & API shows the last 50 calls (§4.14). No bodies, no patient values.
    'CREATE TABLE api_call_log (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        token_id BIGINT UNSIGNED NULL,
        at DATETIME(3) NOT NULL,
        method VARCHAR(8) NOT NULL,
        path VARCHAR(190) NOT NULL,
        status SMALLINT UNSIGNED NOT NULL,
        ms INT UNSIGNED NOT NULL,
        KEY ix_acl (token_id, at)
    )' . $T,

    // Idempotency-Key replay store (§8.1). Response bodies are encrypted (they can
    // hold rendered messages). Purged after 7 days by cron.
    'CREATE TABLE idempotency (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        token_id BIGINT UNSIGNED NOT NULL,
        idem_key VARCHAR(128) NOT NULL,
        method VARCHAR(8) NOT NULL,
        path VARCHAR(190) NOT NULL,
        request_hash CHAR(64) NOT NULL,
        response_status SMALLINT UNSIGNED NULL,
        response_enc MEDIUMBLOB NULL,
        created_at DATETIME(3) NOT NULL,
        UNIQUE KEY uq_idem (token_id, idem_key),
        KEY ix_idem_created (created_at)
    )' . $T,

    // ---------------------------------------------------------------- settings, tags
    'CREATE TABLE setting (
        setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
        value_json JSON NULL,
        version INT UNSIGNED NOT NULL DEFAULT 1,
        updated_at DATETIME(3) NOT NULL,
        updated_by VARCHAR(32) NULL
    )' . $T,

    'CREATE TABLE tag (
        tag_key VARCHAR(40) NOT NULL PRIMARY KEY,
        label VARCHAR(80) NOT NULL,
        fixed TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME(3) NOT NULL
    )' . $T,

    'CREATE TABLE lead_tag (
        lead_id BIGINT UNSIGNED NOT NULL,
        tag_key VARCHAR(40) NOT NULL,
        created_at DATETIME(3) NOT NULL,
        created_by VARCHAR(32) NULL,
        PRIMARY KEY (lead_id, tag_key),
        KEY ix_lt_tag (tag_key),
        CONSTRAINT fk_lt_lead FOREIGN KEY (lead_id) REFERENCES `lead` (id),
        CONSTRAINT fk_lt_tag FOREIGN KEY (tag_key) REFERENCES tag (tag_key)
    )' . $T,

    // Handset pairing (§4.4.4, Monday stretch): 2-minute code shown as a QR.
    'CREATE TABLE handset_pairing (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        code_hash CHAR(64) NOT NULL,
        session_id BIGINT UNSIGNED NOT NULL,
        created_at DATETIME(3) NOT NULL,
        expires_at DATETIME(3) NOT NULL,
        used_at DATETIME(3) NULL,
        handset_session_id BIGINT UNSIGNED NULL,
        UNIQUE KEY uq_pair_code (code_hash)
    )' . $T,
];
