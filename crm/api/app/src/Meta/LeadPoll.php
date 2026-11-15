<?php
declare(strict_types=1);

namespace KD\Meta;

use KD\Core\Clock;
use KD\Core\Db;
use KD\Domain\Flags;
use KD\Domain\Settings;
use KD\Meta\Transport\TransportError;

/**
 * The 5-minute safety poll (META_INTEGRATION §1.5 A2, §4.1 step 3), for every form whose mode is Live, only
 * while instant sign-ups are on:
 *   GET /{form}/leads?limit=100&fields=…&filtering=[{"field":"time_created","operator":"GREATER_THAN","value":<high water − 900>}]
 * Next pages are rebuilt here from paging.cursors.after (at most 5 pages): paging.next is never requested,
 * because it is a URL Meta builds and can carry the token. Every lead goes into meta_lead_intake with via=poll
 * (an erased row is left alone); a new row is processed at once with the lead already fetched (no second GET).
 * X-Business-Use-Case-Usage at 75% or more, or a rate-limit error (80005…), skips until access is regained.
 */
final class LeadPoll
{
    public const OVERLAP = 900;
    public const MAX_PAGES = 5;

    /** @return array<string,int|string> */
    public static function run(float $deadline): array
    {
        $out = ['forms' => 0, 'seen' => 0, 'new' => 0];
        $page = Assets::page();
        if ($page === null || Settings::get('meta_leads_live', false) !== true) {
            return $out + ['skipped' => 'off'];
        }
        $minutes = (int)Settings::get('meta_poll_minutes', 5);
        $minutes = max(5, min(15, $minutes));
        JobState::set('poll', ['next_at' => Clock::now()->modify("+$minutes minutes"), 'last_at' => Clock::now()]);
        foreach (Assets::forms() as $form) {
            if ($form['mode'] !== 'live' || microtime(true) > $deadline) {
                continue;
            }
            $out['forms']++;
            try {
                $r = self::pollForm($form, $deadline);
            } catch (Throttled $t) {
                JobState::set('poll', ['next_at' => Clock::now()->modify('+' . max(5, $t->minutes) . ' minutes'), 'last_result' => 'throttled']);
                return $out + ['skipped' => 'throttled'];
            } catch (GraphError $e) {
                if ($e->isAuth()) {
                    Flags::raise('meta_down', ['assignee' => 'owner', 'dedupe_key' => 'token',
                        'text' => "Lead Desk can't read Facebook sign-ups: the Meta token has stopped working. Make a new one and paste it in Settings › Meta connection."]);
                }
                JobState::set('poll', ['last_result' => $e->code()]);
                continue;
            } catch (TransportError $e) {
                JobState::set('poll', ['last_result' => 'net:' . $e->kind]);
                continue;
            } catch (MetaNotReady $e) {
                JobState::set('poll', ['last_result' => 'not_set_up']);
                return $out;
            }
            $out['seen'] += $r['seen'];
            $out['new'] += $r['new'];
        }
        JobState::set('poll', ['last_result' => $out['seen'] . ' seen, ' . $out['new'] . ' new']);
        return $out;
    }

    /** @return array{seen:int, new:int} */
    private static function pollForm(array $form, float $deadline): array
    {
        $high = Clock::fromDb($form['poll_high_water']) ?? Clock::now()->modify('-1 hour');
        $since = $high->getTimestamp() - self::OVERLAP;
        $query = [
            'limit' => 100,
            'fields' => Leadgen::FIELDS,
            'filtering' => json_encode([['field' => 'time_created', 'operator' => 'GREATER_THAN', 'value' => $since]]),
        ];
        $seen = 0;
        $new = 0;
        $newest = $high;
        for ($p = 0; $p < self::MAX_PAGES; $p++) {
            try {
                $res = Graph::get('/{form}/leads', ['form' => (string)$form['external_id']], $query, 'page', ['timeout' => 30]);
            } catch (GraphError $e) {
                if ($e->isThrottle()) {
                    throw new Throttled(15);
                }
                throw $e;
            }
            $u = Graph::usage($res['headers']);
            foreach ((array)($res['data']['data'] ?? []) as $lead) {
                if (!is_array($lead) || !is_string($lead['id'] ?? null) || !preg_match('/^\d{1,32}$/', $lead['id'])) {
                    continue;
                }
                $seen++;
                $lead['form_id'] = (string)$form['external_id'];
                try {
                    $t = Clock::parseIso((string)($lead['created_time'] ?? ''));
                    if ($t > $newest) {
                        $newest = $t;
                    }
                } catch (\Throwable) {
                    $t = null;
                }
                if (self::intake($lead, $form, $t)) {
                    $new++;
                }
            }
            if ($u['pct'] >= 75) {
                self::finish($form, $newest);
                throw new Throttled(max(5, $u['regain_minutes']));
            }
            $after = $res['data']['paging']['cursors']['after'] ?? null;
            if (!is_string($after) || $after === '' || count((array)($res['data']['data'] ?? [])) === 0 || microtime(true) > $deadline) {
                break;
            }
            $query['after'] = $after; // rebuilt from the cursor; never the URL Meta hands back
        }
        self::finish($form, $newest);
        return ['seen' => $seen, 'new' => $new];
    }

    private static function finish(array $form, \DateTimeImmutable $newest): void
    {
        Assets::touch((int)$form['id'], ['poll_high_water' => Clock::db($newest), 'last_poll_at' => Clock::db()]);
    }

    /** @return bool true if the poll found a lead the webhook hadn't */
    private static function intake(array $lead, array $form, ?\DateTimeImmutable $created): bool
    {
        $id = (string)$lead['id'];
        $now = Clock::db();
        $cur = Db::one('SELECT * FROM meta_lead_intake WHERE leadgen_id = :g', ['g' => $id]);
        if ($cur === null) {
            Db::exec(
                "INSERT INTO meta_lead_intake (leadgen_id, form_id, page_id, ad_id, created_time, via, status, attempts, next_try_at, first_seen_at)
                 VALUES (:g, :f, :p, :a, :c, 'poll', 'queued', 0, :n, :fs) ON DUPLICATE KEY UPDATE via = CONCAT_WS(',', via, 'poll')",
                ['g' => $id, 'f' => (string)$form['external_id'], 'p' => (string)(Assets::page()['external_id'] ?? ''), 'a' => is_string($lead['ad_id'] ?? null) ? mb_substr($lead['ad_id'], 0, 32) : null,
                    'c' => $created === null ? null : Clock::db($created), 'n' => $now, 'fs' => $now]
            );
            $row = Db::one('SELECT * FROM meta_lead_intake WHERE leadgen_id = :g', ['g' => $id]);
            if ($row !== null && $row['status'] === 'queued') {
                Leadgen::processSafely($row, $lead, 'meta_poll');
            }
            return true;
        }
        if ($cur['status'] === 'erased') {
            return false;
        }
        Db::exec("UPDATE meta_lead_intake SET via = CONCAT_WS(',', via, 'poll') WHERE leadgen_id = :g", ['g' => $id]);
        if (in_array($cur['status'], ['queued', 'failed'], true)) {
            Leadgen::processSafely($cur, $lead, 'meta_poll'); // the webhook saw it first: use the lead we already have
        }
        return false;
    }
}

