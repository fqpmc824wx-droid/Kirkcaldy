<?php
declare(strict_types=1);

namespace KDTest;

use KD\Core\Clock;
use KD\Core\Db;
use KD\Domain\ContactIndex;
use KD\Domain\Leads;
use KD\Domain\Phone;
use KD\Domain\Rules;
use KD\Domain\Settings;
use KD\Domain\Text;
use KD\Domain\Views;

/**
 * Helpers for the domain tests. All data is synthetic: numbers in the Ofcom drama
 * range 07700 900500–900999, emails on .test, invented names.
 * The virtual clock moves forward only (TOTP replay protection), and both the
 * in-process app (Clock::set) and the server (X-KD-Test-Now) see the same time.
 */
final class Kit
{
    private static int $phone = 500;
    /** @var array<string,array{client:Client, login:int, last:int}> */
    private static array $staff = [];

    /** Move the shared virtual clock to $iso (never backwards). */
    public static function at(string $iso): void
    {
        $t = new \DateTimeImmutable($iso, new \DateTimeZone('UTC'));
        if (Harness::$now !== null && $t < Harness::$now) {
            throw new \RuntimeException('The virtual clock only moves forward: ' . Harness::nowIso() . ' > ' . $iso);
        }
        Harness::$now = $t;
        self::sync();
    }

    public static function advance(string $modify): void
    {
        Harness::advance($modify);
        self::sync();
    }

    public static function sync(): void
    {
        Clock::set(Harness::$now);
        Settings::reset();
        Rules::reset();
        Views::reset();
    }

    /** The auth tests normally create Amy; a filtered run creates her here instead. */
    public static function ensureStaff(): void
    {
        if (isset(Harness::$facts['reception'])) {
            return;
        }
        $email = 'amy@example.test';
        $password = 'harbour-biscuit-violet-73';
        if (Db::val('SELECT id FROM `user` WHERE email = :e', ['e' => $email]) === null) {
            Db::insert('user', [
                'public_id' => \KD\Core\Ulid::new(), 'name' => 'Amy', 'email' => $email, 'role' => 'reception',
                'password_hash' => \KD\Auth\Passwords::hash($password), 'password_changed_at' => Clock::db(),
                'active' => 1, 'created_at' => Clock::db(), 'updated_at' => Clock::db(), 'updated_by' => 'system',
            ]);
        }
        Harness::$facts['reception'] = ['email' => $email, 'password' => $password];
    }

    public static function nextPhone(): string
    {
        return '+447700900' . str_pad((string)self::$phone++, 3, '0', STR_PAD_LEFT);
    }

    /** A signed-in staff client ('owner' or 'amy'), re-signed in when idle or old. */
    public static function staff(string $who): Client
    {
        $now = Harness::$now->getTimestamp();
        $s = self::$staff[$who] ?? null;
        if ($s !== null && $now - $s['last'] < 20 * 60 && $now - $s['login'] < 11 * 3600) {
            self::$staff[$who]['last'] = $now;
            return $s['client'];
        }
        $c = new Client();
        if ($who === 'owner') {
            $o = Harness::$facts['owner'];
            $r = $c->login($o['email'], $o['password'], $o['totp']);
            self::sync(); // login() moved the clock on by 31 s for a fresh TOTP step
        } else {
            $r = $c->login(Harness::$facts['reception']['email'], Harness::$facts['reception']['password']);
        }
        if ($r->status !== 200) {
            throw new \RuntimeException("$who could not sign in: $r");
        }
        $now = Harness::$now->getTimestamp();
        self::$staff[$who] = ['client' => $c, 'login' => $now, 'last' => $now];
        return $c;
    }

    public static function forget(string $who): void
    {
        unset(self::$staff[$who]);
    }

    /** A Claude call with a fresh Idempotency-Key (or the one given). */
    public static function claude(string $method, string $path, ?array $body = null, ?string $key = null): Resp
    {
        $c = new Client();
        $c->sendOrigin = false;
        $h = ['Authorization' => 'Bearer ' . Harness::$facts['claude_token']];
        if ($method !== 'GET') {
            $h['Idempotency-Key'] = $key ?? ('test:' . bin2hex(random_bytes(8)));
        }
        return $c->req($method, $path, $body, $h);
    }

    /**
     * A waiting Dentally job for a lead (test set-up): Claude may read someone's details only while one exists (B8).
     * Returns the outbox row id.
     */
    public static function dentallyJob(array $lead, string $action = 'push_dentally'): int
    {
        $pub = \KD\Core\Ulid::new();
        return Db::insert('outbox', [
            'public_id' => $pub, 'lead_id' => (int)$lead['id'], 'action' => $action, 'payload_json' => '{}',
            'idempotency_key' => 'test:' . $pub, 'created_at' => Clock::db(), 'created_by' => 'system', 'not_before' => Clock::db(), 'status' => 'queued',
        ]);
    }

    public static function userId(string $email): int
    {
        return (int)Db::val('SELECT id FROM `user` WHERE email = :e', ['e' => $email]);
    }

    public static function amyId(): int
    {
        return self::userId(Harness::$facts['reception']['email']);
    }

    public static function ownerId(): int
    {
        return self::userId(Harness::$facts['owner']['email']);
    }

    /**
     * A synthetic lead created in-process, with column overrides.
     * @param array<string,mixed> $over
     * @return array<string,mixed>
     */
    public static function lead(array $over = []): array
    {
        $now = Clock::now();
        $name = $over['name'] ?? ('Test Person ' . self::$phone);
        $phone = array_key_exists('phone', $over) ? $over['phone'] : self::nextPhone();
        $email = $over['email'] ?? null;
        unset($over['name'], $over['phone'], $over['email']);
        [$first, $last] = Leads::splitName($name);
        $row = [
            'source' => 'facebook', 'signed_up_at' => Clock::db($now->modify('-3 days')), 'name' => $name, 'first_name' => $first,
            'name_norm' => Text::nameNorm($name), 'postcode' => 'KY1 2XX', 'postcode_key' => 'KY12XX', 'form_people' => 1, 'form_who_for' => 'adult',
            'consent_source' => 'meta_form', 'consent_at' => Clock::db($now->modify('-3 days')),
            'stage' => 'tocall', 'stage_entered_at' => Clock::db($now->modify('-1 day')),
            'next_step_type' => 'ring', 'next_step_at' => Clock::db($now->modify('-1 hour')), 'next_step_source' => 'rule',
            'first_email_sent_at' => Clock::db($now->modify('-3 days')),
        ] + ContactIndex::phoneColumns($phone) + ContactIndex::emailColumns($email);
        if ($phone === null) {
            $row['phone_type'] = 'unknown';
        }
        foreach ($over as $k => $v) {
            $row[$k] = $v;
        }
        return Leads::create($row, $first, $last, $phone);
    }

    /** Set columns directly (test set-up only, not audited). */
    public static function set(array $lead, array $cols): array
    {
        if (array_key_exists('name', $cols)) {
            // The name is stored encrypted (M40): its plain keys become the stored columns for this row.
            $name = (string)$cols['name'];
            $first = isset($cols['first_name']) ? (string)$cols['first_name'] : null;
            unset($cols['name'], $cols['first_name'], $cols['name_norm']);
            $cols += \KD\Domain\Names::leadColumns($name, (string)$lead['public_id'], $first);
        }
        Db::update('lead', \KD\Domain\FreeText::row('lead', $cols), 'id = :id', ['id' => (int)$lead['id']]);
        return Leads::byId((int)$lead['id']);
    }

    /**
     * SQL that takes a current schema back to the layout from before 0017 (plain, NOT NULL lead names, plain person
     * names, no *_enc / name_hmac), and forgets 0017/0018: the starting point of the names update path.
     * @return list<string>
     */
    public static function preNamesSql(): array
    {
        return [
            'ALTER TABLE `lead` DROP COLUMN name_enc, DROP COLUMN first_name_enc, DROP COLUMN name_hmac,
                ADD COLUMN name VARCHAR(160) NOT NULL AFTER signed_up_at, ADD COLUMN first_name VARCHAR(80) NOT NULL AFTER name,
                ADD COLUMN name_norm VARCHAR(160) NOT NULL AFTER first_name, ADD KEY ix_lead_name (name_norm)',
            "ALTER TABLE person DROP COLUMN first_name_enc, DROP COLUMN last_name_enc, DROP COLUMN name_hmac,
                ADD COLUMN first_name VARCHAR(80) NULL AFTER sort_order, ADD COLUMN last_name VARCHAR(80) NULL AFTER first_name,
                ADD COLUMN name_norm VARCHAR(160) NOT NULL DEFAULT '' AFTER last_name, ADD KEY ix_person_name (name_norm)",
            "DELETE FROM schema_migration WHERE version IN ('0017_name_enc', '0018_drop_plain_names')",
        ];
    }

    /**
     * SQL that takes a current schema back to what the live site had on 6 Dec (migrations up to 0015): no bound-field
     * re-seal record (0016), and none of the redesign's columns or seeds (0020-0023). Use with preNamesSql() for the
     * names, and delete the re-seal marker file (Crypto::resealMarkerPath) of that database too.
     */
    public static function pre0016Sql(): array
    {
        return [
            'ALTER TABLE `lead` DROP COLUMN family_more_asked_at, DROP COLUMN family_more_answer, DROP COLUMN other_practice_enc',
            'ALTER TABLE person DROP COLUMN relationship, DROP COLUMN phone_same, DROP COLUMN phone_enc, DROP COLUMN phone_hmac',
            "DELETE FROM template WHERE template_key IN ('S1F', 'Q_DELETE', 'S3N')",
            "DELETE FROM schema_migration WHERE version IN ('0016_bind_field_encryption', '0020_find_family', '0021_find_family_seed', '0022_other_practice', '0023_family_question_seed')",
        ];
    }

    public static function fresh(array $lead): array
    {
        return Leads::byId((int)$lead['id']);
    }

    /** A synthetic weekly rota row. */
    public static function shift(int $userId, int $weekday, string $start, string $end): void
    {
        Db::insert('shift_pattern', [
            'user_id' => $userId, 'weekday' => $weekday, 'start_time' => "$start:00", 'end_time' => "$end:00",
            'valid_from' => '2026-11-01', 'valid_to' => null, 'created_at' => Clock::db(), 'updated_at' => Clock::db(), 'updated_by' => 'system',
        ]);
    }

    public static function display(string $e164): string
    {
        return (string)Phone::display($e164);
    }
}
