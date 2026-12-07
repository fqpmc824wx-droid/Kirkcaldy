# Lead Desk API (PHP)

The PHP back end of the Lead Desk (`team.kirkcaldydental.co.uk`).
- **Spec:** `../DESIGN.md`.
- **API contract:** `../CONTRACT.md` (read it before you write a route or a screen).
- **Stack:** PHP 8.2+, MySQL 8 / MariaDB 10.6+, no Composer dependencies, no framework.

## Layout (mirrors the server, DESIGN.md §13)

```
api/
  public_html/          → upload to domains/team.kirkcaldydental.co.uk/public_html/
    .htaccess           HTTPS, routing, denies, security headers, cache rules
    .user.ini           display_errors off etc. (LSAPI/FPM)
    robots.txt          Disallow: /
    api/index.php       the API front controller (+ api/.htaccess: JSON-only CSP, no-store)
    d/index.php         self-serve details page (week 1; neutral stub for now)
    install/            the web installer (locks itself after the first install)
  app/                  → upload NEXT TO public_html (never inside it)
    bootstrap.php       autoloader, UTC, display_errors off
    routes.php          every /api route; the two still unbuilt (handset, Claude's half of an erasure) answer 501
    migrate.php         php app/migrate.php
    reset-2fa.php       php app/reset-2fa.php <email> --yes: a locked-out owner's last resort (removes the 6-digit code and recovery codes,
                        signs every session out, audited; the password stays; CONTRACT M35)
    cron.php            php app/cron.php minute|daily|meta|backfill (the Meta jobs ride on `minute`, after the core jobs, under their own lock;
                        `backfill` is run by hand after an update: it encrypts notes an older version stored in plain, prints how many remain, safe to re-run)
    migrations/         0001 schema · 0002 seeds (roles, rules, settings, approved wording) · 0003 audit triggers (optional) · 0004 domain columns ·
                        0005 opener (fresh_until, lead_key) · 0006 staff texts (outbox staff_text, body_enc) · 0007 their templates, permissions, import default ·
                        0008 the Meta link (meta_secret, meta_asset, meta_event, meta_lead_intake, meta_job; meta_down; meta.manage; R21; switches off) ·
                        0009 lead quality to Meta (meta_capi_event; the switch, off) ·
                        0010 the switch "owner 2FA required" (seeded ON; the installer records it OFF; CONTRACT §2.1) ·
                        0011 no-password device links (user.sign_in_method, session.kind, invite_link purpose 'device' + used_session_id, login_attempt 'link',
                        flag 'new_device', settings device_session_days 90 / device_idle_days 30; idempotent, a closure; CONTRACT §2.2, M30) ·
                        0012 the audit allow-list (audit.ctx_json, chain kd-audit-v3), person.dentally_error_enc, claude_run.errors_enc + error_count,
                        flag 'unreadable' (17 Nov security hardening; idempotent; CONTRACT M31) ·
                        0013 the staff notes' *_enc columns (lead: alt_contact_name, next_step_note, callback_said, stop_reason, lost_note; flag.resolution_note),
                        DROP TABLE phone_gram (CONTRACT M32, M33) · 0014 drops the plain note columns, and only when none holds a value: otherwise it
                        WAITS (migrate.php says so and exits 3) until `php app/cron.php backfill` has encrypted them ·
                        0015 recovery_code and api_token_ip (HMACs only), flag 'security' and 'bulk_access' (stage 3; idempotent; CONTRACT M35–M38) ·
                        0025 "What they've told us": lead.told_us_enc (one line per channel, bound encrypted), told_us_at, told_us_by, tracker_checks_enc
                        (the old tracker's checks); idempotent (V1.2 F1–F3) ·
                        0026 "Hold – don't call": lead.hold_reason_enc (the required reason, bound encrypted), hold_at, hold_by; held people
                        are on no call list (Calls, Ring today, Call-backs today, Lists::CALL_LISTS); idempotent (V1.2 B9) ·
                        0027 the patient file: activity.answered_at/answered_by,
                        lead.form_answers_enc, lead.family_hints_enc (bound encrypted); idempotent (V1.2 E2, E3, E5)
    src/Core/           Config, Db, Clock, Crypto, Audit, ChangeFeed, RateLimiter, Log, Ulid, Json, Migrator, Http/*
    src/Auth/           sessions (incl. device sessions), LoginGuard, Passwords (Argon2id), Totp, Qr (SVG), ApiTokens (every scope ends), Permissions (NEVER_ON_LINK), Ctx,
                        OwnerTwoFactor (the switch), DeviceName, RecoveryCodes, ReadGuard (the bulk-read bucket)
    src/Controllers/    Auth, Me, Users, Admin, SyncRuns · Home, People, Queue, Message, Sync, Privacy (erase, export) · MetaWebhook, MetaAdmin
    src/Meta/           the direct Meta link (CONTRACT §17): Graph + Transport/{CurlTransport,FakeTransport} (the only network code),
                        SendGuard, Secrets (write-only, 0x02 AEAD), Webhook, Leadgen, LeadPoll, FormMap, Health, Status, Capi, Erasure, Jobs
    src/Domain/         Phone, Text, ContactIndex, FreeText (the encrypted staff notes), CallingWindow, Shifts, Settings, Flags, PracticePatient ·
                        Leads, Household, Details, Queue, Ladder, Callbacks, Outcomes, Undo, Stops, Outbox, Texts, Rules, Signups (one door for every sign-up),
                        Templates, HouseRules, Script, Lists, Stats, Views, Activity, Hours, FlagActions, Erase (the erasure plan and the export)
    src/Install/        Installer
    src/Cron/Jobs.php   minute and daily jobs (R17, R11, R5, Finish these, lock expiry · audit verify, purges, R15)
    data/common-passwords.txt
  config/               → upload next to public_html; the installer writes secret.php here (chmod 600)
    secret.example.php  the shape of secret.php (no real secrets in the repo, ever)
  storage/logs/         → next to public_html; logs carry ids, never patient values; php-error.log too (renamed php-error-YYYY-MM-DD.log daily); the daily cron deletes logs after 60 days
  dev/router.php        LOCAL ONLY: php -S router that behaves like .htaccess
  tests/                run.php (the suite), apache_check.php (real .htaccess under Apache)
```

`app/`, `config/` and `storage/` each carry a deny-all `.htaccess`, in case one is ever uploaded into `public_html` by mistake.

## Deploying to Hostinger

The step-by-step guide is `../DEPLOY.md` (switch: Thu 19 Nov 08:00). The upload is `../dist/kd-team-upload.zip`, built by `python3 ../tools/package.py` and checked end to end by `sudo python3 ../tools/verify_upload_zip.py`. For developers, in short:

- **Where:** its own website `team.kirkcaldydental.co.uk` on the Hostinger Cloud Enterprise account `u780084456` (the one hosting kirkcaldydental.co.uk, 88.222.219.199), with `public_html/`, `app/`, `config/` and `storage/` side by side under `/home/u780084456/domains/team.kirkcaldydental.co.uk/`. Never a sub-folder of the main site.
- **Claude, through the Hostinger API** (after the owner's OK): `POST /api/hosting/v1/orders/{order}/onboardings` (the website), `PATCH …/php/version` 8.3 and `…/php/extensions` (`pdo_mysql`, `sodium`, `mbstring`), `POST /api/hosting/v1/accounts/{user}/databases`, `POST /api/hosting/v1/files/upload-urls` + TUS (the zip lands in `public_html`), a one-off cron job that unpacks it next to `public_html`, `POST …/ssl/setup`, and the two permanent cron jobs:
  - `* * * * * <php 8.3> /home/u780084456/domains/team.kirkcaldydental.co.uk/app/cron.php minute`
  - `30 7 * * * <php 8.3> /home/u780084456/domains/team.kirkcaldydental.co.uk/app/cron.php daily`
- **The owner:** one A record `team` at Squarespace; `/install/` (writes `config/secret.php` with fresh keys, runs the migrations, creates the owner, offers his TOTP with a **Skip for now** button and records the switch "owner 2FA required" off (CONTRACT §2.1), seeds the Practice Patient, shows Claude's token once, then locks itself); the offline backup of `config/secret.php` (never next to database backups); Amy's invite link and the shifts.
- Claude's runs return `audit_head` ({seq, hash}): Claude appends it to the sheet's log tab every run, so the audit history is anchored outside the database (§10.4).

Later schema changes: upload and unpack the new zip, then run `php app/migrate.php` once as a one-off cron job. If it says a step is waiting (exit 3), run `php app/cron.php backfill`, then `migrate.php` again.

## Local development

```bash
# MariaDB (once): apt-get install mariadb-server; mysqld_safe --user=mysql &
mariadb -uroot -e "CREATE USER 'kd_test'@'localhost' IDENTIFIED BY 'kd_test_pw';
  CREATE USER 'kd_test'@'127.0.0.1' IDENTIFIED BY 'kd_test_pw';
  GRANT ALL ON \`kd\_test%\`.* TO 'kd_test'@'localhost'; GRANT ALL ON \`kd\_test%\`.* TO 'kd_test'@'127.0.0.1';
  CREATE DATABASE kd_test_dev CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

# A dev instance: config OUTSIDE the repo, dev mode for the installer.
mkdir -p ~/.kd-dev/config ~/.kd-dev/storage/logs
KD_CONFIG_DIR=~/.kd-dev/config KD_STORAGE_DIR=~/.kd-dev/storage KD_INSTALL_ENV=dev \
  php -S 127.0.0.1:8080 api/dev/router.php
# open http://127.0.0.1:8080/install/
#   database kd_test_dev, user kd_test, address http://127.0.0.1:8080
```
- In dev, the session cookie is `kd_dev` (not `__Host-`, because there is no https).
- `KD_INSTALL_ENV=test` also turns on `X-KD-Test-Now` time travel.
- `dev/router.php` serves `web/dist/` (override it with `KD_WEB_DIST`) together with the API, so the built front end works same-origin.

**Vite dev server:**
- Proxy `/api` to `http://127.0.0.1:8080`, and **rewrite the `Origin` header to the PHP address**: in the proxy's `configure`, run `proxyReq.setHeader('origin', 'http://127.0.0.1:8080')`.
- Or install with the Vite address as the app URL.
- Otherwise every write answers `403 origin_failed`, by design.

## Tests

```bash
php api/tests/run.php            # everything (about 110 s, 327 tests on 6 Dec): lint, migrations, installer, auth (incl. the owner 2FA switch, test_22), security, crypto, audit (incl. the allow-list, test_51), cron, domain, sync, Ring next, staff texts, the Meta link, device links, encrypted notes and search (test_97), and last test_99 (hardening + every audit row the suite wrote)
php api/tests/run.php audit      # one area (the installer test always runs first)
KD_TEST_KEEP=1 php api/tests/run.php     # keep the temp dir (server log, config)
php api/tests/apache_check.php   # optional: the real .htaccess under Apache + mod_php + TLS (root, local only)
node tests/acceptance.spec.js    # from crm/: the acceptance check end to end (CONTRACT §16; build web/ first)
```
- `KD_TEST_NOW=<ISO> php app/cron.php minute` runs the cron at a test time. Like `X-KD-Test-Now`, it works only when `secret.php` says env `dev`/`test` with `allow_time_travel`; production ignores it.
- Tests use throwaway databases named `kd_test_*`. Credentials come from `KD_TEST_DB_HOST/PORT/USER/PASS` (defaults: `127.0.0.1`, `3306`, `kd_test`, `kd_test_pw`).
- Two builds on one database server: `KD_TEST_DB_NAME` names the suite's own database (default `kd_test_run`) and `KD_TEST_DB_PREFIX` goes in front of every other database a test makes (default `<KD_TEST_DB_NAME>_` when that is set, else `kd_test_`: `kd_test_mig`, `kd_test_b2`, `kd_test_names`, `kd_test_skip`, `kd_test_apache`; the web tests' `kd_test_frontend` and `kd_test_acceptance`, the zip check's `kd_test_zipcheck`). Example: `KD_TEST_DB_NAME=kd_test_enc KD_TEST_DB_PREFIX=kd_test_enc_ php api/tests/run.php`. The real-API web test's database can also be named outright with `KD_TEST_FRONTEND_DB`, and the zip check's with `KD_ZIPCHECK_DB_NAME` (its Apache ports with `KD_ZIPCHECK_HTTP_PORT` and `KD_ZIPCHECK_HTTPS_PORT`). The web tests' ports move with `KD_SMOKE_PORT`, `KD_REAL_API_PORT` and `KD_ACCEPT_PORT`. The smoke and real-API tests stop at once (exit 2) when their port is already taken: otherwise they would test another checkout's server.
- `test_99n_names` (runs last) covers the encrypted names (M40): storage, the row/column binding, search and sort parity, R18 and the 409, erasure, export, the feed, undo, the Dentally payload, the update path on a populated database (0017, backfill, a forced rollback, a backfill under a PHP without intl, stale hashes rewritten, a name conflict kept and flagged then adopted, 0018), padding, the intl-free match key, ß/apostrophe/hyphen equivalence, looser search, the "(unreadable)" write guard, a static check that every raw lead/person read decrypts its names, and no name in any log.
- `test_99z_find_people` (after `test_99n_names`) covers sort, filters, the family call lists and the family fields (relationship and own phone, bound like every other number).
- All data is synthetic: Ofcom drama numbers `07700 900xxx` and `.test` emails.
- Nothing contacts a real service. The Meta tests start the fake Graph server (`php -S 127.0.0.1:<free port> api/tests/fake_graph/router.php`) and point the test instance at it (`meta.graph_base` in its secret.php, env test); it refuses calls without a correct `appsecret_proof`, logs every call to `storage/fake-graph.log` (never a token value) and hands out fresh fake secrets that test_94 greps for.

## The domain layer (built 14 Nov)

- Every Monday route of `../CONTRACT.md` §8–§12 is built. Only two are still stubs (they answer 501):
  - `GET /api/me/active` (handset mode, a stretch goal)
  - `POST /api/v1/erasures/{id}/complete` (week 3)
- `src/Domain/` holds the rules, and `src/Controllers/{Home,People,Queue,Message,Sync}Controller.php` hold the routes. CONTRACT.md §15 maps them and lists every decision and additive field.
- `Cron/Jobs.php`:
  - minute: R17, R11 missed call-backs, Finish these, lock expiry, R5
  - daily: the audit check, purges, R15 retention review
- `Domain/PracticePatient::reset()` backs `POST /api/practice/reset`.
- `public_html/d/index.php` (the self-serve link, week 1) is still the neutral stub. When it ships, set the setting `self_serve_live` to true: the templates then carry `{link}`, and the one text is rendered from T1 instead of Claude's leadText().

Rules for SQL in this codebase (checked by `tests/test_00_lint.php`):
- Back-quote the tables `` `lead` `` and `` `user` ``: **LEAD is reserved in MySQL 8**.
- Never use `NOW()`: bind `Clock::db()`.
- Never call out to the network from PHP, except through `KD\Meta\Graph` (only `Meta/Transport/CurlTransport.php` may call `curl_init`, only `Meta/Graph.php` may name Graph's host).
- Values always go through bound parameters (`Db::*`).

Every write calls `Audit::record()` in the same transaction. Claude-visible changes also call `ChangeFeed::record()`. Patient values go in as plain values; the audit layer encrypts the personal ones and keeps only their hashes in the chain. **A new key you pass to `Audit::record()` must be classified** in `Audit::SAFE_FIELDS` (a non-personal id, code, count, time or switch) or `PERSONAL_FIELDS`: an unlisted key is encrypted anyway, logs `audit_unclassified`, and fails `test_51`/`test_99`. Never put free text in `reason` expecting to query it: it is encrypted (`Audit::reasonOf()`).
