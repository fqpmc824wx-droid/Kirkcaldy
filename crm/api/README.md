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
    routes.php          every /api route; the two still unbuilt (handset, erasures) answer 501
    migrate.php         php app/migrate.php
    cron.php            php app/cron.php minute|daily
    migrations/         0001 schema · 0002 seeds (roles, rules, settings, approved wording) · 0003 audit triggers (optional) · 0004 domain columns
    src/Core/           Config, Db, Clock, Crypto, Audit, ChangeFeed, RateLimiter, Log, Ulid, Json, Migrator, Http/*
    src/Auth/           sessions, LoginGuard, Passwords (Argon2id), Totp, Qr (SVG), ApiTokens, Permissions, Ctx
    src/Controllers/    Auth, Me, Users, Admin, SyncRuns · Home, People, Queue, Message, Sync
    src/Domain/         Phone, Text, ContactIndex, CallingWindow, Shifts, Settings, Flags, PracticePatient ·
                        Leads, Household, Details, Queue, Ladder, Callbacks, Outcomes, Undo, Stops, Outbox, Rules,
                        Templates, HouseRules, Script, Lists, Stats, Views, Activity, Hours, FlagActions
    src/Install/        Installer
    src/Cron/Jobs.php   minute and daily jobs (R17, R11, R5, Finish these, lock expiry · audit verify, purges, R15)
    data/common-passwords.txt
  config/               → upload next to public_html; the installer writes secret.php here (chmod 600)
    secret.example.php  the shape of secret.php (no real secrets in the repo, ever)
  storage/logs/         → next to public_html; logs carry ids, never patient values
  dev/router.php        LOCAL ONLY: php -S router that behaves like .htaccess
  tests/                run.php (the suite), apache_check.php (real .htaccess under Apache)
```

`app/`, `config/` and `storage/` each carry a deny-all `.htaccess`, in case one is ever uploaded into `public_html` by mistake.

## Deploying to Hostinger (Sunday)

The owner's step-by-step guide is `../DEPLOY.md`. The upload is `../dist/kd-team-upload.zip`, built by `python3 ../tools/package.py` and checked end to end by `sudo python3 ../tools/verify_upload_zip.py`. The summary below is for developers.

1. **hPanel › Websites:** add `team.kirkcaldydental.co.uk` (subdomain or its own site) and turn on SSL.
   - DNS: add the record Hostinger asks for in **Google Admin › Domains › DNS**.
   - **Don't touch MX, SPF or the nameservers.**
2. **hPanel › Advanced › PHP Configuration:** choose PHP **8.2 or 8.3**. Check that the extensions `pdo_mysql`, `sodium` and `mbstring` are on.
3. **hPanel › Databases:** create a database and a user, and note the name, user and password. The host is `localhost`.
4. **File Manager**, in `domains/team.kirkcaldydental.co.uk/`:
   - upload `public_html/*` into `public_html/`, including the dotfiles `.htaccess` and `.user.ini`
   - upload `app/`, `config/` and `storage/` **next to** `public_html`
   - make `config/` and `storage/` writable by PHP (700)
   - upload the front-end build (`web/dist/*`) into `public_html/` as well
5. Open `https://team.kirkcaldydental.co.uk/install/`:
   - **Step 1:** enter the database details, the address and the owner's name, email and password. This writes `config/secret.php` with fresh keys, runs the migrations, creates the owner and seeds the Practice Patient.
   - **Step 2:** scan the QR into an authenticator app and type a code.
   - The page then shows **Claude's API token once**: paste it into Claude's settings at once.
   - The installer locks itself after that.
6. **Back up `config/secret.php` offline** (the owner's password manager). Without `keys.enc`, every encrypted phone, email, DOB, first line and note is unreadable. Never keep it next to the database backups.
7. **hPanel › Advanced › Cron Jobs:**
   - `* * * * * php /home/uXXXX/domains/team.kirkcaldydental.co.uk/app/cron.php minute`
   - `30 7 * * * php /home/uXXXX/domains/team.kirkcaldydental.co.uk/app/cron.php daily`
8. Sign in. In Settings › Team & logins, make the receptionist's invite link and send it yourself, then enter the shifts.
   **Enter the rota before Claude runs the Sunday import.** Imported call-backs are for anyone on shift; the rota decides who rings them (and the 16:45 "after your shift" banner).
9. Claude's runs return `audit_head` ({seq, hash}): Claude appends it to the sheet's log tab every run, so the audit history is anchored outside the database (§10.4).

Later schema changes: upload `app/`, then run `php app/migrate.php` (hPanel › SSH, or a one-off cron).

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
php api/tests/run.php            # everything (about 20 s): lint, migrations, installer, auth, security, crypto, audit, cron, domain, sync, Ring next
php api/tests/run.php audit      # one area (the installer test always runs first)
KD_TEST_KEEP=1 php api/tests/run.php     # keep the temp dir (server log, config)
php api/tests/apache_check.php   # optional: the real .htaccess under Apache + mod_php + TLS (root, local only)
node tests/acceptance.spec.js    # from crm/: the Monday acceptance check end to end (CONTRACT §16; build web/ first)
```
- `KD_TEST_NOW=<ISO> php app/cron.php minute` runs the cron at a test time. Like `X-KD-Test-Now`, it works only when `secret.php` says env `dev`/`test` with `allow_time_travel`; production ignores it.
- Tests use throwaway databases named `kd_test_*`. Credentials come from `KD_TEST_DB_HOST/PORT/USER/PASS` (defaults: `127.0.0.1`, `3306`, `kd_test`, `kd_test_pw`).
- All data is synthetic: Ofcom drama numbers `07700 900xxx` and `.test` emails.
- Nothing contacts a real service.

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
- Never call out to the network from PHP.
- Values always go through bound parameters (`Db::*`).

Every write calls `Audit::record()` in the same transaction. Claude-visible changes also call `ChangeFeed::record()`. Patient values go in as plain values; the audit layer encrypts the personal ones and keeps only their hashes in the chain.
