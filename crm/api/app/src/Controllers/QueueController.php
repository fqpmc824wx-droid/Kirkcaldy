<?php
declare(strict_types=1);

namespace KD\Controllers;

use KD\Auth\Ctx;
use KD\Core\Audit;
use KD\Core\Clock;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Request;
use KD\Core\Http\Response;
use KD\Core\Ulid;
use KD\Domain\CallingWindow;
use KD\Domain\Callbacks;
use KD\Domain\Find;
use KD\Domain\Household;
use KD\Domain\Hours;
use KD\Domain\Leads;
use KD\Domain\Lists;
use KD\Domain\Outcomes;
use KD\Domain\Phone;
use KD\Domain\PracticePatient;
use KD\Domain\Queue;
use KD\Domain\Rules;
use KD\Domain\Script;
use KD\Domain\Settings;
use KD\Domain\Undo;
use KD\Domain\Views;

/** Ring next (CONTRACT §10): the queue, the atomic claim, locks, dials, outcomes and undo. */
final class QueueController
{
    /** GET /api/queue (background) */
    public static function queue(Request $req, Ctx $ctx): array
    {
        $category = self::category($req->query['category'] ?? null);
        $find = Find::params($req->query, $ctx->isOwner());
        $now = Clock::now();
        $q = Queue::build($ctx->user, $now);
        // Sort and filters (Dec 2026): the filters narrow every tab, so the tab counts follow them too.
        $q['rows'] = Queue::find($q['rows'], $q['persons'], ['sort' => 'best'] + $find, $now);
        $q['locked'] = Queue::find($q['locked'], $q['persons'], ['sort' => 'best'] + $find, $now);
        $categories = Queue::categoryCounts($q['rows'], $q['persons']);
        $q['rows'] = Queue::filterCategory($q['rows'], $q['persons'], $category);
        $q['locked'] = Queue::filterCategory($q['locked'], $q['persons'], $category);
        // People on someone else's call stay in the pane, in their place, with the lock pill (§4.4.1);
        // `total` counts only the people this viewer can claim.
        $display = array_merge($q['rows'], $q['locked']);
        usort($display, static fn($a, $b) => $a['sort'] <=> $b['sort']);
        Find::sort($display, $find['sort'], $q['persons'], $now, static fn($r) => $r['lead']);
        $first = array_slice($display, 0, 30);
        $persons = [];
        foreach ($first as $r) {
            $persons[(int)$r['lead']['id']] = $q['persons'][(int)$r['lead']['id']] ?? [];
        }
        $rows = Views::leadRows(array_map(static fn($r) => $r['lead'], $first), $ctx->userId(), $persons);
        $out = [];
        foreach ($first as $i => $r) {
            $out[] = ['lead' => $rows[$i], 'why_now' => $r['why']];
        }
        return [
            'calling' => CallingWindow::status(),
            'total' => count($q['rows']),
            'rows' => $out,
            'hidden_count' => count($q['hidden']),
            'closed_reason' => $q['closed_reason'],
            // Calls screen tabs (add-only, Dec 2026): counts over everyone claimable now, and the tab these rows are for.
            'category' => $category,
            'categories' => $categories,
            'sort' => $find['sort'],
        ];
    }

    /** ?category= / {category}: all (default), dob, address, family, anyone_else or never_asked. */
    private static function category(mixed $v): string
    {
        if ($v === null || $v === '') {
            return 'all';
        }
        if (!is_string($v) || !in_array($v, Queue::CATEGORIES, true)) {
            throw HttpError::validation(['category' => 'all, dob, address, family, anyone_else or never_asked.']);
        }
        return $v;
    }

    /** GET /api/queue/hidden — "Hidden right now", with the reason and when they come back. */
    public static function hidden(Request $req, Ctx $ctx): array
    {
        $q = Queue::build($ctx->user);
        $leads = array_map(static fn($h) => $h['lead'], $q['hidden']);
        $rows = Views::leadRows($leads, $ctx->userId());
        $out = [];
        foreach ($q['hidden'] as $i => $h) {
            $out[] = ['lead' => $rows[$i], 'reason' => $h['reason'], 'text' => $h['text'], 'back_at' => $h['back_at']];
        }
        return ['rows' => $out];
    }

    /** POST /api/queue/claim {lead_id?, practice?} */
    public static function claim(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $user = $ctx->user;
        $sessionId = (int)$ctx->session['id'];
        $now = Clock::now();
        if (($b['practice'] ?? false) === true) {
            // The first-login practice run: every button works, nothing reaches Claude or the numbers.
            $id = PracticePatient::seed();
            $token = Db::tx(static fn() => Queue::tryLock($id, (int)$user['id'], $sessionId, $now, true));
            if ($token === null) {
                throw Leads::lockHeldError(Leads::byId($id));
            }
            return ['card' => self::card(Leads::byId($id), ['tier' => 'T4', 'text' => 'Practice run: this rings nobody', 'late' => false], $token, 1, 1, $user, true)];
        }
        if (!CallingWindow::isOpen($now)) {
            throw HttpError::rule('outside_window', 'Calls open at ' . CallingWindow::bounds()[0] . '.');
        }
        $category = self::category($b['category'] ?? null);
        if (isset($b['lead_id']) && $b['lead_id'] !== null) {
            if (!is_string($b['lead_id'])) {
                throw HttpError::validation(['lead_id' => 'A person id.']);
            }
            $res = Db::tx(static function () use ($b, $user, $sessionId, $now) {
                $lead = Leads::find($b['lead_id'], true);
                if ((int)$lead['is_practice'] === 1) {
                    throw HttpError::rule('not_allowed_now', 'Start the practice run from Today.');
                }
                if (Leads::stopOn($lead, 'call')) {
                    throw HttpError::rule('stop_on', 'Stop is on.');
                }
                if (Leads::lockedByOther($lead, (int)$user['id'], $now)) {
                    throw Leads::lockHeldError($lead);
                }
                Rules::dueToCall($lead, $now);
                $token = Queue::tryLock((int)$lead['id'], (int)$user['id'], $sessionId, $now);
                if ($token === null) {
                    throw Leads::lockHeldError(Leads::byId((int)$lead['id']));
                }
                $lead = Leads::byId((int)$lead['id']);
                $e = Queue::evaluate($lead, Household::personsOf((int)$lead['id']), $now, ['viewer_id' => (int)$user['id'], 'owner' => true, 'ask_hamza' => [], 'sunday' => false, 'staffed' => true, 'band' => Hours::band($now), 'shift_start' => null]);
                $why = $e !== null && $e['hidden'] === null ? $e['why'] : ['tier' => 'T4', 'text' => 'Opened by you', 'late' => false];
                return ['lead' => $lead, 'why' => $why, 'token' => $token, 'position' => 1, 'total' => 1];
            });
        } else {
            $find = Find::params($b, $ctx->isOwner());
            $res = Db::tx(static function () use ($user, $sessionId, $now, $category, $find) {
                $r = Queue::claimNext($user, $sessionId, $category, $find);
                if ($r !== null) {
                    Rules::dueToCall($r['lead'], $now);
                    $r['lead'] = Leads::byId((int)$r['lead']['id']);
                }
                return $r;
            });
            if ($res === null) {
                return ['card' => null, 'empty_text' => Queue::emptyText($user, $now)];
            }
        }
        return ['card' => self::card($res['lead'], $res['why'], $res['token'], $res['position'], $res['total'], $user, false, $category)];
    }

    /** QueueCard (CONTRACT §10). */
    private static function card(array $lead, array $why, string $token, int $position, int $total, array $user, bool $practice, string $category = 'all'): array
    {
        $detail = Views::leadDetail($lead, (int)$user['id']);
        $persons = Household::personsOf((int)$lead['id']);
        $w1 = Leads::allowed($lead)['whatsapp'] && $lead['phone_type'] === 'mobile' ? 'W1' : null;
        return [
            'lead' => $detail['lead'],
            'persons' => $detail['persons'],
            'why_now' => $why,
            'lock' => ['token' => $token, 'expires_at' => Clock::iso($lead['lock_expires_at'])],
            'position' => $position,
            'total' => $total,
            'history' => array_slice($detail['history'], 0, 5),
            'script' => Script::build($lead, $persons, (string)$user['name'], $category),
            'callback_options' => Callbacks::quickPicks($user),
            'offer_after' => ['no_answer' => $w1, 'voicemail' => $w1],
            'practice' => $practice,
        ];
    }

    /** POST /api/locks/{id}/renew {lock_token} (background, every 30 s) */
    public static function renew(Request $req, Ctx $ctx): array
    {
        $token = (string)$req->str('lock_token', true, 64);
        $lead = Leads::find($req->param('id'));
        return ['expires_at' => Queue::renew($lead, $ctx->userId(), $token)];
    }

    /** POST /api/locks/{id}/release {lock_token} */
    public static function release(Request $req, Ctx $ctx): ?array
    {
        $token = (string)$req->str('lock_token', true, 64);
        Db::tx(static function () use ($req, $token, $ctx): void {
            $lead = Leads::find($req->param('id'), true);
            if ($lead['lock_token'] !== null && hash_equals((string)$lead['lock_token'], $token) && (int)$lead['lock_user_id'] === $ctx->userId()) {
                Leads::update($lead, Leads::clearedLock(), 'lock_release', ['bump' => false, 'feed' => false]);
            }
        });
        return null;
    }

    /** POST /api/locks/{id}/break {reason?} — owner only, audited lock_break. */
    public static function break(Request $req, Ctx $ctx): array
    {
        $reason = $req->str('reason', false, 255);
        Db::tx(static function () use ($req, $reason): void {
            $lead = Leads::find($req->param('id'), true);
            if ($lead['lock_user_id'] === null) {
                return;
            }
            $who = Views::user((int)$lead['lock_user_id'])['name'] ?? 'someone';
            Leads::update($lead, Leads::clearedLock(), 'lock_break', ['bump' => false, 'feed' => false, 'reason' => "Broke $who's lock" . ($reason ? ": $reason" : '')]);
        });
        return ['broken' => true];
    }

    /** POST /api/dials {lead_id, lock_token, number, source} → 201 {dial_id, tel_url, …} */
    public static function dial(Request $req, Ctx $ctx): Response
    {
        $b = $req->json();
        $number = $b['number'] ?? 'main';
        $source = $b['source'] ?? 'tool_phone';
        if (!in_array($number, ['main', 'alt'], true)) {
            throw HttpError::validation(['number' => 'main or alt.']);
        }
        if (!in_array($source, ['tool_phone', 'tool_laptop', 'handset'], true)) {
            throw HttpError::validation(['source' => 'tool_phone, tool_laptop or handset.']);
        }
        $user = $ctx->user;
        $out = Db::tx(static function () use ($b, $number, $source, $user, $ctx) {
            $now = Clock::now();
            if (!is_string($b['lead_id'] ?? null)) {
                throw HttpError::validation(['lead_id' => 'A person id.']);
            }
            $lead = Leads::find($b['lead_id'], true);
            $practice = (int)$lead['is_practice'] === 1;
            if (Leads::stopOn($lead, 'call')) {
                throw HttpError::rule('stop_on', 'Stop is on.');
            }
            if (!$practice && !CallingWindow::isOpen($now)) {
                throw HttpError::rule('outside_window', 'Calls open at ' . CallingWindow::bounds()[0] . '.');
            }
            if (Leads::lockedByOther($lead, (int)$user['id'], $now)) {
                throw Leads::lockHeldError($lead);
            }
            $isCallback = $lead['next_step_type'] === 'callback' && $lead['next_step_at'] !== null && Callbacks::inQueueWindow(Clock::fromDb($lead['next_step_at']), $now);
            if (!$practice && Leads::attemptsToday($lead, $now) + Leads::dialsToday($lead, $now) >= 2 && !$isCallback) {
                throw HttpError::rule('tries_exhausted', 'Already tried twice today. Next try ' . Hours::dayInline(Hours::at(Hours::nextWorkingDay(Hours::date($now)), '08:00'), $now) . '.');
            }
            $e164 = $number === 'alt' ? Leads::altPhone($lead) : Leads::phone($lead);
            if ($e164 === null) {
                throw HttpError::rule('not_allowed_now', $number === 'alt' ? 'There is no other contact number.' : 'There is no number to ring.');
            }
            if ($number === 'main' && $lead['phone_status'] === 'wrong') {
                throw HttpError::rule('not_allowed_now', 'Wrong number: try the other contact.');
            }
            $token = is_string($b['lock_token'] ?? null) ? $b['lock_token'] : '';
            $mineValid = $lead['lock_token'] !== null && hash_equals((string)$lead['lock_token'], $token) && (int)$lead['lock_user_id'] === (int)$user['id'];
            if (!$mineValid) {
                // Lock lost but nobody else has it: take it again.
                $token = Queue::tryLock((int)$lead['id'], (int)$user['id'], (int)$ctx->session['id'], $now, $practice);
                if ($token === null) {
                    throw Leads::lockHeldError(Leads::byId((int)$lead['id']));
                }
            }
            $exp = $now->modify('+' . (int)Settings::get('dial_lock_minutes', 10) . ' minutes');
            Db::exec('UPDATE `lead` SET lock_expires_at = :e WHERE id = :id', ['e' => Clock::db($exp), 'id' => (int)$lead['id']]);
            $pub = Ulid::new();
            Db::insert('dial', [
                'public_id' => $pub, 'lead_id' => (int)$lead['id'], 'user_id' => (int)$user['id'], 'session_id' => (int)$ctx->session['id'],
                'number_used' => $number, 'started_at' => Clock::db($now), 'source' => $source, 'status' => 'open',
            ]);
            Audit::record('dial_start', 'lead', (string)$lead['public_id'], null, ['dial_id' => $pub, 'number_used' => $number, 'source' => $source], ['lead_id' => (int)$lead['id']]);
            $warnings = [];
            $cool = Leads::cooloffUntil($lead, $now);
            if ($cool !== null && !$isCallback) {
                $warnings[] = ['code' => 'cooloff', 'text' => 'Contacted ' . Hours::ago(Clock::fromDb($lead['last_contact_at']), $now) . '. The cool-off runs until ' . Hours::hm($cool) . '.'];
            }
            $res = ['dial_id' => $pub, 'started_at' => Clock::isoOf($now), 'lock_expires_at' => Clock::isoOf($exp), 'lock_token' => $token, 'warnings' => $warnings];
            if ($practice) {
                $res['tel_url'] = null;
                $res['practice_text'] = 'Practice: this would ring ' . Phone::display($e164);
            } else {
                $res['tel_url'] = 'tel:' . $e164;
            }
            return $res;
        });
        return Response::json($out, 201);
    }

    /** POST /api/dials/{id}/returned {returned_at} */
    public static function returned(Request $req, Ctx $ctx): array
    {
        $d = self::myDial($req->param('id'), $ctx->userId());
        $at = isset($req->json()['returned_at']) ? Outcomes::parseAt($req->json()['returned_at'], 'returned_at') : Clock::now();
        $started = Clock::fromDb($d['started_at']);
        if ($at < $started) {
            $at = $started;
        }
        if ($d['returned_at'] === null) {
            Db::update('dial', ['returned_at' => Clock::db($at)], 'id = :id', ['id' => (int)$d['id']]);
        }
        $away = $at->getTimestamp() - $started->getTimestamp();
        $mins = intdiv($away + 30, 60);
        return ['away_seconds' => $away, 'label' => 'Rang ' . Hours::hm($started) . ' · away ' . ($mins < 1 ? 'under a minute' : "$mins min")];
    }

    /** POST /api/dials/{id}/abandon — "I didn't ring after all": not a dial; the lock goes back to 3 min. */
    public static function abandon(Request $req, Ctx $ctx): ?array
    {
        Db::tx(static function () use ($req, $ctx): void {
            $d = self::myDial($req->param('id'), $ctx->userId());
            if (!in_array($d['status'], ['open', 'no_outcome'], true)) {
                throw HttpError::rule('not_allowed_now', 'That call already has an outcome.');
            }
            Db::update('dial', ['status' => 'abandoned'], 'id = :id', ['id' => (int)$d['id']]);
            $lead = Leads::byId((int)$d['lead_id'], true);
            if ((int)$lead['lock_user_id'] === $ctx->userId()) {
                Db::exec('UPDATE `lead` SET lock_expires_at = :e WHERE id = :id', ['e' => Clock::db(Clock::now()->modify('+' . (int)Settings::get('lock_minutes', 3) . ' minutes')), 'id' => (int)$lead['id']]);
            }
            Audit::record('dial_abandon', 'lead', (string)$lead['public_id'], null, ['dial_id' => $d['public_id']], ['lead_id' => (int)$lead['id']]);
        });
        return null;
    }

    private static function myDial(string $pub, int $userId): array
    {
        $d = Db::one('SELECT * FROM dial WHERE public_id = :p', ['p' => $pub]);
        if ($d === null || (int)$d['user_id'] !== $userId) {
            throw HttpError::notFound('No such call.');
        }
        return $d;
    }

    /** POST /api/leads/{id}/outcome */
    public static function outcome(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $lead = Leads::find($req->param('id'));
        $token = $b['lock_token'] ?? null;
        if (is_string($token) && $lead['lock_token'] !== null && !hash_equals((string)$lead['lock_token'], $token) && Leads::lockedByOther($lead, $ctx->userId())) {
            throw Leads::lockHeldError($lead);
        }
        return Outcomes::log($req->param('id'), $b, $ctx->user, (int)$ctx->session['id'], 'call');
    }

    /** GET /api/finish-these — my dials with no outcome after 10 minutes. */
    public static function finishThese(Request $req, Ctx $ctx): array
    {
        $rows = Lists::finishTheseRows($ctx->userId());
        $leads = [];
        foreach ($rows as $d) {
            $leads[(int)$d['lead_id']] ??= Leads::byId((int)$d['lead_id']);
        }
        $views = [];
        foreach (Views::leadRows(array_values($leads), $ctx->userId()) as $v) {
            $views[$v['id']] = $v;
        }
        $out = [];
        foreach ($rows as $d) {
            $l = $leads[(int)$d['lead_id']];
            $out[] = ['lead' => $views[$l['public_id']], 'dial_id' => $d['public_id'], 'rang_at' => Clock::iso($d['started_at'])];
        }
        return ['rows' => $out];
    }

    /** POST /api/activity/{id}/undo */
    public static function undo(Request $req, Ctx $ctx): array
    {
        $lead = Db::tx(static fn() => Undo::apply($req->param('id'), $ctx->userId()));
        return ['lead' => Views::leadRows([$lead], $ctx->userId())[0], 'toast' => 'Undone'];
    }
}
