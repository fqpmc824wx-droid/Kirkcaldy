<?php
declare(strict_types=1);

namespace KD\Domain;

use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Ulid;

/**
 * The Practice Patient (§4.1): a lead with is_practice = 1 on 07700 900000
 * (Ofcom drama range: rings nobody). Excluded from the change feed, Claude
 * and every number. Seeded by the installer.
 *
 * POST /api/practice/reset calls reset(); the queue only offers this lead through
 * POST /api/queue/claim {practice: true} (the first-login practice run).
 */
final class PracticePatient
{
    public const PHONE = '+447700900000';

    public static function seed(): int
    {
        $existing = Db::val('SELECT id FROM `lead` WHERE is_practice = 1 LIMIT 1');
        if ($existing !== null) {
            return (int)$existing;
        }
        return Db::tx(static function (): int {
            $now = Clock::db();
            $pub = Ulid::new();
            $row = [
                'public_id' => $pub,
                'source' => 'other',
                'signed_up_at' => $now,
                'manual' => 1,
                'created_by' => 'system',
                'phone_status' => 'ok',
                'postcode' => 'KY1 1RW',
                'postcode_key' => 'KY11RW',
                'form_people' => 2,
                'form_who_for' => 'family',
                'family_closed' => 0,
                'consent_source' => 'import',
                'consent_at' => $now,
                'stage' => 'new',
                'stage_entered_at' => $now,
                'next_step_type' => 'ring',
                'next_step_at' => $now,
                'next_step_source' => 'rule',
                'is_practice' => 1,
                'created_at' => $now,
                'updated_at' => $now,
                'updated_by' => 'system',
            ] + ContactIndex::phoneColumns(self::PHONE) + ContactIndex::emailColumns(null) + Names::leadColumns('Practice Patient', $pub, 'Practice');
            $leadId = Db::insert('lead', $row);
            $personPub = Ulid::new();
            Db::insert('person', Names::personColumns('Practice', 'Patient', $personPub) + [
                'public_id' => $personPub,
                'lead_id' => $leadId,
                'role' => 'main',
                'postcode' => 'KY1 1RW',
                'postcode_key' => 'KY11RW',
                'created_at' => $now,
                'updated_at' => $now,
                'updated_by' => 'system',
            ]);
            Audit::record('practice_seed', 'lead', $pub, null, ['is_practice' => true], ['lead_id' => $leadId]);
            // Deliberately no ChangeFeed row: the Practice Patient never reaches Claude.
            return $leadId;
        });
    }

    /**
     * POST /api/practice/reset: put the Practice Patient back as new for the next starter.
     * Clears its timeline, dials, flags, messages and tags, removes added family members,
     * blanks the main person's details and resets stage, attempts and next step. Never
     * touches a real lead (is_practice = 1 only). Audited 'practice_reset'.
     */
    public static function reset(): string
    {
        $id = self::seed();
        return Db::tx(static function () use ($id): string {
            $lead = Db::one('SELECT * FROM `lead` WHERE id = :id AND is_practice = 1 FOR UPDATE', ['id' => $id]);
            if ($lead === null) {
                throw new \LogicException('Practice Patient missing');
            }
            $now = Clock::db();
            Db::exec('DELETE FROM activity WHERE lead_id = :l', ['l' => $id]);
            Db::exec('DELETE FROM dial WHERE lead_id = :l', ['l' => $id]);
            Db::exec('DELETE FROM flag WHERE lead_id = :l', ['l' => $id]);
            Db::exec('DELETE FROM staff_message WHERE lead_id = :l', ['l' => $id]);
            Db::exec('DELETE FROM lead_tag WHERE lead_id = :l', ['l' => $id]);
            Db::exec('DELETE FROM outbox WHERE lead_id = :l', ['l' => $id]); // never any: the outbox refuses the practice lead
            Db::exec("DELETE FROM person WHERE lead_id = :l AND role = 'member'", ['l' => $id]);
            if (\KD\Core\Schema::auditCtxReady()) {
                Db::exec("UPDATE person SET dentally_error_enc = NULL WHERE lead_id = :l AND role = 'main'", ['l' => $id]);
            }
            foreach (Db::all("SELECT id, public_id FROM person WHERE lead_id = :l AND role = 'main'", ['l' => $id]) as $mp) {
                Db::update('person', Names::personColumns('Practice', 'Patient', (string)$mp['public_id']), 'id = :id', ['id' => (int)$mp['id']]);
            }
            Db::exec("UPDATE person SET dob_enc = NULL, dob_hmac = NULL,
                        birth_year = NULL, address_line1_enc = NULL, postcode = 'KY1 1RW', postcode_key = 'KY11RW', dentally_patient_id = NULL,
                        dentally_status = 'not_yet', dentally_error = NULL, dentally_synced_at = NULL, details_source = NULL, confirmed_read_back = 0,
                        details_taken_by = NULL, details_taken_at = NULL, proposed_enc = NULL, version = version + 1, updated_at = :t, updated_by = 'system'
                      WHERE lead_id = :l AND role = 'main'", ['l' => $id, 't' => $now]);
            Db::exec("UPDATE `lead` SET stage = 'new', stage_entered_at = :t, next_step_type = 'ring', next_step_at = :t, next_step_band = NULL,
                        next_step_user_id = NULL, next_step_source = 'rule', callback_booked_by = NULL,
                        attempts_total = 0, attempts_today = 0, attempts_today_date = NULL, attempts_since_reached = 0, bands_tried = '',
                        voicemail_left_at = NULL, reached_at = NULL, skip_until = NULL, skip_count = 0, last_contact_at = NULL,
                        last_contact_channel = NULL, last_contact_by = NULL, first_human_contact_at = NULL, phone_status = 'ok', whatsapp_ok = 1,
                        family_closed = 0, form_people = 2, form_who_for = 'family', preferred_channel = NULL,
                        stop_all = 0, stop_call = 0, stop_whatsapp = 0, stop_email = 0, stop_how = NULL, stop_by = NULL, stop_at = NULL,
                        lost_reason = NULL, lost_at = NULL, retention_review_at = NULL, owner_user_id = NULL,
                        lock_user_id = NULL, lock_session_id = NULL, lock_token = NULL, lock_expires_at = NULL, lock_since = NULL,
                        version = version + 1, updated_at = :t, updated_by = :b
                      WHERE id = :l AND is_practice = 1", ['l' => $id, 't' => $now, 'b' => \KD\Core\Actor::current()->tag()]);
            // The notes (next step, call-back, Stop, Not going ahead): every stored column, whatever the schema state (FreeText, B2).
            Db::update('lead', FreeText::columns(['next_step_note' => null, 'callback_said' => null, 'stop_reason' => null, 'lost_note' => null]),
                'id = :l AND is_practice = 1', ['l' => $id]);
            Audit::record('practice_reset', 'lead', (string)$lead['public_id'], null, ['is_practice' => true], ['lead_id' => $id]);
            return (string)$lead['public_id'];
        });
    }
}
