<?php
declare(strict_types=1);

namespace KD\Domain;

use KD\Core\Clock;
use KD\Core\Crypto;
use KD\Core\Db;
use KD\Core\Json;
use KD\Core\Schema;

/**
 * The patient file, V1.2 section E (7 Dec, 09:35 check):
 *
 *   E1 old tracker notes   an imported history row (meta.imported) or a line of the imported earlier notes that mentions
 *                          NHS wording, a name on the owner's blocked-terms list (other practices, the group), the
 *                          person's other practice or "one of 21 practices" is never sent to reception. The owner gets
 *                          it marked old_tracker and the screens keep it behind an "Old tracker notes" toggle. Nothing
 *                          is deleted or changed: the rule is applied when the history is read, so a new blocked term
 *                          hides old notes at once.
 *   E2 open questions      questions the patient asked that nobody has answered yet: a logged "They asked", a reply
 *                          Claude read as a question, an imported row tagged as one (meta.question). "Answered" stamps
 *                          activity.answered_at / answered_by (0027); nothing else changes.
 *   E3 form answers        what they actually typed on the form (lead.form_answers_enc, 0027): a short list of
 *                          {key, label, value}; people is the real number they typed, not the 1–4 the queue counts.
 *   E5 family hints        "Son, 9" for family members we have no name for yet: from a family member saved without a
 *                          name, then from lead.family_hints_enc (0027, set by Claude or the import).
 *   E7 Dentally link       the patient's page in Dentally, opened in a new tab.
 */
final class PatientFile
{
    public const MAX_ANSWERS = 8;
    public const MAX_LABEL = 60;
    public const MAX_VALUE = 300;
    public const MAX_HINTS = 4;
    public const MAX_HINT = 40;
    public const MAX_OPEN = 10;
    /** The Dentally web app's patient page (E7). */
    public const DENTALLY_PATIENT_URL = 'https://app.dentally.co/patients/';
    /** What reception reads instead of a question whose words they must not see (E1). */
    public const ASK_HAMZA = 'Asked something only Hamza can answer. Ask Hamza.';
    /** Fixed labels for the form's own questions (never the form's wording, which can say NHS). */
    public const LABELS = ['who_for' => 'Who it is for', 'people' => 'How many people', 'registered' => 'Registered with a dentist', 'names' => 'Names', 'message' => 'Message'];

    /** @var list<string>|null */
    private static ?array $terms = null;

    public static function ready(): bool
    {
        return Schema::hasColumn('lead', 'form_answers_enc');
    }

    public static function reset(): void
    {
        self::$terms = null;
    }

    /**
     * E1: words reception must never see: NHS wording, the owner's blocked terms, this person's other practice, or
     * "one of 21 practices" (the group's own line).
     */
    public static function offLimits(string $text, ?array $lead = null): bool
    {
        // 7 Dec (Hamza): NHS may be recorded and shown; the screens carry a 'never say NHS to patients' notice instead.
        if (preg_match('/\bone of (?:\d+|our|the)\s+(?:dental\s+)?practices\b/i', $text)) {
            return true;
        }
        self::$terms ??= array_values(array_filter(array_map('strval', array_column(Db::all('SELECT term FROM blocked_term'), 'term')), static fn($t) => trim($t) !== ''));
        foreach (self::$terms as $t) {
            if (mb_stripos($text, $t) !== false) {
                return true;
            }
        }
        return $lead !== null && Texts::mentionsOtherPractice($lead, $text);
    }

    /** E1: an imported history row whose words (or label) reception must not see. */
    public static function oldTracker(array $a, array $meta, ?string $text, ?array $lead): bool
    {
        if (($meta['imported'] ?? false) !== true) {
            return false;
        }
        $words = trim(($text ?? '') . ' ' . (is_string($meta['label'] ?? null) ? $meta['label'] : ''));
        return $words !== '' && self::offLimits($words, $lead);
    }

    /**
     * E1: the imported earlier notes split into [what reception may read, the old tracker lines (owner only)], line by
     * line. Either part is null when empty.
     * @return array{0:?string, 1:?string}
     */
    public static function splitBackground(?string $notes, array $lead): array
    {
        if ($notes === null || trim($notes) === '') {
            return [$notes, null];
        }
        $keep = [];
        $old = [];
        foreach (preg_split('/\R/u', $notes) ?: [] as $line) {
            if (trim($line) !== '' && self::offLimits($line, $lead)) {
                $old[] = $line;
            } else {
                $keep[] = $line;
            }
        }
        $k = trim(implode("\n", $keep));
        return [$k === '' ? null : $k, $old === [] ? null : implode("\n", $old)];
    }

    // ------------------------------------------------------------------ E2 open questions

    /**
     * Unanswered questions, newest first (at most MAX_OPEN): [{id, at, text, from, ask_hamza}]. For anyone but the
     * owner a question in words reception must not see reads ASK_HAMZA. Empty before migration 0027.
     * @return list<array<string,mixed>>
     */
    public static function openQuestions(array $lead, bool $owner): array
    {
        if (!Schema::hasColumn('activity', 'answered_at')) {
            return [];
        }
        $rows = Db::all(
            "SELECT * FROM activity WHERE lead_id = :l AND undone_at IS NULL AND answered_at IS NULL
                AND (kind = 'question' OR meta_json LIKE '%question%') ORDER BY at DESC, id DESC LIMIT 50",
            ['l' => (int)$lead['id']]
        );
        $out = [];
        foreach ($rows as $a) {
            $meta = Json::decode($a['meta_json']) ?? [];
            $from = self::questionFrom($a, $meta);
            if ($from === null) {
                continue;
            }
            $text = $a['text_enc'] === null ? null : Views::open($a['text_enc'], 'history note', (int)$lead['id'], null, false);
            $text = $text !== null && trim($text) !== '' ? trim($text) : (is_string($meta['chip'] ?? null) ? $meta['chip'] : 'A question');
            $hidden = !$owner && self::offLimits($text, $lead);
            $out[] = [
                'id' => $a['public_id'],
                'at' => Clock::iso($a['at']),
                'text' => $hidden ? self::ASK_HAMZA : mb_substr($text, 0, 300),
                'from' => $from,
                'ask_hamza' => $hidden || ($meta['question_key'] ?? null) === 'Q_OTHER',
            ];
            if (count($out) >= self::MAX_OPEN) {
                break;
            }
        }
        return $out;
    }

    /** Where a question came from, in plain words, or null if the row is not a question. */
    private static function questionFrom(array $a, array $meta): ?string
    {
        $ch = ['sms' => 'by text', 'email' => 'by email', 'whatsapp' => 'on WhatsApp', 'messenger' => 'on Messenger'];
        if ($a['kind'] === 'question') {
            return ($meta['imported'] ?? false) === true ? 'Old tracker' : 'On a call';
        }
        if ($a['kind'] === 'reply' && ($meta['reading'] ?? null) === 'question') {
            return 'Reply ' . ($ch[$meta['channel'] ?? ''] ?? 'by message');
        }
        if (($meta['question'] ?? false) === true) {
            return ($meta['imported'] ?? false) === true ? 'Old tracker' : 'Note';
        }
        return null;
    }

    /** "Answered": stamps one open question of this lead. False when it isn't one of its open questions. */
    public static function answer(array $lead, string $activityId, string $by): bool
    {
        $a = Db::one('SELECT * FROM activity WHERE public_id = :p AND lead_id = :l', ['p' => $activityId, 'l' => (int)$lead['id']]);
        if ($a === null || $a['answered_at'] !== null || $a['undone_at'] !== null || self::questionFrom($a, Json::decode($a['meta_json']) ?? []) === null) {
            return false;
        }
        Db::exec('UPDATE activity SET answered_at = :t, answered_by = :b WHERE id = :id', ['t' => Clock::db(), 'b' => $by, 'id' => (int)$a['id']]);
        return true;
    }

    // ------------------------------------------------------------------ E3 form answers

    /** One form question's key from its wording (the form's own question key or label). */
    public static function keyOf(string $label): string
    {
        $l = mb_strtolower($label);
        return match (true) {
            (bool)preg_match('/how.?many|people|number/', $l) => 'people',
            (bool)preg_match('/registered|currently|dentist/', $l) => 'registered',
            (bool)preg_match('/name/', $l) => 'names',
            (bool)preg_match('/who|adult|family|for whom/', $l) => 'who_for',
            (bool)preg_match('/message|comment|anything|question|note/', $l) => 'message',
            default => 'other',
        };
    }

    /**
     * Incoming answers ({label: value} or [{label, value, key?}]) → [kept list, warnings]. A value that names another
     * practice, the group, NHS wording or health details is left out (form_answer_refused:<n>); at most MAX_ANSWERS.
     * @return array{0:list<array{key:string,label:string,value:string}>, 1:list<string>}
     */
    public static function parseAnswers(mixed $in, ?array $lead): array
    {
        if (!is_array($in)) {
            return [[], ['form_answers_refused']];
        }
        $items = [];
        foreach ($in as $k => $v) {
            if (is_array($v)) {
                $items[] = [is_string($v['label'] ?? null) ? $v['label'] : '', $v['value'] ?? null, is_string($v['key'] ?? null) ? $v['key'] : null];
            } else {
                $items[] = [is_string($k) ? $k : '', $v, null];
            }
        }
        $out = [];
        $warn = [];
        foreach ($items as $n => [$label, $value, $key]) {
            if (!is_scalar($value)) {
                continue;
            }
            $value = trim(preg_replace('/\s+/u', ' ', (string)$value) ?? '');
            $label = trim(preg_replace('/[_\s]+/u', ' ', $label) ?? '');
            if ($value === '') {
                continue;
            }
            if (self::offLimits($value, $lead) || \KD\Controllers\PeopleController::looksLikeHealth($value)) {
                $warn[] = 'form_answer_refused:' . $n;
                continue;
            }
            $key = $key !== null && (isset(self::LABELS[$key]) || $key === 'other') ? $key : self::keyOf($label);
            // Our own words for the form's questions; another question keeps its wording unless it says what we never say.
            $label = self::LABELS[$key] ?? ($label === '' || self::offLimits($label, $lead) ? 'Other answer' : ucfirst(mb_substr($label, 0, self::MAX_LABEL)));
            $out[] = ['key' => $key, 'label' => $label, 'value' => mb_substr($value, 0, self::MAX_VALUE)];
            if (count($out) >= self::MAX_ANSWERS) {
                break;
            }
        }
        return [$out, $warn];
    }

    /** @return list<array{key:string,label:string,value:string}> */
    public static function answers(array $lead): array
    {
        if (($lead['form_answers_enc'] ?? null) === null) {
            return [];
        }
        $json = Views::safely(static fn() => Crypto::openRow('lead', 'form_answers_enc', $lead), 'form answers', isset($lead['id']) ? (int)$lead['id'] : null, null);
        $list = $json === null ? null : json_decode($json, true);
        return is_array($list) ? array_values(array_filter($list, static fn($x) => is_array($x) && is_string($x['label'] ?? null) && is_string($x['value'] ?? null))) : [];
    }

    /** @param list<array<string,string>> $answers @return array<string,mixed> */
    public static function answerColumns(array $answers): array
    {
        return ['form_answers_enc' => Crypto::field($answers === [] ? null : (string)json_encode(array_values($answers), JSON_UNESCAPED_UNICODE))];
    }

    /**
     * LeadDetailLead.form_answers: {fields: [{label, value}], people} or null when nothing was kept. people: the
     * number they typed ("5", "five of us"), uncapped; null if they didn't say.
     * @return array<string,mixed>|null
     */
    public static function answersView(array $lead): ?array
    {
        $list = self::answers($lead);
        if ($list === []) {
            return null;
        }
        $people = null;
        foreach ($list as $a) {
            if (($a['key'] ?? null) === 'people') {
                $people = self::peopleNumber($a['value']);
                break;
            }
        }
        return ['fields' => array_map(static fn($a) => ['label' => $a['label'], 'value' => $a['value']], $list), 'people' => $people];
    }

    public static function peopleNumber(string $v): ?int
    {
        $l = mb_strtolower($v);
        if (preg_match('/\d+/', $l, $m)) {
            $n = (int)$m[0];
            return $n >= 1 && $n <= 30 ? $n : null;
        }
        if (preg_match('/\bjust me\b|\bmyself\b|\bonly me\b/', $l)) {
            return 1;
        }
        foreach (['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10] as $w => $n) {
            if (preg_match('/\b' . $w . '\b/', $l)) {
                return $n;
            }
        }
        return null;
    }

    /** Fill blanks only: answers are what they typed once; a later sign-up or refresh never replaces them. */
    public static function setAnswers(int $leadId, mixed $in): array
    {
        if (!self::ready()) {
            return [false, ['form_answers_not_saved']];
        }
        $lead = Leads::byId($leadId, true);
        if ($lead === null) {
            return [false, []];
        }
        [$list, $warn] = self::parseAnswers($in, $lead);
        if ($list === [] || ($lead['form_answers_enc'] ?? null) !== null) {
            return [false, $warn];
        }
        Leads::update($lead, self::answerColumns($list), 'lead_update', ['before' => ['form_answers' => null], 'after' => ['form_answers' => self::flat($list)], 'op' => 'update']);
        return [true, $warn];
    }

    /** @param list<array<string,string>> $list */
    public static function flat(array $list): ?string
    {
        return $list === [] ? null : implode("\n", array_map(static fn($a) => $a['label'] . ': ' . $a['value'], $list));
    }

    // ------------------------------------------------------------------ E5 family hints

    /**
     * Incoming hints (a list of short strings such as "Son, 9") → [kept, warnings]. Off-limits words or health
     * details are left out (family_hint_refused:<n>).
     * @return array{0:list<string>, 1:list<string>}
     */
    public static function parseHints(mixed $in, ?array $lead): array
    {
        if (!is_array($in) || ($in !== [] && !array_is_list($in))) {
            return [[], ['family_hints_refused']];
        }
        $out = [];
        $warn = [];
        foreach ($in as $n => $h) {
            if (!is_string($h)) {
                continue;
            }
            $h = trim(preg_replace('/\s+/u', ' ', $h) ?? '');
            if ($h === '') {
                continue;
            }
            if (mb_strlen($h) > self::MAX_HINT || self::offLimits($h, $lead) || \KD\Controllers\PeopleController::looksLikeHealth($h)) {
                $warn[] = 'family_hint_refused:' . $n;
                continue;
            }
            $out[] = ucfirst($h);
            if (count($out) >= self::MAX_HINTS) {
                break;
            }
        }
        return [$out, $warn];
    }

    /** @return list<string> */
    public static function hints(array $lead): array
    {
        if (($lead['family_hints_enc'] ?? null) === null) {
            return [];
        }
        $json = Views::safely(static fn() => Crypto::openRow('lead', 'family_hints_enc', $lead), 'family hints', isset($lead['id']) ? (int)$lead['id'] : null, null);
        $list = $json === null ? null : json_decode($json, true);
        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /** @param list<string> $hints @return array<string,mixed> */
    public static function hintColumns(array $hints): array
    {
        return ['family_hints_enc' => Crypto::field($hints === [] ? null : (string)json_encode(array_values($hints), JSON_UNESCAPED_UNICODE))];
    }

    /** Claude or the import replaces the hints (null or [] clears them). [changed, warnings]. */
    public static function setHints(int $leadId, mixed $in): array
    {
        if (!self::ready()) {
            return [false, ['family_hints_not_saved']];
        }
        $lead = Leads::byId($leadId, true);
        if ($lead === null) {
            return [false, []];
        }
        [$list, $warn] = $in === null ? [[], []] : self::parseHints($in, $lead);
        $cur = self::hints($lead);
        if ($list === $cur || ($list === [] && $warn !== [])) {
            return [false, $warn];
        }
        Leads::update($lead, self::hintColumns($list), 'lead_update', ['before' => ['family_hints' => $cur === [] ? null : implode("\n", $cur)],
            'after' => ['family_hints' => $list === [] ? null : implode("\n", $list)], 'op' => 'update']);
        return [true, $warn];
    }

    /**
     * One hint per empty family slot (LeadDetailLead.family_slots): "Son, 9" when we know something, else null
     * ("name needed"). Family members saved without a name come first, then the stored hints.
     * @param list<array<string,mixed>> $persons (hydrated, with dob)
     * @return list<?string>
     */
    public static function slots(array $lead, array $persons, int $placeholders, \DateTimeImmutable $now): array
    {
        if ($placeholders <= 0) {
            return [];
        }
        $rel = ['partner' => 'Partner', 'child' => 'Child', 'parent' => 'Parent', 'sibling' => 'Sibling'];
        $known = [];
        foreach ($persons as $p) {
            if ($p['role'] === 'main' || trim((string)($p['first_name'] ?? '')) !== '') {
                continue;
            }
            $age = Household::age($p['dob'] ?? null, $now);
            $bits = array_filter([$rel[$p['relationship'] ?? ''] ?? null, $age === null ? null : (string)$age], static fn($x) => $x !== null);
            if ($bits !== []) {
                $known[] = implode(', ', $bits);
            }
        }
        $all = array_merge($known, self::hints($lead));
        $out = [];
        for ($i = 0; $i < $placeholders; $i++) {
            $out[] = $all[$i] ?? null;
        }
        return $out;
    }

    // ------------------------------------------------------------------ E7

    public static function dentallyUrl(mixed $patientId): ?string
    {
        $id = is_scalar($patientId) ? trim((string)$patientId) : '';
        return preg_match('/^[0-9]{1,12}$/', $id) ? self::DENTALLY_PATIENT_URL . $id : null;
    }
}
