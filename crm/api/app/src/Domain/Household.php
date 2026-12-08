<?php
declare(strict_types=1);

namespace KD\Domain;

use DateTimeImmutable;
use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;

/**
 * Household maths (§5.4, §6.11). A lead is one household; persons are its people.
 *
 *  needs        main: dob (no DOB), address (no first line or no postcode);
 *               member: name_and_dob (no name), dob (name but no DOB);
 *               household: family (count = placeholders)
 *  placeholders family_closed ? 0 : max(0, max(form_people, 1) − named persons)   (4+ counts as 4)
 *  complete     main has DOB, first line and postcode; every member has a name and DOB;
 *               and placeholders = 0
 */
final class Household
{
    /**
     * Persons of several leads, DOB decrypted (for age only; never sent to lists).
     * @param list<int> $leadIds
     * @return array<int, list<array<string,mixed>>>
     */
    public static function persons(array $leadIds): array
    {
        $out = [];
        if ($leadIds === []) {
            return $out;
        }
        $ph = [];
        $p = [];
        foreach (array_values(array_unique($leadIds)) as $i => $id) {
            $ph[] = ':l' . $i;
            $p['l' . $i] = (int)$id;
        }
        $rows = Db::all('SELECT * FROM person WHERE erased_at IS NULL AND lead_id IN (' . implode(',', $ph) . ') ORDER BY lead_id, role = \'member\', sort_order, id', $p);
        foreach ($rows as $r) {
            $out[(int)$r['lead_id']][] = self::hydrate($r);
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public static function personsOf(int $leadId): array
    {
        return self::persons([$leadId])[$leadId] ?? [];
    }

    /**
     * A person row with its DOB opened. A DOB that won't open (damaged, another key, an old-format or moved value)
     * never takes a list down: dob is null, dob_unreadable is true, and the owner gets the usual "can't be read" flag
     * (Views::safely), as for a phone, email or note. Nothing is sent to Dentally for that person until it is re-taken.
     * @param array<string,mixed> $r a person row
     */
    public static function hydrate(array $r): array
    {
        $r = Names::person($r);
        $r['dob_unreadable'] = false;
        $r['dob'] = null;
        if ($r['dob_enc'] !== null) {
            $row = $r;
            $r['dob'] = Views::safely(static fn() => Crypto::openRow('person', 'dob_enc', $row), 'date of birth',
                isset($r['lead_id']) ? (int)$r['lead_id'] : null, null);
            $r['dob_unreadable'] = $r['dob'] === null;
        }
        $r['has_address'] = $r['address_line1_enc'] !== null;
        return $r;
    }

    public static function age(?string $dob, ?DateTimeImmutable $now = null): ?int
    {
        if ($dob === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob)) {
            return null;
        }
        $today = new DateTimeImmutable(Hours::date($now ?? Clock::now()));
        return (int)(new DateTimeImmutable($dob))->diff($today)->y;
    }

    public static function formPeople(array $lead): int
    {
        return max(1, min(4, (int)($lead['form_people'] ?? 1)));
    }

    /** @param list<array<string,mixed>> $persons */
    public static function named(array $persons): int
    {
        $n = 0;
        foreach ($persons as $p) {
            if (trim((string)($p['first_name'] ?? '')) !== '') {
                $n++;
            }
        }
        return $n;
    }

    /** @param list<array<string,mixed>> $persons */
    public static function placeholders(array $lead, array $persons): int
    {
        if ((int)$lead['family_closed'] === 1) {
            return 0;
        }
        return max(0, self::formPeople($lead) - self::named($persons));
    }

    /** @param list<array<string,mixed>> $persons */
    public static function size(array $lead, array $persons): int
    {
        return max(1, self::named($persons) + self::placeholders($lead, $persons));
    }

    /** @return list<string> dob | address | name_and_dob */
    public static function personNeeds(array $lead, array $p): array
    {
        $needs = [];
        if ($p['role'] === 'main') {
            if ($p['dob'] === null) {
                $needs[] = 'dob';
            }
            $postcode = $p['postcode'] ?? $lead['postcode'] ?? null;
            if (!$p['has_address'] || $postcode === null || $postcode === '') {
                $needs[] = 'address';
            }
            return $needs;
        }
        if (trim((string)($p['first_name'] ?? '')) === '') {
            return ['name_and_dob'];
        }
        if ($p['dob'] === null) {
            $needs[] = 'dob';
        }
        return $needs;
    }

    /** @param list<array<string,mixed>> $persons */
    public static function complete(array $lead, array $persons): bool
    {
        $hasMain = false;
        foreach ($persons as $p) {
            if ($p['role'] === 'main') {
                $hasMain = true;
            }
            if (self::personNeeds($lead, $p) !== []) {
                return false;
            }
        }
        return $hasMain && self::placeholders($lead, $persons) === 0;
    }

    /**
     * The Need list of CONTRACT §5.5.
     * @param list<array<string,mixed>> $persons
     * @return list<array<string,mixed>>
     */
    public static function needs(array $lead, array $persons): array
    {
        $out = [];
        foreach ($persons as $p) {
            foreach (self::personNeeds($lead, $p) as $n) {
                $out[] = ['person_id' => $p['public_id'], 'first_name' => $p['first_name'] ?: null, 'need' => $n];
            }
        }
        $ph = self::placeholders($lead, $persons);
        if ($ph > 0) {
            $out[] = ['person_id' => null, 'first_name' => null, 'need' => 'family', 'count' => $ph];
        }
        return $out;
    }

    /** "people still missing" for queue order: each person with a need, plus placeholders. */
    public static function missingCount(array $lead, array $persons): int
    {
        $n = 0;
        foreach ($persons as $p) {
            if (self::personNeeds($lead, $p) !== []) {
                $n++;
            }
        }
        return $n + self::placeholders($lead, $persons);
    }

    /** {missing}: "your date of birth and the first line of your address". */
    public static function missingWords(array $lead, array $persons): string
    {
        $main = null;
        foreach ($persons as $p) {
            if ($p['role'] === 'main') {
                $main = $p;
            }
        }
        $parts = [];
        $mn = $main === null ? ['dob', 'address'] : self::personNeeds($lead, $main);
        if (in_array('dob', $mn, true)) {
            $parts[] = 'your date of birth';
        }
        if (in_array('address', $mn, true)) {
            $parts[] = 'the first line of your address';
        }
        $others = 0;
        foreach ($persons as $p) {
            if ($p['role'] === 'member' && self::personNeeds($lead, $p) !== []) {
                $others++;
            }
        }
        $others += self::placeholders($lead, $persons);
        if ($others > 0) {
            $parts[] = 'the name and date of birth of each family member';
        }
        if ($parts === []) {
            return 'nothing more';
        }
        if (count($parts) === 1) {
            return $parts[0];
        }
        $last = array_pop($parts);
        return implode(', ', $parts) . ' and ' . $last;
    }

    /** {family_words}: "your family" / "the others". */
    public static function familyWords(array $lead, array $persons): string
    {
        $members = 0;
        foreach ($persons as $p) {
            if ($p['role'] === 'member' && trim((string)$p['first_name']) !== '') {
                $members++;
            }
        }
        return $members > 0 ? 'the others' : 'your family';
    }

    /** {family_names}: the named family members' first names, "Tom", "Tom and Ella", "Tom, Ella and Sam" (else "your family"). */
    public static function familyNames(array $persons): string
    {
        $names = [];
        foreach ($persons as $p) {
            $f = trim((string)($p['first_name'] ?? ''));
            if ($p['role'] === 'member' && $f !== '') {
                $names[] = $f;
            }
        }
        if ($names === []) {
            return 'your family';
        }
        $last = array_pop($names);
        return $names === [] ? $last : implode(', ', $names) . ' and ' . $last;
    }

    /**
     * The fields that record "anyone else at home?" as answered (migration 0020), for a Leads::update set. Empty when
     * it is already recorded, or before 0020 has run.
     * @return array<string,string>
     */
    public static function askedSet(array $lead, string $answer): array
    {
        if (!array_key_exists('family_more_asked_at', $lead) || ($lead['family_more_asked_at'] !== null && ($lead['family_more_answer'] ?? null) === $answer)) {
            return [];
        }
        return ['family_more_asked_at' => $lead['family_more_asked_at'] ?? Clock::db(), 'family_more_answer' => $answer];
    }

    /** Is family still owed (the household's family need)? */
    public static function familyOwed(array $lead, array $persons): bool
    {
        return self::placeholders($lead, $persons) > 0;
    }

    /** "M.B." */
    public static function initials(?string $name): string
    {
        $parts = preg_split('/\s+/', trim((string)$name)) ?: [];
        $parts = array_values(array_filter($parts, static fn($s) => $s !== ''));
        if ($parts === []) {
            return '?';
        }
        $first = mb_strtoupper(mb_substr($parts[0], 0, 1));
        if (count($parts) === 1) {
            return $first . '.';
        }
        return $first . '.' . mb_strtoupper(mb_substr(end($parts), 0, 1)) . '.';
    }
}
