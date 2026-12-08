<?php
declare(strict_types=1);

namespace KD\Domain;

use DateTimeImmutable;
use KD\Core\Clock;
use KD\Core\Db;

/**
 * The fixed Lists of §3.6, as server-side predicates. Counts are live everywhere.
 * The Practice Patient, merged and erased records are never counted. Stopped people
 * appear only in `stopped` (and in search and on the Board).
 */
final class Lists
{
    public const LABELS = [
        'ring-today' => 'Ring today',
        'callbacks-today' => 'Call-backs today',
        'missing-dob' => 'Missing date of birth',
        'address-to-fix' => 'Address to fix',
        'family-to-get' => 'Family names to get',
        'anyone-else' => 'Anyone else in the family?',
        'never-asked-family' => 'Never asked about family',
        'three-no-answers' => '3+ no answers',
        'wrong-number' => 'Wrong number',
        'replies' => 'Replies to check',
        'stuck' => 'Stuck 3+ days',
        'dentally-errors' => 'Dentally errors',
        'going-in' => '✓ Saved',
        'not-reached' => 'Not reached (owner decides)',
        'cant-reach' => "Can't reach",
        'duplicates' => 'Possible duplicates',
        'asked-private' => 'Asked about private',
        'stopped' => 'Stopped',
        'not-going-ahead' => 'Not going ahead',
        'finish-these' => 'Finish these',
        'on-hold' => "On hold – don't call", // 0026 (V1.2 B9)
    ];
    public const OWNER_ONLY = ['asked-private'];
    /**
     * The lists people are rung from (V1.2 B9): someone on "Hold – don't call" is on none of them until it is taken off.
     * The review lists (replies, Dentally errors, duplicates, stuck, not reached…) still show them.
     */
    public const CALL_LISTS = ['ring-today', 'callbacks-today', 'missing-dob', 'address-to-fix', 'family-to-get', 'anyone-else',
        'never-asked-family', 'three-no-answers'];

    /**
     * Everything the predicates need, loaded once.
     * @return array{leads:array<int,array>, persons:array<int,list<array>>, flags:array<int,array<string,bool>>, tags:array<int,array<string,bool>>, finish:array<int,bool>}
     */
    public static function load(array $viewer, ?DateTimeImmutable $now = null): array
    {
        $now ??= Clock::now();
        $leads = [];
        foreach (Db::all('SELECT * FROM `lead` WHERE is_practice = 0 AND merged_into_id IS NULL AND erased_at IS NULL') as $l) {
            $leads[(int)$l['id']] = Names::lead($l);
        }
        $flags = [];
        foreach (Db::all('SELECT lead_id, kind FROM flag WHERE resolved_at IS NULL AND lead_id IS NOT NULL') as $f) {
            $flags[(int)$f['lead_id']][(string)$f['kind']] = true;
        }
        $tags = [];
        foreach (Db::all('SELECT lead_id, tag_key FROM lead_tag') as $t) {
            $tags[(int)$t['lead_id']][(string)$t['tag_key']] = true;
        }
        $finish = [];
        foreach (self::finishTheseRows((int)$viewer['id'], $now) as $d) {
            $finish[(int)$d['lead_id']] = true;
        }
        return ['leads' => $leads, 'persons' => Household::persons(array_keys($leads)), 'flags' => $flags, 'tags' => $tags, 'finish' => $finish];
    }

    /** Dials by me with no outcome after 10 minutes (the safety net, §5.1.1 step 9). @return list<array<string,mixed>> */
    public static function finishTheseRows(int $userId, ?DateTimeImmutable $now = null): array
    {
        $now ??= Clock::now();
        return Db::all(
            "SELECT d.* FROM dial d JOIN `lead` l ON l.id = d.lead_id
              WHERE d.user_id = :u AND l.is_practice = 0 AND l.erased_at IS NULL
                AND (d.status = 'no_outcome' OR (d.status = 'open' AND d.started_at <= :cut))
              ORDER BY d.started_at",
            ['u' => $userId, 'cut' => Clock::db($now->modify('-10 minutes'))]
        );
    }

    public static function matches(string $key, array $l, array $data, array $viewer, DateTimeImmutable $now): bool
    {
        $id = (int)$l['id'];
        $persons = $data['persons'][$id] ?? [];
        $flags = $data['flags'][$id] ?? [];
        $active = in_array($l['stage'], Leads::ACTIVE_STAGES, true);
        $stopped = Leads::anyStop($l);
        if ($key === 'stopped') {
            return $stopped;
        }
        if ($stopped && $key !== 'finish-these' && $key !== 'duplicates') {
            return false;
        }
        $lost = $l['stage'] === 'lost';
        $at = Clock::fromDb($l['next_step_at']);
        if ($key === 'on-hold') {
            return Hold::on($l);
        }
        if (Hold::on($l) && in_array($key, self::CALL_LISTS, true)) {
            return false; // "Hold – don't call" (V1.2 B9): never on a list of people to ring
        }
        switch ($key) {
            case 'ring-today':
                return $active && in_array($l['next_step_type'], ['ring', 'callback', 'check_reply'], true) && $at !== null
                    && $at < Hours::endOfDay($now) && (Leads::mainCallable($l) || Leads::altCallable($l))
                    && Leads::attemptsToday($l, $now) < 2 && (int)$l['attempts_since_reached'] < 5
                    && (!isset($flags['ask_hamza']) || ($viewer['role'] ?? '') === 'owner')
                    && (!Hours::noFollowUps($now) || $l['next_step_type'] === 'callback');
            case 'callbacks-today':
                return $active && $l['next_step_type'] === 'callback' && $at !== null && $at >= Hours::startOfDay($now) && $at < Hours::endOfDay($now);
            case 'missing-dob':
                return !$lost && self::missingDob($persons);
            case 'address-to-fix':
                return !$lost && self::addressToFix($l, $persons);
            case 'family-to-get':
                return !$lost && self::familyToGet($l, $persons);
            case 'anyone-else':
                return !$lost && self::anyoneElse($l, $persons);
            case 'never-asked-family':
                return !$lost && self::neverAskedFamily($l, $persons);
            case 'three-no-answers':
                return $active && (int)$l['attempts_since_reached'] >= 3;
            case 'wrong-number':
                return !$lost && $l['phone_status'] === 'wrong';
            case 'replies':
                return isset($flags['reply_to_check']);
            case 'stuck':
                return $active && Clock::fromDb($l['stage_entered_at']) <= $now->modify('-3 days');
            case 'dentally-errors':
                foreach ($persons as $p) {
                    if ($p['dentally_status'] === 'error') {
                        return true;
                    }
                }
                return false;
            case 'going-in':
                foreach ($persons as $p) {
                    if ($p['dentally_status'] === 'pending') {
                        return true;
                    }
                }
                return false;
            case 'not-reached':
                return isset($flags['not_reached']) || ($active && (int)$l['attempts_since_reached'] >= 5);
            case 'cant-reach':
                if (isset($flags['cant_reach'])) {
                    return true;
                }
                return !$lost && !Leads::mainCallable($l) && !Leads::altCallable($l) && ($l['email_enc'] === null || $l['email_status'] === 'bounced');
            case 'duplicates':
                return isset($flags['duplicate']);
            case 'asked-private':
                return isset($data['tags'][$id]['asked_private']);
            case 'not-going-ahead':
                return $lost;
            case 'finish-these':
                return isset($data['finish'][$id]);
        }
        return false;
    }

    /** Someone named on the sign-up has no date of birth yet (list missing-dob, Calls tab "Missing date of birth"). */
    public static function missingDob(array $persons): bool
    {
        foreach ($persons as $p) {
            if (trim((string)$p['first_name']) !== '' && $p['dob'] === null) {
                return true;
            }
        }
        return false;
    }

    /** The main person has no first line of address or no postcode (list address-to-fix, Calls tab "Address to fix"). */
    public static function addressToFix(array $l, array $persons): bool
    {
        foreach ($persons as $p) {
            if ($p['role'] === 'main') {
                return in_array('address', Household::personNeeds($l, $p), true);
            }
        }
        return false;
    }

    /** Family names still to get (list family-to-get, Calls tab "Family"). */
    public static function familyToGet(array $l, array $persons): bool
    {
        return ($l['form_who_for'] === 'family' || (int)$l['form_people'] > 1) && (int)$l['family_closed'] === 0
            && Household::named($persons) < Household::formPeople($l);
    }

    /** Family members named on the sign-up (not counting the main person). */
    public static function namedMembers(array $persons): int
    {
        $n = 0;
        foreach ($persons as $p) {
            if ($p['role'] === 'member' && trim((string)$p['first_name']) !== '') {
                $n++;
            }
        }
        return $n;
    }

    /** "Anyone else at home?" is answered (migration 0020: family_more_asked_at), or can't be stored yet. */
    public static function familyAsked(array $l): bool
    {
        return !array_key_exists('family_more_asked_at', $l) || $l['family_more_asked_at'] !== null;
    }

    /**
     * Anyone else in the family? (list anyone-else, Calls tab): they already gave family members, no family names are
     * still owed, and nobody has asked them "anyone else at home?" yet.
     */
    public static function anyoneElse(array $l, array $persons): bool
    {
        return self::namedMembers($persons) > 0 && !self::familyToGet($l, $persons) && !self::familyAsked($l);
    }

    /**
     * Never asked about family (list never-asked-family, Calls tab): the form said just them (or didn't say), no family
     * members are named, and nobody has asked them about family yet.
     */
    public static function neverAskedFamily(array $l, array $persons): bool
    {
        return self::namedMembers($persons) === 0 && $l['form_who_for'] !== 'family' && (int)$l['form_people'] <= 1 && !self::familyAsked($l);
    }

    /** @return list<array{key:string,label:string,count:int,owner_only:bool}> */
    public static function counts(array $viewer, ?array $keys = null, ?DateTimeImmutable $now = null): array
    {
        $now ??= Clock::now();
        $data = self::load($viewer, $now);
        $owner = ($viewer['role'] ?? '') === 'owner';
        $out = [];
        foreach (self::LABELS as $key => $label) {
            if ($keys !== null && !in_array($key, $keys, true)) {
                continue;
            }
            if (in_array($key, self::OWNER_ONLY, true) && !$owner) {
                continue;
            }
            $n = 0;
            foreach ($data['leads'] as $l) {
                if (self::matches($key, $l, $data, $viewer, $now)) {
                    $n++;
                }
            }
            $out[] = ['key' => $key, 'label' => $label, 'count' => $n, 'owner_only' => in_array($key, self::OWNER_ONLY, true)];
        }
        return $out;
    }
}
