<?php
declare(strict_types=1);

use KD\Core\Crypto;
use KD\Core\CryptoError;
use KD\Core\Db;
use KD\Domain\ContactIndex;
use KD\Domain\Phone;
use KD\Domain\Text;

/**
 * Field encryption (libsodium secretbox) and blind-index search (§6):
 * any 4+ digits of a number in any format, exact email, names and postcodes.
 * Synthetic data only (Ofcom drama numbers, .test emails).
 */

test('encryption round-trips, uses a fresh nonce each time and never stores plaintext', static function (): void {
    $plain = '1984-08-12';
    $a = Crypto::encrypt($plain);
    $b = Crypto::encrypt($plain);
    ok($a !== $b, 'fresh nonce each time');
    ok(!str_contains($a, $plain), 'ciphertext does not contain the value');
    eq($plain, Crypto::decrypt($a));
    eq(null, Crypto::decrypt(null));
    eq('14 Example Road', Crypto::decrypt(Crypto::encrypt('14 Example Road')));
    eq('Ünïcødé – 23–25 Tolbooth', Crypto::decrypt(Crypto::encrypt('Ünïcødé – 23–25 Tolbooth')));
});

test('a tampered ciphertext or the wrong key fails loudly', static function (): void {
    $c = Crypto::encrypt('07700900123');
    $t = $c;
    $t[strlen($t) - 1] = chr(ord($t[strlen($t) - 1]) ^ 1);
    $failed = false;
    try {
        Crypto::decrypt($t);
    } catch (CryptoError) {
        $failed = true;
    }
    ok($failed, 'tamper detected');
    $orig = \KD\Core\Config::get('keys.enc');
    \KD\Core\Config::set('keys.enc', 'base64:' . base64_encode(random_bytes(32)));
    $failed = false;
    try {
        Crypto::decrypt($c);
    } catch (CryptoError) {
        $failed = true;
    }
    \KD\Core\Config::set('keys.enc', $orig);
    ok($failed, 'wrong key detected');
    eq('07700900123', Crypto::decrypt($c), 'right key works again');
});

test('blind indexes are keyed, deterministic and separated by purpose', static function (): void {
    eq(Crypto::emailIndex('M.Baird@Example.TEST '), Crypto::emailIndex('m.baird@example.test'), 'email case/space-insensitive');
    ok(Crypto::blindIndex('phone', '+447700900123') !== Crypto::blindIndex('email', '+447700900123'), 'purpose separation');
    ok(Crypto::blindIndex('phone', '+447700900123') !== hash('sha256', '+447700900123', true), 'not a plain hash');
    ok(!method_exists(Crypto::class, 'digitGrams'), 'no phone-fragment hashes any more (B3)');
});

test('UK phone parsing: any format → E.164, type and display', static function (): void {
    foreach (['07700 900123', '+44 7700 900123', '+44 (0)7700 900123', '0044 7700 900123', '447700900123', '7700900123'] as $in) {
        eq('+447700900123', Phone::toE164($in), $in);
    }
    eq('mobile', Phone::type('+447700900123'));
    eq('landline', Phone::type(Phone::toE164('01592 214225')));
    eq('01592 214225', Phone::display(Phone::toE164('01592214225')));
    eq('07700 9•••••', Phone::masked('+447700900123'));
    eq(null, Phone::toE164('12345'));
    eq('KY1 1RW', Text::postcode('ky11rw'));
    eq(null, Text::postcode('not a postcode'));
    eq('morag baird', Text::nameNorm('  Morág   BAIRD '));
});

test('search on any 4+ digits, in any format, finds exactly the right people', static function (): void {
    $now = \KD\Core\Clock::db();
    $mk = static function (string $name, string $phone, ?string $alt = null, ?string $email = null) use ($now): int {
        $e164 = Phone::toE164($phone);
        $row = [
            'public_id' => \KD\Core\Ulid::new(), 'signed_up_at' => $now, 'name' => $name, 'first_name' => Text::firstName($name),
            'name_norm' => Text::nameNorm($name), 'stage_entered_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ] + ContactIndex::phoneColumns($e164) + ContactIndex::emailColumns($email);
        if ($alt !== null) {
            $row += ContactIndex::altPhoneColumns(Phone::toE164($alt));
        }
        return Db::insert('lead', \KD\Domain\Names::leadRow($row));
    };
    $a = $mk('Test Alpha', '07700 900123', null, 'alpha@example.test');
    $b = $mk('Test Bravo', '07700 900456');
    $c = $mk('Test Charlie', '+44 7700 900789');
    $d = $mk('Test Delta', '01592 214225', '07700 900321');
    $find = static function (string $q) use ($a, $b, $c, $d): array {
        $ids = ContactIndex::searchDigits($q);
        $names = [];
        foreach ([$a => 'A', $b => 'B', $c => 'C', $d => 'D'] as $id => $n) {
            if (in_array($id, $ids, true)) {
                $names[] = $n;
            }
        }
        return $names;
    };
    eq(['A'], $find('900123'), 'last 6 digits');
    eq(['A', 'B', 'C', 'D'], $find('0770 090'), 'a prefix in another format (D via the other contact)');
    eq(['C'], $find('+44 7700 900789'), '+44 format');
    eq(['D'], $find('214225'), 'landline');
    eq(['D'], $find('900321'), 'other-contact number');
    eq(['A'], $find('9001'), '4 digits');
    eq([], $find('4567'), 'windows present but not contiguous: no false positive');
    eq([], $find('123'), 'fewer than 4 digits finds nothing');
    eq([$a], ContactIndex::searchEmail('ALPHA@example.test'), 'email exact match');
    // Nothing readable sits in the database.
    $raw = Db::one('SELECT phone_enc, email_enc FROM `lead` WHERE id = :id', ['id' => $a]);
    ok(!str_contains((string)$raw['phone_enc'], '900123') && !str_contains((string)$raw['email_enc'], 'alpha'), 'stored encrypted');
    eq(0, (int)Db::val("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'phone_gram'"), 'no phone_gram table (B3)');
    // B3: the scan skips erased leads, stops at the limit (newest first) and ignores a number that won't decrypt.
    Db::exec('UPDATE `lead` SET erased_at = :t WHERE id = :id', ['t' => $now, 'id' => $b]);
    eq(['A', 'C', 'D'], $find('0770 090'), 'an erased lead is never found');
    eq([$d], ContactIndex::searchDigits('0770 090', 1), 'limit 1 → the newest match');
    $bad = $mk('Test Echo', '07700 900654');
    Db::exec('UPDATE `lead` SET phone_enc = :x WHERE id = :id', ['x' => "\x01" . str_repeat('x', 60), 'id' => $bad]);
    ok(!in_array($bad, ContactIndex::searchDigits('900654'), true), 'an unreadable number is skipped, not a 500');
    Db::exec('UPDATE `lead` SET erased_at = NULL WHERE id = :id', ['id' => $b]);
    Db::exec('DELETE FROM `lead` WHERE id = :id', ['id' => $bad]);
});

test('B3: partial-digit search gives the same hits as the old 4-digit-window index on a fixture set', static function (): void {
    // The old rule, kept here only as the reference: every 4-digit window of the query present, then the decrypted
    // national number checked for the real substring. That is exactly "the national number contains the digits".
    $now = \KD\Core\Clock::db();
    $nums = ['07700 900111', '07700 900112', '07700 900211', '01592 214000', '07700 900999', '01334 900111', '07700 911900'];
    $ids = [];
    foreach ($nums as $i => $n) {
        $e164 = Phone::toE164($n);
        $ids[$e164] = Db::insert('lead', \KD\Domain\Names::leadRow([
            'public_id' => \KD\Core\Ulid::new(), 'signed_up_at' => $now, 'name' => "Test Parity $i", 'first_name' => 'Test',
            'name_norm' => "test parity $i", 'stage_entered_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ] + ContactIndex::phoneColumns($e164)));
    }
    foreach (['9001', '900111', '0111', '2140', '1192', '0770 0900 9', '+44 1334', '9119', '7700'] as $q) {
        $digits = Phone::searchDigits($q);
        $want = [];
        foreach ($ids as $e164 => $id) {
            if (str_contains(Phone::national($e164), (string)$digits)) {
                $want[] = $id;
            }
        }
        $got = array_values(array_intersect(ContactIndex::searchDigits($q, 500), array_values($ids)));
        sort($want);
        sort($got);
        eq($want, $got, "parity for '$q'");
    }
    // Exact match and duplicates still use phone_hmac.
    $e = Phone::toE164('07700 900112');
    eq([$ids[$e]], array_map('intval', array_column(Db::all('SELECT id FROM `lead` WHERE phone_hmac = :h', ['h' => Crypto::blindIndex('phone', $e)]), 'id')), 'exact match by phone_hmac');
    Db::exec('DELETE FROM `lead` WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
});
