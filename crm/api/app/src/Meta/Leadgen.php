<?php
declare(strict_types=1);

namespace KD\Meta;

use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Domain\Flags;
use KD\Domain\Leads;
use KD\Domain\Rules;
use KD\Domain\Settings;
use KD\Domain\SignupBusy;
use KD\Domain\Signups;
use KD\Meta\Transport\TransportError;

/**
 * Phase A, instant sign-ups (META_INTEGRATION §1.5 A1, A5–A7, A10). For each queued `meta_lead_intake` row of
 * the known Page whose form is Live or Test: GET /{leadgen_id} with the Page token → FormMap → Signups::upsert
 * (consent.source = meta_form), under the sign-up lock. Never a GET for any other form, and none while
 * meta_leads_live is off (rows wait as `held`, ids only).
 *
 * - Test leads (a Test form; organic + no ad + an example.com email; Meta's testing-tool values) → `ignored_test`,
 *   no person; only the mapped field names are kept, for "Last test sign-up 14:02 · fields found: …".
 * - The dashboard's sample id (one digit repeated, e.g. 444444444444) fails with 100/33 → `sample`, no flag.
 *   Any other 100/33 twice → `gone`.
 * - The opener is left out (the sheet sends it, §1.7): R1 takes the one-text slot as opener_sent_by_sheet and
 *   queues no C1. The intake row is marked opener_assumed for the reconciliation with Claude's sheet row.
 */
final class Leadgen
{
    public const FIELDS = 'id,created_time,ad_id,ad_name,adset_id,adset_name,campaign_id,campaign_name,form_id,field_data,platform,is_organic,custom_disclaimer_responses';
    /** Backoff after each failure, in minutes (then every 6 hours). */
    public const BACKOFF = [1, 5, 15, 60, 240];
    public const MAX_DAYS = 90;

    public static function backoff(int $attempts): \DateTimeImmutable
    {
        $m = self::BACKOFF[$attempts - 1] ?? 360;
        return Clock::now()->modify("+$m minutes");
    }

    public static function isSampleId(string $id): bool
    {
        return (bool)preg_match('/^(\d)\1{9,}$/', $id);
    }

    /** When meta_leads_live is switched on: held rows under 90 days old become queued; older ones are left. */
    public static function releaseHeld(): int
    {
        if (Settings::get('meta_leads_live', false) !== true) {
            return 0;
        }
        return Db::exec(
            "UPDATE meta_lead_intake SET status = 'queued', next_try_at = :n WHERE status = 'held' AND first_seen_at >= :cut",
            ['n' => Clock::db(), 'cut' => Clock::db(Clock::now()->modify('-' . self::MAX_DAYS . ' days'))]
        );
    }

    /** A form set Live (or Test): its ignored_form rows under 90 days are queued again (held while sign-ups are off). */
    public static function requeueForm(string $formId): int
    {
        $status = Settings::get('meta_leads_live', false) === true ? 'queued' : 'held';
        return Db::exec(
            "UPDATE meta_lead_intake SET status = :s, next_try_at = :n, attempts = 0 WHERE form_id = :f AND status = 'ignored_form' AND first_seen_at >= :cut",
            ['s' => $status, 'n' => Clock::db(), 'f' => $formId, 'cut' => Clock::db(Clock::now()->modify('-' . self::MAX_DAYS . ' days'))]
        );
    }

    /**
     * Process due rows until $max or the deadline (microtime).
     * @return array<string,int>
     */
    public static function processDue(int $max, float $deadline): array
    {
        $rows = Db::all(
            "SELECT * FROM meta_lead_intake WHERE status IN ('queued','failed') AND next_try_at <= :n ORDER BY first_seen_at, leadgen_id LIMIT " . max(1, $max),
            ['n' => Clock::db()]
        );
        $out = [];
        foreach ($rows as $r) {
            if (microtime(true) > $deadline) {
                break;
            }
            $s = self::processSafely($r, null, 'meta_webhook');
            $out[$s] = ($out[$s] ?? 0) + 1;
        }
        return $out;
    }

    /**
     * process(), but one odd sign-up can't stop the rest: anything it throws is logged (class and place only)
     * and the row backs off like any other failure (1, 5, 15… minutes; the leads_failing flag after 8 tries).
     */
    public static function processSafely(array $row, ?array $fetched, string $reason): string
    {
        try {
            return self::process($row, $fetched, $reason);
        } catch (\Throwable $e) {
            \KD\Core\Log::exception($e, 'meta_lead');
            return self::failed((string)$row['leadgen_id'], (int)$row['attempts'], 'error:' . (new \ReflectionClass($e))->getShortName());
        }
    }

    /**
     * One intake row. $fetched: the lead already read by the poll (no second GET).
     * @return string the row's new status (or 'busy' / 'failed')
     */
    public static function process(array $row, ?array $fetched, string $reason): string
    {
        $id = (string)$row['leadgen_id'];
        $page = Assets::page();
        $form = Assets::form((string)$row['form_id']);
        if ($page === null || ($row['page_id'] !== null && (string)$row['page_id'] !== (string)$page['external_id'])) {
            return self::mark($id, 'ignored_form', ['last_error' => 'unknown_asset']);
        }
        if ($form === null || $form['mode'] === 'ignored') {
            return self::mark($id, 'ignored_form', []);
        }
        if (Settings::get('meta_leads_live', false) !== true) {
            return self::mark($id, 'held', []);
        }
        $attempts = (int)$row['attempts'];
        $lead = $fetched;
        if ($lead === null) {
            try {
                $lead = Graph::get('/{lead}', ['lead' => $id], ['fields' => self::FIELDS], 'page')['data'];
            } catch (GraphError $e) {
                if ($e->is(100, 33)) {
                    if (self::isSampleId($id)) {
                        return self::mark($id, 'sample', ['last_error' => $e->code()]);
                    }
                    if ($attempts + 1 >= 2) {
                        return self::mark($id, 'gone', ['last_error' => $e->code(), 'attempts' => $attempts + 1]);
                    }
                }
                if ($e->isAuth() || $e->is(103)) {
                    Flags::raise('meta_down', ['assignee' => 'owner', 'dedupe_key' => 'token',
                        'text' => $e->is(103)
                            ? "Meta won't let Lead Desk read sign-ups (Leads access). Assign Lead Desk as a CRM in Business Settings › Leads access."
                            : "Lead Desk can't read Facebook sign-ups: the Meta token has stopped working. Make a new one and paste it in Settings › Meta connection."]);
                }
                return self::failed($id, $attempts, $e->code());
            } catch (TransportError $e) {
                return self::failed($id, $attempts, 'net:' . $e->kind);
            } catch (MetaNotReady $e) {
                return self::failed($id, $attempts, 'not_set_up:' . $e->what);
            }
        }
        if ((string)($lead['id'] ?? '') !== $id || (isset($lead['form_id']) && (string)$lead['form_id'] !== (string)$row['form_id'])) {
            return self::failed($id, $attempts, 'mismatch');
        }
        $m = FormMap::map($lead, $form);
        $mapped = implode(',', $m['mapped']);
        if ($m['test']) {
            self::mark($id, 'ignored_test', ['mapped_fields' => $mapped]);
            Assets::touch((int)$form['id'], ['last_ok_at' => Clock::db()]);
            JobState::set('last_test_lead', ['last_at' => Clock::now(), 'last_result' => mb_substr($mapped, 0, 64)]);
            return 'ignored_test';
        }
        if ($m['no_name']) {
            Flags::raise('meta_down', ['assignee' => 'owner', 'dedupe_key' => 'map',
                'text' => "A Facebook sign-up arrived without a name. Check the form's questions."]);
            return self::failed($id, $attempts, 'map:no_name', $mapped);
        }
        try {
            $n = Signups::normalise($m['upsert'], 'lead');
        } catch (HttpError) {
            return self::failed($id, $attempts, 'map:invalid', $mapped);
        }
        try {
            return Signups::withLock(static function () use ($id, $n, $reason, $mapped, $form): string {
                return Db::tx(static function () use ($id, $n, $reason, $mapped, $form): string {
                    $cur = Db::one('SELECT status FROM meta_lead_intake WHERE leadgen_id = :g FOR UPDATE', ['g' => $id]);
                    if ($cur !== null && !in_array($cur['status'], ['queued', 'failed'], true)) {
                        return (string)$cur['status']; // another path got there first
                    }
                    $r = Signups::upsertOne($n, false, ['path' => $reason, 'reason' => $reason]);
                    if ($r['result'] === 'erased') {
                        self::mark($id, 'erased', ['mapped_fields' => $mapped]);
                        return 'erased';
                    }
                    // Not create-only, so duplicate_suspected here means a new (separate) sign-up was created.
                    $created = in_array($r['result'], ['created', 'duplicate_suspected'], true);
                    self::mark($id, 'upserted', [
                        'upserted_at' => Clock::db(), 'lead_id' => $r['lead_id'] ?? null, 'result' => $r['result'],
                        'opener_assumed' => $created && Settings::get('meta_opener_by_sheet', true) !== false ? 1 : 0,
                        'mapped_fields' => $mapped, 'last_error' => null,
                    ]);
                    if ($created) {
                        Rules::fired('R21', (int)$r['lead_id']);
                        self::holdForSheetAlert((int)$r['lead_id']);
                    }
                    Assets::touch((int)$form['id'], ['last_ok_at' => Clock::db()]);
                    JobState::set('last_signup', ['last_at' => Clock::now(), 'last_result' => $r['result']]);
                    return 'upserted';
                });
            });
        } catch (SignupBusy) {
            Db::exec('UPDATE meta_lead_intake SET next_try_at = :t WHERE leadgen_id = :g', ['t' => Clock::db(Clock::now()->modify('+1 minute')), 'g' => $id]);
            return 'busy';
        }
    }

    /**
     * H18(b), A10: if the sheet still texts a team member "NEW LEAD … call now", hold the new person back
     * 20 minutes so she isn't rung twice. Off (the recommendation) by default.
     */
    private static function holdForSheetAlert(int $leadId): void
    {
        if (Settings::get('meta_sheet_alerts', false) !== true) {
            return;
        }
        $l = Leads::byId($leadId);
        if ($l === null || $l['next_step_type'] !== 'ring') {
            return;
        }
        Leads::update($l, [
            'next_step_at' => Clock::db(Clock::now()->modify('+20 minutes')),
            'next_step_note' => 'The sheet has alerted a team member',
            'fresh_until' => null,
        ], 'next_step_rule', ['reason' => 'A10: the sheet alerted a team member']);
    }

    /** @param array<string,mixed> $cols */
    private static function mark(string $id, string $status, array $cols): string
    {
        Db::update('meta_lead_intake', ['status' => $status] + $cols, 'leadgen_id = :g', ['g' => $id]);
        return $status;
    }

    private static function failed(string $id, int $attempts, string $code, ?string $mapped = null): string
    {
        $a = min(250, $attempts + 1);
        Db::update('meta_lead_intake', [
            'status' => 'failed', 'attempts' => $a, 'last_error' => mb_substr($code, 0, 64),
            'next_try_at' => Clock::db(self::backoff($a)),
        ] + ($mapped !== null ? ['mapped_fields' => $mapped] : []), 'leadgen_id = :g', ['g' => $id]);
        if ($a >= 8) {
            Flags::raise('meta_down', ['assignee' => 'owner', 'dedupe_key' => 'leads_failing',
                'text' => 'Some Facebook sign-ups have failed to come in 8 times. The 5-minute check and the sign-up sheet still cover them. Check Settings › Meta connection.']);
        }
        return 'failed';
    }
}
