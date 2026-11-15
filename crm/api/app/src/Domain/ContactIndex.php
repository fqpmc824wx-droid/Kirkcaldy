<?php
declare(strict_types=1);

namespace KD\Domain;

use KD\Core\Crypto;
use KD\Core\Db;

/**
 * Encrypted contact fields + their blind indexes for `lead`.
 *
 * Usage (domain engineer): build the lead row with
 *   $row += ContactIndex::phoneColumns($e164);          // phone_enc, phone_hmac, phone_type
 *   $row += ContactIndex::emailColumns($email);         // email_enc, email_hmac, email_status
 * then, after insert/update in the same transaction:
 *   ContactIndex::writeGrams($leadId, 'main', $e164);   // and 'alt' for alt_contact_phone
 * Search: ContactIndex::searchDigits('0770 090') -> list of lead ids.
 */
final class ContactIndex
{
    /** @return array{phone_enc:?string, phone_hmac:?string, phone_type:string} */
    public static function phoneColumns(?string $e164): array
    {
        return [
            'phone_enc' => Crypto::encrypt($e164),
            'phone_hmac' => $e164 === null ? null : Crypto::blindIndex('phone', $e164),
            'phone_type' => $e164 === null ? 'invalid' : Phone::type($e164),
        ];
    }

    /** @return array{alt_contact_phone_enc:?string, alt_contact_phone_hmac:?string} */
    public static function altPhoneColumns(?string $e164): array
    {
        return [
            'alt_contact_phone_enc' => Crypto::encrypt($e164),
            'alt_contact_phone_hmac' => $e164 === null ? null : Crypto::blindIndex('phone', $e164),
        ];
    }

    /** @return array{email_enc:?string, email_hmac:?string, email_status:string} */
    public static function emailColumns(?string $email): array
    {
        $email = $email === null ? null : trim($email);
        if ($email === '') {
            $email = null;
        }
        return [
            'email_enc' => Crypto::encrypt($email),
            'email_hmac' => Crypto::emailIndex($email),
            'email_status' => $email === null ? 'none' : 'ok',
        ];
    }

    /** Replace the 4-digit-window index rows for one number of a lead ($kind: main|alt). */
    public static function writeGrams(int $leadId, string $kind, ?string $e164): void
    {
        if (!in_array($kind, ['main', 'alt'], true)) {
            throw new \InvalidArgumentException('kind');
        }
        Db::exec('DELETE FROM phone_gram WHERE lead_id = :l AND kind = :k', ['l' => $leadId, 'k' => $kind]);
        if ($e164 === null) {
            return;
        }
        foreach (Crypto::digitGrams(Phone::national($e164)) as $g) {
            Db::exec('INSERT INTO phone_gram (lead_id, kind, gram) VALUES (:l, :k, :g)', ['l' => $leadId, 'k' => $kind, 'g' => $g]);
        }
    }

    /**
     * Lead ids whose main or other-contact number contains the query's digits
     * (any 4+ digits, any format). Verified against the decrypted number, so
     * there are no false positives.
     *
     * @return list<int>
     */
    public static function searchDigits(string $query, int $limit = 50): array
    {
        $digits = Phone::searchDigits($query);
        if ($digits === null) {
            return [];
        }
        $grams = Crypto::digitGrams($digits);
        $params = [];
        $ph = [];
        foreach ($grams as $i => $g) {
            $ph[] = ':g' . $i;
            $params['g' . $i] = $g;
        }
        $params['n'] = count($grams);
        $rows = Db::all(
            'SELECT pg.lead_id, pg.kind FROM phone_gram pg
              WHERE pg.gram IN (' . implode(',', $ph) . ')
              GROUP BY pg.lead_id, pg.kind
             HAVING COUNT(DISTINCT pg.gram) = :n
              LIMIT 500',
            $params
        );
        $found = [];
        foreach ($rows as $r) {
            $lead = Db::one('SELECT phone_enc, alt_contact_phone_enc FROM `lead` WHERE id = :id', ['id' => (int)$r['lead_id']]);
            if ($lead === null) {
                continue;
            }
            $enc = $r['kind'] === 'alt' ? $lead['alt_contact_phone_enc'] : $lead['phone_enc'];
            $e164 = Crypto::decrypt($enc);
            if ($e164 !== null && str_contains(Phone::national($e164), $digits)) {
                $found[(int)$r['lead_id']] = true;
            }
            if (count($found) >= $limit) {
                break;
            }
        }
        return array_keys($found);
    }

    /** @return list<int> lead ids with exactly this email (case-insensitive). */
    public static function searchEmail(string $email): array
    {
        $h = Crypto::emailIndex($email);
        if ($h === null) {
            return [];
        }
        return array_map('intval', array_column(Db::all('SELECT id FROM `lead` WHERE email_hmac = :h', ['h' => $h]), 'id'));
    }
}
