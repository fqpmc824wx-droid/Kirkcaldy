<?php
declare(strict_types=1);

namespace KD\Domain;

use KD\Core\Crypto;
use KD\Core\CryptoError;
use KD\Core\Db;

/**
 * Encrypted contact fields + their blind indexes for `lead`.
 *
 * Usage (domain engineer): build the lead row with
 *   $row += ContactIndex::phoneColumns($e164);          // phone_enc, phone_hmac, phone_type
 *   $row += ContactIndex::emailColumns($email);         // email_enc, email_hmac, email_status
 * Search: ContactIndex::searchDigits('0770 090') -> list of lead ids (decrypts and scans; no fragment index).
 */
final class ContactIndex
{
    /** @return array{phone_enc:?\KD\Core\FieldSeal, phone_hmac:?string, phone_type:string} (the number sealed for its row by Db/Leads) */
    public static function phoneColumns(?string $e164): array
    {
        return [
            'phone_enc' => Crypto::field($e164),
            'phone_hmac' => $e164 === null ? null : Crypto::blindIndex('phone', $e164),
            'phone_type' => $e164 === null ? 'invalid' : Phone::type($e164),
        ];
    }

    /** @return array{alt_contact_phone_enc:?\KD\Core\FieldSeal, alt_contact_phone_hmac:?string} */
    public static function altPhoneColumns(?string $e164): array
    {
        return [
            'alt_contact_phone_enc' => Crypto::field($e164),
            'alt_contact_phone_hmac' => $e164 === null ? null : Crypto::blindIndex('phone', $e164),
        ];
    }

    /** @return array{email_enc:?\KD\Core\FieldSeal, email_hmac:?string, email_status:string} */
    public static function emailColumns(?string $email): array
    {
        $email = $email === null ? null : trim($email);
        if ($email === '') {
            $email = null;
        }
        return [
            'email_enc' => Crypto::field($email),
            'email_hmac' => Crypto::emailIndex($email),
            'email_status' => $email === null ? 'none' : 'ok',
        ];
    }

    /** Most stored numbers one partial-number search decrypts (newest sign-ups first). */
    public const SCAN_CAP = 20000;
    private const SCAN_BATCH = 1000;

    /**
     * Lead ids whose main or other-contact number contains the query's digits (any 4+ digits, any format),
     * newest first. There is no index of number fragments (B3, V13: the old phone_gram table of 4-digit window
     * hashes could be turned back into numbers): the stored numbers of leads that are not erased are decrypted
     * and checked in PHP, in batches, up to SCAN_CAP rows and $limit hits. Exact matches and duplicate checks
     * keep using phone_hmac.
     *
     * @return list<int>
     */
    public static function searchDigits(string $query, int $limit = 50): array
    {
        $digits = Phone::searchDigits($query);
        if ($digits === null || $limit < 1) {
            return [];
        }
        $found = [];
        $before = PHP_INT_MAX;
        $scanned = 0;
        while ($scanned < self::SCAN_CAP) {
            $rows = Db::all(
                'SELECT id, public_id, phone_enc, alt_contact_phone_enc FROM `lead`
                  WHERE erased_at IS NULL AND id < :b AND (phone_enc IS NOT NULL OR alt_contact_phone_enc IS NOT NULL)
                  ORDER BY id DESC LIMIT ' . min(self::SCAN_BATCH, self::SCAN_CAP - $scanned),
                ['b' => $before]
            );
            if ($rows === []) {
                break;
            }
            foreach ($rows as $r) {
                $before = (int)$r['id'];
                $scanned++;
                foreach (['phone_enc', 'alt_contact_phone_enc'] as $col) {
                    if ($r[$col] === null) {
                        continue;
                    }
                    try {
                        $e164 = Crypto::openRow('lead', $col, $r);
                    } catch (CryptoError) {
                        continue; // the person page shows "(unreadable)" and flags it
                    }
                    if ($e164 !== null && str_contains(Phone::national($e164), $digits)) {
                        $found[] = $before;
                        break;
                    }
                }
                if (count($found) >= $limit) {
                    return $found;
                }
            }
        }
        return $found;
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
