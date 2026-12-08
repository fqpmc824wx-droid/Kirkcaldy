<?php
declare(strict_types=1);

namespace KD\Controllers;

use DateTimeImmutable;
use KD\Auth\Ctx;
use KD\Core\Audit;
use KD\Core\ChangeFeed;
use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Http\Request;
use KD\Core\Http\Response;
use KD\Core\Json;
use KD\Core\Schema;
use KD\Domain\Activity;
use KD\Domain\FreeText;
use KD\Domain\Callbacks;
use KD\Domain\ContactIndex;
use KD\Domain\Details;
use KD\Domain\Find;
use KD\Domain\Flags;
use KD\Domain\Hold;
use KD\Domain\Household;
use KD\Domain\Names;
use KD\Domain\Hours;
use KD\Domain\Leads;
use KD\Domain\Lists;
use KD\Domain\Outbox;
use KD\Domain\Outcomes;
use KD\Domain\Phone;
use KD\Domain\PracticePatient;
use KD\Domain\Rules;
use KD\Domain\Settings;
use KD\Domain\Stops;
use KD\Domain\Templates;
use KD\Domain\Text;
use KD\Domain\ToldUs;
use KD\Domain\Undo;
use KD\Domain\Views;

/** People, search, Add someone, the person page and everything on it (CONTRACT §9). */
final class PeopleController
{
    public const ADD_SOURCES = ['phone', 'walk_in', 'leaflet', 'banner', 'word_of_mouth', 'facebook', 'website', 'instagram', 'fbgroups', 'other'];
    public const LANE_HINT = ['new' => 'signed up, nobody yet', 'awaiting' => 'Claude asked for details', 'tocall' => 'no reply, give a ring',
        'callback' => 'asked for a set time', 'complete' => 'details complete', 'booked' => 'appointment made (after we open)',
        'lost' => 'not interested, moved away or duplicate'];

    // ------------------------------------------------------------------ 9.1 People list
    /**
     * GET /api/people?list=…&stage=… or, with search text, POST /api/people {q, list, stage, …} (B4): the same filters,
     * from the body. A GET that carries q is refused, so search text never sits in an address.
     */
    public static function people(Request $req, Ctx $ctx): array
    {
        $q = self::listParams($req);
        $now = Clock::now();
        $viewer = $ctx->user;
        $list = self::qs($q, 'list');
        if ($list !== null && !array_key_exists($list, Lists::LABELS)) {
            throw HttpError::validation(['list' => 'Unknown list.']);
        }
        if ($list !== null && in_array($list, Lists::OWNER_ONLY, true) && !$ctx->isOwner()) {
            throw HttpError::forbidden();
        }
        $find = Find::params($q, $ctx->isOwner(), ['today', '30d']);
        $data = Lists::load($viewer, $now);
        $search = self::qs($q, 'q');
        $searchIds = $search === null ? null : array_flip(self::searchIds($search, 500));
        $stage = self::qs($q, 'stage');
        $missing = self::qs($q, 'missing');
        $who = self::qs($q, 'who');
        $signed = $find['signed_up'];
        $allowedF = self::qs($q, 'allowed');
        $whoId = null;
        if ($who !== null && !in_array($who, ['me', 'unassigned'], true)) {
            $whoId = (int)(Db::val('SELECT id FROM `user` WHERE public_id = :p', ['p' => $who]) ?? -1);
        }
        $rows = [];
        $hiddenStopped = 0;
        foreach ($data['leads'] as $id => $l) {
            $stoppedHere = false;
            if ($list !== null) {
                if (!Lists::matches($list, $l, $data, $viewer, $now)) {
                    continue;
                }
            } elseif (Leads::anyStop($l) && $searchIds === null && !$find['has_stop']) {
                $stoppedHere = true; // stopped people appear only in Stopped and in search (counted in the header)
            }
            if ($searchIds !== null && !isset($searchIds[$id])) {
                continue;
            }
            if ($stage !== null && $l['stage'] !== $stage) {
                continue;
            }
            if (!Find::keep($l, $find, $now)) {
                continue;
            }
            if ($missing !== null) {
                $needs = array_column(Household::needs($l, $data['persons'][$id] ?? []), 'need');
                $want = $missing === 'family' ? ['family'] : ($missing === 'dob' ? ['dob', 'name_and_dob'] : [$missing]);
                if (array_intersect($needs, $want) === []) {
                    continue;
                }
            }
            if ($who === 'me' && (int)$l['owner_user_id'] !== (int)$viewer['id'] && (int)$l['next_step_user_id'] !== (int)$viewer['id']) {
                continue;
            }
            if ($who === 'unassigned' && ($l['owner_user_id'] !== null || $l['next_step_user_id'] !== null)) {
                continue;
            }
            if ($whoId !== null && (int)$l['owner_user_id'] !== $whoId && (int)$l['next_step_user_id'] !== $whoId) {
                continue;
            }
            if ($allowedF !== null && in_array($allowedF, ['call', 'whatsapp', 'email'], true) && !Leads::allowed($l)[$allowedF]) {
                continue;
            }
            if ($stoppedHere) {
                $hiddenStopped++;
                continue;
            }
            $rows[] = $l;
        }
        // Best order: next step due first (never set last), then the oldest sign-up. Every other sort starts from it,
        // so ties keep this order. Names sort in PHP (Find::nameKey), never in SQL.
        usort($rows, static fn($a, $b) => [$a['next_step_at'] === null ? 1 : 0, (string)$a['next_step_at'], (string)$a['signed_up_at'], (int)$a['id']]
            <=> [$b['next_step_at'] === null ? 1 : 0, (string)$b['next_step_at'], (string)$b['signed_up_at'], (int)$b['id']]);
        Find::sort($rows, $find['sort'], $data['persons'], $now, static fn($l) => $l);
        $perPage = max(1, min(100, (int)($q['per_page'] ?? 100)));
        $page = max(1, (int)($q['page'] ?? 1));
        $total = count($rows);
        $peopleTotal = 0;
        $bySource = [];
        foreach ($rows as $l) {
            // Like Numbers (Stats::numbers): a Not going ahead household is a sign-up but not people to see.
            $peopleTotal += $l['stage'] === 'lost' ? 0 : Household::size($l, $data['persons'][(int)$l['id']] ?? []);
            $k = $l['ad_name'] ?: ucfirst(str_replace('_', ' ', (string)$l['source']));
            $bySource[$k] = ($bySource[$k] ?? 0) + 1;
        }
        arsort($bySource);
        $pageRows = array_slice($rows, ($page - 1) * $perPage, $perPage);
        $persons = [];
        foreach ($pageRows as $l) {
            $persons[(int)$l['id']] = $data['persons'][(int)$l['id']] ?? [];
        }
        $noun = $total === 1 ? 'person' : 'people';
        if ($list !== null) {
            $header = Lists::LABELS[$list] . " · $total";
        } elseif ($signed === 'today') {
            $parts = [];
            foreach (array_slice($bySource, 0, 4, true) as $k => $n) {
                $parts[] = ($parts === [] ? "$n from " : "$n ") . $k;
            }
            $header = "$total $noun signed up today" . ($parts === [] ? '' : ' · ' . implode(', ', $parts));
        } else {
            $header = "$total sign-ups · $peopleTotal people including family" . ($hiddenStopped > 0 ? " · $hiddenStopped stopped (see Stopped)" : '');
        }
        return [
            'header' => $header,
            'total' => $total,
            'people_total' => $peopleTotal,
            'stopped_hidden' => $hiddenStopped,
            // V1.2 B8: everyone on the list (live, not stopped), for "Filtered: 12 of 340 · Clear".
            'everyone' => count(array_filter($data['leads'], static fn($l) => !Leads::anyStop($l))),
            'page' => $page,
            'per_page' => $perPage,
            'rows' => Views::leadRows($pageRows, (int)$viewer['id'], $persons),
        ];
    }

    /** @return array<string,string> the list filters: the query string of a GET, the JSON body of a POST */
    private static function listParams(Request $req): array
    {
        if ($req->method !== 'POST') {
            if (array_key_exists('q', $req->query)) {
                throw HttpError::validation(['q' => 'Send search text in the body of POST /api/people, never in the address.']);
            }
            return $req->query;
        }
        $out = [];
        foreach ($req->json() as $k => $v) {
            if (is_string($k) && (is_string($v) || is_int($v))) {
                $out[$k] = (string)$v;
            }
        }
        return $out;
    }

    private static function qs(array $q, string $k): ?string
    {
        $v = $q[$k] ?? null;
        return is_string($v) && $v !== '' ? mb_substr($v, 0, 100) : null;
    }

    // ------------------------------------------------------------------ 9.2 search
    /** POST /api/search {q} (B4: never GET with the text in the address). */
    public static function search(Request $req, Ctx $ctx): array
    {
        $raw = $req->json()['q'] ?? '';
        if (!is_string($raw)) {
            throw HttpError::validation(['q' => 'Send the search text as a string.']);
        }
        $q = trim($raw);
        $q = mb_substr($q, 0, 100);
        $kind = Phone::searchDigits($q) !== null && !preg_match('/\p{L}/u', $q) ? 'digits' : 'text';
        if (mb_strlen($q) < 2) {
            return ['q' => $q, 'kind' => $kind, 'rows' => [], 'add_prefill' => null, 'empty_text' => 'Type a name, 4 or more digits of a number, or a postcode.'];
        }
        $ids = self::searchIds($q, 20);
        $leads = [];
        foreach ($ids as $id) {
            $l = Leads::byId($id);
            if ($l !== null) {
                $leads[] = $l;
            }
        }
        $rows = Views::leadRows($leads, $ctx->userId());
        $out = ['q' => $q, 'kind' => $kind, 'rows' => $rows, 'add_prefill' => null];
        if ($rows === []) {
            $out['add_prefill'] = $kind === 'digits' ? ['phone' => $q] : ['name' => $q];
            $out['empty_text'] = "No one matches '$q'. Try the last 6 digits of their number, or their postcode.";
        }
        return $out;
    }

    /**
     * POST /api/duplicate-check {phone?, email?} (V1.2 B2): the live duplicate check of Add someone, run while she types,
     * before anything is saved. The same keys as the check on save (Rules::duplicateMatches: same mobile, same email),
     * by their keyed hashes; nothing is written. A number or email that isn't valid yet just finds nobody.
     */
    public static function duplicateCheck(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $phone = is_string($b['phone'] ?? null) && trim($b['phone']) !== '' ? Phone::toE164($b['phone']) : null;
        $email = is_string($b['email'] ?? null) && filter_var(trim($b['email']), FILTER_VALIDATE_EMAIL) ? trim($b['email']) : null;
        if ($phone === null && $email === null) {
            return ['matches' => []];
        }
        $probe = ['id' => 0, 'public_id' => '', 'name' => '', 'first_name' => '', 'postcode_key' => null, 'erased_at' => null, 'alt_contact_phone_hmac' => null]
            + ContactIndex::phoneColumns($phone) + ContactIndex::emailColumns($email);
        $out = [];
        foreach (array_slice(Rules::duplicateMatches($probe), 0, 5) as $m) {
            $l = Leads::byId((int)$m['lead_id']);
            $out[] = array_diff_key($m, ['lead_id' => 1]) + ['stage' => $l['stage'] ?? null, 'stopped' => $l !== null && Leads::anyStop($l)];
        }
        return ['matches' => $out];
    }

    /** @return list<int> live lead ids matching a search (Practice Patient excluded; Stop included). */
    public static function searchIds(string $q, int $limit): array
    {
        $q = trim($q);
        $found = [];
        $live = ' AND l.is_practice = 0 AND l.merged_into_id IS NULL AND l.erased_at IS NULL';
        if (Phone::searchDigits($q) !== null && !preg_match('/\p{L}/u', $q)) {
            foreach (ContactIndex::searchDigits($q, $limit * 2) as $id) {
                $found[$id] = true;
            }
        } else {
            if (str_contains($q, '@')) {
                foreach (ContactIndex::searchEmail($q) as $id) {
                    $found[$id] = true;
                }
            }
            // Names are encrypted (M40): decrypted and checked in PHP, word starts only ("Sarah Mur", "Mur").
            foreach (Names::search($q, 400) as $id) {
                $found[$id] = true;
            }
            $pk = Text::postcodeKey($q);
            if ($pk !== null && strlen($pk) >= 3 && preg_match('/^[A-Z]{1,2}\d/', $pk)) {
                foreach (Db::all("SELECT l.id FROM `lead` l WHERE l.postcode_key LIKE :p$live LIMIT 200", ['p' => $pk . '%']) as $r) {
                    $found[(int)$r['id']] = true;
                }
            }
            if (preg_match('/^#?(\d{3,12})$/', $q, $m)) {
                foreach (Db::all("SELECT DISTINCT p.lead_id FROM person p JOIN `lead` l ON l.id = p.lead_id WHERE p.dentally_patient_id = :d$live", ['d' => $m[1]]) as $r) {
                    $found[(int)$r['lead_id']] = true;
                }
            }
        }
        if ($found === []) {
            return [];
        }
        // Keep only live records (searchDigits/searchEmail don't filter).
        $ids = array_keys($found);
        $ph = implode(',', array_map('intval', $ids));
        $ok = array_map('intval', array_column(Db::all("SELECT id FROM `lead` l WHERE l.id IN ($ph)$live ORDER BY l.signed_up_at DESC"), 'id'));
        return array_slice($ok, 0, $limit);
    }

    // ------------------------------------------------------------------ 9.3 Add someone
    public static function create(Request $req, Ctx $ctx): Response
    {
        $b = $req->json();
        $errors = [];
        $name = is_string($b['name'] ?? null) ? trim(preg_replace('/\s+/', ' ', $b['name']) ?? '') : '';
        if ($name === '' || mb_strlen($name) > 160) {
            $errors['name'] = 'Their full name.';
        }
        $phone = null;
        if (isset($b['phone']) && $b['phone'] !== '' && $b['phone'] !== null) {
            $phone = is_string($b['phone']) ? Phone::toE164($b['phone']) : null;
            if ($phone === null) {
                $errors['phone'] = 'Use a UK phone number, like 07700 900123.';
            }
        }
        $email = null;
        if (isset($b['email']) && $b['email'] !== '' && $b['email'] !== null) {
            $email = is_string($b['email']) && filter_var(trim($b['email']), FILTER_VALIDATE_EMAIL) ? trim($b['email']) : null;
            if ($email === null) {
                $errors['email'] = 'That email doesn\'t look right.';
            }
        }
        if ($phone === null && $email === null && !isset($errors['phone']) && !isset($errors['email'])) {
            $errors['phone'] = 'Add a phone number or an email.';
        }
        $postcode = null;
        if (isset($b['postcode']) && $b['postcode'] !== '' && $b['postcode'] !== null) {
            $postcode = is_string($b['postcode']) ? Text::postcode($b['postcode']) : null;
            if ($postcode === null) {
                $errors['postcode'] = 'Use a UK postcode.';
            }
        }
        $source = $b['source'] ?? null;
        if (!is_string($source) || !in_array($source, self::ADD_SOURCES, true)) {
            $errors['source'] = 'How did they hear about us?';
        }
        $whoFor = $b['who_for'] ?? 'adult';
        if (!in_array($whoFor, ['adult', 'family'], true)) {
            $errors['who_for'] = 'adult or family.';
        }
        $formPeople = $b['form_people'] ?? ($whoFor === 'family' ? 2 : 1);
        if (!is_int($formPeople) || $formPeople < 1 || $formPeople > 4) {
            $errors['form_people'] = '1 to 4 (4 means 4 or more).';
        }
        if (($b['consent_waiting_list'] ?? null) !== true) {
            $errors['consent_waiting_list'] = 'Tick "They asked to join the waiting list".';
        }
        $how = $b['consent_how'] ?? null;
        if (!in_array($how, ['staff_phone', 'staff_in_person'], true)) {
            $errors['consent_how'] = 'staff_phone or staff_in_person.';
        }
        $marketing = $b['marketing_opt_in'] ?? false;
        if (!is_bool($marketing)) {
            $errors['marketing_opt_in'] = 'true or false.';
        }
        if ($errors !== []) {
            throw HttpError::validation($errors);
        }
        $now = Clock::now();
        $user = $ctx->user;
        $result = Db::tx(static function () use ($b, $name, $phone, $email, $postcode, $source, $whoFor, $formPeople, $how, $marketing, $now, $user) {
            [$first, $last] = Leads::splitName($name);
            $row = [
                'source' => $source,
                'signed_up_at' => Clock::db($now),
                'manual' => 1,
                'name' => $name,
                'first_name' => $first,
                'name_norm' => Text::nameNorm($name),
                'postcode' => $postcode,
                'postcode_key' => Text::postcodeKey($postcode),
                'form_people' => $formPeople,
                'form_who_for' => $whoFor,
                'family_closed' => (int)(($b['family_closed'] ?? false) === true),
                'consent_source' => $how,
                'consent_at' => Clock::db($now),
                'consent_by_user_id' => (int)$user['id'],
                'consent_text_version' => 'staff-v1',
                'marketing_opt_in' => $marketing ? 1 : 0,
                'marketing_opt_in_at' => $marketing ? Clock::db($now) : null,
                'stage' => 'new',
                'next_step_type' => 'none',
            ] + ContactIndex::phoneColumns($phone) + ContactIndex::emailColumns($email);
            if ($row['family_closed'] === 1 && Schema::hasColumn('lead', 'family_more_asked_at')) {
                // That's everyone ticked when adding them: "anyone else at home?" is answered (no one), so they stay
                // out of the two family call lists.
                $row['family_more_asked_at'] = Clock::db($now);
                $row['family_more_answer'] = 'no_one';
            }
            if ($phone === null) {
                $row['phone_type'] = 'unknown';
                $row['phone_status'] = 'unknown';
            }
            // Duplicate check on save (same mobile, email, or name + postcode).
            $probe = $row + ['id' => 0, 'public_id' => '', 'alt_contact_phone_hmac' => null];
            $matches = Rules::duplicateMatches($probe);
            $ack = $b['duplicate_ack'] ?? null;
            $ackOk = is_string($ack) && in_array($ack, array_column($matches, 'id'), true);
            if ($matches !== [] && !$ackOk) {
                throw new HttpError(409, 'duplicate', 'Same ' . str_replace('same ', '', $matches[0]['why']) . ' as ' . $matches[0]['name'] . '.', [
                    'matches' => array_map(static fn($m) => array_diff_key($m, ['lead_id' => 1]), $matches),
                ]);
            }
            $lead = Leads::create($row, $first, $last, $phone);
            Audit::record('lead_create', 'lead', (string)$lead['public_id'], null, [
                'name' => $name, 'phone' => $phone, 'email' => $email, 'postcode' => $postcode, 'source' => $source,
                'manual' => true, 'consent_source' => $how, 'form_people' => $formPeople,
            ], ['lead_id' => (int)$lead['id'], 'reason' => $ackOk ? 'Added despite a possible duplicate' : null]);
            ChangeFeed::record('lead', (string)$lead['public_id'], 'create', ['source' => $source, 'manual' => true, 'stage' => 'new']);
            $label = ['staff_phone' => 'phone', 'staff_in_person' => 'in person'][$how];
            Activity::add((int)$lead['id'], 'system', ['meta' => ['label' => 'Added by ' . $user['name'] . " ($label)"]]);
            $persons = $b['persons'] ?? [];
            if (is_array($persons) && $persons !== []) {
                $res = Details::save($lead, $persons, ['family_closed' => $b['family_closed'] ?? null, 'source' => 'staff_form', 'user' => $user, 'confirmed_read_back' => false]);
                $lead = $res['lead'];
            }
            $lead = Leads::byId((int)$lead['id']);
            // No form opener went (staff added her), so C1 may go, unless "Still add" was pressed over a possible
            // duplicate, or the same mobile or email already had an opener on another sign-up. Never a text.
            $lead = Rules::firstContact($lead, Household::personsOf((int)$lead['id']), ['form_text' => false, 'duplicate' => $ackOk]);
            Rules::checkDuplicates($lead);
            return Leads::byId((int)$lead['id']);
        });
        return Response::json(['lead' => Views::leadRows([$result], (int)$user['id'])[0]], 201);
    }

    // ------------------------------------------------------------------ 9.4 / 9.5 the person page
    public static function show(Request $req, Ctx $ctx): array
    {
        $lead = Leads::find($req->param('id'));
        if ((int)$lead['is_practice'] === 0) {
            $lead = Db::tx(static fn() => Rules::dueToCall(Leads::find((string)$lead['public_id'], true)));
        }
        $before = isset($req->query['before']) && is_string($req->query['before']) ? $req->query['before'] : null;
        // B8 (V38): the page shows the decrypted earlier notes, so opening it is an access row (once an hour per
        // session and person: the page re-reads itself every 30 seconds).
        if ($lead['background_notes_enc'] !== null && $ctx->session !== null
            && \KD\Core\RateLimiter::hit('view_lead:' . (int)$ctx->session['id'] . ':' . (int)$lead['id'], 1, 3600)[0]) {
            Audit::record('view_lead', 'lead', (string)$lead['public_id'], null, ['field' => 'background_notes'], ['lead_id' => (int)$lead['id']]);
        }
        return Views::leadDetail($lead, $ctx->userId(), $before);
    }

    public static function patch(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $lead = Db::tx(static function () use ($req, $b, $ctx) {
            $lead = Leads::find($req->param('id'), true);
            Leads::checkVersion($lead, $b['version'] ?? null, $ctx->userId());
            $errors = [];
            $set = [];
            $before = [];
            $after = [];
            $contactChanged = false;
            if (array_key_exists('phone', $b)) {
                $e164 = is_string($b['phone']) && $b['phone'] !== '' ? Phone::toE164($b['phone']) : null;
                if ($b['phone'] !== null && $b['phone'] !== '' && $e164 === null) {
                    $errors['phone'] = 'Use a UK phone number, like 07700 900123.';
                } else {
                    $old = Leads::phone($lead);
                    if ($old !== $e164) {
                        $set += ContactIndex::phoneColumns($e164);
                        if ($e164 === null) {
                            $set['phone_type'] = 'unknown';
                        }
                        $before['phone'] = $old;
                        $after['phone'] = $e164;
                        $contactChanged = true;
                        // A new number after Wrong number: back to To call, due now. Never another text (§5.6).
                        if ($e164 !== null) {
                            $set['phone_status'] = 'ok';
                            $set['whatsapp_ok'] = 1;
                            if ($lead['phone_status'] === 'wrong' && in_array($lead['stage'], Leads::ACTIVE_STAGES, true)) {
                                $set += ['stage' => 'tocall', 'stage_entered_at' => Clock::db(), 'next_step_type' => 'ring', 'next_step_at' => Clock::db(),
                                    'next_step_band' => null, 'next_step_source' => 'staff'];
                            }
                        }
                    }
                }
            }
            if (array_key_exists('email', $b)) {
                $email = is_string($b['email']) && trim($b['email']) !== '' ? trim($b['email']) : null;
                if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $errors['email'] = 'That email doesn\'t look right.';
                } elseif ($email !== Leads::email($lead)) {
                    $set += ContactIndex::emailColumns($email);
                    $before['email'] = Leads::email($lead);
                    $after['email'] = $email;
                    $contactChanged = true;
                }
            }
            if (array_key_exists('alt_contact', $b)) {
                $alt = $b['alt_contact'];
                if ($alt === null) {
                    $set += ['alt_contact_name' => null] + ContactIndex::altPhoneColumns(null);
                } elseif (is_array($alt)) {
                    $ap = is_string($alt['phone'] ?? null) ? Phone::toE164($alt['phone']) : null;
                    if ($ap === null) {
                        $errors['alt_contact.phone'] = 'Use a UK phone number.';
                    } else {
                        $set += ['alt_contact_name' => is_string($alt['name'] ?? null) ? mb_substr(trim($alt['name']), 0, 80) : null] + ContactIndex::altPhoneColumns($ap);
                        $after['alt_contact_phone'] = $ap;
                        $contactChanged = true;
                    }
                } else {
                    $errors['alt_contact'] = '{name, phone} or null.';
                }
            }
            if (array_key_exists('postcode', $b)) {
                $pc = $b['postcode'] === null || $b['postcode'] === '' ? null : (is_string($b['postcode']) ? Text::postcode($b['postcode']) : null);
                if ($b['postcode'] !== null && $b['postcode'] !== '' && $pc === null) {
                    $errors['postcode'] = 'Use a UK postcode.';
                } else {
                    $set += ['postcode' => $pc, 'postcode_key' => Text::postcodeKey($pc)];
                }
            }
            if (array_key_exists('preferred_channel', $b)) {
                if ($b['preferred_channel'] !== null && !in_array($b['preferred_channel'], ['call', 'whatsapp', 'email'], true)) {
                    $errors['preferred_channel'] = 'call, whatsapp, email or null.';
                } else {
                    $set['preferred_channel'] = $b['preferred_channel'];
                }
            }
            if (array_key_exists('owner_user_id', $b)) {
                if ($b['owner_user_id'] === null) {
                    $set['owner_user_id'] = null;
                } else {
                    $uid = is_string($b['owner_user_id']) ? Db::val('SELECT id FROM `user` WHERE public_id = :p AND active = 1', ['p' => $b['owner_user_id']]) : null;
                    if ($uid === null) {
                        $errors['owner_user_id'] = 'No such person on the team.';
                    } else {
                        $set['owner_user_id'] = (int)$uid;
                    }
                }
            }
            foreach (['family_closed', 'whatsapp_ok'] as $f) {
                if (array_key_exists($f, $b)) {
                    if (!is_bool($b[$f])) {
                        $errors[$f] = 'true or false.';
                    } else {
                        $set[$f] = $b[$f] ? 1 : 0;
                        if ($f === 'family_closed' && $b[$f]) {
                            $set += Household::askedSet($lead, 'no_one'); // "That's everyone" answers "anyone else at home?"
                        }
                    }
                }
            }
            if (array_key_exists('form_people', $b)) {
                if (!is_int($b['form_people']) || $b['form_people'] < 1 || $b['form_people'] > 4) {
                    $errors['form_people'] = '1 to 4 (4 means 4 or more).';
                } else {
                    $set['form_people'] = $b['form_people'];
                }
            }
            if (array_key_exists('other_practice', $b)) {
                // 0022: the staff-only "also a patient at …" line. Optional free text, stored only encrypted.
                $op = $b['other_practice'];
                if ($op !== null && !is_string($op)) {
                    $errors['other_practice'] = 'Text or null.';
                } else {
                    $op = $op === null ? null : trim(preg_replace('/\s+/u', ' ', $op) ?? '');
                    $op = $op === '' ? null : $op;
                    if ($op !== null && mb_strlen($op) > 120) {
                        $errors['other_practice'] = 'Keep it under 120 characters.';
                    } elseif ($op !== null && self::looksLikeHealth($op)) {
                        // Health details never go in the CRM's notes (hard rule): this line is for a practice's name only.
                        $errors['other_practice'] = 'Only the practice name here. No health details.';
                    } elseif (!Schema::hasColumn('lead', 'other_practice_enc')) {
                        throw new HttpError(503, 'updating', 'Lead Desk is updating. Try again in a minute.', ['retry_after' => 60], ['Retry-After' => '60']);
                    } else {
                        $old = ($lead['other_practice_enc'] ?? null) === null ? null : Views::safely(static fn() => Crypto::openRow('lead', 'other_practice_enc', $lead), 'other practice', (int)$lead['id']);
                        if ($old !== $op) {
                            $set['other_practice_enc'] = Crypto::field($op); // sealed for this lead (R3) by Leads::update
                            $before['other_practice'] = $old;
                            $after['other_practice'] = $op;
                        }
                    }
                }
            }
            if (array_key_exists('told_us', $b) || array_key_exists('tracker_checks', $b)) {
                // 0025 (V1.2 F1, F3): what they've told us (one line per channel, each overwritten) and the old tracker's checks.
                if (!ToldUs::ready()) {
                    throw new HttpError(503, 'updating', 'Lead Desk is updating. Try again in a minute.', ['retry_after' => 60], ['Retry-After' => '60']);
                }
                if (array_key_exists('told_us', $b)) {
                    [$changes, $tErr] = ToldUs::parse($b['told_us'], $lead);
                    $errors += $tErr;
                    if ($tErr === [] && $changes !== []) {
                        [$cols, $old, $new] = ToldUs::apply($lead, $changes, (string)$ctx->userId());
                        if ($cols !== []) {
                            $set += $cols;
                            $before['told_us'] = $old;
                            $after['told_us'] = $new;
                        }
                    }
                }
                if (array_key_exists('tracker_checks', $b)) {
                    $tc = $b['tracker_checks'];
                    if ($tc !== null && (!is_array($tc) || !array_is_list($tc))) {
                        $errors['tracker_checks'] = 'A list of the checks to keep, or null to clear them.';
                    } else {
                        // Staff only keep or clear the old tracker's checks (each one a check that was there): never add new text here.
                        $cur = ToldUs::checks($lead);
                        $keep = array_values(array_filter($cur, static fn($c) => in_array($c, (array)$tc, true)));
                        if ($keep !== $cur) {
                            $set += ToldUs::checkColumns($keep);
                            $before['tracker_checks'] = implode("\n", $cur);
                            $after['tracker_checks'] = $keep === [] ? null : implode("\n", $keep);
                        }
                    }
                }
            }
            $holdLabel = null;
            if (array_key_exists('hold', $b)) {
                // 0026 (V1.2 B9): "Hold – don't call", with a required reason (stored only encrypted). Held people leave
                // Calls, Ring today and Call-backs today until it is taken off.
                if (!Hold::ready()) {
                    throw new HttpError(503, 'updating', 'Lead Desk is updating. Try again in a minute.', ['retry_after' => 60], ['Retry-After' => '60']);
                }
                [$reason, $hErr] = Hold::parse($b['hold'], $lead);
                if ($hErr === null && $reason !== null && (int)$lead['is_practice'] === 1) {
                    $hErr = 'The Practice Patient is never on hold.';
                }
                if ($hErr !== null) {
                    $errors['hold'] = $hErr;
                } else {
                    $cols = Hold::columns($lead, $reason, (string)$ctx->userId());
                    if ($cols !== []) {
                        $set += $cols;
                        $before['hold_reason'] = Hold::on($lead) ? Hold::reason($lead) : null;
                        $after['hold_reason'] = $reason;
                        $holdLabel = $reason === null ? 'Hold taken off: back on the call lists' : (Hold::on($lead) ? 'Hold reason changed' : "On hold – don't call");
                    }
                }
            }
            if ($errors !== []) {
                throw HttpError::validation($errors);
            }
            $lead = Leads::update($lead, $set, 'lead_update', ['before' => $before, 'after' => $after, 'op' => $contactChanged ? 'contact' : 'update']);
            if ($holdLabel !== null) {
                Activity::add((int)$lead['id'], 'system', ['meta' => ['label' => $holdLabel]]); // the reason stays in the encrypted column only
            }
            if ($contactChanged) {
                Rules::checkDuplicates($lead);
            }
            return $lead;
        });
        return ['lead' => Views::leadDetail($lead, $ctx->userId())['lead']];
    }

    // ------------------------------------------------------------------ 9.6 stage
    public static function stage(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $stage = $b['stage'] ?? null;
        if (!is_string($stage) || !array_key_exists($stage, Views::STAGE_LABEL)) {
            throw HttpError::validation(['stage' => 'Unknown stage.']);
        }
        $uid = $ctx->userId();
        $out = Db::tx(static function () use ($req, $b, $stage, $ctx, $uid) {
            $lead = Leads::find($req->param('id'), true);
            Leads::checkVersion($lead, $b['version'] ?? null, $uid);
            if ($lead['stage'] === $stage) {
                return ['lead' => $lead, 'activity' => null];
            }
            $now = Clock::now();
            $persons = Household::personsOf((int)$lead['id']);
            $snap = Undo::begin($lead);
            $set = ['stage' => $stage, 'stage_entered_at' => Clock::db($now)];
            $after = [];
            $noUndo = null;
            switch ($stage) {
                case 'complete':
                    if (!Household::complete($lead, $persons)) {
                        $needs = Household::needs($lead, $persons);
                        throw HttpError::rule('not_allowed_now', self::missingText($needs), ['missing' => $needs]);
                    }
                    $set += Leads::clearedNextStep();
                    break;
                case 'booked':
                    if (Settings::get('practice_mode', 'waiting_list') === 'waiting_list') {
                        throw HttpError::rule('not_allowed_now', 'Booked in comes after we open (Book next).');
                    }
                    break;
                case 'lost':
                    $reason = $b['lost_reason'] ?? null;
                    $ok = array_merge(Outcomes::LOST_REASONS, $ctx->isOwner() ? Outcomes::LOST_REASONS_OWNER : []);
                    if (!is_string($reason) || !in_array($reason, $ok, true)) {
                        throw HttpError::validation(['lost_reason' => 'Choose a reason.'], 'Choose a reason.');
                    }
                    $note = is_string($b['lost_note'] ?? null) ? mb_substr(trim($b['lost_note']), 0, 255) : null;
                    if ($reason === 'other' && ($note === null || $note === '')) {
                        throw HttpError::validation(['lost_note' => 'Add a short note for "Other".']);
                    }
                    $set += ['lost_reason' => $reason, 'lost_note' => $note, 'lost_at' => Clock::db($now),
                        'retention_review_at' => Clock::db($now->modify('+' . Rules::param('R15', 'months', 6) . ' months'))] + Leads::clearedNextStep() + Leads::clearedLock();
                    $label = Views::LOST_LABEL[$reason];
                    $noMore = ($b['no_more_contact'] ?? false) === true;
                    if ($noMore) {
                        $noUndo = 'They asked for no more contact (Stop). Only Hamza can undo a Stop.';
                    }
                    $after[] = static function (array $l) use ($label, $noMore, $note): array {
                        Outbox::cancelOpen($l, null, 'not_needed');
                        $inD = (int)Db::val("SELECT COUNT(*) FROM person WHERE lead_id = :l AND (dentally_patient_id IS NOT NULL OR dentally_status = 'in_dentally')", ['l' => (int)$l['id']]);
                        if ($inD > 0) {
                            Outbox::enqueue($l, 'dentally_note', ['payload' => ['note' => "Not going ahead: $label"], 'key' => 'lost:' . substr(\KD\Core\Ulid::new(), -8)]);
                        }
                        return $noMore ? Stops::set($l, ['all'], 'phone', $note)['lead'] : $l;
                    };
                    break;
                case 'callback':
                    if ($lead['next_step_type'] !== 'callback') {
                        throw HttpError::rule('not_allowed_now', 'Set the call-back time first (Next step › Call-back).');
                    }
                    break;
                default: // new, awaiting, tocall
                    if ($lead['next_step_type'] === 'none' || $lead['stage'] === 'lost' || $lead['stage'] === 'complete') {
                        $set += ['next_step_type' => 'ring', 'next_step_at' => Clock::db($now), 'next_step_band' => null, 'next_step_source' => 'staff'];
                    }
                    if ($lead['next_step_type'] === 'callback') {
                        $set += ['next_step_type' => 'ring', 'callback_said' => null, 'callback_booked_by' => null];
                    }
            }
            if ($lead['stage'] === 'lost' && $stage !== 'lost') {
                $set += ['lost_reason' => null, 'lost_note' => null, 'lost_at' => null, 'retention_review_at' => null];
            }
            $lead = Leads::update($lead, $set, 'stage_change', ['reason' => 'Moved to ' . Views::STAGE_LABEL[$stage], 'op' => 'stage']);
            foreach ($after as $fn) {
                $lead = $fn($lead);
            }
            $act = Activity::add((int)$lead['id'], 'stage', ['meta' => ['from' => $snap['lead']['stage'], 'to' => $stage] + ($noUndo ? ['no_undo' => $noUndo] : [])]);
            Db::update('activity', ['undo_enc' => Crypto::encrypt(Json::encode(Undo::finish($snap, (int)$lead['id'])))], 'id = :id', ['id' => $act['id']]);
            return ['lead' => Leads::byId((int)$lead['id']), 'activity' => $act, 'no_undo' => $noUndo];
        });
        return self::withUndo(['lead' => Views::leadRows([$out['lead']], $uid)[0]], $out['activity'], $out['no_undo'] ?? null);
    }

    public static function missingText(array $needs): string
    {
        foreach ($needs as $n) {
            $who = $n['first_name'] ? $n['first_name'] . "'s" : 'their';
            return match ($n['need']) {
                'dob' => "Still missing $who DOB.",
                'address' => "Still missing $who first line or postcode.",
                'name_and_dob' => 'Still missing a family member\'s name and DOB.',
                'family' => 'Still missing ' . $n['count'] . ' family ' . ($n['count'] === 1 ? 'name' : 'names') . '.',
                default => 'Still missing details.',
            };
        }
        return 'Still missing details.';
    }

    private static function withUndo(array $out, ?array $act, ?string $noUndo = null): array
    {
        if ($act !== null) {
            $out['activity_id'] = $act['public_id'];
            $out['undo_until'] = $noUndo !== null ? null : Clock::isoOf(Clock::fromDb($act['at'])->modify('+' . Undo::WINDOW_SECONDS . ' seconds'));
        }
        return $out;
    }

    // ------------------------------------------------------------------ 9.7 next step / 9.8 call-back options
    public static function nextStep(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $type = $b['type'] ?? null;
        if (!in_array($type, ['ring', 'callback', 'whatsapp', 'email', 'check_reply', 'none'], true)) {
            throw HttpError::validation(['type' => 'ring, callback, whatsapp, email, check_reply or none.']);
        }
        $user = $ctx->user;
        $out = Db::tx(static function () use ($req, $b, $type, $user) {
            $lead = Leads::find($req->param('id'), true);
            Leads::checkVersion($lead, $b['version'] ?? null, (int)$user['id']);
            if (Leads::stopOn($lead, 'call') && in_array($type, ['ring', 'callback'], true)) {
                throw HttpError::rule('stop_on', 'Stop is on.');
            }
            $now = Clock::now();
            $snap = Undo::begin($lead);
            $message = null;
            $assignee = null;
            $note = is_string($b['note'] ?? null) ? mb_substr(trim($b['note']), 0, 255) : null;
            if ($type === 'none') {
                $set = Leads::clearedNextStep();
            } else {
                $band = $b['band'] ?? null;
                if ($band !== null && !in_array($band, ['A', 'B', 'C'], true)) {
                    throw HttpError::validation(['band' => 'A, B or C.']);
                }
                $at = isset($b['at']) && $b['at'] !== null ? Outcomes::parseAt($b['at'], 'at') : null;
                if ($type === 'callback') {
                    if ($at === null) {
                        throw HttpError::validation(['at' => 'Pick a time for the call-back.']);
                    }
                    if (isset($b['user_id']) && $b['user_id'] !== null) {
                        $u = is_string($b['user_id']) ? Db::one('SELECT id, public_id, name, role FROM `user` WHERE public_id = :p AND active = 1', ['p' => $b['user_id']]) : null;
                        if ($u === null) {
                            throw HttpError::validation(['user_id' => 'No such person on the team.']);
                        }
                    }
                    // "Take it": the same call-back handed to someone else is a reassignment, not a new booking.
                    $reassign = isset($u) && $lead['next_step_type'] === 'callback' && $lead['next_step_at'] !== null
                        && Clock::fromDb($lead['next_step_at'])->getTimestamp() === $at->getTimestamp();
                    $check = $reassign ? ['ok' => true, 'assignee' => null, 'message' => null] : Callbacks::check($at, $user, $now);
                    if (!$check['ok']) {
                        throw HttpError::rule((string)$check['code'], (string)$check['reason']);
                    }
                    $assignee = $u ?? $check['assignee'];
                    $message = isset($u) ? null : $check['message'];
                    $said = is_string($b['said'] ?? null) ? mb_substr(trim($b['said']), 0, 140) : ($reassign ? FreeText::get($lead, 'callback_said') : null);
                    $set = ['next_step_type' => 'callback', 'next_step_at' => Clock::db($at), 'next_step_band' => null, 'next_step_note' => $reassign && $note === null ? FreeText::get($lead, 'next_step_note') : $note,
                        'next_step_user_id' => $assignee['id'] ?? null, 'next_step_source' => 'staff', 'callback_said' => $said,
                        'callback_booked_by' => $reassign && $lead['callback_booked_by'] !== null ? (int)$lead['callback_booked_by'] : (int)$user['id']];
                    if (in_array($lead['stage'], ['new', 'awaiting', 'tocall'], true)) {
                        $set += ['stage' => 'callback', 'stage_entered_at' => Clock::db($now)];
                    }
                } else {
                    if ($at === null) {
                        $day = Hours::date($now);
                        $at = $band !== null ? Hours::bandStart($day, $band) : $now;
                        if ($at < $now && $band !== null) {
                            $at = Hours::bandStart(Hours::nextWorkingDay($day), $band);
                        }
                    } elseif ($band !== null) {
                        $at = Hours::bandStart(Hours::date($at), $band);
                    }
                    $at = Hours::offSunday($at); // follow-ups never land on a Sunday (D23)
                    $uid = null;
                    if (isset($b['user_id']) && $b['user_id'] !== null) {
                        $uid = is_string($b['user_id']) ? Db::val('SELECT id FROM `user` WHERE public_id = :p AND active = 1', ['p' => $b['user_id']]) : null;
                        if ($uid === null) {
                            throw HttpError::validation(['user_id' => 'No such person on the team.']);
                        }
                        $assignee = Views::user((int)$uid);
                    }
                    $set = ['next_step_type' => $type, 'next_step_at' => Clock::db($at), 'next_step_band' => $band, 'next_step_note' => $note,
                        'next_step_user_id' => $uid === null ? null : (int)$uid, 'next_step_source' => 'staff', 'callback_said' => null, 'callback_booked_by' => null];
                    if ($lead['stage'] === 'callback') {
                        $set += ['stage' => 'tocall', 'stage_entered_at' => Clock::db($now)];
                    }
                }
            }
            $lead = Leads::update($lead, $set, 'next_step', ['op' => 'next_step']);
            $ns = Views::nextStep($lead, $now);
            $meta = ['next' => $ns['label'] ?? 'cleared'];
            if ($type === 'callback') {
                $meta['callback_at'] = Clock::iso($lead['next_step_at']);
                $meta['assignee'] = $lead['next_step_user_id'] === null ? null : (int)$lead['next_step_user_id'];
            }
            $act = Activity::add((int)$lead['id'], 'next_step', ['meta' => $meta]);
            Db::update('activity', ['undo_enc' => Crypto::encrypt(Json::encode(Undo::finish($snap, (int)$lead['id'])))], 'id = :id', ['id' => $act['id']]);
            return ['lead' => Leads::byId((int)$lead['id']), 'assignee' => $assignee, 'message' => $message, 'activity' => $act];
        });
        return self::withUndo([
            'lead' => Views::leadRows([$out['lead']], (int)$user['id'])[0],
            'assigned_to' => Views::userRef($out['assignee']),
            'message' => $out['message'],
        ], $out['activity']);
    }

    public static function callbackOptions(Request $req, Ctx $ctx): array
    {
        $out = ['quick' => Callbacks::quickPicks($ctx->user), 'check' => null];
        $at = $req->query['at'] ?? null;
        if (is_string($at) && $at !== '') {
            $t = Outcomes::parseAt($at, 'at');
            $c = Callbacks::check($t, $ctx->user);
            $out['check'] = ['at' => Clock::isoOf($t), 'ok' => $c['ok'], 'reason' => $c['reason'], 'assignee' => Views::userRef($c['assignee']), 'message' => $c['message']];
        }
        return $out;
    }

    // ------------------------------------------------------------------ 9.9 reveal (D19)
    public static function reveal(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $field = $b['field'] ?? null;
        $viewId = $b['view_id'] ?? null;
        if (!in_array($field, ['dob', 'address_line1'], true)) {
            throw HttpError::validation(['field' => 'dob or address_line1.']);
        }
        if (!is_string($viewId) || !preg_match('/^[A-Za-z0-9_-]{8,64}$/', $viewId)) {
            throw HttpError::validation(['view_id' => 'A random id for this page view.']);
        }
        $p = Db::one('SELECT * FROM person WHERE public_id = :p AND erased_at IS NULL', ['p' => $req->param('id')]);
        if ($p === null) {
            throw HttpError::notFound('No such person.');
        }
        $value = Crypto::openRow('person', $field === 'dob' ? 'dob_enc' : 'address_line1_enc', $p);
        // One access row per page view and field. The view id is a random page id (not personal), so it sits in
        // after_json where the dedupe can find it; the reason column is encrypted since B1.
        $seen = Db::val(
            "SELECT seq FROM audit WHERE action = 'view_sensitive' AND entity = 'person' AND entity_id = :e
                AND JSON_UNQUOTE(JSON_EXTRACT(after_json, '$.view_id')) = :v AND JSON_UNQUOTE(JSON_EXTRACT(after_json, '$.field')) = :f LIMIT 1",
            ['e' => $p['public_id'], 'v' => $viewId, 'f' => $field]
        );
        if ($seen === null) {
            Audit::record('view_sensitive', 'person', (string)$p['public_id'], null, ['field' => $field, 'view_id' => $viewId],
                ['reason' => "view:$viewId:$field", 'lead_id' => (int)$p['lead_id'], 'person_id' => (int)$p['id']]);
        }
        $out = ['value' => $value, 'reveal_until' => Clock::isoOf(Clock::now()->modify('+5 minutes'))];
        if ($field === 'dob' && $value !== null) {
            $out['words'] = Details::dobWords($value);
        }
        return $out;
    }

    // ------------------------------------------------------------------ 9.10–9.12 details
    public static function details(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $user = $ctx->user;
        return Db::tx(static function () use ($req, $b, $user) {
            $lead = Leads::find($req->param('id'), true);
            Leads::checkVersion($lead, $b['version'] ?? null, (int)$user['id']);
            if (Leads::lockedByOther($lead, (int)$user['id'])) {
                throw Leads::lockHeldError($lead);
            }
            $source = $b['source'] ?? 'staff_form';
            if (!in_array($source, ['call', 'whatsapp', 'email', 'staff_form'], true)) {
                throw HttpError::validation(['source' => 'call, whatsapp, email or staff_form.']);
            }
            $persons = $b['persons'] ?? [];
            if (!is_array($persons) || !array_is_list($persons)) {
                throw HttpError::validation(['persons' => 'A list of people.']);
            }
            $snap = Undo::begin($lead);
            $res = Details::save($lead, $persons, [
                'family_closed' => $b['family_closed'] ?? null,
                'confirmed_read_back' => ($b['confirmed_read_back'] ?? false) === true,
                'source' => $source,
                'user' => $user,
                'require_read_back' => $source === 'call',
            ]);
            $act = Activity::add((int)$lead['id'], 'details', ['meta' => [
                'people' => count($res['saved']) + count($res['details_differ']), 'members_added' => $res['members_added'], 'source' => $source,
            ]]);
            Db::update('activity', ['undo_enc' => Crypto::encrypt(Json::encode(Undo::finish($snap, (int)$lead['id'])))], 'id = :id', ['id' => $act['id']]);
            return self::withUndo(Outcomes::detailsResult($res, (int)$user['id']), $act);
        });
    }

    public static function addPerson(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $user = $ctx->user;
        return Db::tx(static function () use ($req, $b, $user) {
            $lead = Leads::find($req->param('id'), true);
            Leads::checkVersion($lead, $b['version'] ?? null, (int)$user['id']);
            $p = $b['person'] ?? null;
            if (!is_array($p)) {
                throw HttpError::validation(['person' => 'The person to add.']);
            }
            $p['role'] = 'member';
            unset($p['id']);
            if (trim((string)($p['first_name'] ?? '')) === '') {
                throw HttpError::validation(['person.first_name' => 'Their first name.']);
            }
            $res = Details::save($lead, [$p], ['source' => 'staff_form', 'user' => $user, 'confirmed_read_back' => false]);
            $newest = Household::hydrate(Db::one("SELECT * FROM person WHERE lead_id = :l AND role = 'member' ORDER BY id DESC LIMIT 1", ['l' => (int)$lead['id']]));
            Activity::add((int)$lead['id'], 'details', ['meta' => ['people' => 1, 'members_added' => 1, 'source' => 'staff_form'], 'person_id' => (int)$newest['id']]);
            $l = Leads::byId((int)$lead['id']);
            return ['lead' => Views::leadDetail($l, (int)$user['id'])['lead'], 'person' => Views::person(Household::hydrate($newest), $l)];
        });
    }

    public static function patchPerson(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $user = $ctx->user;
        return Db::tx(static function () use ($req, $b, $user) {
            $p = Names::personOrNull(Db::one('SELECT * FROM person WHERE public_id = :p AND erased_at IS NULL FOR UPDATE', ['p' => $req->param('id')]));
            if ($p === null) {
                throw HttpError::notFound('No such person.');
            }
            $lead = Leads::byId((int)$p['lead_id'], true);
            if (!is_int($b['version'] ?? null) || (int)$b['version'] !== (int)$p['version']) {
                throw HttpError::conflict(Views::person(Household::hydrate($p), $lead), Leads::conflictText($lead));
            }
            $dp = ['id' => $p['public_id']];
            foreach (['first_name', 'last_name', 'dob', 'address_line1', 'postcode', 'duplicate_ack', 'relationship', 'phone_same', 'phone'] as $f) {
                if (array_key_exists($f, $b)) {
                    $dp[$f] = $b[$f];
                }
            }
            Details::save($lead, [$dp], ['source' => is_string($b['source'] ?? null) && in_array($b['source'], ['call', 'whatsapp', 'email', 'staff_form'], true) ? $b['source'] : 'staff_form',
                'user' => $user, 'confirmed_read_back' => ($b['confirmed_read_back'] ?? false) === true]);
            Activity::add((int)$lead['id'], 'details', ['meta' => ['people' => 1, 'source' => 'staff_form'], 'person_id' => (int)$p['id']]);
            $l = Leads::byId((int)$lead['id']);
            $fresh = Household::hydrate(Db::one('SELECT * FROM person WHERE id = :id', ['id' => (int)$p['id']]));
            return ['person' => Views::person($fresh, $l), 'lead' => Views::leadDetail($l, (int)$user['id'])['lead']];
        });
    }

    /**
     * POST /api/leads/{id}/family-asked {version, answer: no_one | added}: the caller asked "anyone else at home?"
     * (0020). The household leaves the Calls categories Anyone else in the family? and Never asked about family.
     */
    public static function familyAsked(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $answer = $b['answer'] ?? null;
        if (!in_array($answer, ['no_one', 'added'], true)) {
            throw HttpError::validation(['answer' => 'no_one or added.']);
        }
        $uid = $ctx->userId();
        $lead = Db::tx(static function () use ($req, $b, $answer, $uid) {
            $lead = Leads::find($req->param('id'), true);
            Leads::checkVersion($lead, $b['version'] ?? null, $uid);
            if (Leads::lockedByOther($lead, $uid)) {
                throw Leads::lockHeldError($lead);
            }
            if (!Schema::hasColumn('lead', 'family_more_asked_at')) {
                throw new HttpError(503, 'updating', 'Lead Desk is updating. Try again in a minute.', ['retry_after' => 60], ['Retry-After' => '60']);
            }
            $set = Household::askedSet($lead, $answer);
            if ($set === []) {
                return $lead;
            }
            Activity::add((int)$lead['id'], 'note', ['meta' => ['label' => $answer === 'no_one' ? 'Asked about family: no one else' : 'Asked about family: added someone']]);
            return Leads::update($lead, $set, 'family_asked', ['op' => 'family']);
        });
        return ['lead' => Views::leadDetail($lead, $uid)['lead']];
    }

    // ------------------------------------------------------------------ 9.13 / 9.14 Stop
    public static function stop(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $channels = Stops::channels($b['channels'] ?? null);
        $how = $b['how'] ?? null;
        if (!in_array($how, ['phone', 'whatsapp', 'email', 'in_person'], true)) {
            throw HttpError::validation(['how' => 'phone, whatsapp, email or in_person.']);
        }
        $note = is_string($b['note'] ?? null) ? mb_substr(trim($b['note']), 0, 255) : null;
        $uid = $ctx->userId();
        $r = Db::tx(static function () use ($req, $b, $channels, $how, $note, $uid) {
            $lead = Leads::find($req->param('id'), true);
            Leads::checkVersion($lead, $b['version'] ?? null, $uid);
            return Stops::set($lead, $channels, $how, $note);
        });
        return ['lead' => Views::leadDetail($r['lead'], $uid)['lead'], 'cancelled_outbox' => $r['cancelled']];
    }

    public static function unstop(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        $channels = Stops::channels($b['channels'] ?? null);
        $reason = is_string($b['reason'] ?? null) ? trim($b['reason']) : '';
        if ($reason === '') {
            throw HttpError::validation(['reason' => 'Say why Stop is being lifted.']);
        }
        $uid = $ctx->userId();
        $lead = Db::tx(static function () use ($req, $b, $channels, $reason, $uid) {
            $lead = Leads::find($req->param('id'), true);
            Leads::checkVersion($lead, $b['version'] ?? null, $uid);
            return Stops::unset($lead, $channels, mb_substr($reason, 0, 255));
        });
        return ['lead' => Views::leadDetail($lead, $uid)['lead']];
    }

    // ------------------------------------------------------------------ 9.15–9.18 notes, questions, tags, Ask Hamza
    public static function notes(Request $req, Ctx $ctx): array
    {
        $text = trim((string)$req->str('text', true, 2000));
        $user = $ctx->user;
        return Db::tx(static function () use ($req, $text, $user) {
            $lead = Leads::find($req->param('id'), true);
            $act = Activity::add((int)$lead['id'], 'note', ['text' => $text]);
            Audit::record('note_add', 'lead', (string)$lead['public_id'], null, ['note' => $text], ['lead_id' => (int)$lead['id']]);
            $flag = null;
            if (preg_match('/@hamza\b/i', $text)) {
                $f = Flags::raise('ask_hamza', ['lead_id' => (int)$lead['id'], 'assignee' => 'owner', 'dedupe_key' => 'lead:' . $lead['public_id'],
                    'text' => $user['name'] . ' asks: "' . mb_substr($text, 0, 200) . '" · ' . Household::initials($lead['name'])]);
                $flag = Views::flag(Db::one('SELECT * FROM flag WHERE id = :id', ['id' => $f['id']]));
            }
            $a = Db::one('SELECT * FROM activity WHERE id = :id', ['id' => $act['id']]);
            return ['activity' => Views::activity($a, (int)$user['id'])] + ($flag ? ['flag' => $flag] : []);
        });
    }

    public static function questions(Request $req, Ctx $ctx): array
    {
        $key = $req->str('question_key', true, 20);
        if (!preg_match('/^Q_[A-Z]+$/', (string)$key)) {
            throw HttpError::validation(['question_key' => 'One of the approved questions.']);
        }
        $user = $ctx->user;
        return Db::tx(static function () use ($req, $key, $user) {
            $lead = Leads::find($req->param('id'), true);
            $tpl = Templates::get((string)$key);
            $answer = Templates::render($tpl, $lead, null, ['me' => $user['name']])['body'];
            $tag = null;
            if ($key === 'Q_PRIVATE' && Leads::addTag($lead, 'asked_private')) {
                $tag = 'asked_private';
                Db::exec('UPDATE `lead` SET version = version + 1, updated_at = :t, updated_by = :b WHERE id = :id', ['t' => Clock::db(), 'b' => (string)$user['id'], 'id' => (int)$lead['id']]);
            }
            Activity::add((int)$lead['id'], 'question', ['meta' => ['question_key' => $key, 'chip' => $tpl['name']]]);
            Audit::record('question_logged', 'lead', (string)$lead['public_id'], null, ['question_key' => $key], ['lead_id' => (int)$lead['id']]);
            return ['answer' => $answer, 'tag_added' => $tag, 'opens' => match ($key) {
                'Q_OTHER' => 'ask_hamza',
                'Q_DELETE' => 'ask_hamza_erasure',
                'Q_FAMILY' => 'family',
                default => null,
            }];
        });
    }

    public static function addTag(Request $req, Ctx $ctx): array
    {
        $b = $req->json();
        return self::tagChange($req, $ctx, (string)$req->str('tag_key', true, 40), $b['version'] ?? null, true);
    }

    public static function removeTag(Request $req, Ctx $ctx): array
    {
        $b = $req->body === '' ? [] : $req->json();
        $version = $b['version'] ?? (isset($req->query['version']) ? (int)$req->query['version'] : null);
        return self::tagChange($req, $ctx, $req->param('tag'), $version, false);
    }

    private static function tagChange(Request $req, Ctx $ctx, string $tag, mixed $version, bool $add): array
    {
        $uid = $ctx->userId();
        $lead = Db::tx(static function () use ($req, $tag, $version, $add, $uid) {
            $lead = Leads::find($req->param('id'), true);
            Leads::checkVersion($lead, $version, $uid);
            if (Db::val('SELECT fixed FROM tag WHERE tag_key = :k', ['k' => $tag]) === null) {
                throw HttpError::validation(['tag_key' => 'Fixed tags only.']);
            }
            $changed = $add ? Leads::addTag($lead, $tag) : Leads::removeTag($lead, $tag);
            if ($changed) {
                Db::exec('UPDATE `lead` SET version = version + 1, updated_at = :t, updated_by = :b WHERE id = :id', ['t' => Clock::db(), 'b' => (string)$uid, 'id' => (int)$lead['id']]);
                if (Leads::isLive($lead)) {
                    ChangeFeed::record('lead', (string)$lead['public_id'], 'tags', ['tags' => Leads::tags((int)$lead['id'])]);
                }
            }
            return Leads::byId((int)$lead['id']);
        });
        return ['lead' => Views::leadDetail($lead, $uid)['lead']];
    }

    public static function askHamza(Request $req, Ctx $ctx): array
    {
        $note = trim((string)$req->str('note', true, 500));
        $erasure = ($req->json()['erasure'] ?? false) === true;
        $user = $ctx->user;
        return Db::tx(static function () use ($req, $note, $user, $erasure) {
            $lead = Leads::find($req->param('id'), true);
            $f = Flags::raise('ask_hamza', Flags::askHamzaOptions($user, $lead, $note, $erasure) + ['lead_id' => (int)$lead['id']]);
            if ($erasure) {
                Outbox::cancelOpen($lead, null, 'delete_asked'); // nothing more goes to them while Hamza deals with it
            }
            Activity::add((int)$lead['id'], 'note', ['text' => $note, 'meta' => ['label' => $erasure ? 'Asked Hamza: delete request' : 'Asked Hamza']]);
            return ['flag' => Views::flag(Db::one('SELECT * FROM flag WHERE id = :id', ['id' => $f['id']]))];
        });
    }

    // ------------------------------------------------------------------ 9.19 They rang us
    public static function inboundCall(Request $req, Ctx $ctx): array
    {
        return Outcomes::log($req->param('id'), $req->json(), $ctx->user, (int)$ctx->session['id'], 'inbound');
    }

    // ------------------------------------------------------------------ 9.20 Board
    public static function board(Request $req, Ctx $ctx): array
    {
        $q = $req->query;
        $now = Clock::now();
        $viewer = $ctx->user;
        $leads = Names::leads(Db::all('SELECT * FROM `lead` WHERE is_practice = 0 AND merged_into_id IS NULL AND erased_at IS NULL'));
        $persons = Household::persons(array_map(static fn($l) => (int)$l['id'], $leads));
        $owner = self::qs($q, 'owner');
        $ownerId = $owner === 'me' ? (int)$viewer['id'] : ($owner === null ? null : (int)(Db::val('SELECT id FROM `user` WHERE public_id = :p', ['p' => $owner]) ?? -1));
        $missing = self::qs($q, 'missing');
        $source = self::qs($q, 'source');
        $lanes = [];
        foreach (Views::STAGE_LABEL as $stage => $label) {
            $lanes[$stage] = ['stage' => $stage, 'label' => $label, 'hint' => self::LANE_HINT[$stage], 'count' => 0, 'stuck' => 0, 'oldest_days' => 0,
                'folded' => in_array($stage, ['complete', 'booked', 'lost'], true), 'cards' => []];
        }
        $byLane = [];
        foreach ($leads as $l) {
            if ($ownerId !== null && (int)$l['owner_user_id'] !== $ownerId && (int)$l['next_step_user_id'] !== $ownerId) {
                continue;
            }
            if ($source !== null && $l['source'] !== $source) {
                continue;
            }
            $ps = $persons[(int)$l['id']] ?? [];
            if ($missing !== null) {
                $needs = array_column(Household::needs($l, $ps), 'need');
                $want = $missing === 'family' ? ['family'] : ($missing === 'dob' ? ['dob', 'name_and_dob'] : [$missing]);
                if (array_intersect($needs, $want) === []) {
                    continue;
                }
            }
            $days = intdiv(max(0, $now->getTimestamp() - Clock::fromDb($l['stage_entered_at'])->getTimestamp()), 86400);
            // V1.2 C5: someone whose details are complete is not "To call" (or New / Waiting) unless they have a real
            // next step (a call-back, a WhatsApp, an email, a reply to check): they show under On the list.
            $laneKey = $l['stage'];
            if (in_array($laneKey, ['new', 'awaiting', 'tocall'], true) && in_array($l['next_step_type'], ['none', 'ring'], true) && Household::complete($l, $ps)) {
                $laneKey = 'complete';
            }
            $lane = &$lanes[$laneKey];
            $lane['count']++;
            if ($days >= 3 && in_array($laneKey, Leads::ACTIVE_STAGES, true)) {
                $lane['stuck']++;
            }
            $lane['oldest_days'] = max($lane['oldest_days'], $days);
            unset($lane);
            $byLane[$laneKey][] = $l;
        }
        foreach ($byLane as $stage => $ls) {
            usort($ls, static fn($a, $b) => [$a['next_step_at'] === null ? 1 : 0, (string)$a['next_step_at'], (string)$a['signed_up_at']]
                <=> [$b['next_step_at'] === null ? 1 : 0, (string)$b['next_step_at'], (string)$b['signed_up_at']]);
            $ls = array_slice($ls, 0, 50);
            $ps = [];
            foreach ($ls as $l) {
                $ps[(int)$l['id']] = $persons[(int)$l['id']] ?? [];
            }
            $lanes[$stage]['cards'] = Views::leadRows($ls, (int)$viewer['id'], $ps);
        }
        return ['mode' => Settings::get('practice_mode', 'waiting_list'), 'lanes' => array_values($lanes)];
    }

    // ------------------------------------------------------------------ 9.21 Practice Patient
    public static function practiceReset(Request $req, Ctx $ctx): array
    {
        return ['lead_id' => PracticePatient::reset()];
    }

    /**
     * The staff-only "also a patient at …" line takes a practice's name, never a health detail (hard rule: health
     * details are never stored in the CRM's notes). A short list of words that only make sense as health details;
     * "dental", "surgery", "clinic", "care" and "health centre" stay allowed because they are in practices' names.
     */
    public const HEALTH_WORDS = ['pain', 'painful', 'abscess', 'infection', 'infected', 'pregnant', 'pregnancy', 'diabetes', 'diabetic',
        'cancer', 'medication', 'medicine', 'allergy', 'allergic', 'anxiety', 'anxious', 'phobia', 'toothache', 'bleeding', 'swelling',
        'swollen', 'broken', 'cracked', 'epilepsy', 'asthma', 'blood', 'hiv', 'illness', 'disease', 'depression', 'stroke',
        'tablets', 'antibiotics', 'filling', 'extraction', 'root canal', 'decay'];

    public static function looksLikeHealth(string $s): bool
    {
        $t = mb_strtolower($s);
        foreach (self::HEALTH_WORDS as $w) {
            if (preg_match('/\\b' . preg_quote($w, '/') . '\\b/u', $t) === 1) {
                return true;
            }
        }
        return false;
    }
}
