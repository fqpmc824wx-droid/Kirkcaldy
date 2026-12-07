<?php
declare(strict_types=1);

namespace KD\Domain;

use DateTimeImmutable;
use KD\Core\Actor;
use KD\Core\Audit;
use KD\Core\ChangeFeed;
use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Http\HttpError;
use KD\Core\Json;
use KD\Core\Schema;
use KD\Core\Ulid;

/**
 * Got details (§4.5, §5.3, §5.4) as one transaction:
 *  - validation (DOB, first line, postcode) answers 400 with fields like persons.1.dob
 *  - a name + DOB match on another lead answers 409 duplicate unless acknowledged
 *  - each saved person → dentally_status pending + push_dentally (R8)
 *  - a person already ✓ in Dentally with different details is NOT overwritten: the new
 *    values are kept encrypted in proposed_enc and a details_differ flag asks staff (§5.3)
 *  - household complete → On the list, next step cleared, the text skipped (R3)
 *  - family still owed → next step WhatsApp W2 at +2 working days (R20)
 * One detail is enough to save.
 */
final class Details
{
    public const SOURCES = ['call', 'whatsapp', 'email', 'staff_form', 'self_serve', 'claude_reply', 'import'];
    public const RELATIONSHIPS = ['partner', 'child', 'parent', 'sibling', 'other'];

    /**
     * @param list<mixed> $input DetailsPerson list
     * @return list<array<string,mixed>> normalised persons
     */
    public static function validate(array $input, array $lead, array $existing, string $prefix = 'persons'): array
    {
        $errors = [];
        $byId = [];
        foreach ($existing as $p) {
            $byId[(string)$p['public_id']] = $p;
        }
        $out = [];
        foreach ($input as $i => $dp) {
            $k = "$prefix.$i";
            if (!is_array($dp)) {
                $errors[$k] = 'Each person is an object.';
                continue;
            }
            $n = ['index' => $i, 'row' => null, 'role' => $dp['role'] ?? 'member', 'fields' => [], 'extra' => [], 'duplicate_ack' => $dp['duplicate_ack'] ?? null];
            if (isset($dp['id']) && $dp['id'] !== null && $dp['id'] !== '') {
                if (!is_string($dp['id']) || !isset($byId[$dp['id']])) {
                    $errors["$k.id"] = 'That person isn\'t on this sign-up.';
                    continue;
                }
                $n['row'] = $byId[$dp['id']];
                $n['role'] = $n['row']['role'];
            } elseif (!in_array($n['role'], ['main', 'member'], true)) {
                $errors["$k.role"] = 'main or member.';
            } elseif ($n['role'] === 'main') {
                foreach ($existing as $p) {
                    if ($p['role'] === 'main') {
                        $n['row'] = $p; // the main person exists: this row edits them
                    }
                }
            }
            foreach (['first_name', 'last_name'] as $f) {
                if (array_key_exists($f, $dp) && $dp[$f] !== null) {
                    $v = is_string($dp[$f]) ? trim(preg_replace('/\s+/', ' ', $dp[$f]) ?? '') : null;
                    if ($v === null || mb_strlen($v) > 80 || ($v !== '' && !preg_match("/^[\p{L}][\p{L}' .\-]*$/u", $v))) {
                        $errors["$k.$f"] = 'Letters only, up to 80.';
                    } elseif ($v !== '') {
                        $n['fields'][$f] = $v;
                    }
                }
            }
            if (array_key_exists('dob', $dp) && $dp['dob'] !== null && $dp['dob'] !== '') {
                $msg = self::dobError($dp['dob']);
                if ($msg !== null) {
                    $errors["$k.dob"] = $msg;
                } else {
                    $n['fields']['dob'] = $dp['dob'];
                }
            }
            if (array_key_exists('address_line1', $dp) && $dp['address_line1'] !== null && $dp['address_line1'] !== '') {
                $a = is_string($dp['address_line1']) ? trim(preg_replace('/\s+/', ' ', $dp['address_line1']) ?? '') : '';
                $msg = self::addressError($a);
                if ($msg !== null) {
                    $errors["$k.address_line1"] = $msg;
                } else {
                    $n['fields']['address_line1'] = $a;
                }
            }
            if (array_key_exists('postcode', $dp) && $dp['postcode'] !== null && $dp['postcode'] !== '') {
                $pc = is_string($dp['postcode']) ? Text::postcode($dp['postcode']) : null;
                if ($pc === null) {
                    $errors["$k.postcode"] = 'Use a UK postcode.';
                } else {
                    $n['fields']['postcode'] = $pc;
                }
            }
            // Family member extras (0020): relationship and their own phone. Never Dentally details, never on the main person.
            foreach (['relationship', 'phone_same', 'phone'] as $f) {
                if (!array_key_exists($f, $dp)) {
                    continue;
                }
                if ($n['role'] === 'main') {
                    $errors["$k.$f"] = 'Only for family members.';
                    continue;
                }
                $v = $dp[$f];
                if ($f === 'relationship') {
                    if ($v !== null && $v !== '' && !in_array($v, self::RELATIONSHIPS, true)) {
                        $errors["$k.$f"] = 'partner, child, parent, sibling or other.';
                    } else {
                        $n['extra'][$f] = $v === '' ? null : $v;
                    }
                } elseif ($f === 'phone_same') {
                    if ($v !== null && !is_bool($v)) {
                        $errors["$k.$f"] = 'true or false.';
                    } else {
                        $n['extra'][$f] = $v;
                    }
                } elseif ($v === null || $v === '') {
                    $n['extra']['phone'] = null;
                } else {
                    $e164 = is_string($v) ? Phone::toE164($v) : null;
                    if ($e164 === null) {
                        $errors["$k.$f"] = 'Use a UK phone number, like 07700 900123.';
                    } else {
                        $n['extra']['phone'] = $e164;
                    }
                }
            }
            if (($n['extra']['phone_same'] ?? null) === true && ($n['extra']['phone'] ?? null) !== null) {
                $errors["$k.phone"] = 'Same phone is on: leave their own number empty.';
            }
            if ($n['row'] === null && $n['fields'] === []) {
                continue; // an empty new row: nothing to save
            }
            if ($n['row'] === null && $n['role'] !== 'main' && !isset($n['fields']['first_name']) && !isset($errors["$k.first_name"])) {
                // A copied surname alone is not a family member: never save a nameless person (§5.4).
                $errors["$k.first_name"] = 'Add their first name, or leave this row empty.';
                continue;
            }
            $out[] = $n;
        }
        if ($errors !== []) {
            throw HttpError::validation($errors);
        }
        return $out;
    }

    public static function dobError(mixed $v, ?DateTimeImmutable $now = null): ?string
    {
        if (!is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) {
            return 'Date of birth as day, month, year.';
        }
        if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return 'That date doesn\'t exist.';
        }
        $today = Hours::date($now ?? Clock::now());
        if ($v > $today) {
            return 'That date is in the future.';
        }
        if ((int)(new DateTimeImmutable($v))->diff(new DateTimeImmutable($today))->y > 110) {
            return 'Over 110: check the year.';
        }
        return null;
    }

    /** A house number, or a house name of two or more words; a postcode alone is refused. */
    public static function addressError(string $a): ?string
    {
        if ($a === '' || mb_strlen($a) > 120) {
            return 'Add a house number or house name.';
        }
        if (Text::postcode($a) !== null) {
            return 'Add a house number or house name.';
        }
        $words = preg_split('/\s+/', $a) ?: [];
        if (preg_match('/\d/', $a) || count($words) >= 2) {
            return null;
        }
        return 'Add a house number or house name.';
    }

    /** "Sunday 12 August 1984" */
    public static function dobWords(string $dob): string
    {
        return (new DateTimeImmutable($dob))->format('l j F Y');
    }

    /**
     * Save details for a lead (CONTRACT §9.10). Call inside Db::tx.
     * @param array{family_closed?:?bool, confirmed_read_back?:bool, source:string, user?:?array, require_read_back?:bool} $o
     * @return array<string,mixed> DetailsResult (without the lead view; the caller adds it)
     */
    public static function save(array $lead, array $personsInput, array $o): array
    {
        $now = Clock::now();
        $source = $o['source'];
        if (!in_array($source, self::SOURCES, true)) {
            throw HttpError::validation(['source' => 'call, whatsapp, email or staff_form.']);
        }
        $readBack = (bool)($o['confirmed_read_back'] ?? false);
        if (($o['require_read_back'] ?? false) && !$readBack) {
            throw HttpError::validation(['confirmed_read_back' => 'Read the details back first.'], 'Read the details back first.');
        }
        $existing = Household::personsOf((int)$lead['id']);
        $norm = self::validate($personsInput, $lead, $existing);
        if ($norm === [] && !isset($o['family_closed'])) {
            throw HttpError::validation(['persons' => 'Add at least one detail.'], 'Add at least one detail.');
        }
        self::checkNameDobDuplicates($lead, $norm);

        $user = $o['user'] ?? null;
        $actorTag = Actor::current()->tag();
        $saved = [];
        $differ = [];
        $members = 0;
        $mainRenamed = null;
        $sort = 0;
        foreach ($existing as $p) {
            $sort = max($sort, (int)$p['sort_order']);
        }
        foreach ($norm as $n) {
            $f = $n['fields'];
            $row = $n['row'];
            if ($row === null) {
                $sort++;
                $members++;
                $first = $f['first_name'] ?? null;
                $last = $f['last_name'] ?? null;
                $newPub = Ulid::new();
                $pid = Db::insert('person', Names::personColumns($first, $last, $newPub) + [
                    'public_id' => $newPub,
                    'lead_id' => (int)$lead['id'],
                    'role' => 'member',
                    'sort_order' => $sort,
                    'created_at' => Clock::db($now),
                    'updated_at' => Clock::db($now),
                    'updated_by' => $actorTag,
                ]);
                $row = Household::hydrate(Db::one('SELECT * FROM person WHERE id = :id', ['id' => $pid]));
                Audit::record('person_add', 'person', (string)$row['public_id'], null, ['first_name' => $first, 'last_name' => $last, 'role' => 'member'], ['lead_id' => (int)$lead['id'], 'person_id' => $pid]);
            }
            if ($n['extra'] !== []) {
                self::applyExtra($lead, $row, $n['extra'], $now);
            }
            $r = self::applyFields($lead, $row, $f, $source, $readBack, $user, $now);
            // V1.2 A4: a spelling fixed at read-back on the main person is the sign-up's name too.
            if ($r === 'saved' && $row['role'] === 'main' && (isset($f['first_name']) || isset($f['last_name']))) {
                $mainRenamed = (string)$row['public_id'];
            }
            if ($r === 'differ') {
                $differ[] = (string)$row['public_id'];
            } elseif ($r === 'saved') {
                $saved[] = (string)$row['public_id'];
            }
        }
        if ($mainRenamed !== null) {
            $m = Household::hydrate(Db::one('SELECT * FROM person WHERE public_id = :p', ['p' => $mainRenamed]));
            $full = trim(($m['first_name'] ?? '') . ' ' . ($m['last_name'] ?? ''));
            if ($full !== '' && $m['first_name'] !== Views::UNREADABLE && $m['last_name'] !== Views::UNREADABLE && $full !== $lead['name']) {
                $lead = Leads::update($lead, ['name' => $full, 'first_name' => (string)$m['first_name']], 'lead_update', ['reason' => 'Name fixed at read-back', 'op' => 'details']);
            }
        }
        if (isset($o['family_closed']) && $o['family_closed'] !== null && (bool)$o['family_closed'] !== ((int)$lead['family_closed'] === 1)) {
            $lead = Leads::update($lead, ['family_closed' => (bool)$o['family_closed'] ? 1 : 0] + ((bool)$o['family_closed'] ? Household::askedSet($lead, 'no_one') : []), 'family_closed', ['op' => 'family']);
        }

        // The household after the save.
        $persons = Household::personsOf((int)$lead['id']);
        $complete = Household::complete($lead, $persons);
        $set = [];
        $textSkipped = false;
        if ($complete && in_array($lead['stage'], Leads::ACTIVE_STAGES, true)) {
            $set += ['stage' => 'complete', 'stage_entered_at' => Clock::db($now)] + Leads::clearedNextStep();
        }
        // §4.5 / §5.1.4: details taken by the team (any save, not only a complete household) mean the one
        // text isn't needed any more; R3 covers a complete household from any source.
        $byTeam = $saved !== [] && in_array($source, ['call', 'whatsapp', 'email', 'staff_form'], true);
        if (($complete || $byTeam) && $lead['text_sent_at'] === null && (int)$lead['text_skip'] === 0) {
            $claimed = (int)Db::val("SELECT COUNT(*) FROM outbox WHERE lead_id = :l AND action = 'send_text' AND status IN ('claimed','done')", ['l' => (int)$lead['id']]);
            if ($claimed === 0) {
                $set['text_skip'] = 1;
                $textSkipped = true;
            }
        }
        $familyOwed = Household::familyOwed($lead, $persons);
        if (!$complete && $familyOwed && $saved !== [] && Rules::enabled('R20') && in_array($lead['stage'], Leads::ACTIVE_STAGES, true)) {
            $at = Hours::plusWorkingDays($now, Rules::param('R20', 'working_days', 2));
            $set += ['next_step_type' => 'whatsapp', 'next_step_at' => Clock::db($at), 'next_step_band' => null, 'next_step_note' => 'W2 · family names',
                'next_step_user_id' => null, 'next_step_source' => 'rule', 'callback_said' => null, 'callback_booked_by' => null];
            Rules::fired('R20', (int)$lead['id']);
        }
        // Someone added by the team answers "anyone else at home?" (0020): they leave the family call lists.
        if ($members > 0 && in_array($source, ['call', 'whatsapp', 'email', 'staff_form'], true)) {
            $set += Household::askedSet($lead, 'added');
        }
        if ($set !== []) {
            $lead = Leads::update($lead, $set, isset($set['stage']) ? 'stage_change' : 'details_rules', ['reason' => $complete ? 'Household complete' : 'Details saved', 'op' => isset($set['stage']) ? 'stage' : 'details']);
        }
        if ($textSkipped) {
            Outbox::cancelOpen($lead, ['send_text'], 'text_skip');
            Rules::fired('R3', (int)$lead['id']);
        }
        if ($complete) {
            Outbox::cancelOpen($lead, ['send_email'], 'not_needed', ['E1', 'E4']);
        }

        $warnings = [];
        foreach ($norm as $n) {
            $pc = $n['fields']['postcode'] ?? null;
            if ($pc !== null && !str_starts_with($pc, 'KY')) {
                $warnings[] = ['person_index' => $n['index'], 'code' => 'outside_ky'];
            }
            if ($n['role'] === 'main' && isset($n['fields']['dob']) && (Household::age($n['fields']['dob'], $now) ?? 99) < 16) {
                $warnings[] = ['person_index' => $n['index'], 'code' => 'under_16_main'];
            }
        }
        return [
            'lead' => $lead,
            'persons' => $persons,
            'household_complete' => $complete,
            'stage' => $lead['stage'],
            'text_skipped' => $textSkipped,
            'details_differ' => $differ,
            'warnings' => $warnings,
            'saved' => $saved,
            'members_added' => $members,
        ];
    }

    /**
     * Write one person's fields: pending + push_dentally, or (already in Dentally and different)
     * proposed values + a details_differ flag. Returns saved | differ | unchanged.
     */
    /**
     * The details waiting to be confirmed for a person row (person.proposed_enc, a bound value: Crypto::BOUND): null
     * when there are none, false when they won't open (sealed for another person, damaged; the owner is flagged).
     * @return array<string,mixed>|false|null
     */
    public static function proposal(array $row, int $leadId): array|false|null
    {
        if (($row['proposed_enc'] ?? null) === null) {
            return null;
        }
        $raw = Views::safely(static fn() => Crypto::openRow('person', 'proposed_enc', $row), 'details waiting to be confirmed', $leadId, Views::UNREADABLE);
        $v = $raw === Views::UNREADABLE ? null : Json::decode($raw);
        return is_array($v) ? $v : false;
    }

    public static function applyFields(array $lead, array $row, array $f, string $source, bool $readBack, ?array $user, DateTimeImmutable $now): string
    {
        $cur = [
            'first_name' => $row['first_name'],
            'last_name' => $row['last_name'],
            'dob' => $row['dob'],
            'address_line1' => $row['address_line1_enc'] === null ? null : Crypto::openRow('person', 'address_line1_enc', $row),
            'postcode' => $row['postcode'],
        ];
        $changes = [];
        foreach ($f as $k => $v) {
            if (($cur[$k] ?? null) !== $v) {
                $changes[$k] = $v;
            }
        }
        if ($changes === []) {
            return 'unchanged';
        }
        $isDetail = array_intersect_key($changes, array_flip(['dob', 'address_line1', 'first_name', 'last_name', 'postcode'])) !== [];
        if ($row['dentally_status'] === 'in_dentally' && $isDetail) {
            // A proposal that won't open (copied from another row: bound, R3) is replaced, never merged.
            $earlier = self::proposal($row, (int)$lead['id']);
            $proposed = array_merge(is_array($earlier) ? $earlier : [], $changes);
            Db::update('person', [
                'proposed_enc' => Crypto::field(Json::encode($proposed + ['source' => $source, 'read_back' => $readBack, 'by' => $user['id'] ?? null, 'at' => Clock::db($now)])),
                'version' => (int)$row['version'] + 1,
                'updated_at' => Clock::db($now),
                'updated_by' => Actor::current()->tag(),
            ], 'id = :id', ['id' => (int)$row['id']]);
            $who = $user['name'] ?? 'Claude';
            $bits = [];
            if (isset($changes['dob'])) {
                $bits[] = $who . ' took ' . (new DateTimeImmutable($changes['dob']))->format('d/m/Y') . ', Dentally has ' . ($cur['dob'] === null ? 'none' : (new DateTimeImmutable($cur['dob']))->format('d/m/Y'));
            }
            if (isset($changes['address_line1'])) {
                $bits[] = 'a different first line';
            }
            if (isset($changes['first_name']) || isset($changes['last_name'])) {
                $bits[] = 'a different name';
            }
            if (isset($changes['postcode'])) {
                $bits[] = 'a different postcode';
            }
            Flags::raise('details_differ', [
                'lead_id' => (int)$lead['id'],
                'person_id' => (int)$row['id'],
                'text' => 'Details differ from Dentally · ' . Household::initials(trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''))) . ': ' . implode('; ', $bits),
                'dedupe_key' => 'person:' . $row['public_id'],
                'assignee' => 'anyone',
                'suggested' => ['kind' => 'choose', 'options' => ['use_new', 'keep_dentally']],
            ]);
            Audit::record('details_proposed', 'person', (string)$row['public_id'], array_intersect_key($cur, $changes), $changes, ['lead_id' => (int)$lead['id'], 'person_id' => (int)$row['id']]);
            return 'differ';
        }
        self::write($lead, $row, $changes, $source, $readBack, $user, $now);
        return 'saved';
    }

    /** Write changed fields and queue the Dentally push (R8). */
    public static function write(array $lead, array $row, array $changes, string $source, bool $readBack, ?array $user, DateTimeImmutable $now, string $action = 'person_details'): void
    {
        $set = [];
        $before = [];
        $names = [];
        foreach ($changes as $k => $v) {
            switch ($k) {
                case 'first_name':
                case 'last_name':
                    $names[$k] = $v;
                    break;
                case 'dob':
                    $set['dob_enc'] = Crypto::field($v); // sealed for this person by Db::update (R3)
                    $set['dob_hmac'] = Crypto::blindIndex('dob', $v);
                    $set['birth_year'] = (int)substr($v, 0, 4);
                    break;
                case 'address_line1':
                    $set['address_line1_enc'] = Crypto::field($v);
                    break;
                case 'postcode':
                    $set['postcode'] = $v;
                    $set['postcode_key'] = Text::postcodeKey($v);
                    break;
            }
            $before[$k] = $k === 'address_line1' ? ($row['address_line1_enc'] === null ? null : Crypto::openRow('person', 'address_line1_enc', $row)) : ($k === 'dob' ? $row['dob'] : $row[$k]);
        }
        if ($names !== []) {
            // Both parts are written (encrypted, with the full-name hash): the one not changing keeps its value. A
            // part that won't decrypt reads "(unreadable)": that placeholder is never encrypted as the name (nor sent
            // to Dentally), so the edit is refused until both parts are given.
            foreach (['first_name', 'last_name'] as $part) {
                if (!array_key_exists($part, $names) && ($row[$part] ?? null) === Views::UNREADABLE) {
                    throw new HttpError(409, 'name_unreadable', "This person's saved " . str_replace('_', ' ', $part) . " can't be read. Enter both the first and the last name to replace it.");
                }
            }
            $set += Names::personColumns(
                array_key_exists('first_name', $names) ? $names['first_name'] : $row['first_name'],
                array_key_exists('last_name', $names) ? $names['last_name'] : $row['last_name'],
                (string)$row['public_id']
            );
        }
        $set += [
            'dentally_status' => 'pending',
            'dentally_error' => null,
            'details_source' => $source,
        ] + (\KD\Core\Schema::auditCtxReady() ? ['dentally_error_enc' => null] : []) + [
            'confirmed_read_back' => $readBack ? 1 : 0,
            'details_taken_by' => $user['id'] ?? null,
            'details_taken_at' => Clock::db($now),
            'version' => (int)$row['version'] + 1,
            'updated_at' => Clock::db($now),
            'updated_by' => Actor::current()->tag(),
        ];
        Db::update('person', $set, 'id = :id', ['id' => (int)$row['id']]);
        Audit::record($action, 'person', (string)$row['public_id'], $before, $changes + ['dentally_status' => 'pending', 'details_source' => $source],
            ['lead_id' => (int)$lead['id'], 'person_id' => (int)$row['id']]);
        if (Leads::isLive($lead)) {
            ChangeFeed::record('person', (string)$row['public_id'], 'details', ['lead_id' => $lead['public_id'], 'dentally_status' => 'pending', 'changed' => array_keys($changes)]);
        }
        // One open push per person is enough: the payload is rendered when Claude claims it.
        $open = (int)Db::val("SELECT COUNT(*) FROM outbox WHERE person_id = :p AND action = 'push_dentally' AND status = 'queued'", ['p' => (int)$row['id']]);
        if ($open === 0) {
            Outbox::enqueue($lead, 'push_dentally', ['person_id' => (int)$row['id'], 'key' => (string)$row['public_id'] . ':' . substr(Ulid::new(), -8)]);
        }
        Rules::fired('R8', (int)$lead['id']);
    }

    /** Write a family member's relationship and phone (0020): stored and audited, never sent to Dentally. */
    private static function applyExtra(array $lead, array $row, array $extra, DateTimeImmutable $now): void
    {
        if (!Schema::hasColumn('person', 'relationship')) {
            throw new HttpError(503, 'updating', 'Lead Desk is updating. Try again in a minute.', ['retry_after' => 60], ['Retry-After' => '60']);
        }
        $oldPhone = $row['phone_enc'] === null ? null : Crypto::openRow('person', 'phone_enc', $row); // bound to this person (R3)
        $before = ['relationship' => $row['relationship'], 'phone_same' => $row['phone_same'] === null ? null : (bool)$row['phone_same'], 'phone' => $oldPhone];
        $after = $before;
        if (array_key_exists('relationship', $extra)) {
            $after['relationship'] = $extra['relationship'];
        }
        if (array_key_exists('phone_same', $extra)) {
            $after['phone_same'] = $extra['phone_same'];
            if ($extra['phone_same'] === true) {
                $after['phone'] = null;
            }
        }
        if (array_key_exists('phone', $extra)) {
            $after['phone'] = $extra['phone'];
            if ($extra['phone'] !== null) {
                $after['phone_same'] = false;
            }
        }
        $changed = array_filter($after, static fn($v, $k) => $before[$k] !== $v, ARRAY_FILTER_USE_BOTH);
        if ($changed === []) {
            return;
        }
        Db::update('person', [
            'relationship' => $after['relationship'],
            'phone_same' => $after['phone_same'] === null ? null : ($after['phone_same'] ? 1 : 0),
            'phone_enc' => Crypto::field($after['phone']), // sealed for this person by Db::update
            'version' => (int)$row['version'] + 1,
            'updated_at' => Clock::db($now),
            'updated_by' => Actor::current()->tag(),
        ], 'id = :id', ['id' => (int)$row['id']]);
        Audit::record('person_update', 'person', (string)$row['public_id'], array_intersect_key($before, $changed), $changed,
            ['lead_id' => (int)$lead['id'], 'person_id' => (int)$row['id']]);
        if (Leads::isLive($lead)) {
            ChangeFeed::record('person', (string)$row['public_id'], 'family', ['lead_id' => $lead['public_id'], 'changed' => array_keys($changed)]);
        }
    }

    /** 409 duplicate when a name + DOB matches a person on another lead (unless acknowledged). */
    private static function checkNameDobDuplicates(array $lead, array $norm): void
    {
        $matches = [];
        foreach ($norm as $n) {
            $first = $n['fields']['first_name'] ?? $n['row']['first_name'] ?? null;
            $last = $n['fields']['last_name'] ?? $n['row']['last_name'] ?? null;
            $dob = $n['fields']['dob'] ?? null;
            if ($dob === null || $first === null) {
                continue;
            }
            $same = Names::matchSql('p', trim($first . ' ' . ($last ?? '')));
            if ($same === null) {
                continue;
            }
            $rows = Db::all(
                'SELECT ' . Names::personCols('p') . ', l.public_id AS lead_pub
                   FROM person p JOIN `lead` l ON l.id = p.lead_id
                  WHERE p.dob_hmac = :h AND ' . $same[0] . ' AND p.lead_id <> :l AND p.erased_at IS NULL
                    AND l.erased_at IS NULL AND l.merged_into_id IS NULL AND l.is_practice = 0',
                $same[1] + ['h' => Crypto::blindIndex('dob', $dob), 'l' => (int)$lead['id']]
            );
            foreach ($rows as $r) {
                $r = Names::person($r);
                // The other sign-up's name is bound to that lead's own row, so it is read from there.
                $r['lead_name'] = (string)(Leads::byId((int)$r['lead_id'])['name'] ?? '');
                if ($n['duplicate_ack'] === $r['public_id']) {
                    Audit::record('duplicate_ack', 'lead', (string)$lead['public_id'], null, ['other_person' => $r['public_id']], ['lead_id' => (int)$lead['id']]);
                    continue;
                }
                $matches[] = [
                    'person_id' => $r['public_id'],
                    'lead_id' => $r['lead_pub'],
                    'name' => trim($r['first_name'] . ' ' . $r['last_name']),
                    'dob_display' => (new DateTimeImmutable($dob))->format('d/m/Y'),
                    'lead_name' => $r['lead_name'],
                    'index' => $n['index'],
                ];
            }
        }
        if ($matches !== []) {
            $m = $matches[0];
            throw new HttpError(409, 'duplicate', $m['name'] . ', ' . $m['dob_display'] . ", is already on " . $m['lead_name'] . "'s sign-up.", ['matches' => $matches]);
        }
    }
}
