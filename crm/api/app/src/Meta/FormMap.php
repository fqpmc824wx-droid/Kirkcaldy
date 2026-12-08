<?php
declare(strict_types=1);

namespace KD\Meta;

use KD\Core\Json;

/**
 * Lead-form answers → an UpsertLead (META_INTEGRATION Appendix C). Exact keys come from the form's questions
 * (A4, `meta_asset.form_map_json`: question key → field); otherwise the same heuristics as leads/meta-leads.gs.
 * The Graph answer is never stored: only the mapped field NAMES are kept ("name,phone,email"), and (V1.2 E3) the
 * answers to the form's own questions (who for, how many people, registered, any names or message) as form_answers,
 * which Signups keeps encrypted (lead.form_answers_enc, erased with her); name, phone, email and postcode are not in it.
 */
final class FormMap
{
    public const FIELDS = ['name', 'first_name', 'last_name', 'phone', 'email', 'postcode', 'form_people', 'form_who_for', 'form_registered_elsewhere'];

    /**
     * From the form's questions (GET /{form}?fields=questions{key,label,type,options}): question key → field.
     * Keys and types only, no personal data.
     * @param list<array<string,mixed>> $questions
     * @return array<string,string>
     */
    public static function fromQuestions(array $questions): array
    {
        $map = [];
        foreach ($questions as $q) {
            if (!is_array($q) || !is_string($q['key'] ?? null)) {
                continue;
            }
            $f = match (strtoupper((string)($q['type'] ?? ''))) {
                'FULL_NAME' => 'name',
                'FIRST_NAME' => 'first_name',
                'LAST_NAME' => 'last_name',
                'PHONE' => 'phone',
                'EMAIL' => 'email',
                'POST_CODE', 'ZIP' => 'postcode',
                default => self::guess($q['key'] . ' ' . (is_string($q['label'] ?? null) ? $q['label'] : '')),
            };
            if ($f !== null) {
                $map[mb_substr($q['key'], 0, 64)] = $f;
            }
        }
        return $map;
    }

    /** The heuristics of meta-leads.gs, on a question key (or key + label). */
    public static function guess(string $key): ?string
    {
        $k = strtolower($key);
        return match (true) {
            $k === 'full_name' => 'name',
            $k === 'first_name' => 'first_name',
            $k === 'last_name' => 'last_name',
            (bool)preg_match('/phone/', $k) => 'phone',
            (bool)preg_match('/e-?mail/', $k) => 'email',
            (bool)preg_match('/post|zip/', $k) => 'postcode',
            (bool)preg_match('/how_many|people/', $k) => 'form_people',
            (bool)preg_match('/registered|currently/', $k) => 'form_registered_elsewhere',
            (bool)preg_match('/who|adult|family/', $k) => 'form_who_for',
            (bool)preg_match('/name/', $k) => 'name',
            default => null,
        };
    }

    /**
     * Map one lead (the GET /{leadgen_id} answer).
     * @param array<string,mixed> $lead
     * @param array<string,mixed>|null $formAsset
     * @return array{upsert:array<string,mixed>, mapped:list<string>, test:bool, no_name:bool}
     */
    public static function map(array $lead, ?array $formAsset): array
    {
        $map = $formAsset === null ? null : Json::decode($formAsset['form_map_json'] ?? null);
        $map = is_array($map) ? $map : [];
        $vals = [];
        $answers = [];
        $testValues = false;
        foreach ((array)($lead['field_data'] ?? []) as $fd) {
            if (!is_array($fd) || !is_string($fd['name'] ?? null)) {
                continue;
            }
            $v = $fd['values'][0] ?? null;
            $v = is_scalar($v) ? trim((string)$v) : '';
            if ($v === '') {
                continue;
            }
            if (preg_match('/test lead|dummy data/i', $v)) {
                $testValues = true; // Meta's Lead Ads Testing Tool
            }
            $field = $map[$fd['name']] ?? self::guess($fd['name']);
            $first = $field !== null && !isset($vals[$field]);
            if ($first) {
                $vals[$field] = mb_substr($v, 0, 190);
            }
            // Her own name, phone, email and postcode are never answers; a second "name" question (the kids' names) is.
            if (!in_array($field, ['phone', 'email', 'postcode'], true) && !($first && in_array($field, ['name', 'first_name', 'last_name'], true)) && count($answers) < 8) {
                $key = ['form_people' => 'people', 'form_who_for' => 'who_for', 'form_registered_elsewhere' => 'registered'][$field] ?? null;
                $answers[] = ['label' => mb_substr($fd['name'], 0, 60), 'value' => mb_substr($v, 0, 300)] + ($key === null ? [] : ['key' => $key]);
            }
        }
        $name = $vals['name'] ?? trim(($vals['first_name'] ?? '') . ' ' . ($vals['last_name'] ?? ''));
        $id = (string)($lead['id'] ?? '');
        $created = is_string($lead['created_time'] ?? null) ? $lead['created_time'] : null;
        $u = [
            'ref' => 'meta:' . $id,
            'meta_lead_id' => $id,
            'signed_up_at' => $created,
            'source' => ($lead['platform'] ?? null) === 'ig' ? 'instagram' : 'facebook',
            'name' => $name,
            'consent' => ['source' => 'meta_form', 'at' => $created, 'text_version' => is_string($lead['form_id'] ?? null) ? $lead['form_id'] : ($formAsset['external_id'] ?? null)],
            'marketing_opt_in' => self::optIn($lead),
        ];
        // first_email_sent_at / text_sent_at are left out on purpose: the sign-up sheet sends the opener (§1.7).
        foreach (['ad_id', 'ad_name'] as $k) {
            if (is_string($lead[$k] ?? null) && $lead[$k] !== '') {
                $u[$k] = $lead[$k];
            }
        }
        foreach (['phone', 'email', 'postcode'] as $k) {
            if (isset($vals[$k])) {
                $u[$k] = $vals[$k];
            }
        }
        if ($answers !== []) {
            $u['form_answers'] = $answers;
        }
        if (isset($vals['form_people']) && ($n = self::people($vals['form_people'])) !== null) {
            $u['form_people'] = $n;
        }
        if (isset($vals['form_who_for']) && ($w = self::whoFor($vals['form_who_for'])) !== null) {
            $u['form_who_for'] = $w;
        }
        if (isset($vals['form_registered_elsewhere']) && ($r = self::yesNo($vals['form_registered_elsewhere'])) !== null) {
            $u['form_registered_elsewhere'] = $r;
        }
        $mapped = [];
        foreach (['name' => $name !== '', 'phone' => isset($u['phone']), 'email' => isset($u['email']), 'postcode' => isset($u['postcode']),
            'form_people' => isset($u['form_people']), 'form_who_for' => isset($u['form_who_for']), 'form_registered_elsewhere' => isset($u['form_registered_elsewhere'])] as $f => $has) {
            if ($has) {
                $mapped[] = $f;
            }
        }
        $email = strtolower((string)($u['email'] ?? ''));
        $organicTest = ($lead['is_organic'] ?? false) == true && !isset($u['ad_id']) && str_ends_with($email, '@example.com');
        $formTest = $formAsset !== null && $formAsset['mode'] === 'test';
        return ['upsert' => $u, 'mapped' => $mapped, 'test' => $formTest || $organicTest || $testValues, 'no_name' => $name === ''];
    }

    private static function optIn(array $lead): bool
    {
        foreach ((array)($lead['custom_disclaimer_responses'] ?? []) as $r) {
            $c = is_array($r) ? ($r['is_checked'] ?? null) : null;
            if ($c === true || $c === '1' || $c === 1 || $c === 'true') {
                return true;
            }
        }
        return false;
    }

    private static function people(string $v): ?int
    {
        $w = ['one' => 1, 'just me' => 1, 'two' => 2, 'three' => 3, 'four' => 4];
        $l = strtolower($v);
        if (preg_match('/\d+/', $l, $m)) {
            return max(1, min(4, (int)$m[0]));
        }
        foreach ($w as $word => $n) {
            if (str_contains($l, $word)) {
                return $n;
            }
        }
        return null;
    }

    private static function whoFor(string $v): ?string
    {
        $l = strtolower($v);
        return match (true) {
            str_contains($l, 'family') => 'family',
            str_contains($l, 'child') || str_contains($l, 'kid') => 'child',
            str_contains($l, 'adult') || str_contains($l, 'me') || str_contains($l, 'myself') => 'adult',
            default => null,
        };
    }

    private static function yesNo(string $v): ?string
    {
        $l = strtolower(str_replace(['_', '-'], ' ', $v));
        return match (true) {
            str_contains($l, 'not sure') || str_contains($l, 'unsure') || str_contains($l, "don't know") => 'not_sure',
            str_starts_with($l, 'yes') => 'yes',
            str_starts_with($l, 'no') => 'no',
            default => null,
        };
    }
}
