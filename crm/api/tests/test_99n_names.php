<?php
declare(strict_types=1);

/**
 * Patient names encrypted at rest (security hardening S2, names; CONTRACT M40; docs/NAME_ENCRYPTION.md):
 *   - stored only as bound values (Crypto::BOUND/NAMES: format 0x03, padded, bound to table, column and public_id) plus
 *     one exact name_hmac;
 *     no plain name column is left anywhere after 0018;
 *   - search ("Sarah Mur"), sort A-Z, R18 "same name and postcode" and the name + DOB 409 behave as before;
 *   - erasure removes the blobs and the hash; export, the changes feed, the audit, undo and the Dentally payload
 *     still carry the plain names where they did;
 *   - the update path on a populated database: plain -> 0017 (exit 3 at 0018) -> backfill (verified, rolls back on
 *     a bad round trip) -> 0018, the app working at every step and no name lost;
 *   - a static guard against raw reads that skip decryption, and no name in any log.
 *
 * Runs last (after test_99_hardening), so the log check covers the whole suite.
 */

require_once __DIR__ . '/lib/DomainKit.php';

use KD\Core\Actor;
use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Crypto;
use KD\Core\CryptoError;
use KD\Core\Db;
use KD\Core\Ulid;
use KD\Domain\Details;
use KD\Domain\Erase;
use KD\Domain\Household;
use KD\Domain\Leads;
use KD\Domain\Names;
use KD\Domain\Outbox;
use KD\Domain\Rules;
use KD\Domain\Text;
use KDTest\Harness;
use KDTest\Kit;

/** Every fixture name this file uses (the log check looks for each). */
const N99_NAMES = ['Sarah Murray', 'Sara Murdoch', 'Mark Sarandon', 'Morag Murray', 'Tamsin Murray', 'Morven Murray', 'Isla Zqdupe',
    'Zoe Zqsort', 'Ewan Zqundo', 'Rhona Zqundo', 'Fiona Zqerase', 'Lachlan Zqerase', 'Kenna Zqexport', 'Duncan Zqfeed', 'Duncan Zqfed',
    'Ailsa Zqdob', 'Catriona Zqdob', 'Moira Zqmeld', 'Hamish Zqpush', 'Gail Murray', 'Zqpad', 'Zqpadlongername', 'Siobhan Zqaccent', 'Zqaccent',
    'Hans Zqstrauss', 'Zqstrauß', 'Zqoneil', 'Zqsmith', 'Zqmcdonald', 'Zqovergaard', 'Fenna Zqblind', 'Zqblind', 'Zqconflict', 'Zqrenamed'];

function n99_member(array $lead, ?string $first, ?string $last, ?string $dob = null, string $role = 'member'): array
{
    $pub = Ulid::new();
    $now = Clock::db();
    $id = Db::insert('person', Names::personColumns($first, $last, $pub) + [
        'public_id' => $pub, 'lead_id' => (int)$lead['id'], 'role' => $role, 'sort_order' => 5,
        'created_at' => $now, 'updated_at' => $now, 'updated_by' => 'system',
    ] + ($dob === null ? [] : ['dob_enc' => Crypto::field($dob), 'dob_hmac' => Crypto::blindIndex('dob', $dob), 'birth_year' => (int)substr($dob, 0, 4)]));
    return Household::hydrate(Db::one('SELECT * FROM person WHERE id = :id', ['id' => $id]));
}

function n99_as_owner(callable $fn): mixed
{
    $prev = Actor::current();
    Actor::set(new Actor('user', Kit::ownerId()));
    try {
        return Db::tx($fn);
    } finally {
        Actor::set($prev);
    }
}

function n99_raw(string $table, int $id): array
{
    return Db::one('SELECT * FROM `' . $table . '` WHERE id = :id', ['id' => $id]);
}

/** Lead ids a search finds, kept to $among. @param array<string,int> $among label => id @return list<string> labels */
function n99_found(string $q, array $among): array
{
    $ids = \KD\Controllers\PeopleController::searchIds($q, 500);
    $out = [];
    foreach ($among as $label => $id) {
        if (in_array($id, $ids, true)) {
            $out[] = $label;
        }
    }
    sort($out);
    return $out;
}

// ---------------------------------------------------------------- at rest

test('names at rest: only *_enc (bound 0x03, padded) and name_hmac; no plain name column in any table; a raw dump holds no name', static function (): void {
    if (Harness::$now === null) {
        Kit::at('2026-12-01T10:00:00Z'); // a filtered run
    }
    Kit::ensureStaff();
    $lead = Kit::lead(['name' => 'Sarah Murray']);
    $m = n99_member($lead, 'Tamsin', 'Murray', '2016-04-05');
    Harness::$facts['n99_sarah'] = (int)$lead['id'];
    // No plain name column anywhere: the patient tables, and every other table (staff and settings names are named).
    $nameCols = array_column(Db::all("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND (COLUMN_NAME IN ('name', 'first_name', 'last_name', 'full_name', 'name_norm', 'surname', 'display_name', 'contact_name', 'lead_name')
             OR COLUMN_NAME LIKE '%\\_name' OR COLUMN_NAME LIKE '%name\\_norm')
        AND DATA_TYPE IN ('varchar','char','text','tinytext','mediumtext','longtext')"), 'c');
    sort($nameCols);
    // Not patients: staff (S4), Facebook pages/forms, templates, rules, tokens, ad names (campaign labels), meta field keys.
    $notPatients = ['ad_metric.ad_name', 'api_token.name', 'lead.ad_name', 'meta_asset.name', 'role.label', 'rule.name', 'template.name', 'user.name'];
    eq([], array_values(array_diff($nameCols, $notPatients)), 'text columns that could hold a person\'s name');
    foreach (['lead' => ['name_enc', 'first_name_enc', 'name_hmac'], 'person' => ['first_name_enc', 'last_name_enc', 'name_hmac']] as $t => $cols) {
        foreach ($cols as $c) {
            ok(\KD\Core\Schema::hasColumn($t, $c), "$t.$c exists");
        }
    }
    eq(2, (int)Db::val("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND INDEX_NAME IN ('ix_lead_name_hmac', 'ix_person_name_hmac') AND SEQ_IN_INDEX = 1"));
    $l = n99_raw('lead', (int)$lead['id']);
    $p = n99_raw('person', (int)$m['id']);
    foreach ([$l['name_enc'], $l['first_name_enc'], $p['first_name_enc'], $p['last_name_enc']] as $blob) {
        eq("\x03", $blob[0], 'the bound format 0x03');
    }
    eq('Sarah Murray', Crypto::openField('lead', 'name_enc', $l['public_id'], $l['name_enc']));
    eq('Sarah', Crypto::openField('lead', 'first_name_enc', $l['public_id'], $l['first_name_enc']));
    eq('Murray', Crypto::openField('person', 'last_name_enc', $p['public_id'], $p['last_name_enc']));
    eq(Crypto::nameIndex('Sarah Murray'), $l['name_hmac']);
    eq(Crypto::nameIndex('tamsin   MURRAY'), $p['name_hmac'], 'the hash is of the normalised full name');
    // Nothing readable in the raw rows (plain, lower-cased or normalised).
    $dump = strtolower(json_encode(array_map(static fn($v) => is_string($v) && !mb_check_encoding($v, 'UTF-8') ? base64_encode($v) : $v, $l + $p)) ?: '');
    foreach (['sarah', 'murray', 'tamsin'] as $needle) {
        ok(!str_contains($dump, $needle), "no '$needle' in the stored rows");
        ok(!str_contains(strtolower(implode('', array_filter($l + $p, 'is_string'))), $needle), "no raw '$needle' bytes");
    }
    // The screens still read them.
    $amy = Kit::staff('amy');
    $page = $amy->get('/api/leads/' . $lead['public_id'])->json();
    eq('Sarah Murray', $page['lead']['name'] ?? null);
    eq(['Sarah', 'Tamsin'], array_column($page['persons'], 'first_name'));
});

test('names at rest: a name opens only in its own row and column (copied to another row, or moved to another column, it reads "(unreadable)" with one owner flag)', static function (): void {
    $a = n99_raw('lead', (int)Harness::$facts['n99_sarah']);
    $b = Kit::lead(['name' => 'Moira Zqmeld']);
    Db::update('lead', ['name_enc' => $a['name_enc']], 'id = :id', ['id' => (int)$b['id']]);
    $flags0 = (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'unreadable' AND lead_id = :l", ['l' => (int)$b['id']]);
    $read = Leads::byId((int)$b['id']);
    eq('(unreadable)', $read['name'], 'someone else\'s name never shows on her row');
    ok($read['name'] !== 'Sarah Murray');
    $page = Kit::staff('amy')->get('/api/leads/' . $b['public_id']);
    status(200, $page);
    eq('(unreadable)', $page->json()['lead']['name']);
    eq($flags0 + 1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'unreadable' AND lead_id = :l AND resolved_at IS NULL", ['l' => (int)$b['id']]), 'one owner flag');
    // A first name moved into the last-name column fails the same way.
    $m = Db::one("SELECT * FROM person WHERE lead_id = :l AND role = 'member'", ['l' => (int)Harness::$facts['n99_sarah']]);
    $copy = n99_member(Leads::byId((int)Harness::$facts['n99_sarah']), 'Gail', 'Murray');
    Db::update('person', ['last_name_enc' => $m['first_name_enc']], 'id = :id', ['id' => (int)$copy['id']]);
    eq('(unreadable)', Names::person(n99_raw('person', (int)$copy['id']))['last_name']);
    Db::update('person', Names::personColumns('Gail', 'Murray', (string)$copy['public_id']), 'id = :id', ['id' => (int)$copy['id']]);
    eq('Murray', Names::person(n99_raw('person', (int)$copy['id']))['last_name'], 'mended');
    Db::update('lead', Names::leadColumns('Moira Zqmeld', (string)$b['public_id']), 'id = :id', ['id' => (int)$b['id']]);
});

test('names at rest: one scheme (the bound 0x03 of red-team R3): a name never opens on the notes path, with keys.enc itself, in another column or as an unbound 0x01 value', static function (): void {
    $l = n99_raw('lead', (int)Harness::$facts['n99_sarah']);
    foreach (['lead' => ['name_enc', 'first_name_enc'], 'person' => ['first_name_enc', 'last_name_enc']] as $t => $cols) {
        foreach ($cols as $c) {
            ok(Crypto::isBound($t, $c) && Crypto::isName($t, $c), "$t.$c is a bound name column");
        }
    }
    eq(Crypto::NAMES, ['lead' => ['name_enc', 'first_name_enc'], 'person' => ['first_name_enc', 'last_name_enc']]);
    ok(!method_exists(Crypto::class, 'encryptName') && !method_exists(Crypto::class, 'decryptName'), 'no second name format');
    $refused = false;
    try {
        Crypto::decrypt($l['name_enc']);
    } catch (CryptoError) {
        $refused = true;
    }
    ok($refused, 'Crypto::decrypt refuses a name');
    $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
    $ad = "kd-field-v3\0lead\0name_enc\0" . $l['public_id'];
    eq(false, sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($l['name_enc'], 1 + $n), $ad, substr($l['name_enc'], 1, $n), Config::key('enc')), 'not with keys.enc directly');
    ok(is_string(sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($l['name_enc'], 1 + $n), $ad, substr($l['name_enc'], 1, $n), Crypto::encSubkey('enc:field-v3'))), 'the bound-field key and associated data');
    // A name sealed for the phone column of the same row (same key, other column) does not open as the name.
    $asPhone = Crypto::sealField('lead', 'phone_enc', $l['public_id'], 'Sarah Murray');
    $refused = false;
    try {
        Crypto::openField('lead', 'name_enc', $l['public_id'], $asPhone);
    } catch (CryptoError) {
        $refused = true;
    }
    ok($refused, 'a value from another bound column never opens as a name');
    // An unbound 0x01 value is refused in a name column, whatever the re-seal state.
    $refused = false;
    try {
        Crypto::openField('lead', 'name_enc', $l['public_id'], Crypto::encrypt('Sarah Murray'));
    } catch (CryptoError) {
        $refused = true;
    }
    ok($refused, 'a 0x01 note never opens as a name');
    eq(null, Crypto::nameIndex('  '), 'no name, no hash');
    eq(Crypto::nameIndex('Morág  BAIRD'), Crypto::nameIndex('morag baird'), 'case, accents and spacing aside');
    ok(Crypto::nameIndex('Morag Baird') !== Crypto::blindIndex('email', 'morag baird'), 'its own blind-index purpose');
});

// ---------------------------------------------------------------- search, sort, duplicates

test('search by name: "Sarah Mur", "Mur", "SAR", "murray" and accents find the same people as before; erased, merged and Practice never', static function (): void {
    $sarah = (int)Harness::$facts['n99_sarah'];
    $sara = (int)Kit::lead(['name' => 'Sara Murdoch'])['id'];
    $mark = (int)Kit::lead(['name' => 'Mark Sarandon'])['id'];
    $withMember = Kit::lead(['name' => 'Hamish Zqpush']);
    n99_member($withMember, 'Morag', 'Murray');
    $erasedM = n99_member($withMember, 'Morven', 'Murray');
    n99_as_owner(static fn() => Erase::member($erasedM, 'asked'));
    $erased = Kit::lead(['name' => 'Sarah Murray']);
    n99_as_owner(static fn() => Erase::lead(Leads::byId((int)$erased['id']), 'test'));
    $merged = Kit::lead(['name' => 'Sarah Murray']);
    Kit::set($merged, ['merged_into_id' => $sarah]);
    $among = ['sarah' => $sarah, 'sara' => $sara, 'mark' => $mark, 'member' => (int)$withMember['id'], 'erased' => (int)$erased['id'], 'merged' => (int)$merged['id']];
    eq(['sarah'], n99_found('sarah mur', $among));
    eq(['member', 'sara', 'sarah'], n99_found('Mur', $among));
    eq(['mark', 'sara', 'sarah'], n99_found('SAR', $among));
    eq(['member', 'sarah'], n99_found('murray', $among), 'the lead\'s own name, or a living member\'s');
    eq(['sarah'], n99_found('Sárah', $among), 'accents aside');
    eq(['sarah'], n99_found('  sarah   MURRAY ', $among));
    eq([], n99_found('s', $among), 'one letter finds nothing');
    eq([], n99_found('arah', $among), 'only the start of a word');
    eq([], n99_found('morven', $among), 'an erased member is never found');
    eq(['member'], n99_found('morag mur', $among));
    $pp = (int)Db::val('SELECT id FROM `lead` WHERE is_practice = 1');
    ok(!in_array($pp, \KD\Controllers\PeopleController::searchIds('practice patient', 500), true), 'never the Practice Patient');
    // The same old semantics as the LIKE on name_norm: a word start of the normalised full name, for every fixture.
    foreach (['sa', 'mu', 'murd', 'sarah m', 'sarandon', 'hamish zq'] as $q) {
        $qn = Text::nameNorm($q);
        $want = [];
        foreach (['sarah' => ['Sarah Murray'], 'sara' => ['Sara Murdoch'], 'mark' => ['Mark Sarandon'], 'member' => ['Hamish Zqpush', 'Morag Murray']] as $k => $names) {
            foreach ($names as $nm) {
                $nn = Text::nameNorm($nm);
                if (str_starts_with($nn, $qn) || str_contains($nn, ' ' . $qn)) {
                    $want[] = $k;
                    break;
                }
            }
        }
        sort($want);
        eq($want, n99_found($q, $among), "old semantics for '$q'");
    }
    // Both routes.
    $amy = Kit::staff('amy');
    $r = $amy->post('/api/search', ['q' => 'Sarah Mur']);
    status(200, $r);
    $ids = array_column($r->json()['rows'], 'id');
    ok(in_array(Leads::byId($sarah)['public_id'], $ids, true) && !in_array($erased['public_id'], $ids, true), (string)$r);
    eq('Sarah Murray', $r->json()['rows'][array_search(Leads::byId($sarah)['public_id'], $ids, true)]['name']);
    $r = $amy->post('/api/people', ['q' => 'murray', 'per_page' => 100]);
    status(200, $r);
    ok(in_array($withMember['public_id'], array_column($r->json()['rows'], 'id'), true), 'POST /api/people {q} finds her by a member\'s name');
});

test('sort A-Z: the People list orders by surname, then first name, worked out after decryption (accents, hyphens, apostrophes; Find::nameKey)', static function (): void {
    $names = ['Zoe Zqsort', 'Ánna Zqsort', 'anna Zqsort-Bell', "O'Brien Zqsort", 'Bea-Lyn Zqsort', 'Bob Zqsort', 'Ëmma Zqsort'];
    foreach ($names as $n) {
        Kit::lead(['name' => $n]);
    }
    $r = Kit::staff('amy')->post('/api/people', ['q' => 'zqsort', 'sort' => 'name', 'per_page' => 100]);
    status(200, $r);
    $got = array_values(array_filter(array_column($r->json()['rows'], 'name'), static fn($n) => in_array($n, $names, true)));
    // sort=name is the older address of sort=az (the redesign): surname first, so Zqsort-Bell comes after every Zqsort.
    eq(['Ánna Zqsort', 'Bea-Lyn Zqsort', 'Bob Zqsort', 'Ëmma Zqsort', "O'Brien Zqsort", 'Zoe Zqsort', 'anna Zqsort-Bell'], $got, 'A-Z by surname, accents aside');
});

test('duplicates: R18 "same name and postcode" matches on name_hmac (case and spacing aside); another postcode or an erased record never matches', static function (): void {
    $a = Kit::lead(['name' => 'Isla Zqdupe', 'postcode' => 'KY2 5QQ', 'postcode_key' => 'KY25QQ']);
    $b = Kit::lead(['name' => '  isla   ZQDUPE ', 'postcode' => 'KY2 5QQ', 'postcode_key' => 'KY25QQ', 'phone' => null]);
    $c = Kit::lead(['name' => 'Isla Zqdupe', 'postcode' => 'KY1 9ZZ', 'postcode_key' => 'KY19ZZ', 'phone' => null]);
    $m = array_column(Rules::duplicateMatches(Leads::byId((int)$b['id'])), 'why', 'lead_id');
    eq('same name and postcode', $m[(int)$a['id']] ?? null);
    ok(!isset($m[(int)$c['id']]), 'another postcode');
    eq('Isla Zqdupe', array_column(Rules::duplicateMatches(Leads::byId((int)$b['id'])), 'name', 'lead_id')[(int)$a['id']], 'the match shows her name');
    n99_as_owner(static fn() => Erase::lead(Leads::byId((int)$a['id']), 'duplicate'));
    $m = array_column(Rules::duplicateMatches(Leads::byId((int)$b['id'])), 'why', 'lead_id');
    ok(!isset($m[(int)$a['id']]), 'the erased record has no hash left to match');
});

test('duplicates: the name + date of birth check (409) still fires on another sign-up, and duplicate_ack lets it through', static function (): void {
    $one = Kit::lead(['name' => 'Ailsa Zqdob']);
    n99_member($one, 'Catriona', 'Zqdob', '2012-02-03');
    $two = Kit::lead(['name' => 'Moira Zqmeld', 'phone' => null]);
    $user = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => Kit::amyId()]);
    $try = static fn(array $p) => n99_as_owner(static fn() => Details::save(Leads::byId((int)$two['id']), [$p], ['source' => 'staff_form', 'user' => $user, 'confirmed_read_back' => false]));
    $err = null;
    try {
        $try(['role' => 'member', 'first_name' => 'catriona', 'last_name' => 'ZQDOB', 'dob' => '2012-02-03']);
    } catch (\KD\Core\Http\HttpError $e) {
        $err = $e;
    }
    ok($err !== null && $err->status === 409, '409 duplicate');
    $match = $err->extra['matches'][0] ?? [];
    eq(['Catriona Zqdob', 'Ailsa Zqdob'], [$match['name'] ?? null, $match['lead_name'] ?? null], 'names in the 409, decrypted');
    $try(['role' => 'member', 'first_name' => 'Catriona', 'last_name' => 'Zqdob', 'dob' => '2012-02-03', 'duplicate_ack' => $match['person_id']]);
    eq(['Moira', 'Catriona'], array_column(Household::personsOf((int)$two['id']), 'first_name'), 'added once acknowledged');
});

// ---------------------------------------------------------------- erasure, export, feed, audit, undo, Dentally

test('erasure removes the encrypted names and every name_hmac (lead and family); screens say "(erased)"; never found or matched again', static function (): void {
    $lead = Kit::lead(['name' => 'Fiona Zqerase', 'postcode' => 'KY3 3EE', 'postcode_key' => 'KY33EE']);
    $kid = n99_member($lead, 'Lachlan', 'Zqerase', '2014-01-01');
    $keep = Kit::lead(['name' => 'Moira Zqmeld']);
    $keepKid = n99_member($keep, 'Rhona', 'Zqundo');
    n99_as_owner(static fn() => Erase::member($keepKid, 'asked'));
    $kr = n99_raw('person', (int)$keepKid['id']);
    eq([null, null, null], [$kr['first_name_enc'], $kr['last_name_enc'], $kr['name_hmac']], 'Erase::member clears that member');
    ok(n99_raw('lead', (int)$keep['id'])['name_enc'] !== null, 'and only that member');
    n99_as_owner(static fn() => Erase::lead(Leads::byId((int)$lead['id']), 'asked'));
    $l = n99_raw('lead', (int)$lead['id']);
    eq([null, null, null], [$l['name_enc'], $l['first_name_enc'], $l['name_hmac']]);
    foreach (Db::all('SELECT * FROM person WHERE lead_id = :l', ['l' => (int)$lead['id']]) as $p) {
        eq([null, null, null], [$p['first_name_enc'], $p['last_name_enc'], $p['name_hmac']], 'every person on it');
    }
    eq(0, (int)Db::val('SELECT COUNT(*) FROM `lead` WHERE name_hmac = :h', ['h' => Crypto::nameIndex('Fiona Zqerase')]));
    eq(0, (int)Db::val('SELECT COUNT(*) FROM person WHERE name_hmac IN (:a, :b)', ['a' => Crypto::nameIndex('Fiona Zqerase'), 'b' => Crypto::nameIndex('Lachlan Zqerase')]));
    eq(['(erased)', '(erased)', ''], [Leads::byId((int)$lead['id'])['name'], Leads::byId((int)$lead['id'])['first_name'], Leads::byId((int)$lead['id'])['name_norm']]);
    eq([], n99_found('fiona', ['e' => (int)$lead['id']]));
    eq([], n99_found('lachlan', ['e' => (int)$lead['id']]));
    $again = Kit::lead(['name' => 'Fiona Zqerase', 'postcode' => 'KY3 3EE', 'postcode_key' => 'KY33EE', 'phone' => null]);
    ok(!in_array((int)$lead['id'], array_column(Rules::duplicateMatches(Leads::byId((int)$again['id'])), 'lead_id'), true), 'R18 never matches the tombstone');
});

test('erasure: an erased imported person stays erased (a re-import is skipped, a refresh says erased); the import tool\'s duplicate matching still works', static function (): void {
    Kit::advance('+1 minute');
    $sc = json_decode((string)Db::val("SELECT scopes FROM api_token WHERE name = 'Claude'"), true);
    $prevScopes = $sc;
    $sc['import:write'] = Harness::$now->modify('+2 hours')->format('Y-m-d\TH:i:s\Z');
    Db::exec("UPDATE api_token SET scopes = :s WHERE name = 'Claude'", ['s' => json_encode($sc)]);
    $il = ['ref' => 'n99-imp-1', 'name' => 'Kenna Zqexport', 'phone' => '07700 900771', 'source' => 'facebook', 'stage' => 'tocall',
        'signed_up_at' => '2026-11-01T10:00:00Z', 'consent' => ['source' => 'meta_form', 'at' => '2026-11-01T10:00:00Z'],
        'persons' => [['role' => 'main', 'first_name' => 'Kenna', 'last_name' => 'Zqexport', 'dob' => '1981-01-01'],
            ['role' => 'member', 'first_name' => 'Duncan', 'last_name' => 'Zqexport', 'dob' => '2011-01-01']]];
    $r = Kit::claude('POST', '/api/v1/import', ['leads' => [$il]]);
    status(200, $r);
    eq('created', $r->json()['results'][0]['result'] ?? null, $r->body);
    $lead = Leads::find((string)$r->json()['results'][0]['id']);
    eq(['Kenna', 'Duncan'], array_column(Household::personsOf((int)$lead['id']), 'first_name'), 'import writes encrypted names that read back');
    $raw = Db::all('SELECT * FROM person WHERE lead_id = :l', ['l' => (int)$lead['id']]);
    ok(count(array_filter($raw, static fn($p) => $p['first_name_enc'] !== null && $p['name_hmac'] !== null)) === 2, 'both encrypted, both hashed');
    // A refresh with the same people (spacing and case differ) matches them by name + DOB: nobody is added.
    $il2 = $il;
    $il2['persons'][1]['first_name'] = ' DUNCAN ';
    $r = Kit::claude('POST', '/api/v1/import', ['leads' => [$il2], 'refresh' => true]);
    status(200, $r);
    eq(2, count(Household::personsOf((int)$lead['id'])), 'same-name person matched, not duplicated: ' . $r->body);
    // Erase her; a re-import is skipped and a refresh says erased.
    n99_as_owner(static fn() => Erase::lead(Leads::byId((int)$lead['id']), 'asked'));
    $r = Kit::claude('POST', '/api/v1/import', ['leads' => [$il]]);
    eq('skipped', $r->json()['results'][0]['result'] ?? null, $r->body);
    $r = Kit::claude('POST', '/api/v1/import', ['leads' => [$il], 'refresh' => true]);
    $res = $r->json()['results'][0] ?? [];
    ok(($res['result'] ?? null) === 'skipped' && in_array('erased', $res['warnings'] ?? [], true), 'a refresh says erased: ' . $r->body);
    eq(0, (int)Db::val('SELECT COUNT(*) FROM person WHERE name_hmac = :h', ['h' => Crypto::nameIndex('Kenna Zqexport')]), 'never recreated');
    Db::exec("UPDATE api_token SET scopes = :s WHERE name = 'Claude'", ['s' => json_encode($prevScopes)]);
});

test('export: the single-person export shows the decrypted names, and "(unreadable)" for a tampered one', static function (): void {
    $lead = Kit::lead(['name' => 'Kenna Zqexport']);
    $kid = n99_member($lead, 'Duncan', 'Zqexport');
    $x = Erase::export(Leads::byId((int)$lead['id']));
    eq('Kenna Zqexport', $x['contact']['name']);
    eq([['Kenna', 'Zqexport'], ['Duncan', 'Zqexport']], array_map(static fn($p) => [$p['first_name'], $p['last_name']], $x['people']));
    Db::update('person', ['first_name_enc' => Crypto::sealField('person', 'first_name_enc', '01SOMEONEELSE0000000000000', 'Duncan')], 'id = :id', ['id' => (int)$kid['id']]);
    $x = Erase::export(Leads::byId((int)$lead['id']));
    eq('(unreadable)', $x['people'][1]['first_name']);
    eq('Zqexport', $x['people'][1]['last_name'], 'the rest still reads');
});

test('the changes feed says only "name changed"; the audit keeps the old and new name encrypted, never in before/after_json', static function (): void {
    $lead = Kit::lead(['name' => 'Duncan Zqfed']);
    $seq = (int)Db::val('SELECT COALESCE(MAX(seq), 0) FROM change_log');
    $aseq = (int)Db::val('SELECT COALESCE(MAX(seq), 0) FROM audit');
    $fresh = Db::tx(static fn() => Leads::update(Leads::byId((int)$lead['id']), ['name' => 'Duncan Zqfeed'], 'lead_update'));
    eq(['Duncan Zqfeed', 'Duncan', 'duncan zqfeed'], [$fresh['name'], $fresh['first_name'], $fresh['name_norm']]);
    $row = n99_raw('lead', (int)$lead['id']);
    eq('Duncan Zqfeed', Crypto::openField('lead', 'name_enc', $row['public_id'], $row['name_enc']));
    eq(Crypto::nameIndex('Duncan Zqfeed'), $row['name_hmac']);
    $feed = Db::all('SELECT fields_json FROM change_log WHERE seq > :s AND entity_id = :e', ['s' => $seq, 'e' => $lead['public_id']]);
    eq(1, count($feed));
    $f = json_decode((string)$feed[0]['fields_json'], true);
    eq(['name'], $f['changed'] ?? null, (string)$feed[0]['fields_json']);
    ok(!str_contains((string)$feed[0]['fields_json'], 'Zqfe'), 'no value in the feed');
    $a = Db::one("SELECT * FROM audit WHERE seq > :s AND action = 'lead_update' AND entity_id = :e", ['s' => $aseq, 'e' => $lead['public_id']]);
    ok(!str_contains((string)$a['before_json'] . (string)$a['after_json'], 'Zqfe'), 'only hashes in the audit row');
    $v = Db::one("SELECT * FROM audit_value WHERE seq = :s AND field = 'name'", ['s' => (int)$a['seq']]);
    eq(['Duncan Zqfed', 'Duncan Zqfeed'], [json_decode(Crypto::decrypt($v['before_enc']), true), json_decode(Crypto::decrypt($v['after_enc']), true)]);
    $claude = Kit::claude('GET', '/api/v1/changes?since=' . $seq);
    status(200, $claude);
    ok(!str_contains($claude->body, 'Zqfe'), 'Claude\'s changes API carries no name');
    // Nothing changes when the same name comes again.
    $v0 = (int)n99_raw('lead', (int)$lead['id'])['version'];
    Db::tx(static fn() => Leads::update(Leads::byId((int)$lead['id']), ['name' => 'Duncan Zqfeed'], 'lead_update'));
    eq($v0, (int)n99_raw('lead', (int)$lead['id'])['version'], 'same name, no write');
});

test('undo: a renamed family member comes back with the old name and the old name_hmac (the same row, so the blob still opens)', static function (): void {
    Kit::advance('+1 minute');
    $amy = Kit::staff('amy');
    $lead = Kit::lead(['name' => 'Ewan Zqundo', 'form_people' => 2, 'form_who_for' => 'family']);
    $kid = n99_member($lead, 'Rhona', 'Zqundo', '2015-05-05');
    $before = n99_raw('person', (int)$kid['id']);
    $page = $amy->get('/api/leads/' . $lead['public_id'])->json();
    $r = $amy->post('/api/leads/' . $lead['public_id'] . '/details', ['version' => $page['lead']['version'], 'source' => 'staff_form', 'persons' => [
        ['id' => $kid['public_id'], 'first_name' => 'Rhonda'],
    ]]);
    status(200, $r);
    eq('Rhonda', Names::person(n99_raw('person', (int)$kid['id']))['first_name']);
    eq(Crypto::nameIndex('Rhonda Zqundo'), n99_raw('person', (int)$kid['id'])['name_hmac']);
    $feed0 = (int)Db::val('SELECT COALESCE(MAX(seq), 0) FROM change_log');
    status(200, $amy->post('/api/activity/' . $r->json()['activity_id'] . '/undo'));
    $after = n99_raw('person', (int)$kid['id']);
    eq('Rhona', Names::person($after)['first_name']);
    eq([$before['first_name_enc'], $before['name_hmac']], [$after['first_name_enc'], $after['name_hmac']], 'the old blob and hash');
    foreach (Db::all("SELECT fields_json FROM change_log WHERE seq > :s AND entity = 'person'", ['s' => $feed0]) as $f) {
        $ch = json_decode((string)$f['fields_json'], true)['changed'] ?? [];
        ok(!array_filter($ch, static fn($k) => str_ends_with((string)$k, '_enc') || str_ends_with((string)$k, '_hmac')), 'field names, not stored columns: ' . $f['fields_json']);
    }
});

test('Dentally: the push payload Claude gets carries the plain first and last name; a Dentally error flag shows only initials', static function (): void {
    $lead = Kit::lead(['name' => 'Hamish Zqpush']);
    $id = Kit::dentallyJob($lead);
    $item = Db::one('SELECT * FROM outbox WHERE id = :id', ['id' => $id]);
    $main = Db::one("SELECT * FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$lead['id']]);
    $item['person_id'] = (int)$main['id'];
    $p = Outbox::payload($item, Leads::byId((int)$lead['id']));
    eq(['Hamish', 'Zqpush'], [$p['person']['first_name'] ?? null, $p['person']['last_name'] ?? null], json_encode($p));
    ok(!str_contains((string)Db::val('SELECT payload_json FROM outbox WHERE id = :id', ['id' => $id]), 'Zqpush'), 'never stored in the outbox row');
    $r = Kit::claude('POST', '/api/v1/persons/' . $main['public_id'] . '/dentally', ['status' => 'error', 'error' => 'Dentally said the address is too long']);
    status(200, $r);
    $f = Db::one("SELECT * FROM flag WHERE kind = 'dentally_error' AND person_id = :p", ['p' => (int)$main['id']]);
    $text = (string)Crypto::decrypt($f['text_enc']);
    ok(str_contains($text, 'H.Z.') && !str_contains($text, 'Zqpush') && !str_contains($text, 'Hamish'), $text);
});

// ---------------------------------------------------------------- review fixes (6 Dec)

test('names at rest: padded, so the stored length does not give away a name\'s length (only the name columns are padded)', static function (): void {
    $short = Kit::lead(['name' => 'Jo Zqpad']);
    $long = Kit::lead(['name' => 'Annabella-Rose Zqpadlongername']);
    $a = n99_raw('lead', (int)$short['id']);
    $b = n99_raw('lead', (int)$long['id']);
    eq(strlen($a['name_enc']), strlen($b['name_enc']), 'the full names have the same stored length');
    eq(strlen($a['first_name_enc']), strlen($b['first_name_enc']), 'the first names too');
    eq(1 + 24 + 64 + 16, strlen($a['name_enc']), 'one 64-byte block');
    $pa = Db::one("SELECT * FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$short['id']]);
    $pb = Db::one("SELECT * FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$long['id']]);
    eq(strlen($pa['last_name_enc']), strlen($pb['last_name_enc']), 'the surnames too');
    eq('Annabella-Rose Zqpadlongername', Leads::byId((int)$long['id'])['name']);
    // A name of exactly 64 bytes takes the next block (sodium_pad always adds at least one byte) and still opens.
    $n64 = str_repeat('a', 63) . 'Z';
    eq($n64, Crypto::openField('lead', 'name_enc', 'X', Crypto::sealField('lead', 'name_enc', 'X', $n64)));
    eq(1 + 24 + 128 + 16, strlen(Crypto::sealField('lead', 'name_enc', 'X', $n64)), 'the next block');
    eq('', Crypto::openField('lead', 'name_enc', 'X', Crypto::sealField('lead', 'name_enc', 'X', '')));
    eq(1 + 24 + 3 + 16, strlen(Crypto::sealField('lead', 'phone_enc', 'X', 'abc')), 'a phone is not padded');
});

test('the name match key (name_hmac) is the same with and without intl: a fixed table, never Normalizer (the cron CLI and the web always agree)', static function (): void {
    $names = ['Siobhán Zqaccent', 'SIOBHÁN  zqaccent', "Siobha\u{0301}n Zqaccent", 'Hans Zqstrauß', 'Łucja Øvergaard', 'Ærøskøbing Ðoe', 'İlker Çelik', "Ciara O’Neil-Zqoneil"];
    $code = 'require ' . var_export(Harness::$apiDir . '/app/src/Domain/Text.php', true) . '; echo json_encode(array_map([KD\Domain\Text::class, "nameKey"], json_decode($argv[1], true)), JSON_UNESCAPED_UNICODE);';
    $cmd = escapeshellarg(PHP_BINARY) . ' -n -d extension=mbstring -r ' . escapeshellarg($code) . ' ' . escapeshellarg(json_encode($names));
    exec($cmd . ' 2>&1', $out, $rc);
    eq(0, $rc, implode("\n", $out));
    $noIntl = json_decode(implode('', $out), true);
    eq(array_map([Text::class, 'nameKey'], $names), $noIntl, 'nameKey without intl');
    eq(['siobhan zqaccent', 'siobhan zqaccent', 'siobhan zqaccent', 'hans zqstrauss', 'lucja overgaard', 'aeroskobing doe', 'ilker celik', 'ciara oneil zqoneil'], $noIntl);
    $src = (string)file_get_contents(Harness::$apiDir . '/app/src/Domain/Text.php');
    $body = substr($src, strpos($src, 'function nameKey'), 900);
    ok(!str_contains(substr($body, 0, strpos($body, "\n    }\n")), 'Normalizer'), 'no Normalizer in nameKey');
    eq(Crypto::nameIndex('Siobhán Zqaccent'), Crypto::nameIndex("Siobha\u{0301}n ZQACCENT"));
});

test('duplicates: R18 and the 409 treat ß/ss, curly and straight apostrophes, and hyphen/space as the same name', static function (): void {
    $pairs = [['Hans Zqstrauß', 'Hans Zqstrauss'], ["Siobhan O’Zqoneil", "Siobhan O'Zqoneil"], ['Ruth Zqsmith-Jones', 'Ruth Zqsmith Jones']];
    foreach ($pairs as $i => [$x, $y]) {
        $pc = 'KY3 ' . ($i + 1) . 'ZQ';
        $a = Kit::lead(['name' => $x, 'postcode' => $pc, 'postcode_key' => str_replace(' ', '', $pc)]);
        $b = Kit::lead(['name' => $y, 'postcode' => $pc, 'postcode_key' => str_replace(' ', '', $pc), 'phone' => null]);
        eq('same name and postcode', array_column(Rules::duplicateMatches(Leads::byId((int)$b['id'])), 'why', 'lead_id')[(int)$a['id']] ?? null, "$i: R18");
    }
    // The 409 (name + date of birth) on another sign-up.
    $one = Kit::lead(['name' => 'Gail Murray']);
    n99_member($one, 'Hans', 'Zqstrauß', '2001-01-01');
    $two = Kit::lead(['name' => 'Moira Zqmeld', 'phone' => null]);
    $user = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => Kit::amyId()]);
    $err = null;
    try {
        n99_as_owner(static fn() => Details::save(Leads::byId((int)$two['id']), [['role' => 'member', 'first_name' => 'Hans', 'last_name' => 'Zqstrauss', 'dob' => '2001-01-01']], ['source' => 'staff_form', 'user' => $user, 'confirmed_read_back' => false]));
    } catch (\KD\Core\Http\HttpError $e) {
        $err = $e;
    }
    ok($err !== null && $err->status === 409, 'ß and ss: 409 duplicate');
});

test('search by name: apostrophe, hyphen, Mc/Mac, ł/ø/ß variants and words in between all find the person (checked in PHP, no index)', static function (): void {
    $ids = [
        'siobhan' => (int)Kit::lead(['name' => 'Siobhan O’Zqoneil'])['id'],
        'ciara' => (int)Kit::lead(['name' => "Ciara O'Zqoneil"])['id'],
        'ruth' => (int)Kit::lead(['name' => 'Ruth Zqsmith-Jones'])['id'],
        'angus' => (int)Kit::lead(['name' => 'Angus Zqmcdonald'])['id'],
        'lucja' => (int)Kit::lead(['name' => 'Łucja Zqovergaard'])['id'],
        'mary' => (int)Kit::lead(['name' => 'Mary Anne Zqgrey'])['id'],
    ];
    eq(['ciara', 'siobhan'], n99_found("O'Zqoneil", $ids));
    eq(['ciara', 'siobhan'], n99_found('O’Zqoneil', $ids));
    eq(['ciara', 'siobhan'], n99_found('ozqoneil', $ids));
    eq(['ciara', 'siobhan'], n99_found('O Zqoneil', $ids));
    eq(['siobhan'], n99_found("siobhan o'zqon", $ids));
    eq(['ruth'], n99_found('Jones', $ids), 'after a hyphen');
    eq(['ruth'], n99_found('zqsmith jones', $ids));
    eq(['ruth'], n99_found('Zqsmith-Jo', $ids));
    eq(['angus'], n99_found('Zqmcdonald', $ids));
    eq(['angus'], n99_found('Zqmc Donald', $ids), 'Mc with a space');
    eq(['lucja'], n99_found('lucja', $ids), 'ł folded');
    eq(['lucja'], n99_found('ŁUCJA zqøver', $ids));
    eq(['mary'], n99_found('mary zqgrey', $ids), 'a middle name in between');
    eq(['mary'], n99_found('Zqgrey', $ids));
    eq([], n99_found('grey mary', $ids), 'the words in order');
    eq([], n99_found('z', $ids), 'fewer than 2 letters');
    ok(Names::nameMatches(Text::nameKey('Angus McDonald'), Text::nameKey('donald')), 'Donald finds McDonald');
    ok(Names::nameMatches(Text::nameKey('Iain MacKenzie'), Text::nameKey('kenzie')), 'kenzie finds MacKenzie');
    ok(!Names::nameMatches(Text::nameKey('Sarah Murray'), Text::nameKey('urray')), 'never mid-word');
});

test('a family member\'s name that won\'t decrypt is never saved as "(unreadable)" on a partial edit, and never sent to Dentally', static function (): void {
    $lead = Kit::lead(['name' => 'Fenna Zqblind']);
    $other = Kit::lead(['name' => 'Moira Zqmeld', 'phone' => null]);
    $main = Db::one("SELECT * FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$lead['id']]);
    $foreign = Db::one("SELECT last_name_enc FROM person WHERE lead_id = :l AND role = 'main'", ['l' => (int)$other['id']])['last_name_enc'];
    Db::update('person', ['last_name_enc' => $foreign], 'id = :id', ['id' => (int)$main['id']]); // bound to another row: unreadable here
    eq('(unreadable)', Names::person(n99_raw('person', (int)$main['id']))['last_name']);
    $before = n99_raw('person', (int)$main['id']);
    $jobs0 = (int)Db::val("SELECT COUNT(*) FROM outbox WHERE person_id = :p AND action = 'push_dentally'", ['p' => (int)$main['id']]);
    $user = Db::one('SELECT * FROM `user` WHERE id = :id', ['id' => Kit::amyId()]);
    $save = static fn(array $p) => n99_as_owner(static fn() => Details::save(Leads::byId((int)$lead['id']), [$p], ['source' => 'staff_form', 'user' => $user, 'confirmed_read_back' => false]));
    $err = null;
    try {
        $save(['id' => $main['public_id'], 'first_name' => 'Fenella']);
    } catch (\KD\Core\Http\HttpError $e) {
        $err = $e;
    }
    ok($err !== null && $err->status === 409 && $err->errorCode === 'name_unreadable', 'refused with a clear message: ' . ($err?->getMessage() ?? 'none'));
    $after = n99_raw('person', (int)$main['id']);
    eq([$before['first_name_enc'], $before['last_name_enc'], $before['name_hmac'], $before['dentally_status']], [$after['first_name_enc'], $after['last_name_enc'], $after['name_hmac'], $after['dentally_status']], 'nothing written');
    eq($jobs0, (int)Db::val("SELECT COUNT(*) FROM outbox WHERE person_id = :p AND action = 'push_dentally'", ['p' => (int)$main['id']]), 'no Dentally push queued');
    // A queued push for someone whose name reads "(unreadable)" waits; it is never handed to Claude.
    $id = Kit::dentallyJob($lead);
    Db::update('outbox', ['person_id' => (int)$main['id']], 'id = :id', ['id' => $id]);
    $item = Db::one('SELECT * FROM outbox WHERE id = :id', ['id' => $id]);
    $v = Outbox::recheck($item, Leads::byId((int)$lead['id']), Clock::now(), false, true);
    ok($v['cancel'] === null && $v['defer'] !== null, 'deferred, not handed out');
    // Both parts given: the unreadable value is replaced.
    $save(['id' => $main['public_id'], 'first_name' => 'Fenna', 'last_name' => 'Zqblind']);
    $p = Names::person(n99_raw('person', (int)$main['id']));
    eq(['Fenna', 'Zqblind'], [$p['first_name'], $p['last_name']]);
    eq(Crypto::nameIndex('Fenna Zqblind'), n99_raw('person', (int)$main['id'])['name_hmac']);
    ok(Outbox::recheck($item, Leads::byId((int)$lead['id']), Clock::now(), false, true)['defer'] === null, 'readable again: goes out');
    // The same guard on a sign-up's own name: a first-name-only change never encrypts the placeholder.
    $foreignName = n99_raw('lead', (int)$other['id'])['name_enc'];
    Db::update('lead', ['name_enc' => $foreignName], 'id = :id', ['id' => (int)$lead['id']]);
    $err = null;
    try {
        n99_as_owner(static fn() => Leads::update(Leads::byId((int)$lead['id']), ['first_name' => 'Fen'], 'lead_update'));
    } catch (\KD\Core\Http\HttpError $e) {
        $err = $e;
    }
    ok($err !== null && $err->errorCode === 'name_unreadable', 'lead: refused');
    eq($foreignName, n99_raw('lead', (int)$lead['id'])['name_enc'], 'lead: blob kept');
    n99_as_owner(static fn() => Leads::update(Leads::byId((int)$lead['id']), ['name' => 'Fenna Zqblind'], 'lead_update'));
    eq('Fenna Zqblind', Leads::byId((int)$lead['id'])['name']);
});

// ---------------------------------------------------------------- static guard

test('static guard: every raw read of a lead or person row decrypts its names (Names::*, Household::hydrate), and no SQL reads or matches a plain name column', static function (): void {
    $root = Harness::$apiDir . '/app/src';
    // Raw reads that never need a name, each with why.
    $allowed = [
        'Domain/Undo.php' => 'the undo snapshot copies the stored columns (blobs restored to the same row)',
        'Controllers/PeopleController.php:SELECT * FROM person WHERE public_id = :p AND erased_at IS NULL\'' => 'view_sensitive: DOB/address only',
        'Meta/Erasure.php' => 'erased rows: ids only',
        'Domain/PracticePatient.php:SELECT * FROM `lead` WHERE id = :id AND is_practice = 1' => 'reset: public_id only',
    ];
    $bad = [];
    $rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($rii as $f) {
        if (!str_ends_with($f->getFilename(), '.php')) {
            continue;
        }
        $rel = substr($f->getPathname(), strlen($root) + 1);
        if (in_array($rel, ['Domain/Names.php', 'Cron/Backfill.php'], true)) {
            continue;
        }
        $lines = file($f->getPathname()) ?: [];
        foreach ($lines as $i => $line) {
            $code = ltrim($line);
            if (str_starts_with($code, '*') || str_starts_with($code, '//') || str_starts_with($code, '/*')) {
                continue;
            }
            if (preg_match('/SELECT\s+(\*|[lp]\.\*)\s+FROM\s+`?(lead|person)\b/', $line)) {
                $win = implode('', array_slice($lines, max(0, $i - 2), 7));
                $ok = str_contains($win, 'Names::') || str_contains($win, 'Household::hydrate') || str_contains($win, 'self::hydrate(');
                foreach ($allowed as $k => $_why) {
                    [$file, $needle] = array_pad(explode(':', $k, 2), 2, null);
                    if ($file === $rel && ($needle === null || str_contains($line, $needle))) {
                        $ok = true;
                    }
                }
                if (!$ok) {
                    $bad[] = "$rel:" . ($i + 1) . ' raw read without Names hydration';
                }
            }
            if (preg_match('/name_norm\s*(=|LIKE)|\b[lp]\.(name|first_name|last_name|name_norm)\b|SELECT[^\'"]*\b(first_name|last_name)\b[^\'"]*\bFROM\b|SET\s+(first_name|last_name|name_norm|name)\s*=|SELECT\s+name\s+FROM\s+`?(lead|person)\b/i', $line)) {
                $bad[] = "$rel:" . ($i + 1) . ' SQL on a plain name column: ' . trim($line);
            }
        }
    }
    eq([], $bad);
});

// ---------------------------------------------------------------- the update path on a populated database

$nm = new class {
    public string $cfg = '';
    public string $key = '';
    /** @var array<string,array{name?:string, first?:?string, last?:?string, erased?:bool, table:string}> public_id => what was seeded */
    public array $seed = [];

    public function db(): string
    {
        return Harness::dbFor('names');
    }

    public function pdo(): PDO
    {
        $d = Harness::db();
        return new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $d['host'], $d['port'], $this->db()), $d['user'], $d['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    /** @return array{0:int,1:string} */
    public function cli(string $script, string ...$args): array
    {
        $cmd = 'KD_CONFIG_DIR=' . escapeshellarg($this->cfg) . ' KD_STORAGE_DIR=' . escapeshellarg(Harness::$storageDir) . ' '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . implode('', array_map(static fn($a) => ' ' . escapeshellarg($a), $args)) . ' 2>&1';
        exec($cmd, $out, $rc);
        return [$rc, implode("\n", $out)];
    }

    /** The same, under a PHP with no intl (as an hPanel cron's PHP may be): only pdo_mysql and mbstring loaded. */
    public function cliNoIntl(string $script, string ...$args): array
    {
        $cmd = 'KD_CONFIG_DIR=' . escapeshellarg($this->cfg) . ' KD_STORAGE_DIR=' . escapeshellarg(Harness::$storageDir) . ' '
            . escapeshellarg(PHP_BINARY) . ' -n -d extension=pdo -d extension=mysqlnd -d extension=pdo_mysql -d extension=mbstring '
            . escapeshellarg($script) . implode('', array_map(static fn($a) => ' ' . escapeshellarg($a), $args)) . ' 2>&1';
        exec($cmd, $out, $rc);
        return [$rc, implode("\n", $out)];
    }

    public function migrate(): array
    {
        return $this->cli(Harness::$apiDir . '/app/migrate.php');
    }

    public function backfill(string ...$args): array
    {
        return $this->cli(Harness::$apiDir . '/app/cron.php', 'backfill', ...$args);
    }

    /** The app itself (Names, search, R18, Leads) against this database. */
    public function app(array $cmd): mixed
    {
        [$rc, $out] = $this->cli(Harness::$tmp . '/names-app.php', Harness::$apiDir, json_encode($cmd));
        $j = json_decode($out, true);
        if ($rc !== 0 || !is_array($j) || !array_key_exists('ok', $j)) {
            throw new RuntimeException("names-app failed ($rc): $out");
        }
        return $j['ok'];
    }

    public function has(string $t, string $c): bool
    {
        return (int)$this->pdo()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '" . $this->db() . "' AND TABLE_NAME = '$t' AND COLUMN_NAME = '$c'")->fetchColumn() > 0;
    }

    public function open(?string $blob, string $table, string $col, string $pub): ?string
    {
        if ($blob === null) {
            return null;
        }
        $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        // The bound format (Crypto::sealField): 0x03, key HMAC(keys.enc, "kd-v1:enc:field-v3"), names padded to 64 bytes.
        $p = $blob[0] !== "\x03" ? false : sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($blob, 1 + $n), "kd-field-v3\0$table\0$col\0$pub", substr($blob, 1, $n), hash_hmac('sha256', 'kd-v1:enc:field-v3', $this->key, true));
        if ($p !== false) {
            $p = sodium_unpad($p, 64);
        }
        return $p === false ? 'BAD' : $p;
    }

    public function plainLeft(): int
    {
        $p = $this->pdo();
        $n = 0;
        if ($this->has('lead', 'name')) {
            $n += (int)$p->query('SELECT COUNT(*) FROM `lead` WHERE name IS NOT NULL OR first_name IS NOT NULL OR name_norm IS NOT NULL')->fetchColumn();
        }
        if ($this->has('person', 'first_name')) {
            $n += (int)$p->query('SELECT COUNT(*) FROM person WHERE first_name IS NOT NULL OR last_name IS NOT NULL OR name_norm IS NOT NULL')->fetchColumn();
        }
        return $n;
    }

    public function lead(string $name, array $over = []): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $pub = Ulid::new();
        $cols = ['public_id' => $pub, 'signed_up_at' => $now, 'name' => $name, 'first_name' => Leads::splitName($name)[0], 'name_norm' => Text::nameNorm($name),
            'postcode' => 'KY1 1AA', 'postcode_key' => 'KY11AA', 'stage' => 'tocall', 'stage_entered_at' => $now, 'created_at' => $now, 'updated_at' => $now] + $over;
        $st = $this->pdo()->prepare('INSERT INTO `lead` (' . implode(',', array_keys($cols)) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
        $st->execute(array_values($cols));
        $id = (int)$this->pdo()->query("SELECT id FROM `lead` WHERE public_id = '$pub'")->fetchColumn();
        $this->seed[$pub] = ['table' => 'lead', 'name' => $cols['name'], 'first' => $cols['first_name'], 'erased' => isset($over['erased_at'])];
        return $id;
    }

    public function person(int $leadId, ?string $first, ?string $last, string $role = 'member', bool $erased = false): string
    {
        $now = gmdate('Y-m-d H:i:s');
        $pub = Ulid::new();
        $cols = ['public_id' => $pub, 'lead_id' => $leadId, 'role' => $role, 'first_name' => $first, 'last_name' => $last,
            'name_norm' => Text::nameNorm(trim(($first ?? '') . ' ' . ($last ?? ''))), 'created_at' => $now, 'updated_at' => $now]
            + ($erased ? ['erased_at' => $now, 'first_name' => null, 'last_name' => null, 'name_norm' => ''] : []);
        $st = $this->pdo()->prepare('INSERT INTO person (' . implode(',', array_keys($cols)) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
        $st->execute(array_values($cols));
        $this->seed[$pub] = ['table' => 'person', 'first' => $cols['first_name'], 'last' => $cols['last_name'], 'erased' => $erased];
        return $pub;
    }
};

test('names update path: an install from before 0017 with ~30 sign-ups keeps working in the update window (plain written, plain read, search, R18)', static function () use ($nm): void {
    Harness::recreateDatabase($nm->db());
    $nm->cfg = Harness::$tmp . '/names-config';
    @mkdir($nm->cfg, 0700, true);
    $d = Harness::db();
    $nm->key = random_bytes(32);
    file_put_contents($nm->cfg . '/secret.php', '<?php return ' . var_export([
        'env' => 'test',
        'db' => ['host' => $d['host'], 'port' => $d['port'], 'name' => $nm->db(), 'user' => $d['user'], 'pass' => $d['pass']],
        'keys' => ['enc' => 'base64:' . base64_encode($nm->key), 'hmac' => 'base64:' . base64_encode(random_bytes(32))],
    ], true) . ';');
    file_put_contents(Harness::$tmp . '/names-app.php', <<<'PHP'
<?php
require $argv[1] . '/app/bootstrap.php';
KD\Core\Actor::set(KD\Core\Actor::system());
$c = json_decode($argv[2], true);
$out = match ($c['op']) {
    'read' => (static function () use ($c) {
        $l = KD\Domain\Leads::byId((int)$c['id']);
        return ['name' => $l['name'], 'first_name' => $l['first_name'], 'persons' => array_map(static fn($p) => [$p['first_name'], $p['last_name']], KD\Domain\Household::personsOf((int)$c['id']))];
    })(),
    'all' => array_map(static fn($l) => [$l['public_id'], $l['name'], $l['first_name']], KD\Domain\Names::leads(KD\Core\Db::all('SELECT * FROM `lead` ORDER BY id'))),
    'persons' => array_map(static fn($p) => [$p['public_id'], $p['first_name'], $p['last_name']], KD\Domain\Names::persons(KD\Core\Db::all('SELECT * FROM person ORDER BY id'))),
    'search' => KD\Domain\Names::search($c['q'], 500),
    'hash' => bin2hex((string)KD\Core\Crypto::nameIndex($c['q'])),
    'dupes' => array_column(KD\Domain\Rules::duplicateMatches(KD\Domain\Leads::byId((int)$c['id'])), 'why', 'lead_id'),
    'rename' => KD\Core\Db::tx(static fn() => KD\Domain\Leads::update(KD\Domain\Leads::byId((int)$c['id']), ['name' => $c['name']], 'lead_update'))['name'],
    'create' => (int)KD\Core\Db::tx(static fn() => KD\Domain\Leads::create(['source' => 'other', 'signed_up_at' => KD\Core\Clock::db(), 'name' => $c['name'],
        'postcode' => 'KY1 1AA', 'postcode_key' => 'KY11AA', 'stage' => 'tocall', 'next_step_type' => 'none'], ...KD\Domain\Leads::splitName($c['name']), ...[null]))['id'],
    'tamper' => (static function () {
        KD\Cron\Backfill::$beforeVerify = static function (array $cols): array {
            foreach (['name_enc', 'first_name_enc', 'last_name_enc'] as $k) {
                if (($cols[$k] ?? null) !== null) {
                    $cols[$k][strlen($cols[$k]) - 1] = chr(ord($cols[$k][strlen($cols[$k]) - 1]) ^ 1);
                    break;
                }
            }
            return $cols;
        };
        try {
            KD\Cron\Backfill::names(5);
            return 'not refused';
        } catch (Throwable $e) {
            return 'refused:' . get_class($e);
        }
    })(),
};
echo json_encode(['ok' => $out]);
PHP);
    [$rc, $out] = $nm->migrate();
    eq(0, $rc, $out);
    $p = $nm->pdo();
    foreach (Kit::preNamesSql() as $sql) {
        $p->exec($sql);
    }
    ok($nm->has('lead', 'name') && !$nm->has('lead', 'name_enc'), 'the layout from before 0017');
    // ~30 sign-ups and ~50 people, with the awkward cases.
    $ids = [];
    $ids['sarah'] = $nm->lead('Sarah Murray');
    $nm->person($ids['sarah'], 'Sarah', 'Murray', 'main');
    $nm->person($ids['sarah'], 'Morag', 'Murray');
    $nm->person($ids['sarah'], '', 'Murray'); // an empty first name
    $nm->person($ids['sarah'], 'Gone', 'Murray', 'member', true); // an erased member
    $ids['erased'] = $nm->lead(Erase::TOMBSTONE, ['first_name' => Erase::TOMBSTONE, 'name_norm' => '', 'erased_at' => gmdate('Y-m-d H:i:s')]);
    $nm->person($ids['erased'], null, null, 'main', true);
    $long = 'Annabella ' . str_repeat('Mac', 49) . 'x';
    $ids['long'] = $nm->lead(mb_substr($long, 0, 160));
    $nm->person($ids['long'], 'Annabella', mb_substr(str_repeat('Mac', 30), 0, 80), 'main');
    $ids['accent'] = $nm->lead("Siobhán O'Néill-Ross");
    $nm->person($ids['accent'], 'Siobhán', "O'Néill-Ross", 'main');
    $ids['nameless'] = $nm->lead('Moira Twa');
    $nm->person($ids['nameless'], null, null); // a placeholder member with no name at all
    for ($i = 0; $i < 25; $i++) {
        $l = $nm->lead("Test Seedling$i Zqpath");
        $nm->person($l, "Test", "Seedling$i Zqpath", 'main');
        if ($i % 2 === 0) {
            $nm->person($l, "Kid$i", 'Zqpath');
        }
    }
    Harness::$facts['nm_ids'] = $ids;
    eq(30, (int)$p->query('SELECT COUNT(*) FROM `lead`')->fetchColumn());
    ok((int)$p->query('SELECT COUNT(*) FROM person')->fetchColumn() >= 45);
    // The update window: the new code on the old schema.
    eq(['name' => 'Sarah Murray', 'first_name' => 'Sarah', 'persons' => [['Sarah', 'Murray'], ['Morag', 'Murray'], ['', 'Murray']]], $nm->app(['op' => 'read', 'id' => $ids['sarah']]));
    eq([$ids['sarah']], $nm->app(['op' => 'search', 'q' => 'sarah mur']));
    ok(in_array($ids['accent'], $nm->app(['op' => 'search', 'q' => 'oneill']), true) && in_array($ids['accent'], $nm->app(['op' => 'search', 'q' => "o'neill"]), true), 'accents and apostrophes aside');
    $new = $nm->app(['op' => 'create', 'name' => 'sarah  MURRAY']);
    eq('same name and postcode', $nm->app(['op' => 'dupes', 'id' => $new])[(string)$ids['sarah']] ?? null, 'R18 on the old schema');
    eq('sarah murray', $p->query("SELECT name_norm FROM `lead` WHERE id = $new")->fetchColumn(), 'written plain: there is no encrypted column yet');
    $nm->seed[(string)$p->query("SELECT public_id FROM `lead` WHERE id = $new")->fetchColumn()] = ['table' => 'lead', 'name' => 'sarah  MURRAY', 'first' => 'sarah', 'erased' => false];
    $mainPub = (string)$p->query("SELECT public_id FROM person WHERE lead_id = $new AND role = 'main'")->fetchColumn();
    $nm->seed[$mainPub] = ['table' => 'person', 'first' => 'sarah', 'last' => 'MURRAY', 'erased' => false];
});

test('names update path: 0017 adds the encrypted columns and 0018 waits (exit 3) while plain names remain; new writes are encrypted; old rows still read, search and match', static function () use ($nm): void {
    $p = $nm->pdo();
    $left = $nm->plainLeft();
    [$rc, $out] = $nm->migrate();
    eq(3, $rc, $out);
    ok(str_contains($out, 'applied 0017_name_enc') && str_contains($out, 'waiting 0018_drop_plain_names') && str_contains($out, "$left saved names are still in plain text"), $out);
    ok(str_contains($out, 'php app/cron.php backfill'), 'says what to run');
    ok($nm->has('lead', 'name') && $nm->has('lead', 'name_enc') && $nm->has('person', 'name_hmac'), 'both kinds of column');
    eq('YES', $p->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '" . $nm->db() . "' AND TABLE_NAME = 'lead' AND COLUMN_NAME = 'name'")->fetchColumn());
    [$rc2, $out2] = $nm->migrate();
    eq(3, $rc2, 'a re-run still waits, changes nothing: ' . $out2);
    $ids = Harness::$facts['nm_ids'];
    // A new sign-up after 0017 is stored encrypted with no plain copy; old rows still read.
    $new = $nm->app(['op' => 'create', 'name' => 'Sarah Murray']);
    $row = $p->query("SELECT * FROM `lead` WHERE id = $new")->fetch(PDO::FETCH_ASSOC);
    eq([null, null, null], [$row['name'], $row['first_name'], $row['name_norm']], 'no plain copy');
    eq('Sarah Murray', $nm->open($row['name_enc'], 'lead', 'name_enc', $row['public_id']));
    $nm->seed[$row['public_id']] = ['table' => 'lead', 'name' => 'Sarah Murray', 'first' => 'Sarah', 'erased' => false];
    foreach ($p->query("SELECT public_id FROM person WHERE lead_id = $new")->fetchAll(PDO::FETCH_COLUMN) as $pub) {
        $nm->seed[$pub] = ['table' => 'person', 'first' => 'Sarah', 'last' => 'Murray', 'erased' => false];
    }
    eq('Sarah Murray', $nm->app(['op' => 'read', 'id' => $ids['sarah']])['name'], 'an old row reads plain');
    $found = $nm->app(['op' => 'search', 'q' => 'Sarah Mur']);
    ok(in_array($new, $found, true) && in_array($ids['sarah'], $found, true), 'search finds the encrypted and the plain one');
    eq('same name and postcode', $nm->app(['op' => 'dupes', 'id' => $new])[(string)$ids['sarah']] ?? null, 'R18 between a new (hash) and an old (plain) row');
    // Renaming an old row moves it to the encrypted columns.
    eq("Siobhán O'Néill-Ross", $nm->app(['op' => 'rename', 'id' => $ids['accent'], 'name' => "Siobhán O'Néill-Ross"]), 'same name: no write');
    eq('Moira Twa-Brown', $nm->app(['op' => 'rename', 'id' => $ids['nameless'], 'name' => 'Moira Twa-Brown']));
    $r = $p->query('SELECT * FROM `lead` WHERE id = ' . (int)$ids['nameless'])->fetch(PDO::FETCH_ASSOC);
    eq([null, 'Moira Twa-Brown'], [$r['name'], $nm->open($r['name_enc'], 'lead', 'name_enc', $r['public_id'])]);
    $nm->seed[$r['public_id']]['name'] = 'Moira Twa-Brown';
});

test('names update path: a backfill whose round trip does not match rolls the whole batch back (plain names kept)', static function () use ($nm): void {
    $p = $nm->pdo();
    $before = $p->query('SELECT id, name, first_name, name_norm, name_enc FROM `lead` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $left = $nm->plainLeft();
    // A changed blob fails its own check (CryptoError) and a wrong value the comparison (RuntimeException): either refuses.
    ok(in_array($nm->app(['op' => 'tamper']), ['refused:RuntimeException', 'refused:KD\\Core\\CryptoError'], true), 'refused');
    eq($before, $p->query('SELECT id, name, first_name, name_norm, name_enc FROM `lead` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'nothing changed');
    eq($left, $nm->plainLeft());
});

test('names update path: cron.php backfill encrypts every plain name (verified, no name lost), clears the erased, reports 0 left; a second run changes nothing', static function () use ($nm): void {
    $p = $nm->pdo();
    // What the backfill should encrypt: every row that still holds a plain name and is not erased (a person with
    // no name at all only has its empty search copy cleared). Erased rows are cleared, never counted as encrypted.
    $toEncrypt = (int)$p->query('SELECT COUNT(*) FROM `lead` WHERE name IS NOT NULL AND erased_at IS NULL AND name_enc IS NULL')->fetchColumn()
        + (int)$p->query('SELECT COUNT(*) FROM person WHERE (first_name IS NOT NULL OR last_name IS NOT NULL) AND erased_at IS NULL AND name_hmac IS NULL')->fetchColumn();
    $erasedPlain = (int)$p->query('SELECT COUNT(*) FROM `lead` WHERE erased_at IS NOT NULL AND (name IS NOT NULL OR first_name IS NOT NULL OR name_norm IS NOT NULL)')->fetchColumn();
    ok($erasedPlain > 0, 'an erased row with a plain copy to clear');
    $encRows = static fn(): int => (int)$p->query('SELECT COUNT(*) FROM `lead` WHERE name_enc IS NOT NULL')->fetchColumn() + (int)$p->query('SELECT COUNT(*) FROM person WHERE name_hmac IS NOT NULL')->fetchColumn();
    $encBefore = $encRows();
    [$rc, $out] = $nm->backfill();
    eq(0, $rc, $out);
    ok((bool)preg_match('/Encrypted 0 saved notes and (\d+) names/', $out, $mm) && str_contains($out, 'Still in plain text: 0') && str_contains($out, 'Now run php app/migrate.php again'), $out);
    eq($toEncrypt, (int)$mm[1], 'the names count is the rows really encrypted (erased rows are not in it): ' . $out);
    ok((bool)preg_match('/removed (\d+) leftover plain copies/', $out, $mc) && (int)$mc[1] >= $erasedPlain, 'erased rows are counted as cleared: ' . $out);
    eq($encBefore + $toEncrypt, $encRows(), 'and the database agrees');
    eq(0, $nm->plainLeft(), 'no plain name left');
    // Every seeded name decrypts to exactly what was stored (no name lost); erased rows hold nothing.
    foreach (['lead', 'person'] as $t) {
        foreach ($p->query("SELECT * FROM `$t`")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $s = $nm->seed[$r['public_id']] ?? null;
            ok($s !== null, "seeded $t row");
            if ($s['erased']) {
                $cols = $t === 'lead' ? ['name_enc', 'first_name_enc', 'name_hmac'] : ['first_name_enc', 'last_name_enc', 'name_hmac'];
                eq([null, null, null], array_values(array_intersect_key($r, array_flip($cols))), "erased $t row: nothing encrypted");
                continue;
            }
            if ($t === 'lead') {
                eq($s['name'], $nm->open($r['name_enc'], 'lead', 'name_enc', $r['public_id']), 'lead name');
                eq($s['first'], $nm->open($r['first_name_enc'], 'lead', 'first_name_enc', $r['public_id']), 'lead first name');
                ok($r['name_hmac'] !== null && strlen($r['name_hmac']) === 32, 'hashed');
            } else {
                eq([$s['first'], $s['last']], [$nm->open($r['first_name_enc'], 'person', 'first_name_enc', $r['public_id']), $nm->open($r['last_name_enc'], 'person', 'last_name_enc', $r['public_id'])], 'person name');
                eq($s['first'] === null && $s['last'] === null, $r['name_hmac'] === null, 'a hash only with a name');
            }
        }
    }
    $snap = $p->query('SELECT id, version, name_enc, first_name_enc, name_hmac FROM `lead` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $psnap = $p->query('SELECT id, version, first_name_enc, last_name_enc FROM person ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    [$rc2, $out2] = $nm->backfill();
    eq(0, $rc2, $out2);
    ok(str_contains($out2, 'Encrypted 0 saved notes and 0 names') && str_contains($out2, 'Still in plain text: 0'), $out2);
    eq($snap, $p->query('SELECT id, version, name_enc, first_name_enc, name_hmac FROM `lead` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'a re-run changes nothing (same blobs, same versions)');
    eq($psnap, $p->query('SELECT id, version, first_name_enc, last_name_enc FROM person ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
    [$rc3, $json] = $nm->backfill('--print');
    eq(['status' => 'done', 'encrypted' => 0, 'cleared' => 0, 'remaining' => 0, 'names' => ['status' => 'done', 'encrypted' => 0, 'cleared' => 0, 'conflicts' => 0, 'adopted' => 0, 'upgraded' => 0, 'remaining' => 0]],
        json_decode($json, true), $json);
    // The app reads the backfilled names, and search and R18 now use the encrypted copy and the hash.
    $ids = Harness::$facts['nm_ids'];
    eq(['name' => 'Sarah Murray', 'first_name' => 'Sarah', 'persons' => [['Sarah', 'Murray'], ['Morag', 'Murray'], ['', 'Murray']]], $nm->app(['op' => 'read', 'id' => $ids['sarah']]));
    ok(in_array($ids['sarah'], $nm->app(['op' => 'search', 'q' => 'morag']), true));
    ok(in_array((string)$ids['sarah'], array_map('strval', array_keys($nm->app(['op' => 'dupes', 'id' => $ids['sarah']]))), true) === false, 'never herself');
    // The log has counts only.
    $log = implode('', array_map('file_get_contents', glob(Harness::$storageDir . '/logs/*.log') ?: []));
    ok(str_contains($log, 'cron_backfill') && !str_contains($log, 'Seedling') && !str_contains($log, 'Murray'), 'counts only in the log');
});

test('names update path: a backfill run by a PHP without intl hashes accented names exactly as the web does; stale hashes are rewritten', static function () use ($nm): void {
    $p = $nm->pdo();
    $ids = Harness::$facts['nm_ids'];
    // Saved before the update (plain only), not backfilled yet.
    $acc = $nm->lead('Siobhán Zqaccent');
    $accP = $nm->person($acc, 'Siobhán', 'Zqaccent', 'main');
    $str = $nm->lead('Hans Zqstrauß');
    // A row already backfilled with a hash that is not nameKey's (a stale match key).
    $p->prepare('UPDATE `lead` SET name_hmac = ? WHERE id = ?')->execute([random_bytes(32), (int)$ids['sarah']]);
    eq('Sarah Murray', $nm->app(['op' => 'read', 'id' => $ids['sarah']])['name'], 'it still reads');
    [$rc, $json] = $nm->cliNoIntl(Harness::$apiDir . '/app/cron.php', 'backfill', '--print');
    eq(0, $rc, $json);
    $j = json_decode($json, true);
    eq(3, $j['names']['encrypted'] ?? null, $json);
    ok(($j['names']['upgraded'] ?? 0) >= 1, 'the stale-hash row was rewritten: ' . $json);
    eq(0, $nm->plainLeft());
    // The hashes the intl-less CLI wrote are the ones the web (intl loaded) works out.
    $hex = static fn(string $sql): string => bin2hex((string)$p->query($sql)->fetchColumn());
    eq($nm->app(['op' => 'hash', 'q' => 'siobhan ZQACCENT']), $hex("SELECT name_hmac FROM `lead` WHERE id = $acc"), 'lead hash, accents aside');
    eq($nm->app(['op' => 'hash', 'q' => 'Siobhán Zqaccent']), $hex("SELECT name_hmac FROM person WHERE public_id = '$accP'"), 'person hash');
    eq($nm->app(['op' => 'hash', 'q' => 'Hans Zqstrauss']), $hex("SELECT name_hmac FROM `lead` WHERE id = $str"), 'ß as ss');
    // So R18 finds the same person typed again in the web.
    $new = $nm->app(['op' => 'create', 'name' => 'Siobhán Zqaccent']);
    foreach ($p->query("SELECT public_id FROM `lead` WHERE id = $new UNION ALL SELECT public_id FROM person WHERE lead_id = $new")->fetchAll(PDO::FETCH_COLUMN) as $i => $pub) {
        $nm->seed[$pub] = $i === 0 ? ['table' => 'lead', 'name' => 'Siobhán Zqaccent', 'first' => 'Siobhán', 'erased' => false] : ['table' => 'person', 'first' => 'Siobhán', 'last' => 'Zqaccent', 'erased' => false];
    }
    eq('same name and postcode', $nm->app(['op' => 'dupes', 'id' => $new])[(string)$acc] ?? null, 'R18 after an intl-less backfill');
    // The stale-hash row: still the bound format, the same name, the current hash.
    $r = $p->query('SELECT * FROM `lead` WHERE id = ' . (int)$ids['sarah'])->fetch(PDO::FETCH_ASSOC);
    eq("\x03", $r['name_enc'][0]);
    eq('Sarah Murray', $nm->open($r['name_enc'], 'lead', 'name_enc', $r['public_id']));
    eq($nm->app(['op' => 'hash', 'q' => 'Sarah Murray']), bin2hex($r['name_hmac']));
    [$rc2, $json2] = $nm->backfill('--print');
    eq(0, json_decode($json2, true)['names']['upgraded'] ?? null, 'a re-run rewrites nothing: ' . $json2);
});

test('names update path: a plain name written by old code next to an encrypted one is never thrown away: shown, counted as a conflict, flagged (ids only), 0018 waits; --adopt-plain-names keeps it', static function () use ($nm): void {
    $p = $nm->pdo();
    $ids = Harness::$facts['nm_ids'];
    $lid = (int)$ids['sarah'];
    $lpub = (string)$p->query("SELECT public_id FROM `lead` WHERE id = $lid")->fetchColumn();
    $encBefore = $p->query("SELECT name_enc FROM `lead` WHERE id = $lid")->fetchColumn();
    // Old code (a stale opcache, old files put back) renames the sign-up and a family member: plain columns only.
    $p->prepare('UPDATE `lead` SET name = ?, first_name = ?, name_norm = ? WHERE id = ?')->execute(['Sarah Zqrenamed', 'Sarah', 'sarah zqrenamed', $lid]);
    $morag = null;
    foreach ($p->query("SELECT public_id FROM person WHERE lead_id = $lid")->fetchAll(PDO::FETCH_COLUMN) as $pub) {
        if (($nm->seed[$pub]['first'] ?? null) === 'Morag') {
            $morag = $pub;
        }
    }
    ok($morag !== null, 'Morag');
    $p->prepare('UPDATE person SET first_name = ? WHERE public_id = ?')->execute(['Zqconflict', $morag]);
    // A plain copy that says the same as the encrypted one is only a leftover.
    $longPub = (string)$p->query('SELECT public_id FROM `lead` WHERE id = ' . (int)$ids['long'])->fetchColumn();
    $p->prepare('UPDATE `lead` SET name = ? WHERE id = ?')->execute([$nm->seed[$longPub]['name'], (int)$ids['long']]);
    // The screens show the newer (plain) name meanwhile.
    $read = $nm->app(['op' => 'read', 'id' => $lid]);
    eq('Sarah Zqrenamed', $read['name']);
    ok(in_array(['Zqconflict', 'Murray'], $read['persons'], true), json_encode($read['persons']));
    [$rc, $out] = $nm->backfill();
    eq(1, $rc, $out);
    ok(str_contains($out, '2 of them hold a name that differs') && str_contains($out, 'Still in plain text: 2') && !str_contains($out, 'Zqrenamed') && !str_contains($out, 'Zqconflict'), $out);
    eq(2, $nm->plainLeft(), 'both kept; the leftover copy cleared');
    eq([$encBefore, 'Sarah Zqrenamed'], array_values($p->query("SELECT name_enc, name FROM `lead` WHERE id = $lid")->fetch(PDO::FETCH_ASSOC)), 'nothing thrown away');
    $flags = $p->query("SELECT dedupe_key, text_enc FROM flag WHERE kind = 'details_differ' AND dedupe_key LIKE 'name_conflict:%' AND resolved_at IS NULL")->fetchAll(PDO::FETCH_ASSOC);
    eq(2, count($flags), 'one owner flag per row');
    foreach ($flags as $f) {
        $text = sodium_crypto_secretbox_open(substr($f['text_enc'], 25), substr($f['text_enc'], 1, 24), $nm->key);
        ok(is_string($text) && str_contains($text, '--adopt-plain-names') && !str_contains($text, 'Zq') && !str_contains($text, 'Sarah'), 'the flag names no one: ' . $text);
    }
    [$rc, $out] = $nm->migrate();
    eq(3, $rc, $out);
    ok($nm->has('lead', 'name') && str_contains($out, '2 saved names are still in plain text'), '0018 waits: ' . $out);
    [$rc, $out] = $nm->backfill();
    eq(1, $rc, $out);
    eq(2, count($p->query("SELECT id FROM flag WHERE kind = 'details_differ' AND dedupe_key LIKE 'name_conflict:%' AND resolved_at IS NULL")->fetchAll()), 'a re-run raises no second flag');
    [$rc, $json] = $nm->backfill('--adopt-plain-names', '--print');
    eq(0, $rc, $json);
    $j = json_decode($json, true);
    eq([2, 0, 0], [$j['names']['adopted'], $j['names']['conflicts'], $j['names']['remaining']], $json);
    eq(0, $nm->plainLeft());
    $r = $p->query("SELECT * FROM `lead` WHERE id = $lid")->fetch(PDO::FETCH_ASSOC);
    eq(['Sarah Zqrenamed', 'Sarah'], [$nm->open($r['name_enc'], 'lead', 'name_enc', $lpub), $nm->open($r['first_name_enc'], 'lead', 'first_name_enc', $lpub)], 'the newer name kept, encrypted');
    eq($nm->app(['op' => 'hash', 'q' => 'Sarah Zqrenamed']), bin2hex($r['name_hmac']));
    $m = $p->query("SELECT * FROM person WHERE public_id = '$morag'")->fetch(PDO::FETCH_ASSOC);
    eq(['Zqconflict', 'Murray'], [$nm->open($m['first_name_enc'], 'person', 'first_name_enc', $morag), $nm->open($m['last_name_enc'], 'person', 'last_name_enc', $morag)], 'the member: the new first name, the stored last name');
    eq($nm->app(['op' => 'hash', 'q' => 'Zqconflict Murray']), bin2hex($m['name_hmac']));
    $nm->seed[$lpub]['name'] = 'Sarah Zqrenamed';
    $nm->seed[$morag]['first'] = 'Zqconflict';
});

test('names update path: 0018 refuses while a live sign-up has no encrypted name, then drops every plain name column; backfill has nothing left to do', static function () use ($nm): void {
    $p = $nm->pdo();
    $ids = Harness::$facts['nm_ids'];
    $blob = $p->query('SELECT name_enc FROM `lead` WHERE id = ' . (int)$ids['long'])->fetchColumn();
    $p->exec('UPDATE `lead` SET name_enc = NULL WHERE id = ' . (int)$ids['long']);
    [$rc, $out] = $nm->migrate();
    eq(3, $rc, $out);
    ok(str_contains($out, '1 sign-up has no encrypted name') && $nm->has('lead', 'name'), 'nothing dropped: ' . $out);
    $st = $p->prepare('UPDATE `lead` SET name_enc = ? WHERE id = ?');
    $st->execute([$blob, (int)$ids['long']]);
    [$rc, $out] = $nm->migrate();
    eq(0, $rc, $out);
    ok(str_contains($out, 'applied 0018_drop_plain_names'), $out);
    foreach (['lead' => ['name', 'first_name', 'name_norm'], 'person' => ['first_name', 'last_name', 'name_norm']] as $t => $cols) {
        foreach ($cols as $c) {
            ok(!$nm->has($t, $c), "$t.$c dropped");
        }
    }
    eq(0, (int)$p->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = '" . $nm->db() . "' AND INDEX_NAME IN ('ix_lead_name', 'ix_person_name')")->fetchColumn(), 'the old plain indexes went with them');
    $leftover = $p->query("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '" . $nm->db() . "'
        AND COLUMN_NAME IN ('name', 'first_name', 'last_name', 'name_norm') AND TABLE_NAME NOT IN ('user', 'template', 'rule', 'api_token', 'meta_asset')")->fetchAll(PDO::FETCH_COLUMN);
    eq([], $leftover, 'no plain name column anywhere');
    // Every name still reads, after the drop.
    $all = $nm->app(['op' => 'all']);
    foreach ($all as [$pub, $name, $first]) {
        $s = $nm->seed[$pub];
        eq($s['erased'] ? Erase::TOMBSTONE : $s['name'], $name, 'lead name after the drop');
    }
    foreach ($nm->app(['op' => 'persons']) as [$pub, $first, $last]) {
        $s = $nm->seed[$pub];
        eq($s['erased'] ? [null, null] : [$s['first'], $s['last']], [$first, $last], 'person name after the drop');
    }
    ok(in_array($ids['sarah'], $nm->app(['op' => 'search', 'q' => 'sarah m']), true), 'search after the drop');
    [$rc2, $out2] = $nm->backfill();
    eq(0, $rc2, $out2);
    ok(str_contains($out2, 'Nothing to do'), $out2);
    [$rc3, $out3] = $nm->migrate();
    eq(0, $rc3, $out3);
    ok(str_contains($out3, 'Nothing to do'), 'a re-run is a no-op');
    Harness::pdoServer()->exec('DROP DATABASE IF EXISTS `' . $nm->db() . '`');
});

// ---------------------------------------------------------------- whole suite

test('the whole suite: no plain name column in the schema, every stored name decrypts, and no lead or person row holds a readable name', static function (): void {
    eq(0, (int)Db::val("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('lead', 'person')
        AND COLUMN_NAME IN ('name', 'first_name', 'last_name', 'name_norm')"));
    eq('applied', Db::val("SELECT status FROM schema_migration WHERE version = '0018_drop_plain_names'"));
    $bad = 0;
    foreach (Db::all('SELECT id, public_id, erased_at, name_enc, first_name_enc, name_hmac FROM `lead`') as $l) {
        if ($l['erased_at'] === null && $l['name_enc'] === null) {
            $bad++;
        }
        if ($l['erased_at'] !== null && ($l['name_enc'] !== null || $l['name_hmac'] !== null)) {
            $bad++;
        }
    }
    eq(0, $bad, 'every live sign-up has its encrypted name; no erased one keeps one');
    eq(0, (int)Db::val('SELECT COUNT(*) FROM person WHERE erased_at IS NOT NULL AND (first_name_enc IS NOT NULL OR last_name_enc IS NOT NULL OR name_hmac IS NOT NULL)'), 'erased people keep no name');
});

test('the whole suite: no fixture name in any log (app log, PHP error log, server log), and no missed decryption ("Undefined array key name")', static function (): void {
    $files = array_merge(glob(Harness::$storageDir . '/logs/*') ?: [], [Harness::$tmp . '/server.log']);
    $text = '';
    foreach ($files as $f) {
        if (is_file($f)) {
            $text .= (string)file_get_contents($f);
        }
    }
    ok($text !== '', 'there are logs to check');
    $needles = array_merge(N99_NAMES, ['Eilidh Vexlomb', 'Zqmainx', 'Zqmemberx', 'Ailsa Safety', 'Morven Afterboom', 'Kirstin Tulloch', 'Euan Mathieson']);
    foreach ($needles as $n) {
        ok(stripos($text, $n) === false, "'$n' is in a log");
        ok(stripos($text, Text::nameNorm($n)) === false, "'" . Text::nameNorm($n) . "' is in a log");
    }
    foreach (['Undefined array key "name"', 'Undefined array key "first_name"', 'Undefined array key "last_name"', 'Undefined array key "name_norm"'] as $w) {
        ok(!str_contains($text, $w), "$w: a row read without Names hydration");
    }
});
