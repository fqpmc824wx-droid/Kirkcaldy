# Patient names encrypted at rest: implementation design

Status: **built and tested, 6 Dec 2026** (CONTRACT M40; the tests are `api/tests/test_99n_names.php`). Where the build differs from this design it says so in M40 (e.g. backfill `remaining` counts only the steps that could run, so an install from before 0013 does free text first; the backfill verify hook is `Backfill::$beforeVerify`, test-only). Originally: design, 6 Dec 2026. Branch `crm-names-enc`. Implements plan item S2 (names only) of
`docs/SECURITY-HARDENING-PLAN-2026-11-17.md` (finding V12). Postcodes, `birth_year` and staff names are out of scope
(section 13).

> **Integration note (6 Dec, branch `crm-integrate`).** This design was built on its own branch next to the red-team
> fixes (R1–R13, CONTRACT M39), which independently introduced a `0x03` format for *bound* personal columns
> (`Crypto::BOUND`, `Crypto::sealField/openField`, subkey `enc:field-v3`, migration `0016_bind_field_encryption`).
> When the two were merged, names were moved onto that one scheme and this branch's own `0x03`/`0x04` "name" format
> (subkey `enc:name`, associated data `kd-name-v1:…`, `Crypto::encryptName/decryptName`) was deleted; it was never
> deployed, so there is nothing to convert. What changed against the text below:
> - **Migrations are 0017 (`0017_name_enc`) and 0018 (`0018_drop_plain_names`)**, after 0016's re-seal (the numbers
>   below are already the new ones). The decision is CONTRACT **M40** (M39 is the red-team row).
> - **Format:** the name columns are listed in `Crypto::BOUND` and `Crypto::NAMES`. They are sealed by
>   `Crypto::sealField(table, column, public_id, name)` = `0x03 || nonce(24) || XChaCha20-Poly1305-IETF(sodium_pad(name, 64),
>   "kd-field-v3\0{table}\0{column}\0{public_id}", nonce, encSubkey('enc:field-v3'))`, the same key, associated data
>   and row key convention as every other bound column; only the name columns are padded.
> - **Rules kept:** a name only opens in its own table, column and row; `Crypto::decrypt()` refuses `0x03`, so a name
>   never opens through the generic notes path; a `0x01` value in a name column is refused always (not only after
>   0016's re-seal), and 0016's re-seal skips the name columns. `name_hmac` stays on its own blind-index key
>   (`blind:name`).
> - **No ambiguity between schemes:** `0x01` = secretbox (keys.enc, unbound), `0x02` = Meta secrets (own column and
>   subkey), `0x03` = bound (table+column+row in the associated data); there is no `0x04`.
> - **Backfill:** the "upgraded" pass now only rewrites rows whose `name_hmac` is stale (there is no older name format).
> - **Order on a live update from 0015:** `migrate.php` applies 0016 (re-seal), 0017 (adds the name columns) and waits at
>   0018 (exit 3); `cron.php backfill` writes bound name values; `migrate.php` again applies 0018 and every later
>   migration.

The approach copies B2 (migrations 0013/0014, `KD\Domain\FreeText`, `KD\Cron\Backfill`) step for step. The app works
in every schema state. The plain columns are dropped only after a backfill has encrypted every value, and the
migration that drops them waits (exit 3) until then.

---------------------------------------------------------------------------------------------------------------------

## 1. What holds a person's name today

### 1.1 Columns (from `grep` of app/migrations and the live schema)

| Table.column | Type today | Written by | Fate |
|---|---|---|---|
| `lead.name` | VARCHAR(160) NOT NULL | create/upsert/import/refresh/Practice Patient; erase writes `(erased)` | -> `lead.name_enc`, dropped in 0018 |
| `lead.first_name` | VARCHAR(80) NOT NULL | the same (always `Leads::splitName(name)[0]`) | -> `lead.first_name_enc`, dropped in 0018 |
| `lead.name_norm` | VARCHAR(160) NOT NULL, KEY ix_lead_name | the same (`Text::nameNorm(name)`) | -> `lead.name_hmac` (exact) + PHP-computed norm; dropped in 0018 |
| `person.first_name` | VARCHAR(80) NULL | Leads::create, Details::save/write, Sync import/refresh, Practice Patient seed/reset; erase writes NULL | -> `person.first_name_enc`, dropped in 0018 |
| `person.last_name` | VARCHAR(80) NULL | the same | -> `person.last_name_enc`, dropped in 0018 |
| `person.name_norm` | VARCHAR(160) NOT NULL DEFAULT '', KEY ix_person_name | the same | -> `person.name_hmac` + PHP-computed norm; dropped in 0018 |
| `lead.alt_contact_name` | already `alt_contact_name_enc` (0013/0014) | FreeText | unchanged (it stays on the generic key; see 13) |

Already encrypted, or not a column, so no schema change:
- `audit_value.before_enc/after_enc`: `name`, `first_name`, `last_name`, `name_norm` are `Audit::PERSONAL_FIELDS`, so
  they are stored only encrypted and deleted by `Audit::eraseValues`. `audit.before_json/after_json` hold only value hashes.
- `person.proposed_enc`: details waiting for Dentally, including names. `flag.text_enc`, `activity.text_enc`,
  `activity.undo_enc` (whole-row snapshots, so names too), `outbox.body_enc`, `idempotency.response_enc`,
  `claude_run.errors_enc`, `meta_event.payload_enc`: all encrypted already. Erase scrubs the ones that can name her.
- `outbox.payload_json`: non-personal by design. The Dentally push payload (with names) is rendered when Claude claims
  it (`Outbox::dentallyPayload`) and is never stored.
- `change_log.fields_json`: names never enter it (`Leads::FEED_NAME_ONLY` records only "name changed").
- Cached Dentally display names: none are stored. Dentally ids only (`person.dentally_patient_id`).
- `meta_lead_intake`: ids, statuses and mapped field *keys* only.

Not patients, so out of scope: `user.name` (staff, S4), `blocked_term.term` (the owner's list of blocked words),
`meta_asset.name` (Facebook pages and forms), `template.name`, `api_token.name`, `rule.name`.

### 1.2 PHP read, write, search, sort and match sites

**Writes (each must go through the new `Names` helpers):**
- `Domain/Leads.php` `create()` (lead row plus the main person insert, l.194-209) and `update()` (when a caller sets `name`).
- `Domain/Signups.php:268-272` create (`name`, `first_name`, `name_norm`).
- `Controllers/PeopleController.php:345-352` Add someone.
- `Controllers/SyncController.php:671-674` import create, `:749-760` import person update/insert (main
  `Db::update('person')`, member `Db::insert('person')`), `:929-936` refresh lead name (`Leads::update`),
  `:1280-1290` refresh adds a family member.
- `Domain/Details.php:196-210` adds a member (`Db::insert('person')`), `:347-372` `write()` (first/last plus
  `name_norm`, `Db::update('person')`).
- `Domain/PracticePatient.php:30-75` seed (lead plus person), `:104` reset (raw SQL
  `UPDATE person SET first_name='Practice', last_name='Patient', name_norm='practice patient'`).
- `Domain/Erase.php` `PLAN` (lead `name`/`first_name` = TOMBSTONE, `name_norm` = ''; person first/last NULL, norm '').
- `Domain/Undo.php` restores raw columns from the snapshot (`Db::update('person')`, `Leads::update`).
- Test kit: `tests/lib/DomainKit.php:151-171` `Kit::lead()`, `tests/lib/MetaKit.php`.

**Reads of a plain name from a row:**
- Whole-row loaders (`SELECT *`): `Leads::find/byId`; `Household::persons/hydrate` (`personsOf`); `Lists::load`
  (`Lists.php:46`); `Queue.php:41`; `HomeController.php:109` (call-backs); `Cron/Jobs.php:216, 288` (missed
  call-back / retention flags, `Household::initials($l['name'])`); `Stats.php:212, 273`; `Signups.php:169-180, 289`;
  `SyncController.php:220` (dentally error initials), `:607`, `:739`; `PeopleController.php:774, 850, 862, 880, 1026`;
  `PrivacyController.php:42, 68`; `HomeController.php:448`; `Erase.php:220, 396, 408, 411`; `Meta/Erasure.php:59`
  (ids only); `PracticePatient.php:89`; `Details.php:210`.
- Partial selects naming a column: `Views.php:388` (`SELECT public_id, name`, the flag card); `Stats.php:155`
  (`l.name`, missed call-backs); `Queue.php:305` (`SELECT name, next_step_at`); `Rules.php:282` (`$cols` contains
  `name`); `Details.php:410` (`p.first_name, p.last_name, l.name AS lead_name`); `Erase.php:234`
  (`SELECT public_id, first_name, last_name FROM person`).
- Consumers of the hydrated row (no change needed once rows are hydrated): `Views::leadRow` (name, first_name,
  initials), `Views::person`, `Views` queued text (`first_name`), `Templates.php:75, 86` (`{first}`, `{last}`),
  `Texts.php:119`, `Script.php`, `MessageController.php:102`, `Outbox::dentallyPayload` (first/last to Claude),
  `Household::named/personNeeds/needs` (`first_name` empty or not), `Lists.php:106`, `Stats.php:218`,
  `SyncController::lead/claudeLead` (`/api/v1/leads/{id}`), `Meta/Capi.php:128` (test-lead regex on name),
  `Erase::export` (`contactPart`, `personPart`), `PrivacyController` typed confirmation.

**Search:** `PeopleController::searchIds` l.250-259: `name_norm LIKE 'q%' OR LIKE '% q%'` on lead and person (word
prefix of the phrase; "Sarah Mur" and "Mur" both find "Sarah Murray"). Used by `POST /api/search` (limit 20) and
`POST /api/people {q}` (limit 500).

**Sort:** `PeopleController.php:135`, `strcmp(name_norm)` in PHP over `Lists::load` rows. It is already in PHP.

**Exact matching / duplicates:**
- `Rules::duplicateMatches` l.290-291: `name_norm = :n AND postcode_key = :p` (R18 "same name and postcode").
- `Details::checkNameDobDuplicates` l.411-415: `p.dob_hmac = :h AND p.name_norm = :n` (409 duplicate).
- `Signups::fillBlanks` l.372: `nameNorm(new) !== $lead['name_norm']` -> details_differ flag (PHP).
- `SyncController::refreshOne` l.929 (`$name !== $lead['name']`), l.1152-1178 (persons matched in PHP on
  `name_norm`/dob/role over `Household::personsOf`).
- `PrivacyController::erase/confirm` l.39-55, 79, 122: typed name compared with `nameNorm` in PHP.

**Erasure:** `Erase::PLAN`, `Erase::valuesOf` (reads plain names to scrub idempotency/run errors), `Erase::member`
(full name of the member), `Erase::fullNames`.

### 1.3 The tool and the web app

- `crm/tools/import_from_prototype.py`: reads the prototype export (a local file) and sends plain names over HTTPS to
  `/api/v1/import`. Its only name logic is local: `norm_name()` drops duplicate family members inside one export
  (l.521-530). It never reads names back from the server (results are ref/id/result/warning codes) and never prints
  them. **No functional change.** Server-side duplicate handling (refresh person matching, R18) is in PHP.
- `crm/web`: shows `name`, `first_name`, `initials`, persons' `first_name`/`last_name` exactly as the API returns
  them. Search, sort (`sort=name`) and filtering are all server-side (`api.people`, `api.search`). **No code change**:
  the API shapes stay byte-for-byte the same.

---------------------------------------------------------------------------------------------------------------------

## 2. Cryptography

### 2.1 Encryption: the bound format 0x03 (see the integration note at the top)

```
blob = 0x03 || nonce(24) || XChaCha20-Poly1305-IETF(sodium_pad(plain, 64), ad, nonce, K)   (libsodium aead_xchacha20poly1305_ietf)
K    = Crypto::encSubkey('enc:field-v3')  = HMAC-SHA256(keys.enc, "kd-v1:enc:field-v3")   (shared with every bound column)
ad   = "kd-field-v3\0{table}\0{column}\0{row public_id}"
```

- **Bound to its row and column:** someone with database access only cannot swap two people's names, move a last name
  into a first-name column, or copy a phone value into a name column, without the tag failing. Every writer knows the
  public_id before it inserts (`Leads::create` sets it first; every person insert sets `public_id`), and Undo restores a
  blob to the same row. Merges never move a name blob and a row's public_id never changes.
- `Crypto::decrypt()` refuses 0x03 (version check), so a name blob can never be opened through the generic path or
  shown as a "note"; `Crypto::openField` refuses 0x01 in a name column.
- API in `Core/Crypto.php`: `sealField` / `openField` / `openRow` (with `NAMES` deciding the padding), and
  `nameIndex(?string $full): ?string`, which is `blindIndex('name', Text::nameKey($full))`, or null when the key is ''
  (see §14: `nameKey` is a fixed table, never intl).

### 2.2 Blind index: one exact-match HMAC per row

`name_hmac BINARY(32) = HMAC-SHA256(K_blind_name, nameKey(full name))`, with
`K_blind_name = HMAC-SHA256(keys.hmac, "kd-v1:blind:name")` (the existing `Crypto::subkey('blind:name')`).

- Lead: full name = `lead.name`. Person: `trim(first . ' ' . last)`. One purpose for both tables, so a future "is this
  main person already a member elsewhere?" check can compare across tables.
- Used only for exact equality in SQL: R18 same name and postcode, the name+DOB 409, and (during the window, with a
  plain fallback) the same checks. It reveals only what `phone_hmac`/`email_hmac` already reveal: two rows hold the same
  normalised name.
- Removed on erasure (Erase::PLAN sets it NULL).

### 2.3 Search: decrypt and scan, no partial-name index (the decision)

Partial-name search ("Sarah Mur", "Mur", "sar") keeps exactly today's semantics: a query of 2 or more normalised
characters matches a lead if its normalised full name, or the normalised full name of any living person on it, starts
with the query or contains " " + query. It is implemented the way B3 replaced `phone_gram`: the names of live leads
and persons are decrypted and compared in PHP.

Options considered:

| Option | What a database-only reader learns | Search quality | Verdict |
|---|---|---|---|
| A. Decrypt-and-scan (as `ContactIndex::searchDigits`) | `name_hmac` equality only; the blob length says nothing below 64 bytes (padded, §14). Postcode and `birth_year` are still plain (the rest of S2), and with name equality they narrow who someone may be | today's, plus apostrophe, hyphen, Mc/Mac and ł/ø/ß variants (§14) | **chosen** |
| B. Keyed HMAC per whole token (`name_token` table) | which rows share a first name or surname, and how often (frequency analysis: "Smith", "Sarah") | whole words only; "Mur" needs a scan anyway | rejected for now |
| C. Keyed HMAC of short prefixes (2-4 letters) | much more: prefix co-occurrence links nearly all rows, and the small prefix domain allows ranking guesses | as today | rejected: the same mistake as phone_gram (V13) |
| D. Deterministic encryption of the name | full equality and frequency of every name | exact only | rejected |

Cost of A: about 340 leads and 600 persons today, well under 5,000 leads for the life of the waiting list.
Decrypting one XChaCha20-Poly1305 blob of under 200 bytes costs a few microseconds, so a search scans about 1,000
blobs in a few milliseconds. A cap of `SCAN_CAP = 20000` rows per table (as B3) bounds the worst case. The per-session
read bucket (B8, `ReadGuard`) already limits how often search runs. **Trade-off:** search gets slower in proportion
to the list size. If the list ever passes about 20,000 rows, option B (whole tokens only, as a prefilter, then a scan
of the candidates) is the documented next step. CONTRACT records it as a decision.

### 2.4 Sort A-Z

Already in PHP (`usort` on `name_norm`). `name_norm` becomes a computed key on the hydrated row
(`Text::nameNorm(name)`), so `strcmp` order is unchanged. The list is at most 5,000 rows and already fully loaded by
`Lists::load`.

---------------------------------------------------------------------------------------------------------------------

## 3. Schema and migrations

### 3.1 0017_name_enc.php (stage 1: add, make plain nullable). SQL only, guarded by information_schema, re-run is a no-op

```
ALTER TABLE `lead`
  ADD COLUMN name_enc       VARBINARY(1024) NULL AFTER name,
  ADD COLUMN first_name_enc VARBINARY(512)  NULL AFTER first_name,
  ADD COLUMN name_hmac      BINARY(32)      NULL AFTER name_norm,
  ADD KEY ix_lead_name_hmac (name_hmac),
  MODIFY name       VARCHAR(160) NULL,          -- so new writes can store NULL in the plain column
  MODIFY first_name VARCHAR(80)  NULL,
  MODIFY name_norm  VARCHAR(160) NULL;
ALTER TABLE person
  ADD COLUMN first_name_enc VARBINARY(512) NULL AFTER first_name,
  ADD COLUMN last_name_enc  VARBINARY(512) NULL AFTER last_name,
  ADD COLUMN name_hmac      BINARY(32)     NULL AFTER name_norm,
  ADD KEY ix_person_name_hmac (name_hmac),
  MODIFY name_norm VARCHAR(160) NULL DEFAULT NULL;
```
Sizes: 160 characters x 4 bytes + 41 bytes of overhead = 681 (< 1024), and 80 x 4 + 41 = 361 (< 512). Each ADD is
skipped when the column exists, and each MODIFY only when the column still exists and is NOT NULL (read
`IS_NULLABLE`). The doc block follows 0013's: what, why, the three states, and "run `php app/cron.php backfill`".

### 3.2 0018_drop_plain_names.php (stage 2: wait, then drop)

- For each plain column that still exists (`lead.name`, `lead.first_name`, `lead.name_norm`, `person.first_name`,
  `person.last_name`, `person.name_norm`), require its `_enc`/`name_hmac` partner (otherwise RuntimeException:
  "0017 must run first").
- `$left` = number of rows where any of those plain columns IS NOT NULL. Also **`$lost`** = live leads
  (`erased_at IS NULL`) with `name_enc IS NULL`. This must be 0 because every live lead has a name, so a row with no
  ciphertext means a backfill bug. Both must be 0, or it throws `KD\Core\MigrationWaiting("$left saved names are still
  in plain text. Run php app/cron.php backfill, then php app/migrate.php again.")`, and migrate.php exits 3 without
  recording it. If `$lost > 0`, it waits with the message "N sign-ups have no encrypted name: do not drop; tell Claude."
- Then `ALTER TABLE lead DROP COLUMN name, DROP COLUMN first_name, DROP COLUMN name_norm` (`ix_lead_name` goes with
  its column), and the same for person (`ix_person_name` goes too). A re-run after the drop is a no-op.

Migration numbers: 0017 and 0018 come next after 0015_access_erasure. Neither number is used on any other branch
(checked: migrations end at 0015). Fresh installs run 0001…0018 in one go: 0017 adds the columns on empty tables,
0018 finds nothing to wait for and drops, so a fresh install never has plain name columns.

### 3.3 Schema helpers (`Core/Schema.php`)
- `namesEncReady(): bool` means `hasColumn('lead','name_enc')` (0017 has run).
- `namesPlainExists(): bool` means `hasColumn('lead','name')` (0018 has not run).
- Both are memoised per request like `freeTextEncReady/PlainExists`, and reset by `Schema::reset()`.

### 3.4 The three states (as FreeText)

| State | Writes | Reads | Exact match SQL |
|---|---|---|---|
| before 0017 (the minute between unpacking and migrate.php) | plain `name`, `first_name`, `name_norm` / person first, last, norm (as today) | plain | `name_norm = :n` (as today) |
| after 0017, before 0018 | `*_enc` + `name_hmac`; the plain columns set to **NULL** in the same statement | `*_enc`, else the plain column (not yet backfilled) | `(name_hmac = :h OR (name_hmac IS NULL AND name_norm = :n))` |
| after 0018 | `*_enc` + `name_hmac` | `*_enc` | `name_hmac = :h` |

---------------------------------------------------------------------------------------------------------------------

## 4. The `Names` class (`app/src/Domain/Names.php`, new)

FreeText's twin for names. Every reader and writer goes through it, so callers keep using the plain keys `name`,
`first_name`, `last_name`, `name_norm` on rows.

```php
final class Names
{
    public const LEAD   = ['name' => 'name', 'first_name' => 'first name'];     // plain key => on-screen label
    public const PERSON = ['first_name' => 'first name', 'last_name' => 'last name'];
    public const PLAIN  = ['lead' => ['name', 'first_name', 'name_norm'], 'person' => ['first_name', 'last_name', 'name_norm']];
    public const STORED = ['lead' => ['name_enc', 'first_name_enc', 'name_hmac'], 'person' => ['first_name_enc', 'last_name_enc', 'name_hmac']];


    /** A lead row with plain name, first_name and name_norm filled in (idempotent: marks '_names'). */
    public static function lead(array $row): array;
    /** @param list<array> $rows */ public static function leads(array $rows): array;
    /** A person row with plain first_name, last_name and name_norm filled in (idempotent). */
    public static function person(array $row): array;
    public static function persons(array $rows): array;

    /** Columns to write for a lead's name in the current schema state (first defaults to splitName). */
    public static function leadColumns(string $name, string $publicId, ?string $first = null): array;
    /** Columns to write for a person's name (both parts: pass the current one for an unchanged part). */
    public static function personColumns(?string $first, ?string $last, string $publicId): array;
    /** $row with plain name keys replaced by the stored columns (for Db::insert / Db::update). */
    public static function leadRow(array $row): array;      // needs $row['public_id']
    public static function personRow(array $row): array;    // needs $row['public_id']

    /** SQL select list for a partial lead query: "l.id, l.public_id, l.erased_at, l.name_enc, l.first_name_enc" (+ ", l.name, l.first_name" while plain exists). */
    public static function leadCols(string $alias = ''): string;
    public static function personCols(string $alias = ''): string;

    /** SQL fragment + params for exact name equality in the current state (see 3.4). */
    public static function matchSql(string $alias, string $full): array;   // [sql, params]

    /** Live lead ids whose name or a living person's name matches $q (section 2.3), newest first. */
    public static function search(string $q, int $limit): array;

    public static function isLeadField(string $k): bool;      // name | first_name | name_norm
}
```

Hydration rules for `lead()` and `person()`:
1. Already hydrated (`_names` set): returned as is.
2. Lead with `erased_at !== null`: `name = first_name = Erase::TOMBSTONE`, `name_norm = ''`. Person erased:
   first/last null, norm ''.
3. `*_enc` present: decrypted with `Crypto::decryptName(blob, ad(table, col, public_id))` inside
   `Views::safely(..., 'name' | 'first name' | 'last name', leadId)`. A blob that fails shows `(unreadable)` and raises
   the one owner flag `unreadable` (V17), the same as the notes.
4. Else the plain column if it still exists (not yet backfilled). Else '' for lead name, null for person parts.
5. `lead.first_name` with no value falls back to `Leads::splitName(name)[0]`. `name_norm = Text::nameNorm(...)`,
   computed and never stored.
6. **Never logs a name.** `Views::safely` logs `{field, lead_id}` only.

Writer rules for `leadColumns()` / `personColumns()`:
- before 0017: `['name'=>…, 'first_name'=>…, 'name_norm'=>nameNorm]` (and the same for a person), exactly as today.
- after 0017: `name_enc`, `first_name_enc`, `name_hmac` (`Crypto::nameIndex`). While plain columns exist, they are
  also set to `NULL`, never keeping a plain copy next to the ciphertext. A person with no name gets `*_enc = NULL`
  and `name_hmac = NULL`.

---------------------------------------------------------------------------------------------------------------------

## 5. Changes, file by file

### 5.1 Core
- `Core/Crypto.php`: `encryptName`, `decryptName`, `nameIndex`; doc comment (2.1).
- `Core/Schema.php`: `namesEncReady`, `namesPlainExists` (3.3).
- `Core/Audit.php`: add `name_enc`, `first_name_enc`, `last_name_enc`, `name_hmac` to `PERSONAL_FIELDS` (they
  never reach the audit as values because Leads::update skips binary columns, but they are classified on purpose).

### 5.2 Domain
- `Leads.php`:
  - `find()`/`byId()` return `Names::lead($row)`.
  - `create()`: `FreeText::row('lead', Names::leadRow($row))` after `public_id` is set. The main person insert uses
    `Names::personColumns($mainFirst, $mainLast, $personPub)`.
  - `update()`: `Names::isLeadField` keys (callers send `name`, optionally `first_name`, `name_norm`) are compared
    with the hydrated value and written through `Names::leadColumns`. Audit before/after keep the **plain** values
    under `name`/`first_name` (encrypted into audit_value as now).
  - Add `name_enc`, `first_name_enc`, `name_hmac` to `BINARY` and `FEED_NAME_ONLY`. The feed still says
    `changed: ["name"]` (the existing `preg_replace` strips `_enc|_hmac|_norm`).
- `Household.php` `hydrate()`: `Names::person($r)` first (all person loaders use it).
- `Lists.php:46`, `Queue.php:41`, `Stats.php:212, 273`, `Signups.php:169-180, 289`, `Erase.php:220, 396, 408, 411`,
  `PracticePatient.php:89`: wrap with `Names::lead(s)` / `Names::persons`.
- `Queue.php:305`, `Stats.php:155`, `Views.php:388`, `Rules.php:282`: select `Names::leadCols()` instead of `name`,
  then hydrate. (`Rules` needs `public_id` and `name_enc` for the AD.)
- `Rules.php:290-291` R18: `name_hmac = :h AND postcode_key = :p` via `Names::matchSql('', $lead['name'])`; the guard
  becomes `$lead['name_norm'] !== ''` on the hydrated row.
- `Details.php`:
  - `:196-210` add a member: `Names::personColumns($first, $last, $pub)`.
  - `:347-372` `write()`: the `first_name`/`last_name` cases go to `Names::personColumns(new ?? current, new ?? current, $row['public_id'])`.
    The `name_norm` line goes.
  - `:404-415` `checkNameDobDuplicates`: `p.dob_hmac = :h AND <Names::matchSql('p', $full)>`, selecting
    `Names::personCols('p')` and `p.lead_id`, then `Names::person()`. The other lead's name comes from
    `Leads::byId((int)$r['lead_id'])['name']`, because the lead blob is bound to the lead's public_id and the join
    would need two ADs.
- `Signups.php:268-272` create: drop `first_name`/`name_norm` from the row; keep `name` (Names::leadRow inside
  `Leads::create`). `:372` compares against the hydrated `name_norm` (no change once hydrated).
- `PracticePatient.php` seed: through `Leads::create`-style `Names::leadRow`/`personRow`. `:104` reset: replace
  the raw `first_name=… name_norm=…` SQL with `Db::update('person', Names::personColumns('Practice', 'Patient', $pub) + […])`.
- `Erase.php`:
  - `PLAN['lead']`: add `name_enc => null, first_name_enc => null, name_hmac => null`. The plain `name` and
    `first_name` become `null` (they are nullable after 0017; before 0017 they keep the TOMBSTONE because they are
    NOT NULL, so `blank()` picks the value by `Schema::namesEncReady()`). `name_norm => null` (or '' before 0017).
  - `PLAN['person']`: add `first_name_enc`, `last_name_enc`, `name_hmac` => null; plain `name_norm` => null after 0017.
  - `valuesOf()`: hydrate leads (`Names::lead`) and persons (`Names::personCols` + `Names::person`) **before** the
    blanking (it already runs first), so idempotency and run-error scrubbing still match her full name.
  - `member()`: the caller passes a hydrated person (PrivacyController), so `first_name`/`last_name` are plain.
  - `export()`: `personPart` over `Names::persons(...)`; `contactPart` reads the hydrated `$l['name']`.
  - The existing test "every *_enc and *_hmac column is in PLAN or NOT_ABOUT_A_SIGN_UP" covers the new columns.
- `Undo.php`: no change to the snapshot (it copies raw columns; `*_enc`/`*_hmac` are base64'd by `encVal`). Because
  the blobs go back to the same row, the AD still matches. In the ChangeFeed `changed` list, strip `_enc|_hmac` from
  the keys so it says `first_name`, not `first_name_enc`.
- `Outbox.php`, `Templates.php`, `Texts.php`, `Views.php` (leadRow/person/queued), `Household::*`, `Script.php`: no
  change (they read hydrated rows).

### 5.3 Controllers
- `PeopleController.php`:
  - `searchIds()` l.250-259: replace both LIKE queries with `foreach (Names::search($q, 200) as $id)`; the
    postcode, digits, email and Dentally-id branches are unchanged.
  - `create()` l.345-352: drop `first_name`/`name_norm`.
  - l.135 sort: unchanged (hydrated `name_norm`).
  - l.774, 850, 862, 880, 1026: hydrate.
- `SyncController.php`:
  - `importOne` l.671-674: drop `first_name`/`name_norm`; `Leads::create` encrypts. l.739 `$main` via
    `Household::hydrate`. l.749-760: `$set` takes `Names::personColumns($first ?? mainFirst, $last ?? mainLast, $pub)`
    instead of `first_name`/`last_name`/`name_norm`. Audit `import_person` keeps the plain first/last (from `$pp`).
  - `refreshOne` l.929-936: `$name !== $lead['name']` on the hydrated row. If the stored name is `(unreadable)`,
    warn `name_unreadable` and never overwrite. Otherwise `Leads::update($lead, ['name' => $name], …)`.
  - l.1152-1178: no change (in-memory over `Household::personsOf`).
  - l.1280-1290 refresh new member: `Names::personColumns($pp['first_name'] ?? null, $pp['last_name'] ?? null, $pub)`.
  - l.220-238 `dentally()`: person via `Household::hydrate` for the initials.
  - `lead()`/`claudeLead()`: unchanged (Leads::find is hydrated).
- `PrivacyController.php:42, 68`: `Names::persons` / `Names::person` (typed-name confirmation compares in PHP; the
  name typed is never stored or logged).
- `HomeController.php:109, 448`: hydrate.
- `MessageController.php`: unchanged.

### 5.4 Cron and CLI
- `Cron/Backfill.php`: becomes two steps, `free_text` (unchanged) and `names` (new, section 6). `run()` returns the
  free-text keys exactly as now (`status, encrypted, cleared, remaining`, with `remaining` = free text + names) plus
  `'names' => ['status', 'encrypted', 'cleared', 'remaining']`.
  - Status rules: `waiting_for_migration` when either step's encrypted columns are missing, `nothing_to_do` only when
    both steps' plain columns are gone, else `done`.
- `cron.php backfill`: message `"Encrypted N saved notes and M names (…leftover plain copies). Still in plain text: R."`,
  plus "Now run php app/migrate.php again." when R = 0. Exit 1 while R > 0, as now. `Log::write('info',
  'cron_backfill', $r)` holds counts only.
- `migrate.php`: unchanged (0018 throws MigrationWaiting, so exit 3).

### 5.5 Tool, web, docs
- `tools/import_from_prototype.py`: no change. One test added (7.4).
- `web`: no change. Real-API smoke gains a name search (7.5).
- Docs: `CONTRACT.md` new decision **M40** (names encrypted, 0017/0018, backfill, search scan trade-off, A-Z in PHP,
  R18/409 on `name_hmac`, erasure) and a status line at the top; `DESIGN.md` §6 conventions (l.1562 "name_norm kept
  plain" is replaced; Crypto section gains the name columns in BOUND/NAMES and the `blind:name` subkey); `DEPLOY.md` "Updating
  later" runbook for this update (section 8); `README.md` test-DB env vars (section 7.1);
  `docs/SECURITY-HARDENING-PLAN-2026-11-17.md` S2 marked "names done, postcodes deferred".

---------------------------------------------------------------------------------------------------------------------

## 6. Backfill: `php app/cron.php backfill`, step "names"

For `lead`, then `person`, 500 rows per transaction, rows locked:

```
SELECT id, public_id, erased_at, <plain cols>, <enc cols> FROM t
 WHERE (<any plain col> IS NOT NULL) ORDER BY id LIMIT 500 FOR UPDATE
```
For each row:
1. **Erased** (`erased_at IS NOT NULL`) or a lead name equal to `(erased)`: set every plain, `*_enc` and `name_hmac`
   column to NULL. A tombstone is never encrypted. Counted as `cleared`.
2. **`*_enc` already set** (written by new code after 0017): keep the ciphertext, NULL the plain copy (`cleared`).
3. **Otherwise** build `Names::leadColumns(name, public_id, first_name)` / `personColumns(first, last, public_id)`
   (empty strings count as null). **Verify before clearing:** decrypt each new blob with its AD and require
   byte-equality with the source value. On any mismatch, throw: the transaction rolls back, nothing in the batch
   changes, cron exits 1 with "backfill failed: RuntimeException" and no value in the message. Then write the
   ciphertext, the hmac and the plain NULLs in one `UPDATE … WHERE id = :id` (`encrypted`).
- The loop ends when a batch returns fewer than 500 rows. It cannot loop for ever, because every selected row leaves
  the WHERE set.
- No version bump, no audit row, no change-feed row: the value itself does not change (as B2).
- Re-runnable: a second run selects nothing. `remaining()` counts rows with any plain name column still non-NULL
  (0 when 0018 has dropped them).
- It never prints or logs a name: counts only, and exception class names only.

---------------------------------------------------------------------------------------------------------------------

## 7. Tests

### 7.0 Running
```
cd crm/api && KD_TEST_DB_NAME=kd_test_enc KD_TEST_DB_PREFIX=kd_test_enc_ php tests/run.php
cd crm/web && KD_TEST_DB_PREFIX=kd_test_enc_ npm run smoke && npm run build && KD_TEST_DB_PREFIX=kd_test_enc_ node tests/real-api.mjs
cd crm/tools && python3 -m pytest tests   (or python3 -m unittest discover tests)
```

### 7.1 Step 0, before any code: test database overrides (another build uses kd_test_run)
- `tests/lib/Harness.php`:
  - `public static function dbName(): string`, which returns `getenv('KD_TEST_DB_NAME') ?: 'kd_test_run'`.
  - `public static function dbFor(string $suffix): string`, which returns
    `(getenv('KD_TEST_DB_PREFIX') ?: 'kd_test_') . $suffix`.
  - `setup()` calls `recreateDatabase(self::dbName())`, and the config it writes uses it.
- Replace every hard-coded name: `test_10_installer.php:27` ('kd_test_run'), `test_91_meta_leads.php:246`
  (`USE kd_test_run`), `test_05_migrations.php:17,31,35,56,58,69,151,161` ('kd_test_mig', becoming `dbFor('mig')`),
  `test_22_auth_owner_2fa.php:23` ('kd_test_skip'), `apache_check.php:53,160` ('kd_test_apache'),
  `test_97_free_text_search.php` (its own update-path DB, if any). In `web/tests/real-api.mjs:25`, 'kd_test_frontend'
  becomes `(KD_TEST_DB_PREFIX || 'kd_test_') + 'frontend'`.
- Defaults are unchanged. The kd_test MariaDB user already has ALL on `kd_test%`, which matches `kd_test_enc` and
  `kd_test_enc_*`.

### 7.2 New file `tests/test_99n_names.php` (sorts after test_99_hardening)
1. **At rest:** after `Kit::lead(['name' => 'Sarah Murray'])` and a member "Tamsin Murray": no plain name column
   exists (fresh install = after 0018). `name_enc`/`first_name_enc`/`last_name_enc` start with 0x03.
   `Crypto::decrypt()` refuses them. `decryptName` with the right AD gives the names back. A raw `SELECT *` dump of
   lead and person contains no "Sarah", "Murray" or "Tamsin" bytes.
2. **AD binding:** copy lead A's `name_enc` onto lead B. B's page shows `(unreadable)` and raises one `unreadable`
   flag (no crash, no name in the log). Moving `first_name_enc` into `last_name_enc` fails the same way.
3. **Subkey separation:** the 0x03 blob does not open with `keys.enc` directly, and a 0x01 blob does not open with
   `decryptName`.
4. **Search parity:** fixtures "Sarah Murray", "Sara Murdoch", "Mark Sarandon", member "Morag Murray" on another
   lead. Queries "sarah mur", "Mur", "SAR", "murray", "Sárah" (accent), "s" (too short) give the same id sets as the
   old LIKE semantics (the expected sets are hard-coded from the old behaviour). Erased, merged and Practice leads
   are never found. Erased members are not found. `POST /api/search` and `POST /api/people {q}` both return them.
5. **Sort:** `GET /api/people?sort=name` order equals `strcmp(Text::nameNorm)` order over the fixtures, including
   accents and the hyphen/apostrophe cases.
6. **Duplicates:** R18 "same name and postcode" fires on name_hmac (e.g. "sarah  MURRAY" against "Sarah Murray" at
   the same postcode). The name+DOB 409 on Details still fires, and `duplicate_ack` still lets it through.
7. **Erasure:** `Erase::lead` sets `name_enc`, `first_name_enc`, `name_hmac` and the persons' enc/hmac to NULL. The
   row shows `(erased)`. A search for the erased name finds nothing. An R18 check against a new lead with the same
   name and postcode does not match the tombstone. `Erase::member` clears only that member. A re-import of the same
   ref is `skipped` and a refresh says `erased`.
8. **Export:** `Erase::export` shows the plain names (decrypted), and `(unreadable)` for a tampered blob.
9. **Changes API / audit:** a refresh that changes the name writes `change_log` `changed:["name"]` with no value. The
   audit `audit_value` for `name` decrypts to the old and new names. `audit.after_json` holds only hashes.
10. **Undo:** a Details save that renames a member, undone within 10 s, restores the old name (decrypts with the same
    AD) and the old `name_hmac`.
11. **Dentally:** the `push_dentally` claim payload carries the plain first/last names. A Dentally error flag shows
    initials.
12. **Static guard (lint):** under `app/src`, every `SELECT *` / `l.*` / `p.*` from `lead` or `person` is on a list
    of hydrated call sites (file:function), and no SQL string mentions `name_norm`, `l.name`, `p.first_name`,
    `p.last_name` or `first_name FROM`. A new raw read fails the test.
13. **No names in logs:** after the whole suite, `storage/logs/*.log` and the PHP error log contain none of the
    fixture names, and no `Undefined array key "name"`/`"first_name"`/`"last_name"` (missed hydration).

### 7.3 Update path (in test_99n, modelled on test_97 "B2 update path", own DB `dbFor('names')`)
1. Install to the current schema, then rebuild the pre-0017 layout: drop the new columns, restore the NOT NULL plain
   columns, delete the 0017/0018 `schema_migration` rows. Seed 30 leads and 50 persons with plain names via raw SQL,
   including an erased lead with `(erased)`, an erased member, a member with an empty first name, a 160-character
   name, accents and apostrophes.
2. **Update window (code new, schema old):** the app reads and writes plain. Search, sort, R18 and the 409 work.
3. `migrate.php`: `applied 0017_name_enc`, `waiting 0018_drop_plain_names`, exit 3, message "N saved names are still
   in plain text … backfill". After that, new writes go to `*_enc` with plain NULL, old rows still read plain, and
   search, sort and duplicates find both kinds (the matchSql fallback).
4. `cron.php backfill`: exit 0, "Encrypted … names", "Still in plain text: 0". Every plain name column is NULL.
   Each decrypted value equals the seeded one (**no name lost**). Erased rows have no ciphertext. A second run
   changes nothing (same blobs, same versions), and `--print` JSON equals the expected arrays.
5. Inject a mismatch (stub a failing round trip via a test hook, or corrupt the key between encrypt and verify) and
   check that the batch rolls back and the plain values are still there.
6. `migrate.php` again: `applied 0018_drop_plain_names`, exit 0, the plain columns are gone, and the app reads every
   name. Backfill then reports `nothing_to_do` for names.
7. 0018 refuses while a live lead has `name_enc IS NULL` (set one to NULL artificially), even with zero plain values left.

### 7.4 Existing tests to adjust
- `test_97_free_text_search.php`: the allow-list moves `lead.name`, `lead.first_name`, `lead.name_norm`,
  `person.first_name`, `person.last_name` and `person.name_norm` out of `deferred_s2` (postcodes stay). The B2 update
  path now also meets 0017/0018: expect `waiting 0018_drop_plain_names` / exit 3 after 0014 applies, run the backfill
  (names too), and update the `--print` JSON equality to include the `names` key and the total `remaining`.
- `test_98_access_erasure.php:675`: the personal-column list gets the enc/hmac names. `:545` reads the Practice
  Patient name via the API or `Names::lead`, not `SELECT name`.
- `test_91_meta_leads.php:452`: the CHECK on `name <> 'Boom Testcase'` becomes a CHECK on a column that still exists
  (e.g. `CHECK (name_hmac IS NULL OR name_hmac <> <nameIndex('Boom Testcase') as hex>)`). `:470` reads the first
  name via `Names::person`.
- `test_81_import_refresh_safety.php:82`, `test_99_hardening.php:243`: read names via `Names::person`/the API.
- `test_05_migrations.php`: the fresh install has the new columns, no plain name columns, `ix_*_name_hmac` keys,
  0017/0018 applied.
- `test_40_crypto.php`: round trip, AD mismatch, version refusals, and `nameIndex` normalisation (case, accents,
  spaces) for the 0x03 format.
- `tests/lib/DomainKit.php::lead()`, `MetaKit`: drop `first_name`/`name_norm` from the row (Leads::create does it).
  `Kit::set` with name keys goes through `Names::leadRow`.
- Any test that compares `$lead['name_norm']` from a raw row reads the hydrated row instead.

### 7.5 Tool and web
- `tools/tests/test_import_from_prototype.py`: the tool's stdout/stderr and `--report` JSON never contain fixture
  names (dry run, offline and refresh). This guards the "never print names" rule now that the server-side is
  encrypted.
- `web/tests/real-api.mjs`: seed "Sarah Murray" through the API, `search('Sarah Mur')` and `people({sort:'name'})`
  return it in the expected place. `npm run smoke` (mock) is unchanged and must stay green. `npm run build` budget is
  unchanged.

---------------------------------------------------------------------------------------------------------------------

## 8. Live rollout (about 340 real leads), for DEPLOY.md

1. Full backup (DB dump + files), as in DEPLOY "Updating later". Keep it until step 6 has been verified.
2. Upload and unpack the release. Code new, schema old: everything reads and writes plain, and the app works.
3. `php app/migrate.php`: 0017 applies (adds columns, plain nullable), then **exit 3** at 0018 (expected). Names saved
   from now on are encrypted, old ones are read plain, and the app works.
4. `php app/cron.php backfill`: prints counts and "Still in plain text: 0". If not 0, run it again. If it fails, nothing
   is half-done (per-batch transactions). Fix, and re-run.
5. `php app/migrate.php`: 0018 drops the plain columns, exit 0.
6. Health check: People list shows names, search "first name + 2 letters of surname" finds a known person, sort A-Z,
   one person page, and the Settings audit viewer opens. Also `SELECT COUNT(*) FROM lead WHERE erased_at IS NULL AND
   name_enc IS NULL` = 0.

Rollback: before step 3, restore the old code. Between 3 and 5, the old code would show blank names for rows written
or backfilled since step 3, so **roll back only by restoring the step-1 backup**. After 5, the same. DEPLOY says so
in one sentence.

---------------------------------------------------------------------------------------------------------------------

## 9. Erasure: what changes, in one place

- The lead's `name_enc`, `first_name_enc` and `name_hmac`, and every person's `first_name_enc`, `last_name_enc` and
  `name_hmac`, are set to NULL (`Erase::PLAN`). The plain columns are NULL too (before 0018). There is no other name
  index to remove (there is no token table, by design, section 2.3). If one is ever added, it goes in `Erase::DELETE`.
- Screens show `(erased)` from `erased_at` (Names::lead rule 2), not from a stored tombstone.
- Erased people stay erased: matching that could recreate them uses ids (`meta_lead_id`, `sheet_row`, `lead_key`,
  `import_ref`, Dentally ids), all kept on the tombstone. Name matches (R18, the 409, refresh persons) only ever look
  at live rows, and an erased row has no `name_hmac` to match. The refresh still refuses to add a person to a
  household that holds an erased member (`person_not_added_erased`).
- The audit's encrypted name values go via `Audit::eraseValues` (unchanged). Idempotency and run-error scrubbing get
  the decrypted full names from `valuesOf`, read before the blanking.

## 10. Logging

No new log line carries a name. Backfill and migrations log counts. `Views::safely` logs `{field, lead_id}`.
CryptoError messages are fixed strings. The test in 7.2(13) checks the logs after the suite.

## 11. Performance

Per request, hydration costs one AEAD decrypt per name field per row: about 3 x 100 rows on a People page (under
1 ms), and about 5,000 x 2 for a full `Lists::load` (tens of ms at the worst case, about 2 ms today). Search adds one
scan of about 1,000 blobs. No new queries: hydration works on rows already loaded.

## 12. Order of work

0. Harness DB overrides (7.1). Run the suite green on `kd_test_enc`.
1. Crypto + Schema + Names (+ test_40 cases).
2. 0017, writers (5.2/5.3), hydration of every reader, search, matchSql. The suite is green in the "after 0018" state
   (fresh install) and in the "after 0017" state (update-path test).
3. Backfill step + cron message, then 0018.
4. test_99n plus the adjustments in 7.4. Tool and web tests.
5. Docs (CONTRACT M40, DESIGN, DEPLOY, README, plan S2). Rebuild dist/zip only if the release process asks for it.

## 13. Out of scope (stated so nobody assumes otherwise)

- Postcodes (`lead.postcode`, `person.postcode`, `*_postcode_key`) and `person.birth_year`: plan S2's other half,
  not in this change.
- Staff names (`user.name`): S4.
- `lead.alt_contact_name_enc` is a bound column since the red-team fix R3 (0016), not a name column (no padding).
- Key rotation for `enc:field-v3`: same story as every other key (S1).

## Files to change (summary)

New: `app/src/Domain/Names.php`, `app/migrations/0017_name_enc.php`, `app/migrations/0018_drop_plain_names.php`,
`tests/test_99n_names.php`.

Changed (API): `app/src/Core/{Crypto,Schema,Audit}.php`; `app/src/Cron/Backfill.php`; `app/cron.php`;
`app/src/Domain/{Leads,Household,Lists,Queue,Stats,Signups,Rules,Details,Erase,PracticePatient,Views,Undo}.php`;
`app/src/Controllers/{People,Sync,Privacy,Home}Controller.php`.

Changed (tests): `tests/lib/{Harness,DomainKit,MetaKit}.php`; `tests/test_{05,10,22,40,81,91,97,98,99}_*.php`;
`tests/apache_check.php`; `web/tests/real-api.mjs`; `tools/tests/test_import_from_prototype.py`.

Changed (docs): `CONTRACT.md`, `DESIGN.md`, `DEPLOY.md`, `README.md` (and `api/README.md` test env vars),
`docs/SECURITY-HARDENING-PLAN-2026-11-17.md`.

Unchanged: `tools/import_from_prototype.py`, all of `web/src`.

---------------------------------------------------------------------------------------------------------------------

## 14. Review fixes (6 Dec), what changed from the sections above

1. **The match key does not depend on intl.** `name_hmac` is `blindIndex('name', Text::nameKey(full name))`.
   `nameKey` lower-cases with mbstring, folds accented Latin letters and ß→ss, æ→ae, œ→oe, ł→l, ø→o, đ/ð→d, þ→th with a
   fixed table (`Text::FOLD`), drops any other combining mark, removes apostrophes of every kind (`'`, `’`, `‘`, `ʼ`,
   backtick) and turns hyphens and other punctuation into spaces. It never calls `Normalizer`, so the PHP that runs
   `cron.php backfill` (an hPanel cron may use a PHP without intl) writes the same hashes as the web. A test runs
   `nameKey` under `php -n` (mbstring only) and the update-path test runs the backfill that way. `Text::nameNorm`
   (sort order, display) is unchanged.
2. **Equivalences, decided:** R18 "same name and postcode", the name + DOB 409 and the import refresh's same-name
   match treat ß/ss (as MariaDB's `utf8mb4_unicode_ci` did), curly/straight apostrophes, O'Neil/ONeil and
   Smith-Jones/Smith Jones as the same name. A false "possible duplicate" costs a glance; a missed one costs a double
   booking. Mc Donald/McDonald are not folded for matching (only for search).
3. **Search** (PHP only, no index, so it costs nothing at rest) compares on `nameKey` and also finds: the query with
   its spaces ignored ("Mc Donald", "O Neil"), a word after its Mc/Mac ("Donald" finds McDonald), and each query word
   starting a later word in order ("Mary Grey" finds Mary Anne Grey). Never mid-word.
4. **Length is hidden:** the name columns are padded to a multiple of 64 bytes (`sodium_pad`) before they are sealed, so
   any name up to 63 bytes has the same stored length (105 bytes).
5. **The backfill never throws away an edit.** A row with an encrypted name AND a plain one: the plain copy is cleared
   only when it says the same. Otherwise it is a **conflict** (old code renamed the person after 0017: a stale opcache,
   a half-unpacked zip, old files put back): the row is kept as it is, the screens show the plain (newer) name
   (`Names::open` prefers a plain value, which Lead Desk itself never leaves next to an encrypted one), the run counts
   it (`conflicts`) and exits 1, one owner flag (`details_differ`, dedupe `name_conflict:<table>:<id>`, ids only) names
   the sign-up, and 0018 waits because the row still holds a plain name. Settled by `php app/cron.php backfill
   --adopt-plain-names` (encrypts the plain, newer value, verified as usual; `adopted`) or by editing the name in Lead
   Desk.
6. **Counts:** erased rows are counted under `cleared` (never `encrypted`), so "Encrypted N names" equals the rows that
   now hold an encrypted name. New counts in `--print`: `conflicts`, `adopted`, `upgraded`.
7. **Rewrite pass (`upgraded`):** after the plain step, and also after 0018, every non-erased row whose `name_hmac` is not
   `nameKey`'s is re-encrypted and re-hashed, with the same decrypt-and-compare check.
   Values that won't decrypt and rows still holding a plain name are left alone. A second run rewrites nothing.
8. **"(unreadable)" is never written as a name.** `Details::write` refuses (409 `name_unreadable`) a partial name edit
   whose other part reads "(unreadable)", and `Leads::update` a first-name-only change on a sign-up whose name reads so;
   giving the whole name replaces it. A queued `push_dentally` for a person whose name reads "(unreadable)" is deferred
   at claim time (an hour at a time), never handed to Claude.
9. **The import tool** (`norm_name`) uses the same folding as `nameKey` and drops an in-export family member only when
   the key AND the date of birth match (or one side has none), with a `member_duplicate_dropped:<i>` note. A father and
   son with the same name, or René 1950 and Rene 2016, are two people.
10. `tools/verify_upload_zip.py` checks the erased marker by `name_enc`, `first_name_enc` and `name_hmac` being NULL (the
    plain `name` column is gone after 0018).

11. **A failed migration names nobody.** `migrate.php`'s output, the Migrator's log lines and `schema_migration.note`
    pass the database's message through `Migrator::safeMessage`, which turns every quoted literal into `'?'` (MariaDB
    quotes the offending value: "Duplicate entry '…' for key", "Incorrect string value: '…'", and on a populated
    install that value can be a name). Table and column names, versions and counts stay. `test_05_migrations` checks it
    end to end with a re-run seed.
